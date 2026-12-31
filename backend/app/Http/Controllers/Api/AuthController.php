<?php

namespace App\Http\Controllers\Api;

use App\Domains\Notifications\Services\BrandedMail;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\TenantMailBranding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /** Hash of a random string, compared against when the email is unknown. */
    protected static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make(Str::random(32));
    }

    /**
     * Register a new B2C customer against the current storefront tenant
     * (resolved by ResolveTenant from the request Host header). Agent/
     * Sub-Agent/Staff accounts are created via TenantController's nested
     * user endpoints, not this public endpoint.
     */
    public function register(Request $request)
    {
        $tenant = $request->attributes->get('resolved_tenant') ?? app(\App\Domains\Tenancy\Services\TenantContext::class)->get();

        if (! $tenant) {
            abort(422, 'Unable to resolve which storefront to register against.');
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', \App\Support\Security\SafeText::PERSON],
            'email' => [
                'required', 'email', 'max:191',
                Rule::unique('users')->where('tenant_id', $tenant->id),
            ],
            // users has a (tenant_id, phone) unique index: say so nicely
            // instead of failing with a database error.
            'phone' => [
                'nullable', 'string', 'max:20',
                new \App\Rules\UniquePhone($tenant->id),
            ],
            'password' => ['required', 'string', 'min:8'],
            'marketing_consent' => ['nullable', 'boolean'],
            'referral_code' => ['nullable', 'string', 'max:16'],
        ]);

        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'password_hash' => Hash::make($data['password']),
            'role' => User::ROLE_CUSTOMER,
            'status' => User::STATUS_ACTIVE,
        ]);

        Wallet::create([
            'tenant_id' => $tenant->id,
            'owner_type' => Wallet::OWNER_USER,
            'owner_id' => $user->id,
        ]);

        // Signing up means accepting the terms shown on the form; offers
        // only with a separate, unticked-by-default opt-in (DPDP Act).
        $referrer = ! empty($data['referral_code'])
            ? User::query()->where('tenant_id', $tenant->id)->where('referral_code', strtoupper(trim($data['referral_code'])))->value('id')
            : null;
        $user->forceFill(['terms_accepted_at' => now(), 'marketing_consent' => (bool) ($data['marketing_consent'] ?? false), 'referred_by_user_id' => $referrer, 'signup_type' => 'customer'])->save();
        $privacy = app(\App\Domains\Privacy\Services\PrivacyService::class);
        $privacy->log($user, 'terms', true, $request);
        if ($user->marketing_consent) {
            $privacy->setMarketing($user, true, $request);
        }

        $token = $user->issueApiToken();

        // Customer journeys: the welcome email goes out straight away.
        $engagement = app(\App\Domains\Engagement\Services\EngagementService::class);
        dispatch(fn () => $engagement->welcome($user))->afterResponse();

        return response()->json([
            'user' => new UserResource($user),
            'token' => $token,
        ], 201);
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'tenant_uuid' => ['nullable', 'uuid'],
            'two_factor_code' => ['nullable', 'string', 'max:20'],
        ]);

        // Lock the email (from this address) out for a while after too
        // many wrong passwords or codes. Limits are set in admin
        // (Security settings).
        $security = app(\App\Domains\Settings\Services\SettingsService::class)->get('security');
        $maxAttempts = max(1, (int) $security['login_max_attempts']);
        $lockSeconds = max(1, (int) $security['login_lockout_minutes']) * 60;
        $throttleKey = 'login:'.Str::lower($data['email']).'|'.$request->ip();
        // Same email from every address together: stops password guessing
        // spread over many IPs (botnets, rotating proxies).
        $accountKey = 'login-account:'.Str::lower($data['email']);
        $accountMax = $maxAttempts * max(1, (int) config('security.account_lock_multiplier', 3));

        if (RateLimiter::tooManyAttempts($throttleKey, $maxAttempts) || RateLimiter::tooManyAttempts($accountKey, $accountMax)) {
            $minutes = (int) ceil(max(RateLimiter::availableIn($throttleKey), RateLimiter::availableIn($accountKey)) / 60);
            \App\Support\Security\SecurityEvents::record('login_locked', ['email' => Str::lower($data['email'])]);

            return response()->json([
                'message' => "Too many sign-in attempts. Please try again in {$minutes} minute(s).",
                'errors' => ['email' => ["Too many sign-in attempts. Please try again in {$minutes} minute(s)."]],
            ], 429);
        }

        // Each site and app only accepts its own brand's accounts (see
        // BrandAccess). The same email may have an account on more than
        // one brand: use the one that belongs to this site.
        $onlyTenantId = null;
        if (! empty($data['tenant_uuid'])) {
            $tenant = Tenant::query()->where('uuid', $data['tenant_uuid'])->first();
            abort_if(! $tenant, 422, 'Unknown tenant.');
            $onlyTenantId = $tenant->id;
        }

        $site = $request->attributes->get('resolved_tenant') ?? app(\App\Domains\Tenancy\Services\TenantContext::class)->get();
        $candidates = app(\App\Domains\Tenancy\Services\BrandAccess::class)
            ->candidates($data['email'], $site, \App\Domains\Tenancy\Services\BrandAccess::isAppRequest($request), $onlyTenantId);

        // Check a dummy hash for unknown emails too, so response time does
        // not reveal which email addresses have accounts.
        $user = null;
        $passwordOk = false;
        foreach ($candidates as $candidate) {
            if ($candidate->password_hash && Hash::check($data['password'], $candidate->password_hash)) {
                $user = $candidate;
                $passwordOk = true;
                break;
            }
        }
        if ($candidates->isEmpty()) {
            Hash::check($data['password'], self::dummyHash());
        }
        $user ??= $candidates->first();

        if (! $user || ! $user->password_hash || ! $passwordOk) {
            RateLimiter::hit($throttleKey, $lockSeconds);
            RateLimiter::hit($accountKey, $lockSeconds * 3);
            \App\Support\Security\SecurityEvents::record('login_failed', ['email' => Str::lower($data['email'])], $user?->id, $user?->tenant_id);
            throw ValidationException::withMessages([
                'email' => ['These credentials do not match our records.'],
            ]);
        }

        return $this->finishSignIn($user, $data['two_factor_code'] ?? null, $throttleKey, $accountKey, $lockSeconds, $security, 'password');
    }

    /**
     * The part of signing in that is the same for a password and a one-time
     * code: account status, the authenticator-app code when 2FA is on, then
     * the token.
     */
    protected function finishSignIn(User $user, ?string $twoFactorCode, string $throttleKey, string $accountKey, int $lockSeconds, array $security, string $method)
    {
        if ($user->status !== User::STATUS_ACTIVE) {
            throw ValidationException::withMessages([
                'email' => ["This account is currently {$user->status} and cannot sign in."],
            ]);
        }

        // Super admin and staff sign in with their password (and two-factor),
        // never with a one-time code alone: someone who gets into an admin's
        // mailbox or phone must not get into the back office.
        if ($method === 'otp' && $user->isPlatformStaff()) {
            \App\Support\Security\SecurityEvents::record('otp_admin_refused', ['email' => $user->email], $user->id, $user->tenant_id);
            throw ValidationException::withMessages([
                'code' => ['Admin accounts sign in with their password. Use "Sign in with password".'],
            ]);
        }

        if (! \App\Support\Security\StaffNetwork::allows($user, request()->ip())) {
            \App\Support\Security\SecurityEvents::record('staff_ip_blocked', ['email' => $user->email, 'path' => 'sign-in'], $user->id, $user->tenant_id);
            // Same answer as a wrong password: from outside, nobody learns that
            // the password was right.
            throw ValidationException::withMessages([
                'email' => ['These credentials do not match our records.'],
            ]);
        }

        $twoFactor = app(\App\Domains\Auth\Services\TwoFactorService::class);
        if ($twoFactor->isEnabled($user)) {
            if (empty($twoFactorCode)) {
                return response()->json([
                    'message' => 'Enter the 6-digit code from your authenticator app.',
                    'two_factor_required' => true,
                    'errors' => ['two_factor_code' => ['Enter the 6-digit code from your authenticator app.']],
                ], 422);
            }
            if (! $twoFactor->attempt($user, $twoFactorCode)) {
                RateLimiter::hit($throttleKey, $lockSeconds);
                RateLimiter::hit($accountKey, $lockSeconds * 3);
                \App\Support\Security\SecurityEvents::record('2fa_failed', ['email' => $user->email], $user->id, $user->tenant_id);

                return response()->json([
                    'message' => 'That code is not valid. Check the time on your phone and try again.',
                    'two_factor_required' => true,
                    'errors' => ['two_factor_code' => ['That code is not valid.']],
                ], 422);
            }
        }

        // Staff sign-in, second step by email (Dec 28 2026, Saravanan: "one is password and other
        // is Email OTP"). Roles in Security > email_code_roles get a 6-digit code at their email
        // after the right password. Anyone who has the authenticator app on uses that instead.
        if (! $twoFactor->isEnabled($user) && $method === 'password'
            && in_array($user->role, (array) ($security['email_code_roles'] ?? []), true)) {
            $stop = $this->emailCodeStep($user, $twoFactorCode, $throttleKey, $accountKey, $lockSeconds);
            if ($stop) {
                return $stop;
            }
        }

        RateLimiter::clear($throttleKey);
        $user->forceFill(['last_login_at' => now()])->save();
        // Only one-time-code sign-ins are marked (the log never mentions passwords).
        \App\Support\Security\SecurityEvents::record('login_ok', ['email' => $user->email, 'role' => $user->role] + ($method === 'otp' ? ['method' => 'otp'] : []), $user->id, $user->tenant_id);

        $token = $user->issueApiToken('api', \App\Domains\Tenancy\Services\BrandAccess::isAppRequest(request()));

        return response()->json([
            'user' => new UserResource($user),
            'token' => $token,
            // Admin requires 2FA for this role and it isn't set up yet:
            // the portal sends the user to the security page.
            'two_factor_setup_required' => ! $twoFactor->isEnabled($user)
                && in_array($user->role, (array) $security['require_2fa_roles'], true),
        ]);
    }

    /**
     * The emailed code after the password. Returns the answer to send back while the code is
     * still needed, or null once the right code is in. A new code goes out at most once a
     * minute (an earlier code stops working); a code works for security.otp_login.minutes.
     */
    protected function emailCodeStep(User $user, ?string $code, string $throttleKey, string $accountKey, int $lockSeconds)
    {
        $otp = app(\App\Domains\Auth\Services\LoginOtpService::class);
        $minutes = max(1, (int) config('security.otp_login.minutes', 10));
        $masked = preg_replace('/^(.).*?(.)?@/', '$1•••$2@', (string) $user->email);
        $code = $code !== null ? trim($code) : '';

        if ($code === '') {
            $gapKey = 'staff-code-gap:'.$user->id;
            if (RateLimiter::tooManyAttempts($gapKey, 1)) {
                $wait = RateLimiter::availableIn($gapKey);
                $message = "We already sent a code to {$masked}. Check the inbox and spam folder. A new code can be sent in {$wait} seconds.";
            } else {
                RateLimiter::hit($gapKey, 60);
                $sent = $otp->issue($user, null, 'email', request()->ip());
                \App\Support\Security\SecurityEvents::record($sent ? 'staff_code_sent' : 'staff_code_not_sent', ['email' => $user->email], $user->id, $user->tenant_id);
                if (! $sent) {
                    return response()->json(['message' => "We couldn't send the sign-in code to your email just now. Please try again in a minute, or ask a super admin for help."], 503);
                }
                $message = "We sent a 6-digit sign-in code to {$masked}. Enter it to finish signing in. It works for {$minutes} minutes.";
            }

            return response()->json([
                'message' => $message,
                'two_factor_required' => true,
                'two_factor_method' => 'email',
                'errors' => ['two_factor_code' => [$message]],
            ], 422);
        }

        if (! $otp->verify(collect([$user]), $code)) {
            RateLimiter::hit($throttleKey, $lockSeconds);
            RateLimiter::hit($accountKey, $lockSeconds * 3);
            \App\Support\Security\SecurityEvents::record('staff_code_failed', ['email' => $user->email], $user->id, $user->tenant_id);
            $message = 'That code is not valid or has expired. Sign in again to get a new code.';

            return response()->json([
                'message' => $message,
                'two_factor_required' => true,
                'two_factor_method' => 'email',
                'errors' => ['two_factor_code' => [$message]],
            ], 422);
        }

        return null;
    }

    /**
     * "Login with OTP", step 1: send a 6-digit code to the account's email
     * or mobile. Works for accounts without a password too (people moved
     * over from the old portal). Same answer whether or not the account
     * exists, so it cannot be used to find out who has an account. Limits:
     * the route's per-address throttle and bot check, then per email /
     * number a gap between codes and a cap per hour.
     */
    public function requestOtp(Request $request)
    {
        abort_unless((bool) config('security.otp_login.enabled'), 404);
        $data = $request->validate([
            'login' => ['required', 'string', 'max:191'],
            'tenant_uuid' => ['nullable', 'uuid'],
        ]);
        [$via, $id] = $this->otpIdentifier($data['login']);

        $generic = response()->json([
            'message' => $via === 'phone'
                ? 'If this mobile number has an account, we have sent a 6-digit code by SMS (and to the email on the account).'
                : 'If this email has an account, we have sent a 6-digit code to it.',
            'resend_after' => (int) config('security.otp_login.resend_seconds'),
        ]);

        $gapKey = 'otp-gap:'.$id;
        $hourKey = 'otp-hour:'.$id;
        if (RateLimiter::tooManyAttempts($gapKey, 1)) {
            $s = RateLimiter::availableIn($gapKey);

            return response()->json(['message' => "Please wait {$s} seconds before asking for another code.", 'resend_after' => $s], 429);
        }
        if (RateLimiter::tooManyAttempts($hourKey, max(1, (int) config('security.otp_login.per_hour')))) {
            $m = (int) ceil(RateLimiter::availableIn($hourKey) / 60);
            \App\Support\Security\SecurityEvents::record('otp_limit', ['login' => $id]);

            return response()->json(['message' => "Too many codes asked for. Please try again in {$m} minute(s), or sign in with your password."], 429);
        }
        RateLimiter::hit($gapKey, max(1, (int) config('security.otp_login.resend_seconds')));
        RateLimiter::hit($hourKey, 3600);

        $user = $this->otpCandidates($request, $via, $id, $data['tenant_uuid'] ?? null)
            ->first(fn (User $u) => $u->status === User::STATUS_ACTIVE && ! $u->is_guest);
        if ($user) {
            $site = $request->attributes->get('resolved_tenant') ?? app(\App\Domains\Tenancy\Services\TenantContext::class)->get();
            $sent = app(\App\Domains\Auth\Services\LoginOtpService::class)->issue($user, $site, $via, $request->ip());
            \App\Support\Security\SecurityEvents::record($sent ? 'otp_sent' : 'otp_not_sent', ['login' => $id, 'channels' => $sent], $user->id, $user->tenant_id);
        }

        return $generic;
    }

    /**
     * "Login with OTP", step 2: the code signs the account in. Wrong codes
     * count towards the same lock as wrong passwords.
     */
    public function verifyOtp(Request $request)
    {
        abort_unless((bool) config('security.otp_login.enabled'), 404);
        $data = $request->validate([
            'login' => ['required', 'string', 'max:191'],
            'code' => ['required', 'string', 'max:12'],
            'tenant_uuid' => ['nullable', 'uuid'],
            'two_factor_code' => ['nullable', 'string', 'max:20'],
        ]);
        [$via, $id] = $this->otpIdentifier($data['login']);

        $security = app(\App\Domains\Settings\Services\SettingsService::class)->get('security');
        $maxAttempts = max(1, (int) $security['login_max_attempts']);
        $lockSeconds = max(1, (int) $security['login_lockout_minutes']) * 60;
        $throttleKey = 'login:'.$id.'|'.$request->ip();
        $accountKey = 'login-account:'.$id;
        $accountMax = $maxAttempts * max(1, (int) config('security.account_lock_multiplier', 3));
        if (RateLimiter::tooManyAttempts($throttleKey, $maxAttempts) || RateLimiter::tooManyAttempts($accountKey, $accountMax)) {
            $minutes = (int) ceil(max(RateLimiter::availableIn($throttleKey), RateLimiter::availableIn($accountKey)) / 60);
            \App\Support\Security\SecurityEvents::record('login_locked', ['login' => $id]);

            return response()->json([
                'message' => "Too many sign-in attempts. Please try again in {$minutes} minute(s).",
                'errors' => ['code' => ["Too many sign-in attempts. Please try again in {$minutes} minute(s)."]],
            ], 429);
        }

        $candidates = $this->otpCandidates($request, $via, $id, $data['tenant_uuid'] ?? null);
        $otp = app(\App\Domains\Auth\Services\LoginOtpService::class);
        // Authenticator app on and its code not given yet: ask for it and
        // keep the one-time code, so the person does not need a new one.
        $peek = empty($data['two_factor_code']) ? $otp->verify($candidates, $data['code'], false) : null;
        if ($peek && $peek->status === User::STATUS_ACTIVE && app(\App\Domains\Auth\Services\TwoFactorService::class)->isEnabled($peek)) {
            return response()->json([
                'message' => 'Enter the 6-digit code from your authenticator app.',
                'two_factor_required' => true,
                'errors' => ['two_factor_code' => ['Enter the 6-digit code from your authenticator app.']],
            ], 422);
        }
        $user = $otp->verify($candidates, $data['code']);
        if (! $user) {
            RateLimiter::hit($throttleKey, $lockSeconds);
            RateLimiter::hit($accountKey, $lockSeconds * 3);
            \App\Support\Security\SecurityEvents::record('otp_failed', ['login' => $id], $candidates->first()?->id, $candidates->first()?->tenant_id);
            throw ValidationException::withMessages([
                'code' => ['That code is not valid or has expired. Ask for a new code and try again.'],
            ]);
        }
        RateLimiter::clear($accountKey);

        return $this->finishSignIn($user, $data['two_factor_code'] ?? null, $throttleKey, $accountKey, $lockSeconds, $security, 'otp');
    }

    /** @return array{0: 'email'|'phone', 1: string} how the person identified themselves, normalised */
    protected function otpIdentifier(string $login): array
    {
        $login = trim($login);
        if (str_contains($login, '@')) {
            if (! filter_var($login, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['login' => ['Enter a valid email address or mobile number.']]);
            }

            return ['email', Str::lower($login)];
        }
        $variants = \App\Domains\Tenancy\Services\BrandAccess::phoneVariants($login);
        if (! $variants) {
            throw ValidationException::withMessages(['login' => ['Enter a valid email address or mobile number.']]);
        }
        $digits = preg_replace('/\D/', '', $login);
        // One key per number however it was typed (+91 / 0 / spaces).
        $key = preg_match('/^(?:0|91)?([6-9]\d{9})$/', $digits, $m) ? '91'.$m[1] : $digits;

        return ['phone', 'tel:'.$key];
    }

    /** Accounts this site's sign-in may use for that email or number (same rules as password sign-in). */
    protected function otpCandidates(Request $request, string $via, string $id, ?string $tenantUuid)
    {
        $onlyTenantId = null;
        if ($tenantUuid) {
            $onlyTenantId = Tenant::query()->where('uuid', $tenantUuid)->value('id');
            abort_if(! $onlyTenantId, 422, 'Unknown tenant.');
        }
        $site = $request->attributes->get('resolved_tenant') ?? app(\App\Domains\Tenancy\Services\TenantContext::class)->get();
        $access = app(\App\Domains\Tenancy\Services\BrandAccess::class);
        $app = \App\Domains\Tenancy\Services\BrandAccess::isAppRequest($request);

        return $via === 'email'
            ? $access->candidates($id, $site, $app, $onlyTenantId)
            : $access->candidatesByPhone(substr($id, 4), $site, $app, $onlyTenantId);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out.']);
    }

    /**
     * Stay signed in while the app is used (Dec 30): once a day the phone app
     * swaps its login for a fresh one of the same length. Customers (roles in
     * security.renew_session_roles) and agents' app logins ('api-app') are
     * renewed; staff and admin logins keep their fixed hours. Guest checkout
     * sessions, partner API keys and other named tokens are never renewed.
     */
    public function refresh(Request $request)
    {
        $user = $request->user();
        $current = $user->currentAccessToken();
        $roles = (array) (app(\App\Domains\Settings\Services\SettingsService::class)->get('security')['renew_session_roles'] ?? []);
        $renews = $current instanceof \Laravel\Sanctum\PersonalAccessToken && (
            ($current->name === 'api' && in_array($user->role, $roles, true) && $user->role === User::ROLE_CUSTOMER)
            || ($current->name === 'api-app' && ($user->role === User::ROLE_CUSTOMER || in_array($user->role, User::PARTNER_LOGIN_ROLES, true)))
        );
        if ($user->is_guest || ! $renews || ($current->created_at && $current->created_at->gt(now()->subDay()))) {
            return response()->json(['refreshed' => false]);
        }

        $token = DB::transaction(function () use ($user, $current) {
            $token = $user->issueApiToken($current->name);
            $current->delete();

            return $token;
        });

        return response()->json(['refreshed' => true, 'token' => $token, 'user' => new UserResource($user)]);
    }

    public function me(Request $request)
    {
        return new UserResource($request->user());
    }

    /**
     * Self-service profile edit — name/phone/email only. Email uniqueness
     * is scoped to the user's own tenant, same rule as register().
     */
    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', \App\Support\Security\SafeText::PERSON],
            'phone' => [
                'nullable', 'string', 'max:20',
                new \App\Rules\UniquePhone($user->tenant_id, $user->id),
            ],
            'email' => [
                'nullable', 'email', 'max:191',
                Rule::unique('users')->where('tenant_id', $user->tenant_id)->ignore($user->id),
            ],
        ]);

        // A new email or mobile number decides where reset links and sign-in
        // codes go, so it needs proof that the account owner is asking, not
        // someone holding a stolen session: the current password, or (for
        // travellers, many of whom sign in with codes only) a code sent to the
        // email or mobile already on the account (POST /auth/profile/contact-code).
        $changesContact = (array_key_exists('email', $data) && $data['email'] !== $user->email)
            || (array_key_exists('phone', $data) && $data['phone'] !== $user->phone);
        if ($changesContact) {
            $this->confirmContactChange($request, $user);
            \App\Support\Security\SecurityEvents::record('contact_changed', ['email' => $user->email, 'new_email' => $data['email'] ?? $user->email], $user->id, $user->tenant_id);
        }

        $user->forceFill($data)->save();

        return new UserResource($user->fresh());
    }

    /** Throws unless the request carries the current password, or for a traveller a valid contact code. */
    protected function confirmContactChange(Request $request, User $user): void
    {
        $pw = (string) $request->input('current_password', '');
        if ($pw !== '' && $user->password_hash && Hash::check($pw, $user->password_hash)) {
            return;
        }
        $isTraveller = $user->role === User::ROLE_CUSTOMER;
        $code = (string) $request->input('contact_code', '');
        if ($isTraveller && $code !== '' && app(\App\Domains\Auth\Services\LoginOtpService::class)->verify(collect([$user]), $code)) {
            return;
        }

        throw ValidationException::withMessages([
            'current_password' => [$isTraveller
                ? 'To change your email or mobile number, enter your current password, or the code we send to the email or mobile already on your account.'
                : 'Enter your current password to change your email or mobile number, or ask your admin to change it.'],
        ])->status(422);
    }

    /**
     * Sends a traveller a one-time code to the email (and mobile, if any)
     * already on the account, to confirm a change of email or mobile number
     * without the password. Same limits as the sign-in code.
     */
    public function sendContactCode(Request $request)
    {
        $user = $request->user();
        abort_unless($user->role === User::ROLE_CUSTOMER, 403, 'Use your current password to change your email or mobile number.');

        $gapKey = 'contact-code-gap:'.$user->id;
        if (RateLimiter::tooManyAttempts($gapKey, 1)) {
            $s = RateLimiter::availableIn($gapKey);

            return response()->json(['message' => "Please wait {$s} seconds before asking for another code.", 'resend_after' => $s], 429);
        }
        RateLimiter::hit($gapKey, max(1, (int) config('security.otp_login.resend_seconds')));

        $sent = app(\App\Domains\Auth\Services\LoginOtpService::class)->issue($user, null, $user->phone ? 'phone' : 'email', $request->ip());
        abort_if(! $sent, 422, 'We could not send a code just now. Please try again, or use your password.');

        return response()->json([
            'message' => 'We sent a code to the email or mobile already on your account.',
            'sent_to' => array_values($sent),
            'resend_after' => (int) config('security.otp_login.resend_seconds'),
        ]);
    }

    /**
     * Change password while logged in — requires the current password.
     */
    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = $request->user();

        if (! $user->password_hash || ! Hash::check($data['current_password'], $user->password_hash)) {
            throw ValidationException::withMessages([
                'current_password' => ['Your current password is incorrect.'],
            ]);
        }

        $user->forceFill(['password_hash' => Hash::make($data['password'])])->save();
        // Sign out every other device that was using the old password.
        $current = $user->currentAccessToken();
        $user->tokens()->when($current && isset($current->id), fn ($q) => $q->where('id', '!=', $current->id))->delete();

        return response()->json(['message' => 'Password updated.']);
    }

    /**
     * Request a password reset code. Tenant-scoped (see the
     * password_reset_tokens migration for why) — a plain 8-character code
     * rather than a long opaque token, since the reset page asks the user
     * to type it in rather than following a mailed deep link (multi-tenant
     * custom domains make a single reliable link host awkward to resolve
     * from here). Always returns the same message whether or not the
     * email exists, so this can't be used to enumerate accounts.
     *
     * The actual mail send is wrapped in a try/catch: no notification
     * gateway is configured yet (see NotificationGatewayConfig — schema
     * exists, nothing sends through it today), so right now this
     * typically lands in storage/logs/laravel.log via the default mail
     * driver rather than a real inbox. Once a real mail driver/gateway is
     * wired up, this starts delivering for real with no code change here.
     */
    public function forgotPassword(Request $request)
    {
        $tenant = $request->attributes->get('resolved_tenant') ?? app(\App\Domains\Tenancy\Services\TenantContext::class)->get();
        abort_if(! $tenant, 422, 'Unable to resolve which storefront this reset is for.');

        $data = $request->validate(['email' => ['required', 'email']]);

        // The account this site's sign-in would use (same rules as login).
        $user = app(\App\Domains\Tenancy\Services\BrandAccess::class)
            ->candidates($data['email'], $tenant, \App\Domains\Tenancy\Services\BrandAccess::isAppRequest($request))->first();

        if ($user) {
            $code = strtoupper(Str::random(8));

            DB::table('password_reset_tokens')->updateOrInsert(
                ['tenant_id' => $user->tenant_id, 'email' => $user->email],
                ['token' => Hash::make($code), 'created_at' => now()],
            );

            $branding = TenantMailBranding::resolve($tenant);
            $first = preg_split('/\s+/', trim((string) $user->name))[0] ?? '';

            try {
                BrandedMail::send(
                    $user->email,
                    'Your password reset code',
                    'Hi '.($first !== '' ? $first : 'there').",\n\nYour {$branding['brand_name']} password reset code is: {$code}\n\n"
                        ."Enter it on the reset screen and choose a new password. The code expires in 60 minutes.\n\n"
                        ."If you didn't request this, you can ignore this email. Your password stays the same.",
                    $tenant,
                    ['event' => 'password_reset', 'code' => $code, 'code_note' => 'The code expires in 60 minutes.'],
                );
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json(['message' => 'If that email is registered, a password reset code has been sent.']);
    }

    /**
     * Complete a password reset with the code from forgotPassword().
     */
    public function resetPassword(Request $request)
    {
        $tenant = $request->attributes->get('resolved_tenant') ?? app(\App\Domains\Tenancy\Services\TenantContext::class)->get();
        abort_if(! $tenant, 422, 'Unable to resolve which storefront this reset is for.');

        $data = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'max:200', 'confirmed'],
        ]);

        $user = app(\App\Domains\Tenancy\Services\BrandAccess::class)
            ->candidates($data['email'], $tenant, \App\Domains\Tenancy\Services\BrandAccess::isAppRequest($request))->first();
        $record = $user ? DB::table('password_reset_tokens')
            ->where('tenant_id', $user->tenant_id)
            ->where('email', $user->email)
            ->first() : null;

        // Codes last config('security.password_reset_minutes') and are thrown
        // away after a few wrong tries, so they cannot be guessed. (The old
        // check, now()->diffInMinutes(created_at) <= 60, was always true on
        // Carbon 3 because the difference is negative: codes never expired.)
        $attemptsKey = 'reset-attempts:'.$tenant->id.'|'.Str::lower($data['email']);
        $expired = $record && \Illuminate\Support\Carbon::parse($record->created_at)
            ->addMinutes(max(1, (int) config('security.password_reset_minutes', 30)))->isPast();
        $codeIsValid = $record && ! $expired && Hash::check($data['token'], $record->token);

        if (! $codeIsValid) {
            if ($record && RateLimiter::hit($attemptsKey, 3600) >= max(1, (int) config('security.password_reset_max_attempts', 5))) {
                DB::table('password_reset_tokens')->where('tenant_id', $user->tenant_id)->where('email', $user->email)->delete();
                RateLimiter::clear($attemptsKey);
            }
            \App\Support\Security\SecurityEvents::record('reset_failed', ['email' => Str::lower($data['email'])], null, $tenant->id);
            throw ValidationException::withMessages([
                'token' => ['This reset code is invalid or has expired.'],
            ]);
        }
        RateLimiter::clear($attemptsKey);

        $user->forceFill(['password_hash' => Hash::make($data['password'])])->save();
        $user->tokens()->delete();

        DB::table('password_reset_tokens')->where('tenant_id', $user->tenant_id)->where('email', $user->email)->delete();
        \App\Support\Security\SecurityEvents::record('password_reset', ['email' => $user->email], $user->id, $user->tenant_id);

        return response()->json(['message' => 'Password updated. You can now sign in.']);
    }
}

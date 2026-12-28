<?php

namespace App\Http\Controllers\Api;

use App\Domains\Marketing\Models\Lead;
use App\Domains\Marketing\Services\LeadRecorder;
use App\Domains\Tenancy\Services\BrandAccess;
use App\Domains\Tenancy\Services\TenantContext;
use App\Domains\Wallet\Models\Wallet;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\TenantMailBranding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Quick sign-up at "Apply" (visa first): name, email and mobile, then a
 * 6-digit code sent to the email. The code creates the customer account and
 * signs it in, so the visitor carries straight on with the application. An
 * email that already has an account gets a sign-in code instead (the same
 * answer either way, so this can't be used to find out who has an account).
 * Every request is saved as a lead for the CRM, with the country.
 */
class QuickSignupController extends Controller
{
    private const MINUTES = 10;

    private const MAX_ATTEMPTS = 5;

    public function request(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', \App\Support\Security\SafeText::PERSON],
            'email' => ['required', 'email', 'max:191'],
            'phone' => ['required', 'string', 'min:8', 'max:20', 'regex:/^\+?[0-9 ()-]{8,20}$/'],
            'marketing_consent' => ['nullable', 'boolean'],
            'source' => ['nullable', 'in:'.Lead::SOURCE_VISA_APPLY],
            'subject' => ['nullable', 'string', 'max:191'],
            'subject_ref' => ['nullable', 'string', 'max:100'],
        ]);
        $email = Str::lower(trim($data['email']));
        $site = $this->site($request);
        abort_if(! $site, 422, 'Unable to resolve which storefront to sign up on.');

        $gapKey = 'qs-gap:'.$email;
        $hourKey = 'qs-hour:'.$email;
        $resend = (int) config('security.otp_login.resend_seconds', 60);
        if (RateLimiter::tooManyAttempts($gapKey, 1)) {
            $s = RateLimiter::availableIn($gapKey);

            return response()->json(['message' => "Please wait {$s} seconds before asking for another code.", 'resend_after' => $s], 429);
        }
        if (RateLimiter::tooManyAttempts($hourKey, max(1, (int) config('security.otp_login.per_hour', 5)))) {
            return response()->json(['message' => 'Too many codes asked for. Please try again later.'], 429);
        }
        RateLimiter::hit($gapKey, max(1, $resend));
        RateLimiter::hit($hourKey, 3600);

        app(LeadRecorder::class)->record($request, $data['source'] ?? Lead::SOURCE_VISA_APPLY, $data, $data['subject'] ?? null, $data['subject_ref'] ?? null);

        $existing = $this->account($request, $email);
        if ($existing) {
            app(\App\Domains\Auth\Services\LoginOtpService::class)->issue($existing, $site, 'email', $request->ip());
        } elseif (! $this->phoneTaken($site->id, $data['phone'])) {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            Cache::put($this->key($site->id, $email), [
                'name' => trim($data['name']),
                'phone' => trim($data['phone']),
                'consent' => (bool) ($data['marketing_consent'] ?? false),
                'hash' => Hash::make($code),
                'attempts' => 0,
            ], now()->addMinutes(self::MINUTES));
            $this->mailCode($site, $email, trim($data['name']), $code);
        } else {
            throw ValidationException::withMessages(['phone' => ['This mobile number is already on another account. Sign in with that account, or use another number.']]);
        }

        return response()->json([
            'message' => "We have sent a 6-digit code to {$email}. It works once and expires in ".self::MINUTES.' minutes.',
            'resend_after' => $resend,
        ]);
    }

    public function verify(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:191'],
            'code' => ['required', 'string', 'max:12'],
            'two_factor_code' => ['nullable', 'string', 'max:20'],
        ]);
        $email = Str::lower(trim($data['email']));
        $site = $this->site($request);
        abort_if(! $site, 422, 'Unable to resolve which storefront to sign up on.');
        $key = $this->key($site->id, $email);
        $pending = Cache::get($key);

        // An existing account: the code is a normal sign-in code.
        if (! $pending) {
            $request->merge(['login' => $email]);

            return app(AuthController::class)->verifyOtp($request);
        }

        $code = preg_replace('/\D/', '', $data['code']);
        if ($pending['attempts'] >= self::MAX_ATTEMPTS || ! Hash::check($code, $pending['hash'])) {
            $pending['attempts']++;
            $pending['attempts'] >= self::MAX_ATTEMPTS ? Cache::forget($key) : Cache::put($key, $pending, now()->addMinutes(self::MINUTES));
            throw ValidationException::withMessages(['code' => ['That code is not valid or has expired. Ask for a new code and try again.']]);
        }
        Cache::forget($key);

        if ($this->account($request, $email)) {
            throw ValidationException::withMessages(['email' => ['This email already has an account. Ask for a new code to sign in.']]);
        }

        $user = User::create([
            'tenant_id' => $site->id,
            'name' => $pending['name'],
            'email' => $email,
            'phone' => $this->phoneTaken($site->id, $pending['phone']) ? null : $pending['phone'],
            // No password yet: the customer signs in with a code, or sets one with "Forgot password".
            'password_hash' => Hash::make(Str::random(40)),
            'role' => User::ROLE_CUSTOMER,
            'status' => User::STATUS_ACTIVE,
        ]);
        Wallet::create(['tenant_id' => $site->id, 'owner_type' => Wallet::OWNER_USER, 'owner_id' => $user->id]);
        $user->forceFill([
            'terms_accepted_at' => now(),
            'marketing_consent' => $pending['consent'],
            'signup_type' => 'customer',
            'last_login_at' => now(),
        ])->save();
        $privacy = app(\App\Domains\Privacy\Services\PrivacyService::class);
        $privacy->log($user, 'terms', true, $request);
        if ($pending['consent']) {
            $privacy->setMarketing($user, true, $request);
        }
        Lead::query()->where('email', $email)->whereNull('user_id')->update(['user_id' => $user->id]);

        $engagement = app(\App\Domains\Engagement\Services\EngagementService::class);
        dispatch(fn () => $engagement->welcome($user))->afterResponse();

        return response()->json(['user' => new UserResource($user), 'token' => $user->issueApiToken(), 'created' => true], 201);
    }

    private function site(Request $request)
    {
        return $request->attributes->get('resolved_tenant') ?? app(TenantContext::class)->get();
    }

    private function key(int $siteId, string $email): string
    {
        return 'quick-signup:'.$siteId.':'.sha1($email);
    }

    /** The account this site's sign-in would use for the email (same rules as password sign-in). */
    private function account(Request $request, string $email): ?User
    {
        return app(BrandAccess::class)->candidates($email, $this->site($request), BrandAccess::isAppRequest($request))
            ->first(fn (User $u) => ! $u->is_guest);
    }

    private function phoneTaken(int $tenantId, string $phone): bool
    {
        return User::query()->where('tenant_id', $tenantId)->where('phone', trim($phone))->exists();
    }

    private function mailCode($site, string $email, string $name, string $code): void
    {
        $brand = TenantMailBranding::resolve($site);
        $brandName = $brand['brand_name'] ?? config('app.name');
        $body = "Hi {$name},\n\nYour {$brandName} code is {$code}. It works once and expires in ".self::MINUTES." minutes.\n\n"
            ."Enter it to create your account and carry on with your application.\n\n"
            ."If you did not ask for this, you can ignore this email.\n\n— {$brandName}";
        try {
            Mail::raw($body, function ($m) use ($email, $brandName, $code) {
                $m->to($email)->subject("{$code} is your {$brandName} code")->from(config('mail.from.address'), $brandName);
            });
        } catch (\Throwable $e) {
            report($e);
        }
    }
}

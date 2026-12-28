<?php

namespace App\Http\Controllers\Api;

use App\Support\Security\UploadGuard;

use App\Domains\Cards\Models\StaffCard;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * ID cards and business cards (portal page /id-cards).
 *
 * Everybody who works in the back office (super admin, staff, partner admin,
 * agent, sub-agent, staff user) can fill in and print their own card. People
 * with tenant.manage_users can do it for the users of their own account and
 * every account below it; platform staff for every back-office user. Travellers
 * (customers) and API users have no cards.
 *
 * The page draws the cards itself (several designs, PNG / print / PDF); this
 * controller only keeps the details, the photo and the QR verification token.
 * Photos are stored on the private disk and handed to the page as data URLs,
 * so drawing them onto a canvas never trips the browser's cross-origin rules.
 */
class StaffCardController extends Controller
{
    public const CARD_ROLES = [
        User::ROLE_SUPER_ADMIN, User::ROLE_STAFF, User::ROLE_PARTNER_ADMIN,
        User::ROLE_AGENT, User::ROLE_SUB_AGENT, User::ROLE_STAFF_USER,
    ];

    /** People whose cards the signed-in user can manage, with their card details. */
    public function index(Request $request)
    {
        $actor = $this->backOffice($request);
        $d = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::in(self::CARD_ROLES)],
            'tenant_id' => ['nullable', 'integer'],
            'card' => ['nullable', Rule::in(['valid', 'expired', 'revoked', 'none', 'any'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $q = $this->manageableUsers($actor)
            ->with(['tenant:id,name,type'])
            ->when($d['q'] ?? null, function (Builder $b, $v) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $v).'%';
                $b->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('phone', 'like', $like));
            })
            ->when($d['role'] ?? null, fn (Builder $b, $v) => $b->where('role', $v))
            ->when($d['tenant_id'] ?? null, fn (Builder $b, $v) => $b->where('tenant_id', $v));

        $cards = StaffCard::query()->select('user_id');
        match ($d['card'] ?? null) {
            'none' => $q->whereNotIn('id', $cards),
            'any' => $q->whereIn('id', $cards),
            'revoked' => $q->whereIn('id', (clone $cards)->where('is_revoked', true)),
            'expired' => $q->whereIn('id', (clone $cards)->where('is_revoked', false)->whereNotNull('valid_until')->whereDate('valid_until', '<', now()->toDateString())),
            'valid' => $q->whereIn('id', (clone $cards)->where('is_revoked', false)->where(fn ($w) => $w->whereNull('valid_until')->orWhereDate('valid_until', '>=', now()->toDateString()))),
            default => null,
        };

        $page = $q->orderBy('name')->paginate($d['per_page'] ?? 25);
        $byUser = StaffCard::query()->whereIn('user_id', $page->getCollection()->pluck('id'))->get()->keyBy('user_id');

        $page->getCollection()->transform(fn (User $u) => [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone,
            'role' => $u->role, 'status' => $u->status,
            'tenant' => $u->tenant ? ['id' => $u->tenant->id, 'name' => $this->brandName($u->tenant), 'type' => $u->tenant->type] : null,
            'card' => ($c = $byUser->get($u->id)) ? $this->cardView($c) : null,
        ]);

        return response()->json($page);
    }

    /** Everything needed to draw the cards of up to 100 people: ?ids=1,2,3 (or "me"). */
    public function render(Request $request)
    {
        $actor = $this->backOffice($request);
        $raw = (string) $request->query('ids', 'me');
        $ids = $raw === 'me' ? [$actor->id] : array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)))));
        abort_if(count($ids) === 0 || count($ids) > 100, 422, 'Choose between 1 and 100 people.');

        $users = User::query()->whereIn('id', $ids)->with('tenant')->get()->keyBy('id');
        $out = [];
        foreach ($ids as $id) {
            $u = $users->get($id);
            abort_unless($u && $this->canManage($actor, $u), 403, 'You cannot make cards for one of the people chosen.');
            $card = StaffCard::query()->firstOrCreate(['user_id' => $u->id], ['tenant_id' => $u->tenant_id]);
            $out[] = $this->renderView($u, $card);
        }

        return response()->json(['data' => $out]);
    }

    public function update(Request $request, User $user)
    {
        $actor = $this->backOffice($request);
        abort_unless($this->canManage($actor, $user), 403, 'You cannot edit this person\'s card.');

        $d = $request->validate([
            'employee_code' => ['nullable', 'string', 'max:40'],
            'designation' => ['nullable', 'string', 'max:100'],
            'department' => ['nullable', 'string', 'max:100'],
            'blood_group' => ['nullable', Rule::in(StaffCard::BLOOD_GROUPS)],
            'emergency_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+() \-]{6,30}$/'],
            'card_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+() \-]{6,30}$/'],
            'card_email' => ['nullable', 'email', 'max:191'],
            'website' => ['nullable', 'string', 'max:191'],
            'office_address' => ['nullable', 'string', 'max:300'],
            'linkedin' => ['nullable', 'string', 'max:191'],
            'whatsapp' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+() \-]{6,30}$/'],
            'joined_on' => ['nullable', 'date'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:joined_on'],
            'design' => ['nullable', 'array'],
            'design.id_template' => ['nullable', 'string', 'max:40'],
            'design.bc_template' => ['nullable', 'string', 'max:40'],
            'design.primary' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'design.accent' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);
        foreach (['website', 'linkedin'] as $k) {
            if (! empty($d[$k]) && preg_match('#^(javascript|data|vbscript):#i', trim($d[$k]))) {
                abort(422, 'Enter a normal web address.');
            }
        }

        $card = StaffCard::query()->firstOrNew(['user_id' => $user->id]);
        $card->fill($d + ['tenant_id' => $user->tenant_id]);
        $card->updated_by = $actor->id;
        $card->save();

        return response()->json(['data' => $this->renderView($user, $card->fresh())]);
    }

    public function photo(Request $request, User $user)
    {
        $actor = $this->backOffice($request);
        abort_unless($this->canManage($actor, $user), 403, 'You cannot edit this person\'s card.');
        $request->validate(['photo' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:3072', 'dimensions:min_width=80,min_height=80,max_width=6000,max_height=6000', UploadGuard::rule(UploadGuard::IMAGES)]]);

        $card = StaffCard::query()->firstOrCreate(['user_id' => $user->id], ['tenant_id' => $user->tenant_id]);
        $old = $card->photo_path;
        $photo = UploadGuard::clean($request->file('photo'));
        $ext = UploadGuard::extensionFor($photo->getRealPath());
        $path = $photo->storeAs('staff-cards', $user->id.'-'.Str::random(12).'.'.$ext, 'local');
        $card->update(['photo_path' => $path, 'updated_by' => $actor->id]);
        if ($old && $old !== $path) {
            Storage::disk('local')->delete($old);
        }

        return response()->json(['data' => $this->renderView($user, $card->fresh())]);
    }

    public function removePhoto(Request $request, User $user)
    {
        $actor = $this->backOffice($request);
        abort_unless($this->canManage($actor, $user), 403, 'You cannot edit this person\'s card.');
        $card = StaffCard::query()->where('user_id', $user->id)->first();
        if ($card?->photo_path) {
            Storage::disk('local')->delete($card->photo_path);
            $card->update(['photo_path' => null, 'updated_by' => $actor->id]);
        }

        return response()->json(['data' => $card ? $this->renderView($user, $card->fresh()) : null]);
    }

    /** revoke | reinstate | new-qr (the old QR code stops working). Not on your own card. */
    public function action(Request $request, User $user, string $action)
    {
        $actor = $this->backOffice($request);
        abort_unless($actor->id !== $user->id && $actor->hasPermission('tenant.manage_users') && $this->canManage($actor, $user), 403, 'Only a manager can do this.');
        $card = StaffCard::query()->firstOrCreate(['user_id' => $user->id], ['tenant_id' => $user->tenant_id]);
        match ($action) {
            'revoke' => $card->update(['is_revoked' => true, 'updated_by' => $actor->id]),
            'reinstate' => $card->update(['is_revoked' => false, 'updated_by' => $actor->id]),
            'new-qr' => $card->update(['verify_token' => Str::random(40), 'updated_by' => $actor->id]),
        };

        return response()->json(['data' => $this->renderView($user, $card->fresh())]);
    }

    /** Public: what the QR code on an ID card opens. Shows only what is printed on the card. */
    public function verify(string $token)
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{20,64}$/', $token) === 1, 404);
        $card = StaffCard::query()->where('verify_token', $token)->with('user.tenant')->first();
        abort_unless($card && $card->user, 404, 'This card is not known to us.');
        $u = $card->user;

        return response()->json(['data' => [
            'state' => $card->state(),
            'name' => $u->name,
            'designation' => $card->designation ?: $this->roleLabel($u->role),
            'employee_code' => $card->employee_code,
            'company' => $u->tenant ? $this->brandName($u->tenant) : null,
            'valid_until' => $card->valid_until?->toDateString(),
            'checked_at' => now()->toIso8601String(),
        ]]);
    }

    // ------------------------------------------------------------------

    protected function backOffice(Request $request): User
    {
        $u = $request->user();
        abort_unless($u && in_array($u->role, self::CARD_ROLES, true), 403, 'ID and business cards are for staff, partners and agents.');

        return $u;
    }

    protected function canManage(User $actor, User $target): bool
    {
        if (! in_array($target->role, self::CARD_ROLES, true)) {
            return false;
        }
        if ($actor->id === $target->id) {
            return true;
        }
        if (! $actor->hasPermission('tenant.manage_users')) {
            return false;
        }
        if ($actor->isPlatformStaff()) {
            // Staff cannot edit, revoke or re-issue a super admin's or another
            // staff member's card; only a super admin can.
            return ! $target->isPlatformStaff() || $actor->isSuperAdmin();
        }

        return $target->tenant_id !== null && in_array((int) $target->tenant_id, $this->subtree((int) $actor->tenant_id), true)
            && ! $target->isPlatformStaff();
    }

    protected function manageableUsers(User $actor): Builder
    {
        $q = User::query()->whereIn('role', self::CARD_ROLES);
        if (! $actor->hasPermission('tenant.manage_users')) {
            return $q->whereKey($actor->id);
        }
        if ($actor->isPlatformStaff()) {
            return $q;
        }

        return $q->where(fn ($w) => $w->whereKey($actor->id)->orWhere(fn ($x) => $x->whereIn('tenant_id', $this->subtree((int) $actor->tenant_id))
            ->whereNotIn('role', [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF])));
    }

    /** The account and every account below it (walks parent_tenant_id, so seeded tenants count too). */
    protected function subtree(int $tenantId): array
    {
        $all = [$tenantId];
        $frontier = [$tenantId];
        for ($depth = 0; $frontier && $depth < 25; $depth++) {
            $frontier = Tenant::query()->whereIn('parent_tenant_id', $frontier)->pluck('id')->map(fn ($v) => (int) $v)->diff($all)->values()->all();
            $all = array_merge($all, $frontier);
        }

        return $all;
    }

    protected function cardView(StaffCard $c): array
    {
        return [
            'employee_code' => $c->employee_code, 'designation' => $c->designation, 'department' => $c->department,
            'blood_group' => $c->blood_group, 'emergency_phone' => $c->emergency_phone, 'card_phone' => $c->card_phone,
            'card_email' => $c->card_email, 'website' => $c->website, 'office_address' => $c->office_address,
            'linkedin' => $c->linkedin, 'whatsapp' => $c->whatsapp,
            'joined_on' => $c->joined_on?->toDateString(), 'valid_until' => $c->valid_until?->toDateString(),
            'has_photo' => (bool) $c->photo_path, 'state' => $c->state(), 'is_revoked' => $c->is_revoked,
            'design' => $c->design ?: (object) [], 'updated_at' => $c->updated_at?->toIso8601String(),
        ];
    }

    protected function renderView(User $u, StaffCard $c): array
    {
        $u->loadMissing('tenant');
        $t = $u->tenant;
        $site = rtrim($t?->custom_domain ? 'https://'.$t->custom_domain : (string) config('app.frontend_url', config('app.url')), '/');

        return [
            'user' => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'role' => $u->role, 'role_label' => $this->roleLabel($u->role)],
            'card' => $this->cardView($c),
            'photo' => $this->photoDataUrl($c),
            'verify_url' => $site.'/verify-card/'.$c->verify_token,
            'company' => $t ? [
                'name' => $this->brandName($t),
                'legal_name' => $t->legal_name,
                'logo_url' => $t->logo_url,
                'logo' => $this->logoDataUrl($t->logo_url),
                'phone' => $t->support_phone, 'email' => $t->support_email,
                'address' => $t->business_address,
                'website' => $t->custom_domain ? 'https://'.$t->custom_domain : null,
                'type' => $t->type,
            ] : null,
        ];
    }

    protected function brandName(Tenant $t): string
    {
        return trim(preg_replace('/\s*\(Master\)\s*$/i', '', (string) $t->name));
    }

    protected function roleLabel(?string $role): string
    {
        return match ($role) {
            User::ROLE_SUPER_ADMIN => 'Administrator', User::ROLE_STAFF => 'Staff',
            User::ROLE_PARTNER_ADMIN => 'Partner', User::ROLE_AGENT => 'Travel Agent',
            User::ROLE_SUB_AGENT => 'Sub Agent', User::ROLE_STAFF_USER => 'Team Member',
            default => 'Team Member',
        };
    }

    protected function photoDataUrl(StaffCard $c): ?string
    {
        if (! $c->photo_path || ! Storage::disk('local')->exists($c->photo_path)) {
            return null;
        }
        $mime = Storage::disk('local')->mimeType($c->photo_path) ?: 'image/jpeg';

        return 'data:'.$mime.';base64,'.base64_encode(Storage::disk('local')->get($c->photo_path));
    }

    /** Our own uploaded logos are inlined; anything else the page loads itself (or falls back to initials). */
    protected function logoDataUrl(?string $url): ?string
    {
        $base = rtrim((string) config('filesystems.disks.public.url'), '/');
        if (! $url || $base === '' || ! str_starts_with($url, $base.'/')) {
            return null;
        }
        $rel = ltrim(rawurldecode(substr($url, strlen($base))), '/');
        if (str_contains($rel, '..') || ! Storage::disk('public')->exists($rel) || Storage::disk('public')->size($rel) > 1_500_000) {
            return null;
        }
        $mime = Storage::disk('public')->mimeType($rel) ?: 'image/png';
        if (! str_starts_with($mime, 'image/')) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode(Storage::disk('public')->get($rel));
    }
}

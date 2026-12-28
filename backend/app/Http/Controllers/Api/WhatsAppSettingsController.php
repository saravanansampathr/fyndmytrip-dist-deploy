<?php

namespace App\Http\Controllers\Api;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Domains\WhatsApp\Models\WhatsAppTemplateApproval;
use App\Domains\WhatsApp\Services\Conversations;
use App\Domains\WhatsApp\Services\MetaCloudClient;
use App\Domains\WhatsApp\Services\TemplateCatalogue;
use App\Http\Controllers\Concerns\WhatsAppAccess;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Security\UploadGuard;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\WhatsApp\Models\WhatsAppAddonCharge;
use App\Domains\WhatsApp\Services\WhatsAppAddon;
use App\Domains\WhatsApp\Services\WhatsAppSpend;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Inbox → Settings: how the WhatsApp number is set up with Meta (ids, the
 * name review, quality, messaging limit, webhook, keys present or missing),
 * the WhatsApp profile customers see (photo, description, address, email,
 * websites, category), the "Call us" number on offer buttons and the
 * number's monthly spend limit with Meta (WhatsAppSpend).
 *
 * Keys are never shown: only whether each one is saved.
 */
class WhatsAppSettingsController extends Controller
{
    use WhatsAppAccess;

    /** Meta's business categories, with the words the page shows. */
    public const VERTICALS = [
        'TRAVEL' => 'Travel and transportation', 'HOTEL' => 'Hotel and lodging', 'EDU' => 'Education',
        'FINANCE' => 'Finance and banking', 'PROF_SERVICES' => 'Professional services', 'RETAIL' => 'Shopping and retail',
        'EVENT_PLAN' => 'Event planning and service', 'OTHER' => 'Other',
    ];

    public function __construct(protected MetaCloudClient $meta)
    {
    }

    public function show(Request $request)
    {
        $user = $this->waManager($request);
        $gateways = $this->gateways($user);
        $gateway = $request->query('gateway_config_id') ? $gateways->firstWhere('id', (int) $request->query('gateway_config_id')) : $gateways->first();

        $out = [
            'numbers' => $gateways->map(fn ($g) => ['id' => $g->id, 'label' => $this->label($g)])->values(),
            'gateway_config_id' => $gateway?->id,
            'verticals' => self::VERTICALS,
            'call_number' => TemplateCatalogue::callNumber(),
            'can_change_call_number' => $user->isSuperAdmin() && $user->isPlatformStaff(),
            'webhook_url' => url('/api/whatsapp/webhook'),
            'blue_tick' => [
                'help' => 'https://www.facebook.com/business/help/604726921052590',
            ],
        ];
        if ($user->isSuperAdmin() && $user->isPlatformStaff()) {
            $out['addon_billing'] = $this->addonBilling();
        }
        if (! $gateway) {
            return response()->json($out + ['setup' => null, 'status' => null, 'profile' => null]);
        }

        $c = MetaCloudClient::creds($gateway);
        $tenantId = Conversations::tenantIdFor($gateway);
        $templates = WhatsAppTemplateApproval::query()->where('gateway_config_id', $gateway->id)->get(['status']);
        $out['setup'] = [
            'phone_number_id' => $c['phone_number_id'] ?: null,
            'waba_id' => $c['waba_id'] ?? null,
            'access_token_saved' => ! empty($c['access_token']),
            'app_secret_saved' => ! empty($c['app_secret']) || (string) config('whatsapp.app_secret') !== '',
            'verify_token_saved' => ! empty($c['verify_token']) || (string) config('whatsapp.verify_token') !== '',
            'app_id_saved' => (string) config('whatsapp.embedded_signup.app_id') !== '',
            'tested' => $gateway->verified_at !== null,
            'active' => (bool) $gateway->is_active,
            'last_customer_message_at' => WhatsAppConversation::query()->where('tenant_id', $tenantId)->max('last_inbound_at'),
            'templates' => [
                'total' => count(app(TemplateCatalogue::class)->all()),
                'approved' => $templates->where('status', 'approved')->count(),
                'pending' => $templates->where('status', 'pending')->count(),
                'rejected' => $templates->where('status', 'rejected')->count(),
            ],
        ];
        $out['spend'] = $this->spendInfo($user, $gateway);
        $out['status'] = $this->safely(fn () => $this->meta->numberStatus($gateway));
        $out['profile'] = $this->safely(fn () => $this->meta->businessProfile($gateway));

        return response()->json($out);
    }

    /** The WhatsApp profile customers see when they tap the business name. */
    public function profile(Request $request)
    {
        $user = $this->waManager($request);
        $data = $request->validate([
            'gateway_config_id' => ['required', 'integer'],
            'about' => ['nullable', 'string', 'max:139'],
            'description' => ['nullable', 'string', 'max:512'],
            'address' => ['nullable', 'string', 'max:256'],
            'email' => ['nullable', 'email', 'max:128'],
            'websites' => ['nullable', 'array', 'max:2'],
            'websites.*' => ['nullable', 'string', 'max:256', 'regex:#^https?://[^\s]+$#'],
            'vertical' => ['nullable', Rule::in(array_keys(self::VERTICALS))],
        ]);
        $gateway = $this->gateway($user, (int) $data['gateway_config_id']);
        $fields = array_filter([
            'about' => $data['about'] ?? null,
            'description' => $data['description'] ?? null,
            'address' => $data['address'] ?? null,
            'email' => $data['email'] ?? null,
            'vertical' => $data['vertical'] ?? null,
        ], fn ($v) => $v !== null);
        if (array_key_exists('websites', $data)) {
            $fields['websites'] = array_values(array_unique(array_filter(array_map('trim', (array) $data['websites']))));
        }
        try {
            $this->meta->updateBusinessProfile($gateway, $fields);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Saved. WhatsApp shows the new profile within a few minutes.', 'profile' => $this->safely(fn () => $this->meta->businessProfile($gateway))]);
    }

    /** The profile photo: redrawn as a 640 × 640 square, then given to Meta. */
    public function photo(Request $request)
    {
        $user = $this->waManager($request);
        $request->validate([
            'gateway_config_id' => ['required', 'integer'],
            'file' => ['required', 'file', 'max:5120', UploadGuard::rule(['image/jpeg', 'image/png'])],
        ]);
        $gateway = $this->gateway($user, (int) $request->input('gateway_config_id'));
        $square = $this->square(UploadGuard::clean($request->file('file'))->getRealPath());
        try {
            $handle = $this->meta->uploadExample($gateway, $square, 'image/jpeg', 'whatsapp-profile.jpg');
            $this->meta->updateBusinessProfile($gateway, ['profile_picture_handle' => $handle]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Photo saved. WhatsApp shows it within a few minutes.']);
    }

    /** The "Call us" number on offer buttons (one for the platform). */
    public function update(Request $request, SettingsService $settings)
    {
        $user = $this->waManager($request);
        abort_unless($user->isSuperAdmin() && $user->isPlatformStaff(), 403, 'Only a FyndMyTrip super admin can change this.');
        $data = $request->validate([
            'call_number' => ['nullable', 'string', 'regex:/^\+\d{8,15}$/'],
            'addon_wallet_charging' => ['sometimes', 'boolean'],
        ], ['regex' => 'Type the number with the country code, like +919840594820.']);

        // The platform switch for taking WhatsApp add-on fees from tenants' wallets.
        if ($request->has('addon_wallet_charging')) {
            $settings->put('whatsapp_settings', ['addon_wallet_charging' => (bool) $data['addon_wallet_charging']], $user->id);
            $on = (bool) $data['addon_wallet_charging'];

            return response()->json(['addon_billing' => $this->addonBilling(), 'message' => $on
                ? 'Saved. Tenants billed by wallet are charged this month\'s WhatsApp add-on fee at the next daily run (6:40 AM).'
                : 'Saved. No wallet is charged for the WhatsApp add-on until this is switched on again.']);
        }

        $settings->put('whatsapp_settings', ['call_number' => (string) ($data['call_number'] ?? '')], $user->id);

        return response()->json(['call_number' => TemplateCatalogue::callNumber(), 'message' => 'Saved. Templates with a Call us button use it from the next one sent to Meta.']);
    }

    /**
     * PUT /whatsapp/settings/spend-cap: the number's monthly spend limit (0 =
     * no limit) and alert level. A FyndMyTrip super admin can also update
     * Meta's rates the estimate uses, when Meta changes them.
     */
    public function spendCap(Request $request, WhatsAppSpend $spend, SettingsService $settings)
    {
        $user = $this->waManager($request);
        $data = $request->validate([
            'gateway_config_id' => ['required', 'integer'],
            'monthly_limit' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'alert_percent' => ['sometimes', 'integer', 'min:10', 'max:99'],
            'rates' => ['sometimes', 'array'],
            'rates.marketing' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'rates.utility' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'rates.authentication' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'rates.service' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'rates.service_free' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'rates.gst_percent' => ['sometimes', 'numeric', 'min:0', 'max:50'],
        ]);
        $gateway = $this->gateway($user, (int) $data['gateway_config_id']);
        if (isset($data['rates'])) {
            abort_unless($user->isSuperAdmin() && $user->isPlatformStaff(), 403, 'Only a FyndMyTrip super admin can change the rates.');
            $settings->put('whatsapp_settings', ['rates' => array_map(fn ($v) => (float) $v, array_intersect_key($data['rates'], WhatsAppSpend::DEFAULT_RATES))], $user->id);
        }
        $spend->setCap($gateway->id, (float) $data['monthly_limit'], (int) ($data['alert_percent'] ?? $spend->cap($gateway->id)['alert_percent']), $user->id);
        $info = $this->spendInfo($user, $gateway);

        return response()->json(['spend' => $info, 'message' => $info['monthly_limit'] > 0
            ? 'Saved. Offers stop for the rest of the month once this number reaches the limit; booking updates, codes and replies keep going.'
            : 'Saved. This number has no monthly limit now.']);
    }

    protected function spendInfo(User $user, NotificationGatewayConfig $gateway): array
    {
        $spend = app(WhatsAppSpend::class);

        return $spend->month($gateway->id) + [
            'rates' => $spend->rates(),
            'can_change_rates' => $user->isSuperAdmin() && $user->isPlatformStaff(),
        ];
    }

    /** POST /whatsapp/settings/addon-charges/{charge}/invoiced: staff billed this month's fee by hand. */
    public function addonInvoiced(Request $request, int $charge)
    {
        $user = $this->waManager($request);
        abort_unless($user->isSuperAdmin() && $user->isPlatformStaff(), 403, 'Only a FyndMyTrip super admin can change this.');
        $row = WhatsAppAddonCharge::query()->findOrFail($charge);
        abort_if($row->status === WhatsAppAddonCharge::CHARGED, 422, 'This fee was already taken from the wallet.');
        $row->update(['status' => WhatsAppAddonCharge::INVOICED, 'note' => 'Billed by hand ('.$user->name.')']);

        return response()->json(['addon_billing' => $this->addonBilling()]);
    }

    /** This month's WhatsApp add-on fees, for the super admin's Settings tab. */
    protected function addonBilling(): array
    {
        $addon = app(WhatsAppAddon::class);
        $period = now()->format('Y-m');
        $rows = WhatsAppAddonCharge::query()->where('period', $period)->orderBy('status')->orderBy('id')->limit(200)->get();
        $names = Tenant::query()->whereIn('id', $rows->pluck('tenant_id'))->pluck('name', 'id');
        $tenants = Tenant::query()->where('type', '!=', Tenant::TYPE_MASTER)->get(['id', 'config'])
            ->filter(fn ($t) => $addon->isOn($t));

        return [
            'wallet_charging' => $addon->walletChargingOn(),
            'period' => $period,
            'tenants_on' => $tenants->count(),
            'by_wallet' => $tenants->filter(fn ($t) => $addon->billing($t) === WhatsAppAddon::BILL_WALLET)->count(),
            'charges' => $rows->map(fn ($r) => [
                'id' => $r->id, 'tenant' => $names[$r->tenant_id] ?? ('#'.$r->tenant_id), 'amount' => (float) $r->amount,
                'billing' => $r->billing, 'status' => $r->status, 'note' => $r->note,
            ])->values(),
        ];
    }

    protected function square(string $path): string
    {
        $img = imagecreatefromstring((string) file_get_contents($path));
        $w = imagesx($img);
        $h = imagesy($img);
        $side = max($w, $h);
        $out = imagecreatetruecolor(640, 640);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        $scale = 640 / $side;
        imagecopyresampled($out, $img, (int) ((640 - $w * $scale) / 2), (int) ((640 - $h * $scale) / 2), 0, 0, (int) ($w * $scale), (int) ($h * $scale), $w, $h);
        ob_start();
        imagejpeg($out, null, 90);
        imagedestroy($img);
        imagedestroy($out);

        return (string) ob_get_clean();
    }

    /** Meta's answer, or the reason it could not be read. */
    protected function safely(callable $fn): array
    {
        try {
            return ['ok' => true] + (array) $fn();
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    protected function label(NotificationGatewayConfig $g): string
    {
        return 'Number #'.$g->id.($g->tenant_id ? ' (partner '.$g->tenant_id.')' : ' (FyndMyTrip)');
    }

    protected function gateways(User $user)
    {
        return NotificationGatewayConfig::query()->where('channel', 'whatsapp')->where('provider', MetaCloudClient::PROVIDER)
            ->when(! $user->isPlatformStaff(), fn ($q) => $q->where('tenant_id', $user->tenant_id ?? -1))
            ->orderByRaw('tenant_id is not null')->orderBy('id')->get();
    }

    protected function gateway(User $user, int $id): NotificationGatewayConfig
    {
        $g = $this->gateways($user)->firstWhere('id', $id);
        abort_unless($g, 404);

        return $g;
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Payments\Models\GatewaySettlement;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Services\GatewayClient;
use App\Domains\Payments\Services\GatewayTester;
use App\Domains\Payments\Services\PartnerGatewaySettings;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\TenantMailBranding;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Partner gateways: for each white-label / API partner / agent account,
 * use FyndMyTrip's payment gateway, SMS, WhatsApp and email accounts or
 * the partner's own, chosen separately per kind.
 *
 *  /my/gateways...                   the partner's admin, own account only
 *  /admin/partner-gateways/{tenant}  platform staff, any partner account
 *
 * Every lookup of a key set or settlement is constrained to the tenant
 * being managed, so one partner can never see, test, change or delete
 * another's. Keys are stored encrypted and never sent back: only which
 * fields are filled, and a masked hint of the public ones.
 */
class PartnerGatewayController extends Controller
{
    /** Roles that administer their own partner account. */
    protected const PARTNER_ADMINS = [User::ROLE_PARTNER_ADMIN, User::ROLE_AGENT, User::ROLE_SUB_AGENT, User::ROLE_API_USER];

    public function __construct(protected PartnerGatewaySettings $settings, protected GatewayTester $tester) {}

    /* ------------------------------------------------------------ partner */

    public function myShow(Request $request)
    {
        return response()->json(['data' => $this->payload($this->myTenant($request), false)]);
    }

    public function myUpdateSettings(Request $request)
    {
        return $this->updateSettings($request, $this->myTenant($request), false);
    }

    public function mySavePayment(Request $request)
    {
        return $this->savePayment($request, $this->myTenant($request));
    }

    public function mySaveMessaging(Request $request)
    {
        return $this->saveMessaging($request, $this->myTenant($request));
    }

    public function myTest(Request $request, string $kind, int $id)
    {
        return $this->test($request, $this->myTenant($request), $kind, $id);
    }

    public function myRemove(Request $request, string $kind, int $id)
    {
        return $this->remove($this->myTenant($request), $kind, $id);
    }

    public function mySettlements(Request $request)
    {
        return $this->settlementList($request, $this->myTenant($request));
    }

    /* -------------------------------------------------------------- admin */

    public function adminIndex(Request $request)
    {
        $this->staffOnly($request);
        $tenants = Tenant::query()->where('type', '!=', Tenant::TYPE_MASTER)->orderBy('name')->get();
        $ownPay = PaymentGatewayConfig::query()->whereIn('tenant_id', $tenants->pluck('id'))->whereNotNull('verified_at')->where('is_active', true)
            ->get()->groupBy('tenant_id');
        $ownMsg = NotificationGatewayConfig::query()->whereIn('tenant_id', $tenants->pluck('id'))->whereNotNull('verified_at')->where('is_active', true)
            ->get()->groupBy('tenant_id');

        return response()->json(['data' => $tenants->map(function (Tenant $t) use ($ownPay, $ownMsg) {
            $s = $this->settings->for($t);

            return [
                'id' => $t->id,
                'name' => $t->name,
                'type' => $t->type,
                'status' => $t->status,
                'modes' => collect(PartnerGatewaySettings::KINDS)->mapWithKeys(fn ($k) => [$k => $s[$k]['mode']])->all(),
                'allow_own' => collect(PartnerGatewaySettings::KINDS)->mapWithKeys(fn ($k) => [$k => $s[$k]['allow_own']])->all(),
                'platform_fee_percent' => $s['payment']['platform_fee_percent'],
                'settlement' => $s['payment']['settlement'],
                'own_ready' => [
                    'payment' => ($ownPay[$t->id] ?? collect())->pluck('gateway')->values()->all(),
                    'messaging' => ($ownMsg[$t->id] ?? collect())->pluck('channel')->values()->all(),
                ],
            ];
        })->values()]);
    }

    public function adminShow(Request $request, Tenant $tenant)
    {
        $this->staffOnly($request);

        return response()->json(['data' => $this->payload($this->partner($tenant), true)]);
    }

    public function adminUpdateSettings(Request $request, Tenant $tenant)
    {
        $this->staffOnly($request);

        return $this->updateSettings($request, $this->partner($tenant), true);
    }

    public function adminSavePayment(Request $request, Tenant $tenant)
    {
        $this->staffOnly($request);

        return $this->savePayment($request, $this->partner($tenant));
    }

    public function adminSaveMessaging(Request $request, Tenant $tenant)
    {
        $this->staffOnly($request);

        return $this->saveMessaging($request, $this->partner($tenant));
    }

    public function adminTest(Request $request, Tenant $tenant, string $kind, int $id)
    {
        $this->staffOnly($request);

        return $this->test($request, $this->partner($tenant), $kind, $id);
    }

    public function adminRemove(Request $request, Tenant $tenant, string $kind, int $id)
    {
        $this->staffOnly($request);

        return $this->remove($this->partner($tenant), $kind, $id);
    }

    public function adminSettlements(Request $request)
    {
        $this->staffOnly($request);
        $tenantId = $request->integer('tenant_id') ?: null;

        return $this->settlementList($request, $tenantId ? $this->partner(Tenant::query()->findOrFail($tenantId)) : null);
    }

    /** Staff record that a due amount (invoice settlement) has been paid. */
    public function adminMarkSettled(Request $request, GatewaySettlement $settlement)
    {
        $this->staffOnly($request);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:200']]);
        abort_unless($settlement->status === GatewaySettlement::STATUS_DUE, 422, 'Only a due amount can be marked as paid.');

        $label = 'Mark settlement #'.$settlement->id.' as paid (booking #'.$settlement->booking_id.', partner owes '.$settlement->partner_owes.')';
        if ($pending = app(\App\Domains\Approvals\Services\MoneyApprovalService::class)->intercept($request->user(), 'settlement_paid', 'gateway_settlement', $settlement->id,
            $settlement->tenant_id, (string) $settlement->partner_owes, $label, ['note' => $data['note'] ?? null], $data['note'] ?? null)) {
            return $pending;
        }

        $this->markSettled($settlement, $request->user(), $data['note'] ?? null);

        return response()->json(['data' => $this->settlementRow($settlement->fresh(), [])]);
    }

    /** Records a due settlement as paid. Also called by MoneyApprovalService after the two-step check. */
    public function markSettled(GatewaySettlement $settlement, User $by, ?string $note): void
    {
        $locked = GatewaySettlement::query()->whereKey($settlement->id)->lockForUpdate()->firstOrFail();
        abort_unless($locked->status === GatewaySettlement::STATUS_DUE, 422, 'Only a due amount can be marked as paid.');
        $locked->update([
            'status' => GatewaySettlement::STATUS_SETTLED,
            'notes' => mb_substr(trim(($locked->notes ? $locked->notes.' ' : '').'Marked paid by '.$by->email.' on '.now()->toDateString().'. '.($note ?? '')), 0, 500),
        ]);
    }

    /* ------------------------------------------------------------- shared */

    protected function payload(Tenant $tenant, bool $asStaff): array
    {
        $s = $this->settings->for($tenant);
        $client = app(GatewayClient::class);
        $payFields = config('payment_gateways.credential_fields', []);
        $labels = config('payment_gateways.labels', []);
        $msgFields = config('notification_gateways.credential_fields', []);

        $platformPay = PaymentGatewayConfig::query()->whereNull('tenant_id')->where('is_active', true)->get()
            ->filter(fn ($c) => $client->hasKeys($c))->pluck('gateway')->unique()->values()->all();
        $platformMsg = NotificationGatewayConfig::query()->whereNull('tenant_id')->where('is_active', true)->pluck('channel')->unique()->values()->all();

        $ownPay = PaymentGatewayConfig::query()->where('tenant_id', $tenant->id)->orderBy('priority')->get();
        $ownMsg = NotificationGatewayConfig::query()->where('tenant_id', $tenant->id)->get()->keyBy('channel');
        $wallet = app(\App\Domains\Payments\Services\GatewaySettlementService::class)->walletOf($tenant);

        return [
            'tenant' => ['id' => $tenant->id, 'name' => $tenant->name, 'type' => $tenant->type],
            'settings' => $s,
            'can_edit_terms' => $asStaff,
            'wallet' => $wallet ? ['balance' => (float) $wallet->balance, 'available' => (float) $wallet->availableToSpend(), 'currency' => $wallet->currency ?: 'INR'] : null,
            'platform' => [
                'payment' => $platformPay,
                'sms' => in_array('sms', $platformMsg, true),
                'whatsapp' => in_array('whatsapp', $platformMsg, true),
                'email' => true, // falls back to the server's own mail settings
            ],
            'payment' => [
                'gateways' => collect(PartnerGatewaySettings::OWN_PAYMENT_GATEWAYS)->map(fn ($g) => [
                    'gateway' => $g,
                    'label' => $labels[$g] ?? ucfirst($g),
                    'credential_fields' => $payFields[$g] ?? [],
                    'webhook_url' => url("/api/payments/webhooks/{$g}"),
                ])->values(),
                'own' => $ownPay->map(fn ($c) => $this->maskedPayment($c, $payFields[$c->gateway] ?? []))->values(),
            ],
            'messaging' => collect(['sms', 'whatsapp', 'email'])->mapWithKeys(fn ($ch) => [$ch => [
                'providers' => collect(PartnerGatewaySettings::OWN_PROVIDERS[$ch])->map(fn ($p) => ['provider' => $p, 'credential_fields' => $msgFields[$p] ?? []])->values(),
                'own' => ($c = $ownMsg->get($ch)) ? $this->maskedMessaging($c, $msgFields[$c->provider] ?? []) : null,
            ]])->all(),
        ];
    }

    protected function updateSettings(Request $request, Tenant $tenant, bool $asStaff)
    {
        $rules = [];
        foreach (PartnerGatewaySettings::KINDS as $kind) {
            $rules[$kind] = ['sometimes', 'array'];
            $rules["{$kind}.mode"] = ['sometimes', Rule::in([PartnerGatewaySettings::MODE_PLATFORM, PartnerGatewaySettings::MODE_OWN])];
            $rules["{$kind}.allow_own"] = ['sometimes', 'boolean'];
        }
        $rules['payment.platform_fee_percent'] = ['sometimes', 'numeric', 'min:0', 'max:10'];
        $rules['payment.settlement'] = ['sometimes', Rule::in([PartnerGatewaySettings::SETTLE_WALLET, PartnerGatewaySettings::SETTLE_INVOICE])];
        $data = $request->validate($rules);

        return response()->json(['data' => $this->settings->update($tenant, $data, $asStaff)]);
    }

    protected function savePayment(Request $request, Tenant $tenant)
    {
        $data = $request->validate([
            'gateway' => ['required', Rule::in(PartnerGatewaySettings::OWN_PAYMENT_GATEWAYS)],
            'credentials' => ['nullable', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);
        $allowed = collect(config("payment_gateways.credential_fields.{$data['gateway']}", []))->pluck('key')->all();
        $incoming = $this->filledOnly($data['credentials'] ?? [], $allowed);

        $config = PaymentGatewayConfig::query()->firstOrNew(['tenant_id' => $tenant->id, 'gateway' => $data['gateway']]);
        $merged = array_merge($config->credentials_encrypted ?? [], $incoming);
        abort_if($merged === [], 422, 'Enter the keys for this gateway.');
        $deactivating = $config->exists && $config->is_active && array_key_exists('is_active', $data) && $data['is_active'] === false;
        if ($deactivating) {
            $this->assertNotLastOwn($tenant, 'payment', $config->id);
        }
        $config->fill([
            'credentials_encrypted' => $merged,
            'is_active' => $data['is_active'] ?? ($config->exists ? $config->is_active : true),
            'priority' => $data['priority'] ?? ($config->priority ?: 1),
        ]);
        $changedKeys = ! $config->exists || $config->isDirty('credentials_encrypted');
        $wasVerified = $config->verified_at !== null;
        $config->save();

        // New or changed keys are tested straight away. If keys in use stop
        // working, this kind goes back to ours so customers can still pay.
        $test = $changedKeys ? $this->tester->testPayment($config) : null;
        if ($test) {
            $this->afterFailedTest($tenant, 'payment', $wasVerified, $test['ok']);
        }
        $fields = config("payment_gateways.credential_fields.{$config->gateway}", []);

        return response()->json(['data' => $this->maskedPayment($config->fresh(), $fields), 'test' => $test], $changedKeys ? 201 : 200);
    }

    protected function saveMessaging(Request $request, Tenant $tenant)
    {
        $data = $request->validate([
            'channel' => ['required', Rule::in(['sms', 'whatsapp', 'email'])],
            'provider' => ['required', 'string'],
            'credentials' => ['nullable', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:500'],
            'sender_id' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9 +:._@-]*$/'],
            'is_active' => ['nullable', 'boolean'],
            'test_to' => ['nullable', 'string', 'max:120'],
        ]);
        abort_unless(in_array($data['provider'], PartnerGatewaySettings::OWN_PROVIDERS[$data['channel']], true), 422,
            'Choose one of: '.implode(', ', PartnerGatewaySettings::OWN_PROVIDERS[$data['channel']]).'.');
        $testTo = $this->testRecipient($data['channel'], $data['test_to'] ?? null);
        $allowed = collect(config("notification_gateways.credential_fields.{$data['provider']}", []))->pluck('key')->all();
        $incoming = $this->filledOnly($data['credentials'] ?? [], $allowed);

        $config = NotificationGatewayConfig::query()->firstOrNew(['tenant_id' => $tenant->id, 'channel' => $data['channel']]);
        $switchingProvider = $config->exists && $config->provider !== $data['provider'];
        $merged = $switchingProvider ? $incoming : array_merge($config->credentials_encrypted ?? [], $incoming);
        abort_if($merged === [], 422, 'Enter the keys for this provider.');
        if ($config->exists && $config->is_active && array_key_exists('is_active', $data) && $data['is_active'] === false) {
            $this->assertNotLastOwn($tenant, $data['channel'], $config->id);
        }
        $config->fill([
            'provider' => $data['provider'],
            'credentials_encrypted' => $merged,
            'sender_id' => array_key_exists('sender_id', $data) ? $data['sender_id'] : $config->sender_id,
            'is_active' => $data['is_active'] ?? ($config->exists ? $config->is_active : true),
        ]);
        $changedKeys = ! $config->exists || $config->isDirty(['credentials_encrypted', 'provider']);
        $wasVerified = $config->verified_at !== null;
        $config->save();

        $test = ($changedKeys || $testTo) ? $this->tester->testMessaging($config, $testTo, $this->brand($tenant)) : null;
        if ($test) {
            $this->afterFailedTest($tenant, $data['channel'], $wasVerified, $test['ok']);
        }

        return response()->json(['data' => $this->maskedMessaging($config->fresh(), config("notification_gateways.credential_fields.{$config->provider}", [])), 'test' => $test], $changedKeys ? 201 : 200);
    }

    protected function test(Request $request, Tenant $tenant, string $kind, int $id)
    {
        abort_unless(in_array($kind, ['payment', 'messaging'], true), 404);
        $data = $request->validate(['test_to' => ['nullable', 'string', 'max:120']]);

        if ($kind === 'payment') {
            $config = PaymentGatewayConfig::query()->where('tenant_id', $tenant->id)->findOrFail($id);
            $wasVerified = $config->verified_at !== null;
            $result = $this->tester->testPayment($config);
            $this->afterFailedTest($tenant, 'payment', $wasVerified, $result['ok']);

            return response()->json(['data' => $this->maskedPayment($config->fresh(), config("payment_gateways.credential_fields.{$config->gateway}", [])), 'test' => $result]);
        }

        $config = NotificationGatewayConfig::query()->where('tenant_id', $tenant->id)->findOrFail($id);
        $wasVerified = $config->verified_at !== null;
        $result = $this->tester->testMessaging($config, $this->testRecipient($config->channel, $data['test_to'] ?? null), $this->brand($tenant));
        $this->afterFailedTest($tenant, $config->channel, $wasVerified, $result['ok']);

        return response()->json(['data' => $this->maskedMessaging($config->fresh(), config("notification_gateways.credential_fields.{$config->provider}", [])), 'test' => $result]);
    }

    protected function remove(Tenant $tenant, string $kind, int $id)
    {
        abort_unless(in_array($kind, ['payment', 'messaging'], true), 404);
        $config = $kind === 'payment'
            ? PaymentGatewayConfig::query()->where('tenant_id', $tenant->id)->findOrFail($id)
            : NotificationGatewayConfig::query()->where('tenant_id', $tenant->id)->findOrFail($id);
        $this->assertNotLastOwn($tenant, $kind === 'payment' ? 'payment' : $config->channel, $config->id);
        $config->delete();

        return response()->json(null, 204);
    }

    protected function settlementList(Request $request, ?Tenant $tenant)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'status' => ['nullable', Rule::in(['none', 'settled', 'due', 'reversed'])], 'format' => ['nullable', Rule::in(['json', 'csv'])],
        ]);
        $from = isset($data['from']) ? Carbon::parse($data['from'])->startOfDay() : now()->startOfMonth();
        $to = isset($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();

        $rows = GatewaySettlement::query()
            ->when($tenant, fn ($q) => $q->where('tenant_id', $tenant->id))
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->whereBetween('created_at', [$from, $to])->orderByDesc('id')->limit(2000)->get();
        $names = Tenant::query()->whereIn('id', $rows->pluck('tenant_id')->unique())->pluck('name', 'id')->all();
        $codes = \App\Domains\Booking\Models\Booking::withoutTenantScope()->whereIn('id', $rows->pluck('booking_id')->unique())->pluck('booking_code', 'id')->all();
        $out = $rows->map(fn ($r) => $this->settlementRow($r, $names, $codes))->values();

        $totals = [
            'collected_by_platform' => round((float) $rows->where('collected_by', 'platform')->sum('gross_amount'), 2),
            'collected_by_partner' => round((float) $rows->where('collected_by', 'partner')->sum('gross_amount'), 2),
            'fees' => round((float) $rows->sum('fee_amount'), 2),
            'settled' => round((float) $rows->where('status', 'settled')->sum('partner_owes'), 2),
            'due' => round((float) $rows->where('status', 'due')->sum('partner_owes'), 2),
        ];

        if (($data['format'] ?? 'json') === 'csv') {
            $fh = fopen('php://temp', 'r+');
            \App\Support\Security\CsvSafe::put($fh, ['Date', 'Account', 'Booking', 'Collected by', 'Gateway', 'Currency', 'Amount', 'Fee %', 'Fee', 'Partner owes', 'Refunded', 'Settlement', 'Status', 'Notes']);
            foreach ($out as $r) {
                \App\Support\Security\CsvSafe::put($fh, [$r['date'], $r['account'], $r['booking_code'], $r['collected_by'], $r['gateway'], $r['currency'], $r['gross_amount'], $r['fee_percent'], $r['fee_amount'], $r['partner_owes'], $r['refunded_amount'], $r['settlement_method'], $r['status'], $r['notes']]);
            }
            rewind($fh);

            return response(stream_get_contents($fh), 200, [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => 'attachment; filename="gateway-settlements-'.$from->format('Ymd').'-'.$to->format('Ymd').'.csv"',
            ]);
        }

        return response()->json(['data' => $out, 'totals' => $totals, 'meta' => ['from' => $from->toDateString(), 'to' => $to->toDateString()]]);
    }

    protected function settlementRow(GatewaySettlement $r, array $names, array $codes = []): array
    {
        return [
            'id' => $r->id,
            'date' => $r->created_at?->toDateTimeString(),
            'tenant_id' => $r->tenant_id,
            'account' => $names[$r->tenant_id] ?? null,
            'booking_id' => $r->booking_id,
            'booking_code' => $codes[$r->booking_id] ?? ('#'.$r->booking_id),
            'collected_by' => $r->collected_by,
            'simulated' => $r->simulated,
            'gateway' => $r->gateway,
            'currency' => $r->currency,
            'gross_amount' => (float) $r->gross_amount,
            'fee_percent' => (float) $r->fee_percent,
            'fee_amount' => (float) $r->fee_amount,
            'partner_owes' => (float) $r->partner_owes,
            'refunded_amount' => (float) $r->refunded_amount,
            'settlement_method' => $r->settlement_method,
            'status' => $r->status,
            'notes' => $r->notes,
        ];
    }

    /* ------------------------------------------------------------ helpers */

    protected function myTenant(Request $request): Tenant
    {
        $user = $request->user();
        abort_unless(in_array($user->role, self::PARTNER_ADMINS, true), 403, 'Only your account\'s admin can manage its gateways.');
        $tenant = Tenant::query()->findOrFail($user->tenant_id);

        return $this->partner($tenant);
    }

    protected function partner(Tenant $tenant): Tenant
    {
        abort_unless($this->settings->isPartner($tenant), 422, 'The platform account uses the platform gateways (Payment & notification gateways).');

        return $tenant;
    }

    protected function staffOnly(Request $request): void
    {
        abort_unless($request->user()?->isPlatformStaff(), 403, 'Only FyndMyTrip staff can manage partner gateways.');
    }

    /** While a kind runs on the partner's own keys, its last working key set can't be removed or switched off. */
    protected function assertNotLastOwn(Tenant $tenant, string $kind, int $configId): void
    {
        if (! $this->settings->usesOwn($tenant, $kind)) {
            return;
        }
        $remaining = $kind === 'payment'
            ? $this->settings->ownPaymentConfigs($tenant)->where('id', '!=', $configId)->count()
            : 0;
        abort_if($remaining === 0, 422, 'This account is using these keys right now. Switch '.$this->settings->label($kind).' to FyndMyTrip\'s first, or add other working keys.');
    }

    /** A failed re-test of keys in use moves that kind back to ours, so customers can still pay / get messages. */
    protected function afterFailedTest(Tenant $tenant, string $kind, bool $wasVerified, bool $ok): void
    {
        if (! $ok && $wasVerified) {
            $this->settings->fallBackIfBroken($tenant, $kind);
        }
    }

    protected function filledOnly(array $credentials, array $allowed): array
    {
        return array_filter(array_intersect_key($credentials, array_flip($allowed)), fn ($v) => $v !== null && trim((string) $v) !== '');
    }

    protected function testRecipient(string $channel, ?string $to): ?string
    {
        $to = trim((string) $to);
        if ($to === '') {
            return null;
        }
        $ok = $channel === 'email' ? filter_var($to, FILTER_VALIDATE_EMAIL) !== false : (bool) preg_match('/^\+?[0-9 ()-]{8,20}$/', $to);
        abort_unless($ok, 422, $channel === 'email' ? 'Enter a valid email address to send the test to.' : 'Enter a valid mobile number (with country code) to send the test to.');

        return $to;
    }

    protected function brand(Tenant $tenant): string
    {
        return (string) (TenantMailBranding::resolve($tenant)['brand_name'] ?? $tenant->name);
    }

    protected function maskedPayment(PaymentGatewayConfig $c, array $fields): array
    {
        return [
            'id' => $c->id,
            'gateway' => $c->gateway,
            'is_active' => $c->is_active,
            'priority' => $c->priority,
            'live' => $c->credentials_encrypted ? app(GatewayClient::class)->isLive($c) : null,
        ] + $this->testState($c, $fields);
    }

    protected function maskedMessaging(NotificationGatewayConfig $c, array $fields): array
    {
        return [
            'id' => $c->id,
            'channel' => $c->channel,
            'provider' => $c->provider,
            'sender_id' => $c->sender_id,
            'is_active' => $c->is_active,
        ] + $this->testState($c, $fields);
    }

    protected function testState($c, array $fields): array
    {
        $creds = $c->credentials_encrypted ?? [];
        $hints = [];
        foreach ($fields as $f) {
            $v = (string) ($creds[$f['key']] ?? '');
            if ($v === '') {
                continue;
            }
            // Secrets: only "saved". Public values: enough to recognise them.
            $hints[$f['key']] = ! empty($f['secret']) ? 'saved' : (strlen($v) <= 8 ? str_repeat('•', strlen($v)) : substr($v, 0, min(9, (int) floor(strlen($v) / 3))).'••••'.substr($v, -4));
        }

        return [
            'configured_keys' => array_keys(array_filter($creds, fn ($v) => $v !== null && $v !== '')),
            'hints' => $hints,
            'verified' => $c->verified_at !== null,
            'verified_at' => $c->verified_at?->toIso8601String(),
            'last_tested_at' => $c->last_tested_at?->toIso8601String(),
            'last_test_status' => $c->last_test_status,
            'last_test_message' => $c->last_test_message,
        ];
    }
}

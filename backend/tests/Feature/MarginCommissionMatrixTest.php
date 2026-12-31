<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Commission\Models\CommissionCredit;
use App\Domains\Commission\Models\CommissionRule;
use App\Domains\Pricing\Models\OwnMarkupRule;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Suppliers\Models\MarkupRule;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BooksEveryService;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Margin (markup) and commission, end to end through the real search ->
 * hold -> pay -> cancel / refund API, for every service and every kind of
 * user. Each case checks what a person actually sees and pays:
 *
 *  - the price on the results page is the price charged,
 *  - the margin on the booking is exactly what the rule says,
 *  - the partner's commission is credited once, capped by the margin, with
 *    TDS when it is switched on,
 *  - and it is taken back exactly once whichever way the booking is
 *    cancelled or refunded.
 *
 * Set PRICING_REPORT_DIR to write a JSON line per case (used for the
 * pass/fail report in docs/qa/).
 */
class MarginCommissionMatrixTest extends TestCase
{
    use BooksEveryService, InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected User $admin;

    /** @var array<string, Tenant> */
    protected array $tenants = [];

    /** @var array<string, User> */
    protected array $users = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Hundreds of holds by the same few logins: lift the per-login hold caps.
        config(['security.hold_limits.customer' => ['open' => 10000, 'per_hour' => 10000], 'security.hold_limits.business' => ['open' => 10000, 'per_hour' => 10000]]);
        // Pricing tests: holiday GST/TCS on top are covered in Phase1LaunchTest.
        app(\App\Domains\Settings\Services\SettingsService::class)->put('tax', ['holiday_gst' => ['enabled' => false], 'tcs' => ['enabled' => false]]);
        Cache::flush();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $this->seedEveryService($this->master);

        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['pan' => 'ABCDE1234F']);
        $this->tenants = [
            'agent' => $agency,
            'sub_agent' => $this->createChildTenant($agency, Tenant::TYPE_SUB_AGENT),
            'white_label' => $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL),
            'api_partner' => $this->createChildTenant($this->master, Tenant::TYPE_API_PARTNER),
        ];
        $this->users = [
            'customer' => $this->createUserForTenant($this->master, User::ROLE_CUSTOMER),
            'agent' => $this->createUserForTenant($agency, User::ROLE_AGENT),
            'sub_agent' => $this->createUserForTenant($this->tenants['sub_agent'], User::ROLE_SUB_AGENT),
            'white_label' => $this->createUserForTenant($this->tenants['white_label'], User::ROLE_PARTNER_ADMIN),
            'api_partner' => $this->createUserForTenant($this->tenants['api_partner'], User::ROLE_API_USER),
        ];
        foreach ($this->users as $u) {
            $this->fund($u);
        }
    }

    /* ------------------------------------------------------------------ */
    /*  Margin                                                             */
    /* ------------------------------------------------------------------ */

    public function test_every_margin_type_on_every_service_for_every_user_type(): void
    {
        $types = [
            MarkupRule::TYPE_PERCENTAGE => ['percentage' => '10'],
            MarkupRule::TYPE_FLAT_PER_PNR => ['amount' => '100'],
            MarkupRule::TYPE_FLAT_PER_PAX => ['amount' => '50'],
        ];

        foreach ($types as $type => $config) {
            MarkupRule::withoutTenantScope()->delete();
            $this->markup(['rule_type' => $type, 'config' => $config]);

            foreach (self::SERVICES as $service) {
                foreach ($this->users as $who => $user) {
                    $r = $this->searchAndHold($service, $user);
                    $b = $r['booking'];
                    $base = $this->base($b);
                    $expected = match ($type) {
                        MarkupRule::TYPE_PERCENTAGE => round($base * 0.10, 2),
                        MarkupRule::TYPE_FLAT_PER_PNR => 100.0,
                        MarkupRule::TYPE_FLAT_PER_PAX => 50.0 * self::PAX,
                    };
                    $margin = round((float) $b->gross_amount - $base, 2);

                    $case = "margin {$type} · {$service} · {$who}";
                    $this->assertEqualsWithDelta($expected, $margin, 0.011, "{$case}: margin on the booking");

                    // The bus seat map and the visa list price one seat / one applicant
                    // before the party size is known, so a once-per-booking margin is
                    // shown on each (never less than what is charged).
                    if (in_array($service, ['bus', 'visa'], true) && $type === MarkupRule::TYPE_FLAT_PER_PNR) {
                        $this->assertGreaterThanOrEqual((float) $b->gross_amount, (float) $r['shown'], "{$case}: seat price never below the charge");
                    } else {
                        $this->assertEqualsWithDelta((float) $r['shown'], (float) $b->gross_amount, 0.011 * self::PAX, "{$case}: results price = checkout price");
                    }

                    $paid = $this->payInFull($b);
                    $this->assertContains($paid->status, [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED], $case);
                    $this->record('margin', $case, ['shown' => $r['shown'], 'charged' => $b->recalculateTotal(), 'base' => number_format($base, 2, '.', ''), 'margin' => number_format($margin, 2, '.', ''), 'expected' => number_format($expected, 2, '.', '')]);
                }
            }
        }
    }

    public function test_targeted_and_dated_margin_rules_on_every_service(): void
    {
        $agent = $this->users['agent'];
        $agency = $this->tenants['agent'];

        foreach (self::SERVICES as $service) {
            // Who sells this trip (airline / operator / hotel / provider) and through which supplier.
            MarkupRule::withoutTenantScope()->delete();
            $this->pickCarrier = null;
            $shift = $this->dayShift;
            $probe = $this->searchAndHold($service, $agent)['booking'];
            $carrier = ProductMatchForTest::carrier($probe);
            $supplier = $probe->supplier_code;

            $cases = [
                'airline / operator / hotel rule' => [['module' => $service, 'product_codes' => $carrier, 'config' => ['percentage' => '20']], 20],
                'supplier rule' => [['supplier_code' => $supplier, 'config' => ['percentage' => '15']], 15],
                'one account' => [['target_tenant_id' => $agency->id, 'config' => ['percentage' => '12']], 12],
                'one user' => [['user_id' => $agent->id, 'config' => ['percentage' => '13']], 13],
                'agents only' => [['applies_to_role' => MarkupRule::ROLE_AGENT, 'config' => ['percentage' => '11']], 11],
                'this service only' => [['module' => $service, 'config' => ['percentage' => '14']], 14],
                'inside its dates' => [['valid_from' => now()->subDay(), 'valid_until' => now()->addDays(3), 'config' => ['percentage' => '17']], 17],
                'dates ended' => [['valid_from' => now()->subDays(10), 'valid_until' => now()->subDay(), 'config' => ['percentage' => '30']], 10],
                'dates not started' => [['valid_from' => now()->addDay(), 'valid_until' => now()->addDays(10), 'config' => ['percentage' => '30']], 10],
                'switched off' => [['is_active' => false, 'config' => ['percentage' => '30']], 10],
                'customers only (not agents)' => [['applies_to_role' => MarkupRule::ROLE_B2C, 'config' => ['percentage' => '30']], 10],
                'other account' => [['target_tenant_id' => $this->tenants['white_label']->id, 'config' => ['percentage' => '30']], 10],
            ];
            if (in_array($service, ['holiday', 'visa'], true)) {
                unset($cases['airline / operator / hotel rule']); // packages and visas have no carrier
            }
            // Only the visa (always abroad) in this matrix is an international trip.
            $cases['international only'] = [['booking_scope' => MarkupRule::SCOPE_INTERNATIONAL, 'config' => ['percentage' => '30']], $service === 'visa' ? 30 : 10];

            foreach ($cases as $name => [$attrs, $pct]) {
                MarkupRule::withoutTenantScope()->delete();
                $this->markup(['config' => ['percentage' => '10']]); // the general rule
                $this->markup($attrs);
                if ($name === 'airline / operator / hotel rule') {
                    $this->pickCarrier = $carrier;
                    $this->dayShift = $shift;
                }
                $r = $this->searchAndHold($service, $agent);
                $this->pickCarrier = null;
                $b = $r['booking'];
                $base = $this->base($b);
                $case = "targeting · {$service} · {$name}";

                $this->assertEqualsWithDelta(round($base * $pct / 100, 2), round((float) $b->gross_amount - $base, 2), 0.011, "{$case}: expected {$pct}% margin");
                $this->assertEqualsWithDelta((float) $r['shown'], (float) $b->gross_amount, 0.011 * self::PAX, "{$case}: results price = checkout price");
                $this->record('targeting', $case, ['expected_pct' => $pct, 'shown' => $r['shown'], 'charged' => (string) $b->gross_amount, 'carrier' => $carrier]);
            }
        }
    }

    public function test_a_parent_caps_what_its_sub_agent_charges_and_own_markup_never_changes_the_charge(): void
    {
        $sub = $this->users['sub_agent'];
        // Master allows at most 8% for sub-agents; the agency tries 12%.
        $this->markup(['applies_to_role' => MarkupRule::ROLE_SUB_AGENT, 'config' => ['percentage' => '8']]);
        $this->markup(['tenant_id' => $this->tenants['agent']->id, 'applies_to_role' => MarkupRule::ROLE_SUB_AGENT, 'config' => ['percentage' => '12']]);

        foreach (self::SERVICES as $service) {
            $b = $this->searchAndHold($service, $sub)['booking'];
            $base = $this->base($b);
            // FyndMyTrip's 8% always stays, the agency's own 12% is capped at
            // 8% and added on top (margin floor, 2026-12-02): 16% in all.
            $this->assertEqualsWithDelta(round($base * 0.08, 2) + round($base * 0.08, 2), round((float) $b->gross_amount - $base, 2), 0.021, "ceiling · {$service}");
            $this->record('ceiling', "parent ceiling · {$service} · sub-agent", ['charged' => (string) $b->gross_amount, 'capped_at' => '8% + FyndMyTrip 8%']);
        }

        // The partner's own markup on their customer (10% here) is on the
        // customer's invoice only; the platform never charges it.
        $agent = $this->users['agent'];
        OwnMarkupRule::withoutTenantScope()->create(['tenant_id' => $this->tenants['agent']->id, 'name' => 'My 10%', 'rule_type' => OwnMarkupRule::TYPE_PERCENTAGE, 'value' => 10, 'is_active' => true]);
        foreach (self::SERVICES as $service) {
            $b = $this->searchAndHold($service, $agent)['booking'];
            $charged = $b->recalculateTotal();
            $paid = $this->payInFull($b);
            $price = $this->getJson("/api/bookings/{$paid->id}/customer-price")->assertOk();
            $this->assertEqualsWithDelta((float) $paid->total_amount, (float) $charged, 0.001, "own markup · {$service}: platform charge unchanged");
            $this->assertEqualsWithDelta(round((float) $paid->total_amount * 1.10, 2), (float) $price->json('data.customer_price'), 0.011, "own markup · {$service}: customer price");
            $this->record('own markup', "partner own markup · {$service}", ['charged_to_partner' => (string) $paid->total_amount, 'customer_price' => (string) $price->json('data.customer_price')]);
        }
    }

    /* ------------------------------------------------------------------ */
    /*  Commission                                                         */
    /* ------------------------------------------------------------------ */

    public function test_every_commission_type_on_every_service_for_every_partner_type(): void
    {
        $this->markup(['config' => ['percentage' => '10']]);
        $types = [
            CommissionRule::TYPE_PERCENTAGE => ['percentage' => '5'],
            CommissionRule::TYPE_FLAT_PER_PNR => ['amount' => '50'],
            CommissionRule::TYPE_FLAT_PER_PAX => ['amount' => '30'],
        ];

        foreach ($types as $type => $config) {
            CommissionRule::withoutTenantScope()->delete();
            foreach (array_keys($this->tenants) as $tenantType) {
                $this->commission(['applies_to_type' => $tenantType, 'rule_type' => $type, 'config' => $config]);
            }

            foreach (self::SERVICES as $service) {
                // A direct customer of the platform earns nobody commission.
                $direct = $this->payInFull($this->searchAndHold($service, $this->users['customer'])['booking']);
                $this->assertFalse(CommissionCredit::query()->where('booking_id', $direct->id)->exists(), "direct customer · {$service}");

                foreach (array_keys($this->tenants) as $who) {
                    $b = $this->payInFull($this->searchAndHold($service, $this->users[$who])['booking']);
                    $expected = match ($type) {
                        CommissionRule::TYPE_PERCENTAGE => round((float) $b->gross_amount * 0.05, 2),
                        CommissionRule::TYPE_FLAT_PER_PNR => 50.0,
                        CommissionRule::TYPE_FLAT_PER_PAX => 30.0 * self::PAX,
                    };
                    // Never more than the margin the booking made.
                    $expected = min($expected, (float) $b->markup_amount);
                    $credit = CommissionCredit::query()->where('booking_id', $b->id)->first();
                    $case = "commission {$type} · {$service} · {$who}";

                    $this->assertNotNull($credit, "{$case}: credited");
                    $this->assertEqualsWithDelta($expected, (float) $credit->gross_amount, 0.011, $case);
                    $this->assertEqualsWithDelta($expected, (float) $b->commission_amount, 0.011, "{$case}: booking shows it");
                    $this->assertSame($this->tenants[$who]->id, (int) Wallet::withoutTenantScope()->find(\App\Domains\Wallet\Models\WalletLedgerEntry::find($credit->wallet_ledger_entry_id)->wallet_id)->owner_id, "{$case}: paid to the seller");
                    $this->record('commission', $case, ['gross' => (string) $b->gross_amount, 'margin' => (string) $b->markup_amount, 'commission' => (string) $credit->gross_amount, 'expected' => number_format($expected, 2, '.', '')]);
                }
            }
        }
    }

    public function test_commission_targeting_caps_and_dates(): void
    {
        $this->markup(['config' => ['percentage' => '10']]);
        $agent = $this->users['agent'];

        foreach (self::SERVICES as $service) {
            $shift = $this->dayShift;
            $probe = $this->searchAndHold($service, $agent)['booking'];
            $carrier = ProductMatchForTest::carrier($probe);
            $cases = [
                'general rule' => [[], 10],
                'this service' => [['module' => $service, 'config' => ['amount' => '21']], 21],
                'this account' => [['target_tenant_id' => $this->tenants['agent']->id, 'config' => ['amount' => '22']], 22],
                'this supplier' => [['supplier_code' => $probe->supplier_code, 'config' => ['amount' => '23']], 23],
                'capped by max amount' => [['rule_type' => CommissionRule::TYPE_PERCENTAGE, 'config' => ['percentage' => '5'], 'max_commission_amount' => 7, 'module' => $service], 7],
                'dates ended' => [['valid_from' => now()->subDays(5), 'valid_until' => now()->subDay(), 'config' => ['amount' => '99']], 10],
                'switched off' => [['is_active' => false, 'config' => ['amount' => '99']], 10],
                'other account' => [['target_tenant_id' => $this->tenants['white_label']->id, 'config' => ['amount' => '99']], 10],
            ];
            if ($carrier) {
                $cases['this airline / operator / hotel'] = [['product_codes' => $carrier, 'config' => ['amount' => '24']], 24];
            }

            foreach ($cases as $name => [$attrs, $expected]) {
                CommissionRule::withoutTenantScope()->delete();
                $this->commission(['rule_type' => CommissionRule::TYPE_FLAT_PER_PNR, 'config' => ['amount' => '10']]);
                if ($attrs) {
                    $this->commission(array_merge(['rule_type' => CommissionRule::TYPE_FLAT_PER_PNR], $attrs));
                }
                if ($name === 'this airline / operator / hotel') {
                    $this->pickCarrier = $carrier;
                    $this->dayShift = $shift;
                }
                $b = $this->payInFull($this->searchAndHold($service, $agent)['booking']);
                $this->pickCarrier = null;
                $got = (float) CommissionCredit::query()->where('booking_id', $b->id)->value('gross_amount');
                $this->assertEqualsWithDelta($expected, $got, 0.001, "commission targeting · {$service} · {$name}");
                $this->record('commission targeting', "commission · {$service} · {$name}", ['expected' => $expected, 'credited' => $got]);
            }
        }

        // A sub-agent is paid by its own agency's rule when the agency has one.
        CommissionRule::withoutTenantScope()->delete();
        $this->commission(['applies_to_type' => Tenant::TYPE_SUB_AGENT, 'rule_type' => CommissionRule::TYPE_FLAT_PER_PNR, 'config' => ['amount' => '10']]);
        $this->commission(['tenant_id' => $this->tenants['agent']->id, 'applies_to_type' => Tenant::TYPE_SUB_AGENT, 'rule_type' => CommissionRule::TYPE_FLAT_PER_PNR, 'config' => ['amount' => '15']]);
        $b = $this->payInFull($this->searchAndHold('hotel', $this->users['sub_agent'])['booking']);
        $this->assertSame('15.00', (string) CommissionCredit::query()->where('booking_id', $b->id)->value('gross_amount'));
        $this->record('commission targeting', 'sub-agent paid by its agency rule (nearest wins)', ['credited' => '15.00']);
    }

    public function test_commission_is_taken_back_exactly_once_whichever_way_a_booking_is_cancelled_or_refunded(): void
    {
        $this->markup(['config' => ['percentage' => '10']]);
        $this->commission(['applies_to_type' => Tenant::TYPE_AGENT, 'rule_type' => CommissionRule::TYPE_PERCENTAGE, 'config' => ['percentage' => '5']]);
        $agent = $this->users['agent'];
        $agencyWallet = fn () => (float) Wallet::withoutTenantScope()->where('owner_type', Wallet::OWNER_TENANT)->where('owner_id', $agent->tenant_id)->value('balance');

        $routes = [
            'traveller cancels in My Trips' => function (Booking $b) use ($agent) {
                Sanctum::actingAs($agent, ['*']);
                $this->postJson("/api/my-bookings/{$b->id}/cancel", ['reason' => 'plans changed'])->assertOk();
            },
            'staff refund (wallet)' => function (Booking $b) {
                Sanctum::actingAs($this->admin, ['*']);
                $this->postJson("/api/reports/bookings/{$b->id}/refunds", ['method' => 'wallet', 'amount' => (string) $b->total_amount])->assertOk();
            },
            'staff cancels, then refunds by bank' => function (Booking $b) {
                Sanctum::actingAs($this->admin, ['*']);
                $this->postJson("/api/reports/bookings/{$b->id}/status", ['to_status' => 'cancelled', 'reason' => 'Supplier cancelled'])->assertOk();
                $refund = $this->postJson("/api/reports/bookings/{$b->id}/refunds", ['method' => 'bank_transfer', 'amount' => '100', 'bank_account_name' => 'A', 'bank_account_number' => '123', 'bank_ifsc' => 'HDFC0000001'])->assertOk();
                $rid = \App\Domains\Booking\Models\RefundTransaction::query()->where('booking_id', $b->id)->latest('id')->value('id');
                $this->postJson("/api/reports/bookings/{$b->id}/refunds/{$rid}/complete", ['gateway_reference' => 'UTR1'])->assertOk();
            },
        ];

        foreach (self::SERVICES as $service) {
            foreach ($routes as $route => $cancel) {
                // Paid visa fees are non-refundable, so the traveller can't cancel
                // a visa online (audit 29 Dec 2026, ACC-2); staff routes still apply.
                if ($service === 'visa' && $route === 'traveller cancels in My Trips') {
                    $b = $this->payInFull($this->searchAndHold($service, $agent)['booking']);
                    Sanctum::actingAs($agent, ['*']);
                    $this->postJson("/api/my-bookings/{$b->id}/cancel")->assertStatus(422);

                    continue;
                }
                $b = $this->payInFull($this->searchAndHold($service, $agent)['booking']);
                $credit = CommissionCredit::query()->where('booking_id', $b->id)->firstOrFail();
                $before = $agencyWallet();

                $cancel($b);

                $credit->refresh();
                $case = "reversal · {$service} · {$route}";
                $this->assertNotNull($credit->reversed_at, "{$case}: reversed");
                $this->assertSame((string) $credit->amount, (string) $credit->reversed_amount, $case);
                $this->assertEqualsWithDelta($before - (float) $credit->amount, $agencyWallet(), 0.001, "{$case}: taken from the agency wallet once");
                $this->assertSame('0.00', (string) $b->fresh()->commission_amount, $case);
                $this->assertSame(1, \App\Domains\Wallet\Models\WalletLedgerEntry::query()->where('reference_id', $b->id)->where('reference_type', \App\Domains\Wallet\Models\WalletLedgerEntry::REF_ADJUSTMENT)->count(), "{$case}: one reversal entry");
                $this->record('reversal', $case, ['commission' => (string) $credit->amount, 'reversed' => (string) $credit->reversed_amount, 'final_status' => $b->fresh()->status]);
            }
        }
    }

    /** The admin forms show the date part of valid_from / valid_until: it must be the date that was entered (IST), not the UTC day before. */
    public function test_rule_dates_come_back_as_the_dates_entered(): void
    {
        Sanctum::actingAs($this->admin);
        $dates = ['valid_from' => '2026-12-01', 'valid_until' => '2026-12-31'];

        $this->postJson('/api/markup-rules', ['module' => 'bus', 'rule_type' => 'percentage', 'percentage' => 5, 'applies_to_role' => 'all', ...$dates])->assertCreated();
        $markup = collect($this->getJson('/api/markup-rules')->json('data'))->firstWhere('module', 'bus');
        $this->assertStringStartsWith('2026-12-01', $markup['valid_from']);
        $this->assertStringStartsWith('2026-12-31', $markup['valid_until']);

        $this->postJson('/api/commission-rules', ['applies_to_type' => 'agent', 'rule_type' => 'percentage', 'percentage' => 2, ...$dates])->assertCreated();
        $commission = collect($this->getJson('/api/commission-rules')->json('data'))->last();
        $this->assertStringStartsWith('2026-12-01', $commission['valid_from']);
        $this->assertStringStartsWith('2026-12-31', $commission['valid_until']);
    }

    public function test_tds_on_commission_and_reversed_commission_leaves_the_tds_year_total(): void
    {
        $this->markup(['config' => ['percentage' => '10']]);
        $this->commission(['applies_to_type' => Tenant::TYPE_AGENT, 'rule_type' => CommissionRule::TYPE_FLAT_PER_PNR, 'config' => ['amount' => '100']]);
        app(SettingsService::class)->put('tax', ['tds' => ['enabled' => true, 'rate' => 2, 'rate_no_pan' => 20, 'threshold' => 150]]);
        $agent = $this->users['agent'];

        $first = $this->payInFull($this->searchAndHold('hotel', $agent)['booking']);
        $c1 = CommissionCredit::query()->where('booking_id', $first->id)->first();
        $this->assertSame('0.00', (string) $c1->tds_amount, 'below the yearly threshold');

        // Cancel it: that 100 no longer counts towards the year.
        Sanctum::actingAs($agent, ['*']);
        $this->postJson("/api/my-bookings/{$first->id}/cancel")->assertOk();

        $second = $this->payInFull($this->searchAndHold('hotel', $agent)['booking']);
        $c2 = CommissionCredit::query()->where('booking_id', $second->id)->first();
        $this->assertSame('0.00', (string) $c2->tds_amount, 'year total is 100 after the reversal, still below 150');

        $third = $this->payInFull($this->searchAndHold('flight', $agent)['booking']);
        $c3 = CommissionCredit::query()->where('booking_id', $third->id)->first();
        // Year total 200 passes 150: 2% on this 100 and the earlier untaxed 100 (not the reversed one).
        $this->assertSame('4.00', (string) $c3->tds_amount);
        $this->assertSame('96.00', (string) $c3->amount);
        $this->record('tds', 'TDS 2% once the year passes the threshold; reversed commission excluded', ['tds' => '4.00', 'paid' => '96.00']);

        // An agency without PAN pays the higher rate.
        $this->tenants['agent']->update(['pan' => null]);
        // A flight: the demo bus fare on some dates leaves a margin under 100, which caps the commission.
        $fourth = $this->payInFull($this->searchAndHold('flight', $agent)['booking']);
        $this->assertSame('20.00', (string) CommissionCredit::query()->where('booking_id', $fourth->id)->value('tds_amount'));
        $this->record('tds', 'TDS 20% without PAN', ['tds' => '20.00']);

        // The commission statement nets off the reversed commission.
        Sanctum::actingAs($this->admin, ['*']);
        $statement = $this->getJson('/api/reports/commission-statement?preset=this_month')->assertOk();
        $this->assertEqualsWithDelta(100 + 96 + 80, (float) $statement->json('totals.total_amount'), 0.001);
        $this->assertEqualsWithDelta(100, (float) $statement->json('totals.total_reversed'), 0.001);
    }

    /* ------------------------------------------------------------------ */

    protected function markup(array $attrs): MarkupRule
    {
        $attrs = array_merge(['tenant_id' => $this->master->id, 'module' => MarkupRule::MODULE_ALL, 'rule_type' => MarkupRule::TYPE_PERCENTAGE, 'applies_to_role' => MarkupRule::ROLE_ALL, 'is_active' => true, 'booking_scope' => MarkupRule::SCOPE_BOTH], $attrs);

        return MarkupRule::withoutTenantScope()->create($attrs);
    }

    protected function commission(array $attrs): CommissionRule
    {
        return CommissionRule::withoutTenantScope()->create(array_merge([
            'tenant_id' => $this->master->id, 'name' => 'Matrix', 'applies_to_type' => Tenant::TYPE_AGENT,
            'rule_type' => CommissionRule::TYPE_FLAT_PER_PNR, 'config' => ['amount' => '10'],
            'booking_scope' => CommissionRule::SCOPE_BOTH, 'is_active' => true,
        ], $attrs));
    }

    /** What the margin is added to: the supplier cost, or a package / visa's catalogue price. */
    protected function base(Booking $b): float
    {
        return (float) ($b->metadata['catalog_amount'] ?? $b->supplier_net_amount);
    }

    protected function record(string $group, string $case, array $data): void
    {
        $dir = env('PRICING_REPORT_DIR');
        if (! $dir) {
            return;
        }
        @mkdir($dir, 0777, true);
        file_put_contents("{$dir}/results.jsonl", json_encode(['group' => $group, 'case' => $case, 'result' => 'pass'] + $data)."\n", FILE_APPEND);
    }
}

/** The airline / operator / hotel a booking is with, as margin and commission rules see it. */
final class ProductMatchForTest
{
    public static function carrier(Booking $b): ?string
    {
        return \App\Domains\Pricing\Services\ProductMatch::forBooking($b)['carrier'] ?: null;
    }
}

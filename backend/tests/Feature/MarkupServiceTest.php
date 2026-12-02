<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Suppliers\Models\MarkupRule;
use App\Domains\Suppliers\Services\MarkupService;
use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Covers the four markup rule types the feature request asked for ("fixed
 * per PNR or PAX or Destination or percentage wise") and the ancestor
 * ceiling that stops a child tenant configuring its way past its parent's
 * cap — see MarkupService's docblock for the resolution algorithm.
 */
class MarkupServiceTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function service(): MarkupService
    {
        return app(MarkupService::class);
    }

    public function test_percentage_rule_applies_to_net_amount(): void
    {
        $master = $this->createMasterTenant();
        $agent = $this->createChildTenant($master, Tenant::TYPE_AGENT);

        MarkupRule::withoutTenantScope()->create([
            'tenant_id' => $agent->id,
            'module' => Booking::MODULE_FLIGHT,
            'rule_type' => MarkupRule::TYPE_PERCENTAGE,
            'config' => ['percentage' => '10'],
            'applies_to_role' => MarkupRule::ROLE_B2C,
        ]);

        $result = $this->service()->applyMarkup($agent, Booking::MODULE_FLIGHT, 'b2c', '1000.00');

        $this->assertSame('100.00', $result['markup_amount']);
        $this->assertSame('1100.00', $result['gross_amount']);
    }

    public function test_flat_per_pnr_ignores_passenger_count(): void
    {
        $master = $this->createMasterTenant();
        $agent = $this->createChildTenant($master, Tenant::TYPE_AGENT);

        MarkupRule::withoutTenantScope()->create([
            'tenant_id' => $agent->id,
            'module' => Booking::MODULE_FLIGHT,
            'rule_type' => MarkupRule::TYPE_FLAT_PER_PNR,
            'config' => ['amount' => '150'],
            'applies_to_role' => MarkupRule::ROLE_B2C,
        ]);

        $result = $this->service()->applyMarkup($agent, Booking::MODULE_FLIGHT, 'b2c', '1000.00', ['passenger_count' => 4]);

        $this->assertSame('150.00', $result['markup_amount']);
    }

    public function test_flat_per_pax_multiplies_by_passenger_count(): void
    {
        $master = $this->createMasterTenant();
        $agent = $this->createChildTenant($master, Tenant::TYPE_AGENT);

        MarkupRule::withoutTenantScope()->create([
            'tenant_id' => $agent->id,
            'module' => Booking::MODULE_FLIGHT,
            'rule_type' => MarkupRule::TYPE_FLAT_PER_PAX,
            'config' => ['amount' => '50'],
            'applies_to_role' => MarkupRule::ROLE_B2C,
        ]);

        $result = $this->service()->applyMarkup($agent, Booking::MODULE_FLIGHT, 'b2c', '1000.00', ['passenger_count' => 4]);

        $this->assertSame('200.00', $result['markup_amount']);
    }

    public function test_flat_per_destination_only_matches_configured_route(): void
    {
        $master = $this->createMasterTenant();
        $agent = $this->createChildTenant($master, Tenant::TYPE_AGENT);

        MarkupRule::withoutTenantScope()->create([
            'tenant_id' => $agent->id,
            'module' => Booking::MODULE_FLIGHT,
            'rule_type' => MarkupRule::TYPE_FLAT_PER_DESTINATION,
            'config' => ['amount' => '300'],
            'destination' => 'DXB',
            'applies_to_role' => MarkupRule::ROLE_B2C,
        ]);

        $matching = $this->service()->applyMarkup($agent, Booking::MODULE_FLIGHT, 'b2c', '1000.00', [
            'origin' => 'DEL', 'destination' => 'DXB',
        ]);
        $this->assertSame('300.00', $matching['markup_amount']);

        $nonMatching = $this->service()->applyMarkup($agent, Booking::MODULE_FLIGHT, 'b2c', '1000.00', [
            'origin' => 'DEL', 'destination' => 'BOM',
        ]);
        $this->assertSame('0.00', $nonMatching['markup_amount']);
    }

    public function test_no_rule_anywhere_in_chain_applies_zero_markup(): void
    {
        $master = $this->createMasterTenant();
        $agent = $this->createChildTenant($master, Tenant::TYPE_AGENT);

        $result = $this->service()->applyMarkup($agent, Booking::MODULE_FLIGHT, 'b2c', '1000.00');

        $this->assertSame('0.00', $result['markup_amount']);
        $this->assertSame('1000.00', $result['gross_amount']);
    }

    /**
     * The ceiling rule: Master caps every agent's percentage markup at 10%;
     * a sub-agent under Agent A tries to configure 25% for its own
     * customers, but the resolved value is capped to the lowest same-type
     * value found anywhere in the ancestor chain (10%, Master's), never
     * the sub-agent's own higher number.
     */
    public function test_child_tenant_cannot_exceed_ancestor_percentage_ceiling(): void
    {
        $master = $this->createMasterTenant();
        $agentA = $this->createChildTenant($master, Tenant::TYPE_AGENT);
        $subAgent = $this->createChildTenant($agentA, Tenant::TYPE_SUB_AGENT);

        MarkupRule::withoutTenantScope()->create([
            'tenant_id' => $master->id,
            'module' => Booking::MODULE_FLIGHT,
            'rule_type' => MarkupRule::TYPE_PERCENTAGE,
            'config' => ['percentage' => '10'],
            'applies_to_role' => MarkupRule::ROLE_B2C,
        ]);

        MarkupRule::withoutTenantScope()->create([
            'tenant_id' => $subAgent->id,
            'module' => Booking::MODULE_FLIGHT,
            'rule_type' => MarkupRule::TYPE_PERCENTAGE,
            'config' => ['percentage' => '25'],
            'applies_to_role' => MarkupRule::ROLE_B2C,
        ]);

        $result = $this->service()->applyMarkup($subAgent, Booking::MODULE_FLIGHT, 'b2c', '1000.00');

        // The sub-agent's own 25% is capped to Master's 10%, and Master's own
        // 10% always stays on top (margin floor): 100 + 100.
        $this->assertSame('200.00', $result['markup_amount']);
    }

    public function test_a_partner_or_agent_zero_percent_rule_never_removes_fyndmytrips_margin(): void
    {
        // Saravanan, 2026-12-02: FyndMyTrip's margin always stays and the
        // agent's markup is added on top; 0% cannot sell at supplier cost.
        $master = $this->createMasterTenant();
        $wl = $this->createChildTenant($master, Tenant::TYPE_WHITE_LABEL);
        $agent = $this->createChildTenant($wl, Tenant::TYPE_AGENT);
        foreach ([[$master, '4'], [$agent, '0']] as [$t, $pct]) {
            MarkupRule::withoutTenantScope()->create(['tenant_id' => $t->id, 'module' => Booking::MODULE_FLIGHT, 'rule_type' => MarkupRule::TYPE_PERCENTAGE,
                'config' => ['percentage' => $pct], 'applies_to_role' => MarkupRule::ROLE_AGENT]);
        }
        $r = $this->service()->resolve($agent, Booking::MODULE_FLIGHT, 'agent', '5000.00');
        $this->assertSame('200.00', $r['markup_amount']);
        $this->assertSame('200.00', $r['platform_markup']);

        // The agent's own 2% goes on top of FyndMyTrip's 4%.
        MarkupRule::withoutTenantScope()->where('tenant_id', $agent->id)->update(['config' => json_encode(['percentage' => '2'])]);
        $this->assertSame('300.00', $this->service()->applyMarkup($agent, Booking::MODULE_FLIGHT, 'agent', '5000.00')['markup_amount']);

        // A partner's own 0% rule for its whole branch cannot remove it either.
        MarkupRule::withoutTenantScope()->where('tenant_id', $agent->id)->delete();
        MarkupRule::withoutTenantScope()->create(['tenant_id' => $wl->id, 'module' => MarkupRule::MODULE_ALL, 'rule_type' => MarkupRule::TYPE_PERCENTAGE,
            'config' => ['percentage' => '0'], 'applies_to_role' => MarkupRule::ROLE_AGENT]);
        $this->assertSame('200.00', $this->service()->applyMarkup($agent, Booking::MODULE_FLIGHT, 'agent', '5000.00')['markup_amount']);
    }

    public function test_inactive_rule_is_ignored(): void
    {
        $master = $this->createMasterTenant();
        $agent = $this->createChildTenant($master, Tenant::TYPE_AGENT);

        MarkupRule::withoutTenantScope()->create([
            'tenant_id' => $agent->id,
            'module' => Booking::MODULE_FLIGHT,
            'rule_type' => MarkupRule::TYPE_PERCENTAGE,
            'config' => ['percentage' => '10'],
            'applies_to_role' => MarkupRule::ROLE_B2C,
            'is_active' => false,
        ]);

        $result = $this->service()->applyMarkup($agent, Booking::MODULE_FLIGHT, 'b2c', '1000.00');

        $this->assertSame('0.00', $result['markup_amount']);
    }

    /**
     * Platform roadmap Phase 6: "Markup should be in like Domestic &
     * International" — a domestic-only rule must never apply to an
     * international search/booking, and vice versa, even though both share
     * the same module + role.
     */
    public function test_booking_scope_domestic_only_rule_does_not_apply_internationally(): void
    {
        $master = $this->createMasterTenant();
        $agent = $this->createChildTenant($master, Tenant::TYPE_AGENT);

        MarkupRule::withoutTenantScope()->create([
            'tenant_id' => $agent->id,
            'module' => Booking::MODULE_FLIGHT,
            'rule_type' => MarkupRule::TYPE_PERCENTAGE,
            'config' => ['percentage' => '10'],
            'applies_to_role' => MarkupRule::ROLE_B2C,
            'booking_scope' => MarkupRule::SCOPE_DOMESTIC,
        ]);

        $domestic = $this->service()->applyMarkup($agent, Booking::MODULE_FLIGHT, 'b2c', '1000.00', [
            'is_international' => false,
        ]);
        $this->assertSame('100.00', $domestic['markup_amount']);

        $international = $this->service()->applyMarkup($agent, Booking::MODULE_FLIGHT, 'b2c', '1000.00', [
            'is_international' => true,
        ]);
        $this->assertSame('0.00', $international['markup_amount']);
    }

    /**
     * "In that all airlines or Difference in specific airlines" — a rule
     * naming a specific airline overrides the tenant's general rule for
     * that airline only; every other airline still gets the general rule.
     */
    public function test_supplier_specific_rule_overrides_general_rule_for_that_supplier_only(): void
    {
        $master = $this->createMasterTenant();
        $agent = $this->createChildTenant($master, Tenant::TYPE_AGENT);

        MarkupRule::withoutTenantScope()->create([
            'tenant_id' => $agent->id,
            'module' => Booking::MODULE_FLIGHT,
            'rule_type' => MarkupRule::TYPE_PERCENTAGE,
            'config' => ['percentage' => '10'],
            'applies_to_role' => MarkupRule::ROLE_B2C,
        ]);

        MarkupRule::withoutTenantScope()->create([
            'tenant_id' => $agent->id,
            'module' => Booking::MODULE_FLIGHT,
            'rule_type' => MarkupRule::TYPE_PERCENTAGE,
            'config' => ['percentage' => '4'],
            'applies_to_role' => MarkupRule::ROLE_B2C,
            'supplier_code' => '6E',
        ]);

        $indigo = $this->service()->applyMarkup($agent, Booking::MODULE_FLIGHT, 'b2c', '1000.00', [
            'supplier_code' => '6e',
        ]);
        $this->assertSame('40.00', $indigo['markup_amount']);

        $otherAirline = $this->service()->applyMarkup($agent, Booking::MODULE_FLIGHT, 'b2c', '1000.00', [
            'supplier_code' => 'AI',
        ]);
        $this->assertSame('100.00', $otherAirline['markup_amount']);
    }
}

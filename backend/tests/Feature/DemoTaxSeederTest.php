<?php

namespace Tests\Feature;

use App\Domains\Booking\Services\GstService;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use Database\Seeders\DemoTaxSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class DemoTaxSeederTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_dummy_gstins_split_cgst_sgst_and_igst_and_tds_is_on(): void
    {
        $master = $this->createMasterTenant();
        $tn = $this->createChildTenant($master, Tenant::TYPE_AGENT, ['name' => 'Agent TN']);
        $ka = $this->createChildTenant($master, Tenant::TYPE_WHITE_LABEL, ['name' => 'WL KA']);
        $real = $this->createChildTenant($master, Tenant::TYPE_AGENT, ['name' => 'Real', 'business_registration_no' => '29ABCDE1234F1Z5', 'pan' => 'ABCDE1234F']);

        $this->seed(DemoTaxSeeder::class);
        $this->seed(DemoTaxSeeder::class); // safe to run twice

        $master->refresh();
        $tn->refresh();
        $ka->refresh();
        $real->refresh();

        $this->assertSame('33', substr($master->business_registration_no, 0, 2));
        $this->assertStringContainsString('DUMMY', $master->business_registration_no);
        $this->assertNotNull(GstService::gstin($master->business_registration_no));
        $this->assertSame('33', substr($tn->business_registration_no, 0, 2));
        $this->assertSame('29', substr($ka->business_registration_no, 0, 2));
        $this->assertNotNull(GstService::gstin($ka->business_registration_no));
        $this->assertStringStartsWith('DUMMY', $tn->pan);
        // A real registration is never replaced.
        $this->assertSame('29ABCDE1234F1Z5', $real->business_registration_no);
        $this->assertSame('ABCDE1234F', $real->pan);

        $gst = app(GstService::class);
        $same = $gst->breakdown('flight', 18.0, $master->business_registration_no, $tn->business_registration_no);
        $other = $gst->breakdown('flight', 18.0, $master->business_registration_no, $ka->business_registration_no);
        $this->assertFalse($same['inter_state']);
        $this->assertTrue($other['inter_state']);

        $tds = app(SettingsService::class)->value('tax', 'tds');
        $this->assertTrue($tds['enabled']);
        $this->assertEquals(2, $tds['rate']);
    }
}

<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Travellers\Models\AirlineNameRule;
use App\Domains\Travellers\Services\SingleNameService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Owner's ask of 31 Dec 2026: passengers whose passport has only one name.
 * Each airline wants the empty box filled its own way (FNU, LNU, the name
 * twice, the title...), and the name sent to the supplier must follow it.
 */
class SingleNamePassportTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_each_rule_fills_the_two_boxes(): void
    {
        $s = app(SingleNameService::class);
        $rule = fn (string $how) => ['airline' => 'Test Air', 'no_surname' => $how, 'no_first_name' => $how, 'first_filler' => 'FNU', 'last_filler' => 'LNU'];

        $this->assertSame(['Ranveer', 'Ranveer'], $s->fill($rule('repeat'), 'no_surname', 'Ranveer'));
        $this->assertSame(['FNU', 'Ranveer'], $s->fill($rule('fnu_first'), 'no_surname', 'Ranveer'));
        $this->assertSame(['Ranveer', 'LNU'], $s->fill($rule('lnu_last'), 'no_surname', 'Ranveer'));
        $this->assertSame(['MRS', 'Lakshmi'], $s->fill($rule('title_first'), 'no_surname', 'Lakshmi', 'Mrs'));
        $this->assertSame(['MSTR', 'Arun'], $s->fill($rule('title_first'), 'no_first_name', 'Arun', 'Master'));
        $this->assertSame(['Ranveer', 'Kumar'], $s->fill($rule('other_name'), 'no_surname', 'Ranveer', 'Mr', 'Ranveer', 'Kumar'));
        $this->assertSame(['Ranveer', ''], $s->fill($rule('other_name'), 'no_surname', 'Ranveer', 'Mr', 'Ranveer', 'FNU'), 'a filler is not another name');
        $this->assertSame(['FNU', 'UU'], $s->fill($rule('fnu_first'), 'no_first_name', 'U'), 'a one-letter last name is doubled');
        $this->assertSame(['NA', 'Ranveer'], $s->fill(['first_filler' => 'NA'] + $rule('fnu_first'), 'no_surname', 'Ranveer'));
    }

    public function test_the_airline_comes_from_the_flight(): void
    {
        $s = app(SingleNameService::class);
        $this->assertSame('6E', $s->airlineOf([['flight_number' => '6E 2134']]));
        $this->assertSame('AI', $s->airlineOf([['flight_number' => 'AI-101']]));
        $this->assertSame('EK', $s->airlineOf([['flight_number' => 'EK0500']]));
        $this->assertSame('QR', $s->airlineOf([['airline_code' => 'qr', 'flight_number' => 'XX 1']]));
        $this->assertNull($s->airlineOf([['carrier_or_provider' => 'IndiGo']]));
        $this->assertNull($s->airlineOf([]));
    }

    public function test_seeded_rules_and_default(): void
    {
        $s = app(SingleNameService::class);
        $this->assertSame('repeat', $s->ruleFor('6E')['no_surname']);
        $this->assertSame('repeat', $s->ruleFor('SG')['no_surname']);
        $this->assertSame('fnu_first', $s->ruleFor('EK')['no_surname']);
        $this->assertSame('lnu_last', $s->ruleFor('TG')['no_surname']);
        $this->assertSame('fnu_first', $s->ruleFor('TG')['no_first_name']);
        $this->assertSame('title_first', $s->ruleFor('BA')['no_surname']);
        $this->assertSame('*', $s->ruleFor('ZZ')['code'], 'an airline without a row gets the default');
        $this->assertSame('fnu_first', $s->ruleFor(null)['no_surname']);

        $p = $s->apply(['title' => 'Mr', 'first_name' => 'Ranveer', 'last_name' => 'Ranveer', 'name_case' => 'no_surname', 'passport_name' => ' Ranveer '], 'EK');
        $this->assertSame(['FNU', 'Ranveer', 'Ranveer'], [$p['first_name'], $p['last_name'], $p['passport_name']]);
        $plain = $s->apply(['first_name' => 'Asha', 'last_name' => 'Rao', 'name_case' => 'odd'], 'EK');
        $this->assertSame(['Asha', 'Rao'], [$plain['first_name'], $plain['last_name']]);
        $this->assertArrayNotHasKey('name_case', $plain);

        $this->expectException(ValidationException::class);
        $s->apply(['first_name' => '', 'last_name' => 'X', 'name_case' => 'no_surname'], '6E');
    }

    public function test_hold_sends_the_airline_format_and_keeps_the_passport_name(): void
    {
        $master = $this->createMasterTenant();
        $sup = Supplier::create(['code' => 'MOCKAIR', 'name' => 'MOCKAIR', 'supported_modules' => ['flight'], 'adapter_class' => MockFlightSupplierAdapter::class]);
        TenantSupplierConfig::create(['tenant_id' => $master->id, 'supplier_id' => $sup->id, 'credentials_encrypted' => ['api_key' => 'x'], 'is_active' => true, 'priority_order' => 1]);
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_CUSTOMER), ['*']);

        $date = now()->addDays(20)->toDateString();
        $offers = $this->postJson('/api/flights/search', ['origin' => 'DEL', 'destination' => 'BOM', 'departure_date' => $date, 'adults' => 1])->assertOk()->json('data.legs.0.offers');
        $offer = $offers[0];
        $code = app(SingleNameService::class)->airlineOf($offer['segments']);
        $this->assertNotNull($code);
        $hold = fn (array $pax) => $this->postJson('/api/flights/bookings', [
            'legs' => [['supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segments' => $offer['segments']]],
            'travel_date' => $date,
            // The browser may have filled the boxes for another airline: the server decides.
            'passengers' => [array_merge(['title' => 'Mr', 'first_name' => 'Ranveer', 'last_name' => 'Ranveer', 'passenger_type' => 'adult'], $pax)],
        ]);

        // No row for this airline: the default (FNU + name).
        $id = $hold(['name_case' => 'no_surname', 'passport_name' => 'Ranveer'])->assertCreated()->json('data.id');
        $p = Booking::find($id)->passengers()->first();
        $this->assertSame(['FNU', 'Ranveer', 'no_surname', 'Ranveer'], [$p->first_name, $p->last_name, $p->name_case, $p->passport_name]);

        // The airline gets its own row: the name twice.
        AirlineNameRule::query()->create(['airline_code' => $code, 'airline_name' => 'Mock', 'no_surname_rule' => 'repeat', 'no_first_name_rule' => 'title_first']);
        app(SingleNameService::class)->forget();
        $id = $hold(['first_name' => 'FNU', 'name_case' => 'no_surname', 'passport_name' => 'Ranveer'])->assertCreated()->json('data.id');
        $p = Booking::find($id)->passengers()->first();
        $this->assertSame(['Ranveer', 'Ranveer'], [$p->first_name, $p->last_name]);
        $id = $hold(['first_name' => 'x', 'last_name' => 'Iyer', 'name_case' => 'no_first_name'])->assertCreated()->json('data.id');
        $p = Booking::find($id)->passengers()->first();
        $this->assertSame(['MR', 'Iyer', 'Iyer'], [$p->first_name, $p->last_name, $p->passport_name]);

        // Ordinary passengers are untouched (another customer: open holds are limited per person).
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_CUSTOMER), ['*']);
        $id = $hold(['first_name' => 'Asha', 'last_name' => 'Rao'])->assertCreated()->json('data.id');
        $p = Booking::find($id)->passengers()->first();
        $this->assertSame(['Asha', 'Rao', null], [$p->first_name, $p->last_name, $p->name_case]);

        $hold(['name_case' => 'sideways'])->assertStatus(422)->assertJsonValidationErrors(['passengers.0.name_case']);
    }

    public function test_round_trip_on_two_airlines_gets_each_format(): void
    {
        $s = app(SingleNameService::class);
        $pax = [['title' => 'Ms', 'first_name' => 'Kavya', 'last_name' => 'Kavya', 'name_case' => 'no_surname', 'passport_name' => 'Kavya']];
        $out = $s->forLeg($pax, [['flight_number' => '6E 101']]);
        $back = $s->forLeg($pax, [['flight_number' => 'TG 316']]);
        $this->assertSame(['Kavya', 'Kavya'], [$out[0]['first_name'], $out[0]['last_name']]);
        $this->assertSame(['Kavya', 'LNU'], [$back[0]['first_name'], $back[0]['last_name']]);
    }

    public function test_public_list_and_admin_page(): void
    {
        $master = $this->createMasterTenant();
        $this->getJson('/api/flights/name-rules')->assertOk()
            ->assertJsonPath('default.no_surname', 'fnu_first')
            ->assertJsonFragment(['code' => '6E', 'no_surname' => 'repeat']);

        $customer = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($customer, ['*']);
        $this->getJson('/api/admin/airline-name-rules')->assertForbidden();

        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_STAFF), ['*']);
        $rows = $this->getJson('/api/admin/airline-name-rules')->assertOk()->assertJsonPath('can_edit', false)->json('data');
        $this->assertSame('*', $rows[0]['airline_code'], 'the default row is listed first');
        $this->postJson('/api/admin/airline-name-rules', ['airline_code' => 'CX', 'airline_name' => 'Cathay', 'no_surname_rule' => 'fnu_first', 'no_first_name_rule' => 'fnu_first'])->assertForbidden();

        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_SUPER_ADMIN), ['*']);
        $this->postJson('/api/admin/airline-name-rules', ['airline_code' => 'cx', 'airline_name' => 'Cathay Pacific', 'no_surname_rule' => 'title_first', 'no_first_name_rule' => 'title_first'])
            ->assertCreated()->assertJsonPath('data.airline_code', 'CX');
        $this->postJson('/api/admin/airline-name-rules', ['airline_code' => 'CX', 'airline_name' => 'Again', 'no_surname_rule' => 'repeat', 'no_first_name_rule' => 'repeat'])
            ->assertStatus(422)->assertJsonValidationErrors(['airline_code']);
        $this->postJson('/api/admin/airline-name-rules', ['airline_code' => 'C', 'airline_name' => 'Bad', 'no_surname_rule' => 'nope', 'no_first_name_rule' => 'repeat', 'source_url' => 'javascript:alert(1)'])
            ->assertStatus(422)->assertJsonValidationErrors(['airline_code', 'no_surname_rule', 'source_url']);
        $this->getJson('/api/flights/name-rules')->assertJsonFragment(['code' => 'CX', 'no_surname' => 'title_first']);

        $default = AirlineNameRule::query()->where('airline_code', '*')->first();
        $this->putJson("/api/admin/airline-name-rules/{$default->id}", ['airline_code' => 'ZZ', 'airline_name' => 'Every other airline', 'no_surname_rule' => 'repeat', 'no_first_name_rule' => 'fnu_first', 'is_active' => false])
            ->assertOk()->assertJsonPath('data.airline_code', '*')->assertJsonPath('data.is_active', true);
        $this->deleteJson("/api/admin/airline-name-rules/{$default->id}")->assertStatus(422);
        $this->assertSame('repeat', app(SingleNameService::class)->ruleFor('ZZ')['no_surname']);

        $cx = AirlineNameRule::query()->where('airline_code', 'CX')->first();
        $this->deleteJson("/api/admin/airline-name-rules/{$cx->id}")->assertNoContent();
        $this->assertSame('*', app(SingleNameService::class)->ruleFor('CX')['code']);
    }
}

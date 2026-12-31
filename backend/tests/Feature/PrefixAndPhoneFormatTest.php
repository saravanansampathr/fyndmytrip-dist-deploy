<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Phone;
use App\Support\Travellers\PassengerTitle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Owner's asks of 29 Dec 2026: booking forms show only the prefix (gender is
 * worked out from it), and every mobile number is a country code + number,
 * kept as E.164.
 */
class PrefixAndPhoneFormatTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_gender_comes_from_the_prefix(): void
    {
        $this->assertSame('male', PassengerTitle::genderFor('Mr'));
        $this->assertSame('male', PassengerTitle::genderFor('master'));
        $this->assertSame('female', PassengerTitle::genderFor('Mrs.'));
        $this->assertSame('female', PassengerTitle::genderFor('Ms'));
        $this->assertSame('female', PassengerTitle::genderFor('Miss'));
        $this->assertNull(PassengerTitle::genderFor('Dr'));
        $this->assertNull(PassengerTitle::genderFor(null));

        $people = PassengerTitle::fillGenders([
            ['title' => 'Mrs', 'first_name' => 'Asha'],
            ['title' => 'Mr', 'gender' => 'female'],
            ['title' => ['odd'], 'first_name' => 'X'],
            'not a person',
        ]);
        $this->assertSame('female', $people[0]['gender']);
        $this->assertSame('female', $people[1]['gender'], 'a gender that was sent is kept');
        $this->assertArrayNotHasKey('gender', $people[2]);
        $this->assertSame('not a person', $people[3]);
    }

    public function test_numbers_are_kept_as_e164(): void
    {
        foreach (['9840594820', '09840594820', '919840594820', '+91 98405 94820', '+91-9840594820', '0091 9840594820'] as $typed) {
            $this->assertSame('+919840594820', Phone::normalise($typed), $typed);
        }
        $this->assertSame('+971501234567', Phone::normalise('+971 50 123 4567'));
        $this->assertSame('12345', Phone::normalise('12345'), 'unreadable input is left for validation');
        $this->assertTrue(Phone::isValid('+919840594820'));
        $this->assertFalse(Phone::isValid('+911234567890'), 'Indian mobiles start 6-9');
        $this->assertTrue(Phone::isValid('+971501234567'));
        $this->assertContains('9840594820', Phone::variants('+919840594820'));
        $this->assertContains('+919840594820', Phone::variants('98405 94820'));
        $this->assertSame([], Phone::variants(''));
    }

    public function test_every_api_write_gets_the_same_treatment(): void
    {
        Route::middleware('api')->post('api/_probe/normalise', fn (Request $r) => response()->json($r->all()));

        $res = $this->postJson('/api/_probe/normalise', [
            'contact_phone' => '98405 94820',
            'title' => 'Ms', 'first_name' => 'Meera',
            'passengers' => [
                ['title' => 'Mr', 'first_name' => 'Ravi', 'phone' => '919876543210'],
                ['title' => 'Miss', 'first_name' => 'Anu'],
            ],
            'guests' => [['title' => 'Mrs', 'name' => 'Lata']],
        ])->assertOk();

        $res->assertJsonPath('contact_phone', '+919840594820')
            ->assertJsonPath('gender', 'female')
            ->assertJsonPath('passengers.0.gender', 'male')
            ->assertJsonPath('passengers.0.phone', '+919876543210')
            ->assertJsonPath('passengers.1.gender', 'female')
            ->assertJsonPath('guests.0.gender', 'female');
    }

    public function test_sign_in_steps_are_left_as_typed(): void
    {
        Route::middleware('api')->post('api/auth/otp/_probe', fn (Request $r) => response()->json($r->all()));

        $this->postJson('/api/auth/otp/_probe', ['phone' => '98405 94820'])
            ->assertOk()->assertJsonPath('phone', '98405 94820');
    }

    public function test_the_same_number_cannot_open_two_accounts_however_it_was_saved(): void
    {
        $master = $this->createMasterTenant();
        $this->createUserForTenant($master, User::ROLE_CUSTOMER, ['phone' => '98405 94820']);

        $this->postJson('/api/auth/register', [
            'name' => 'New', 'email' => 'new@example.test', 'phone' => '+919840594820', 'password' => 'password123',
        ])->assertStatus(422)->assertJsonValidationErrors('phone');

        $this->postJson('/api/auth/register', [
            'name' => 'Other', 'email' => 'other@example.test', 'phone' => '+91 99999 00001', 'password' => 'password123',
        ])->assertCreated();
        $this->assertSame('+919999900001', User::where('email', 'other@example.test')->value('phone'));
    }
}

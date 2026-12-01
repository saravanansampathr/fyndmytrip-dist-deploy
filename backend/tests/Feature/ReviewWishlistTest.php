<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Reviews\Models\Review;
use App\Domains\Reviews\Models\WishlistItem;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\HolidaySamplePackageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Verified reviews after the trip (moderation, public summary) and the wishlist with price-drop emails. */
class ReviewWishlistTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function customer(?Tenant $t = null): User
    {
        $u = $this->createUserForTenant($t ?? $this->createMasterTenant(), User::ROLE_CUSTOMER, ['name' => 'Priya Shah']);
        Sanctum::actingAs($u, ['*']);

        return $u;
    }

    protected function hotelStay(User $u, int $daysAgo = 3, string $status = Booking::STATUS_CONFIRMED): Booking
    {
        return Booking::withoutTenantScope()->create([
            'tenant_id' => $u->tenant_id, 'created_by_user_id' => $u->id, 'module' => Booking::MODULE_HOTEL, 'supplier_code' => 'MOCKHOTEL', 'status' => $status,
            'gross_amount' => '9000.00', 'supplier_net_amount' => '8000.00', 'travel_date_start' => now()->subDays($daysAgo + 2)->toDateString(),
            'travel_date_end' => now()->subDays($daysAgo)->toDateString(), 'contact_email' => $u->email,
            'metadata' => ['hotel_name' => 'Taj Holiday Village', 'city' => 'Goa', 'nights' => 2],
        ]);
    }

    public function test_traveller_reviews_a_finished_stay_and_it_goes_live_after_approval(): void
    {
        $u = $this->customer();
        $done = $this->hotelStay($u);
        $future = $this->hotelStay($u, -10);

        $my = $this->getJson('/api/my/reviews')->assertOk();
        $this->assertSame([$done->id], array_column($my->json('to_review'), 'booking_id'));
        $this->assertSame(1, $my->json('upcoming_trips'));

        $this->postJson('/api/my/reviews', ['booking_id' => $future->id, 'rating' => 5])->assertStatus(422);
        $this->postJson('/api/my/reviews', ['booking_id' => $done->id, 'rating' => 6])->assertStatus(422);
        $id = $this->postJson('/api/my/reviews', ['booking_id' => $done->id, 'rating' => 4, 'title' => 'Lovely <b>beach</b>', 'body' => 'Clean rooms, friendly staff.',
            'traveller_type' => 'family', 'sub_ratings' => ['cleanliness' => 5, 'service' => 4, 'bogus' => 1]])
            ->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.display_name', 'Priya S.')
            ->assertJsonPath('data.subject_key', 'hotel:taj-holiday-village-goa')->assertJsonPath('data.title', 'Lovely beach')->json('data.id');
        $this->assertSame(['cleanliness' => 5, 'service' => 4], Review::find($id)->sub_ratings);
        $this->postJson('/api/my/reviews', ['booking_id' => $done->id, 'rating' => 5])->assertStatus(422);

        // Someone else's booking cannot be reviewed.
        $other = $this->customer();
        $this->postJson('/api/my/reviews', ['booking_id' => $done->id, 'rating' => 1])->assertNotFound();
        $this->getJson('/api/admin/reviews')->assertForbidden();

        // Not public until approved.
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/public/reviews?subject=hotel:taj-holiday-village-goa')->assertOk()->assertJsonPath('summary.count', 0);

        Sanctum::actingAs($this->createUserForTenant($this->createMasterTenant(), User::ROLE_STAFF), ['*']);
        $list = $this->getJson('/api/admin/reviews?status=pending&period=7d&per_page=25')->assertOk();
        $this->assertSame(1, $list->json('total'));
        $this->assertSame(1, $list->json('stats.pending'));
        $this->putJson("/api/admin/reviews/{$id}", ['status' => 'approved', 'reply' => 'Thank you, Priya!'])->assertOk()->assertJsonPath('data.status', 'approved');

        $this->app['auth']->forgetGuards();
        $pub = $this->getJson('/api/public/reviews?subject=hotel:taj-holiday-village-goa')->assertOk();
        $this->assertSame(1, $pub->json('summary.count'));
        $this->assertEquals(4, $pub->json('summary.average'));
        $this->assertSame('Very good', $pub->json('summary.label'));
        $this->assertSame(100, $pub->json('summary.recommend_pct'));
        $this->assertSame('Thank you, Priya!', $pub->json('data.0.reply'));
        $json = json_encode($pub->json());
        foreach (['booking_id', $u->email, 'moderation'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->postJson("/api/public/reviews/{$id}/helpful")->assertOk()->assertJsonPath('helpful_count', 1);

        // A live review cannot be edited by the traveller.
        Sanctum::actingAs($u, ['*']);
        $this->putJson("/api/my/reviews/{$id}", ['rating' => 1])->assertStatus(422);
        $this->assertSame([], $this->getJson('/api/my/reviews')->json('to_review'));
        unset($other);
    }

    public function test_review_request_email_is_sent_once(): void
    {
        Mail::fake();
        $u = $this->customer();
        $b = $this->hotelStay($u, 2);
        $this->artisan('reviews:send-requests')->assertSuccessful();
        $this->artisan('reviews:send-requests')->assertSuccessful();
        $logs = NotificationLog::query()->withoutGlobalScopes()->where('template_key', 'review_request')->get()->where('recipient', $u->email);
        $this->assertSame(1, $logs->count());
        $this->assertNotEmpty($b->fresh()->metadata['review_requested_at']);
    }

    public function test_partner_admin_moderates_only_their_own_reviews(): void
    {
        $partner = $this->createChildTenant($this->createMasterTenant(), Tenant::TYPE_WHITE_LABEL);
        $mine = Review::query()->create(['tenant_id' => $partner->id, 'user_id' => 1, 'booking_id' => 1, 'module' => 'hotel', 'subject_key' => 'hotel:a', 'subject_name' => 'A', 'rating' => 2, 'display_name' => 'A B.']);
        $theirs = Review::query()->create(['tenant_id' => $this->createMasterTenant()->id, 'user_id' => 2, 'booking_id' => 2, 'module' => 'hotel', 'subject_key' => 'hotel:b', 'subject_name' => 'B', 'rating' => 5, 'display_name' => 'C D.']);
        Sanctum::actingAs($this->createUserForTenant($partner, User::ROLE_PARTNER_ADMIN), ['*']);
        $this->assertSame(1, $this->getJson('/api/admin/reviews')->json('total'));
        $this->putJson("/api/admin/reviews/{$mine->id}", ['status' => 'rejected', 'moderation_note' => 'Off topic'])->assertOk();
        $this->putJson("/api/admin/reviews/{$theirs->id}", ['status' => 'rejected'])->assertNotFound();
    }

    public function test_wishlist_saves_a_package_and_emails_on_price_drop(): void
    {
        Mail::fake();
        $this->seed(HolidaySamplePackageSeeder::class);
        $pkg = HolidayPackage::query()->where('status', HolidayPackage::STATUS_ACTIVE)->first();
        $u = $this->customer();

        $id = $this->postJson('/api/my/wishlist', ['module' => 'holiday', 'slug' => $pkg->slug])->assertCreated()
            ->assertJsonPath('data.subject_key', 'holiday:'.$pkg->slug)->assertJsonPath('data.title', $pkg->name)->json('data.id');
        $this->postJson('/api/my/wishlist', ['module' => 'holiday', 'slug' => $pkg->slug])->assertOk()->assertJsonPath('message', 'Already in your wishlist.');
        $this->postJson('/api/my/wishlist', ['module' => 'hotel', 'subject_key' => 'hotel:taj-holiday-village-goa', 'title' => 'Taj Holiday Village', 'url' => 'https://evil.example'])->assertStatus(422);
        $this->postJson('/api/my/wishlist', ['module' => 'hotel', 'subject_key' => 'hotel:taj-holiday-village-goa', 'title' => 'Taj Holiday Village', 'url' => '/hotels', 'price' => 7000])->assertCreated();
        $this->assertCount(2, $this->getJson('/api/my/wishlist')->json('data'));

        // Small change: no email. 10% cheaper: email once.
        $old = (float) $pkg->sell_price;
        $pkg->forceFill(['sell_price' => round($old * 0.99, 2)])->save();
        WishlistItem::query()->update(['last_checked_at' => now()->subDay()]);
        $this->artisan('wishlist:check-prices')->assertSuccessful();
        $pkg->forceFill(['sell_price' => round($old * 0.88, 2)])->save();
        WishlistItem::query()->update(['last_checked_at' => now()->subDay()]);
        $this->artisan('wishlist:check-prices')->assertSuccessful();
        $this->assertSame(1, NotificationLog::query()->withoutGlobalScopes()->where('template_key', 'wishlist_price_drop')->get()->where('recipient', $u->email)->count());
        $item = $this->getJson('/api/my/wishlist')->json('data');
        $pk = collect($item)->firstWhere('id', $id);
        $this->assertGreaterThan(0, $pk['price_drop']);

        $this->patchJson("/api/my/wishlist/{$id}", ['notify_price_drop' => false])->assertOk()->assertJsonPath('data.notify_price_drop', false);
        Sanctum::actingAs($this->createUserForTenant($u->tenant, User::ROLE_CUSTOMER), ['*']);
        $this->deleteJson("/api/my/wishlist/{$id}")->assertOk();
        $this->assertSame(2, WishlistItem::count());
        Sanctum::actingAs($u, ['*']);
        $this->deleteJson("/api/my/wishlist/{$id}")->assertOk();
        $this->assertSame(1, WishlistItem::count());
    }

    public function test_privacy_export_and_erase_cover_travellers_reviews_and_wishlist(): void
    {
        $u = $this->customer();
        $b = $this->hotelStay($u, 3);
        $this->postJson('/api/my/travellers', ['first_name' => 'Asha', 'last_name' => 'Rao', 'passport_number' => 'P7654321'])->assertCreated();
        $this->postJson('/api/my/reviews', ['booking_id' => $b->id, 'rating' => 5, 'body' => 'Great'])->assertCreated();
        $this->postJson('/api/my/wishlist', ['module' => 'hotel', 'subject_key' => 'hotel:x', 'title' => 'X Hotel', 'price' => 5000])->assertCreated();

        $ex = $this->getJson('/api/privacy/export')->assertOk();
        $this->assertSame('P7654321', $ex->json('saved_travellers.0.passport_number'));
        $this->assertSame('Great', $ex->json('reviews.0.text'));
        $this->assertSame('X Hotel', $ex->json('wishlist.0.item'));

        $this->postJson('/api/privacy/delete-account', ['password' => 'password', 'confirm' => 'DELETE'])->assertOk();
        $this->assertSame(0, \App\Domains\Travellers\Models\SavedTraveller::count());
        $this->assertSame(0, WishlistItem::count());
        $this->assertSame('Former traveller', Review::query()->value('display_name'));
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Traveller reviews (one per finished booking, moderated) and wishlists with price-drop alerts. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->nullable()->index();
            $t->foreignId('user_id')->index();
            $t->foreignId('booking_id')->unique();
            $t->string('module', 20)->index();
            $t->string('subject_key', 160)->index();
            $t->string('subject_name', 200);
            $t->unsignedTinyInteger('rating');
            $t->json('sub_ratings')->nullable();
            $t->string('title', 120)->nullable();
            $t->text('body')->nullable();
            $t->string('traveller_type', 20)->nullable();
            $t->string('display_name', 60);
            $t->date('travel_date')->nullable();
            $t->string('status', 12)->default('pending')->index();
            $t->string('moderation_note', 300)->nullable();
            $t->foreignId('moderated_by')->nullable();
            $t->timestamp('moderated_at')->nullable();
            $t->text('reply')->nullable();
            $t->timestamp('replied_at')->nullable();
            $t->unsignedInteger('helpful_count')->default(0);
            $t->timestamps();
        });

        Schema::create('wishlist_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->index();
            $t->foreignId('tenant_id')->nullable();
            $t->string('module', 20);
            $t->string('subject_key', 160);
            $t->string('title', 200);
            $t->string('subtitle', 200)->nullable();
            $t->string('url', 300)->nullable();
            $t->string('image_url', 500)->nullable();
            $t->decimal('price_at_save', 12, 2)->nullable();
            $t->decimal('last_price', 12, 2)->nullable();
            $t->string('currency', 3)->default('INR');
            $t->boolean('notify_price_drop')->default(true);
            $t->timestamp('last_checked_at')->nullable();
            $t->timestamp('notified_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'subject_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wishlist_items');
        Schema::dropIfExists('reviews');
    }
};

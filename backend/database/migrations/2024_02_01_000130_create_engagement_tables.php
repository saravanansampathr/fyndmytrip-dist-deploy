<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer journeys (Admin → Customer journeys): automatic welcome,
 * services, offers, "need help?" and "can we help you book?" emails after
 * sign-up, plus announcements (new coupons, new services, offers) sent to
 * a segment. Every email's button goes through a tracked link, so the
 * page shows sent / opened / clicked / booked / revenue per message.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // 'customer' or 'agent': which sign-up form created the account.
            $table->string('signup_type', 20)->nullable();
            // Last time the account used the site or app (updated at most hourly).
            $table->timestamp('last_active_at')->nullable();
            // Stops every journey email (tips as well as offers).
            $table->boolean('engagement_opt_out')->default(false);
        });

        Schema::create('engagement_announcements', function (Blueprint $table) {
            $table->id();
            // Brand that sends it (null = the master brand, FyndMyTrip).
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->string('kind', 20); // offer | coupon | new_service | news
            $table->string('title', 191);
            $table->text('body');
            $table->string('coupon_code', 64)->nullable();
            $table->unsignedBigInteger('coupon_id')->nullable()->index();
            $table->string('cta_label', 40)->nullable();
            $table->string('cta_path', 300)->nullable();
            $table->string('audience', 20)->default('all'); // all | customers | agents
            $table->string('interest', 20)->nullable(); // a service, or null for everyone
            $table->string('activity', 20)->default('any'); // any | new | active | idle | never_booked | booked
            $table->string('status', 20)->default('draft'); // draft | scheduled | sending | sent | cancelled
            $table->timestamp('send_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('engagement_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->index(); // sending brand
            $table->unsignedBigInteger('user_id')->index();
            $table->string('step', 40)->index(); // journey step key, or 'announcement'
            $table->unsignedBigInteger('announcement_id')->nullable()->index();
            $table->unsignedBigInteger('notification_log_id')->nullable();
            $table->boolean('marketing')->default(false);
            $table->boolean('ai_written')->default(false);
            $table->string('token', 40)->unique();
            $table->text('target_url');
            $table->timestamp('sent_at')->nullable()->index();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('clicked_at')->nullable();
            $table->unsignedInteger('clicks')->default(0);
            $table->timestamp('converted_at')->nullable();
            $table->unsignedBigInteger('booking_id')->nullable();
            $table->decimal('revenue', 14, 2)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'step']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engagement_messages');
        Schema::dropIfExists('engagement_announcements');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['signup_type', 'last_active_at', 'engagement_opt_out']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * White-label mobile apps: one row per partner whose own branded app is
 * built from the shared mobile/ codebase. Holds the branding the build
 * uses (name, app ID, colours, icon, splash), the store details (Apple team,
 * Play account, listing text, privacy policy, reviewer login) and where
 * each store step stands. The reviewer password is stored encrypted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_apps', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->unique();
            $table->string('app_name', 30)->nullable();
            $table->string('short_name', 12)->nullable();
            $table->string('app_id', 150)->nullable()->unique(); // iOS bundle ID and Android package
            $table->string('primary_color', 7)->nullable();
            $table->string('secondary_color', 7)->nullable();
            $table->string('splash_color', 7)->nullable();
            $table->unsignedBigInteger('icon_media_id')->nullable();
            $table->unsignedBigInteger('splash_media_id')->nullable();
            $table->json('screenshots')->nullable(); // [{id, url, width, height}]
            // Store accounts. Apple always publishes under the partner's own
            // account (guideline 4.2.6); Google may use the partner's or ours.
            $table->string('apple_team_id', 10)->nullable();
            $table->string('apple_account_email', 191)->nullable();
            $table->boolean('apple_access_granted')->default(false);
            $table->string('asc_app_id', 20)->nullable();
            $table->string('play_publisher', 12)->default('partner');
            $table->string('play_developer_id', 30)->nullable();
            $table->string('play_account_email', 191)->nullable();
            $table->boolean('play_access_granted')->default(false);
            // Listing and review.
            $table->string('short_description', 80)->nullable();
            $table->text('full_description')->nullable();
            $table->string('keywords', 100)->nullable();
            $table->string('category', 40)->nullable();
            $table->string('privacy_policy_url', 300)->nullable();
            $table->string('support_url', 300)->nullable();
            $table->string('marketing_url', 300)->nullable();
            $table->string('support_email', 191)->nullable();
            $table->string('reviewer_email', 191)->nullable();
            $table->text('reviewer_password')->nullable();
            $table->text('reviewer_notes')->nullable();
            // Progress.
            $table->string('status', 20)->default('draft');
            $table->json('steps')->nullable();
            $table->string('version', 20)->default('1.0.0');
            $table->unsignedInteger('build_number')->default(0);
            $table->string('app_store_url', 300)->nullable();
            $table->string('play_store_url', 300)->nullable();
            $table->text('staff_note')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('live_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_apps');
    }
};

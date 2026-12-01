<?php

namespace App\Domains\MobileApps\Models;

use App\Domains\Cms\Models\MediaFile;
use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A white-label partner's own branded app (see the create_mobile_apps_table
 * migration). Built from the shared mobile/ code with this row's branding.
 */
class MobileApp extends Model
{
    public const STATUSES = [
        'draft' => 'Draft',
        'submitted' => 'Sent for build',
        'building' => 'Building',
        'testing' => 'In testing (TestFlight / Play internal)',
        'in_review' => 'In store review',
        'changes_needed' => 'Changes needed',
        'live' => 'Live',
    ];

    /** Store steps the platform team moves along; each {status, note, at}. */
    public const STEPS = [
        'apple_access' => 'Partner added us to their Apple developer team',
        'play_access' => 'Partner invited us to their Play Console',
        'store_records' => 'App records created in App Store Connect and Play Console',
        'test_builds' => 'Test builds on TestFlight and Play internal testing',
        'partner_tested' => 'Partner tested the app and approved it',
        'apple_review' => 'Apple review',
        'play_review' => 'Google Play review',
    ];

    public const STEP_STATES = ['todo', 'in_progress', 'done', 'blocked'];

    protected $fillable = [
        'tenant_id', 'app_name', 'short_name', 'app_id', 'primary_color', 'secondary_color', 'splash_color',
        'icon_media_id', 'splash_media_id', 'screenshots',
        'apple_team_id', 'apple_account_email', 'apple_access_granted', 'asc_app_id',
        'play_publisher', 'play_developer_id', 'play_account_email', 'play_access_granted',
        'short_description', 'full_description', 'keywords', 'category',
        'privacy_policy_url', 'support_url', 'marketing_url', 'support_email',
        'reviewer_email', 'reviewer_password', 'reviewer_notes',
        'status', 'steps', 'version', 'build_number', 'app_store_url', 'play_store_url', 'staff_note',
        'submitted_at', 'live_at',
    ];

    protected $casts = [
        'screenshots' => 'array',
        'steps' => 'array',
        'apple_access_granted' => 'boolean',
        'play_access_granted' => 'boolean',
        'reviewer_password' => 'encrypted',
        'build_number' => 'integer',
        'submitted_at' => 'datetime',
        'live_at' => 'datetime',
    ];

    protected $hidden = ['reviewer_password'];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function icon(): BelongsTo
    {
        return $this->belongsTo(MediaFile::class, 'icon_media_id');
    }

    public function splash(): BelongsTo
    {
        return $this->belongsTo(MediaFile::class, 'splash_media_id');
    }

    /** Every step with its state, defaulting to "todo". */
    public function stepList(): array
    {
        $saved = $this->steps ?? [];
        $out = [];
        foreach (self::STEPS as $key => $label) {
            $s = $saved[$key] ?? [];
            $out[] = ['key' => $key, 'label' => $label, 'status' => $s['status'] ?? 'todo', 'note' => $s['note'] ?? null, 'at' => $s['at'] ?? null];
        }

        return $out;
    }
}

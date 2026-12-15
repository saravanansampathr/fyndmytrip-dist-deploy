<?php

namespace App\Domains\Engagement\Models;

use Illuminate\Database\Eloquent\Model;

/** An offer, new coupon, new service or news email sent once to a segment. */
class EngagementAnnouncement extends Model
{
    public const KINDS = ['offer', 'coupon', 'new_service', 'news'];

    public const AUDIENCES = ['all', 'customers', 'agents'];

    public const ACTIVITIES = ['any', 'new', 'active', 'idle', 'never_booked', 'booked'];

    protected $fillable = ['tenant_id', 'kind', 'title', 'body', 'coupon_code', 'coupon_id', 'cta_label', 'cta_path', 'audience', 'interest', 'activity',
        'status', 'send_at', 'sent_at', 'sent_count', 'created_by'];

    protected $casts = ['send_at' => 'datetime', 'sent_at' => 'datetime'];
}

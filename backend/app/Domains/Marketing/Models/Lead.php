<?php

namespace App\Domains\Marketing\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A website lead (see the create_marketing_leads_table migration). Staff work it
 * through the CRM stages below (Domains/Crm, migration 000220): details, notes,
 * follow-ups, a quote, a payment request, then the booking it turned into.
 */
class Lead extends Model
{
    /** CRM stages, in order. won and lost close the lead. */
    public const STAGE_NEW = 'new';

    public const STAGE_CONTACTED = 'contacted';

    public const STAGE_PROSPECT = 'prospect';

    public const STAGE_QUOTED = 'quoted';

    public const STAGE_PAYMENT_REQUESTED = 'payment_requested';

    public const STAGE_WON = 'won';

    public const STAGE_LOST = 'lost';

    public const STAGES = [self::STAGE_NEW, self::STAGE_CONTACTED, self::STAGE_PROSPECT, self::STAGE_QUOTED, self::STAGE_PAYMENT_REQUESTED, self::STAGE_WON, self::STAGE_LOST];

    public const SOURCE_HOLIDAY_ITINERARY = 'holiday_itinerary';

    public const SOURCE_VISA_CHECKLIST = 'visa_checklist';

    public const SOURCE_VISA_APPLY = 'visa_apply';

    /** A chat, WhatsApp or call the travel assistant passed to the team. */
    public const SOURCE_ASSISTANT = 'assistant';

    /** Added by staff in CRM (a call, a walk-in, a referral). */
    public const SOURCE_MANUAL = 'manual';

    public const SOURCES = [self::SOURCE_HOLIDAY_ITINERARY, self::SOURCE_VISA_CHECKLIST, self::SOURCE_VISA_APPLY, self::SOURCE_ASSISTANT, self::SOURCE_MANUAL];

    protected $table = 'marketing_leads';

    protected $fillable = [
        'tenant_id', 'source', 'subject', 'subject_ref', 'name', 'email', 'phone',
        'marketing_consent', 'consent_at', 'user_id', 'ip',
        'stage', 'assigned_to', 'follow_up_at', 'module', 'estimated_value', 'lost_reason', 'quote_id', 'booking_id',
        'prospect_at', 'won_at', 'lost_at', 'last_activity_at', 'details',
    ];

    protected $casts = [
        'marketing_consent' => 'boolean',
        'consent_at' => 'datetime',
        'follow_up_at' => 'datetime',
        'estimated_value' => 'decimal:2',
        'prospect_at' => 'datetime',
        'won_at' => 'datetime',
        'lost_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'details' => 'array',
    ];

    public function activities(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Domains\Crm\Models\LeadActivity::class)->orderByDesc('id');
    }

    public function paymentRequests(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Domains\Crm\Models\PaymentRequest::class)->orderByDesc('id');
    }

    public function assignee(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'assigned_to');
    }

    public function isClosed(): bool
    {
        return in_array($this->stage, [self::STAGE_WON, self::STAGE_LOST], true);
    }
}

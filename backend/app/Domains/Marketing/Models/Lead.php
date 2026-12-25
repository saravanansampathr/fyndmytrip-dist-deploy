<?php

namespace App\Domains\Marketing\Models;

use Illuminate\Database\Eloquent\Model;

/** A website lead (see the create_marketing_leads_table migration). */
class Lead extends Model
{
    public const SOURCE_HOLIDAY_ITINERARY = 'holiday_itinerary';

    public const SOURCE_VISA_CHECKLIST = 'visa_checklist';

    public const SOURCE_VISA_APPLY = 'visa_apply';

    /** A chat, WhatsApp or call the travel assistant passed to the team. */
    public const SOURCE_ASSISTANT = 'assistant';

    public const SOURCE_WHATSAPP = 'whatsapp';

    public const SOURCES = [self::SOURCE_HOLIDAY_ITINERARY, self::SOURCE_VISA_CHECKLIST, self::SOURCE_VISA_APPLY, self::SOURCE_ASSISTANT, self::SOURCE_WHATSAPP];

    protected $table = 'marketing_leads';

    protected $fillable = [
        'tenant_id', 'source', 'subject', 'subject_ref', 'name', 'email', 'phone',
        'marketing_consent', 'consent_at', 'user_id', 'ip',
    ];

    protected $casts = [
        'marketing_consent' => 'boolean',
        'consent_at' => 'datetime',
    ];
}

<?php

namespace App\Domains\Crm\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line on a lead's history: a note or call staff wrote, or something the
 * system did (stage change, assignment, follow-up, quote, payment request sent,
 * payment received, booking made). Written by LeadPipelineService only.
 */
class LeadActivity extends Model
{
    public const UPDATED_AT = null;

    /** Kinds staff can log by hand. The rest are written by the system. */
    public const MANUAL_KINDS = ['note', 'call', 'email', 'whatsapp', 'meeting'];

    protected $fillable = ['lead_id', 'user_id', 'kind', 'body', 'meta', 'created_at'];

    protected $casts = ['meta' => 'array', 'created_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

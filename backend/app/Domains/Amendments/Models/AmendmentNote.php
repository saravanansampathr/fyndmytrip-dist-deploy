<?php

namespace App\Domains\Amendments\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The amendment's thread: staff notes, what the supplier said, what the
 * customer said, and system lines for every step (the audit trail). Only
 * lines marked "customer" are shown to the traveller or agent.
 */
class AmendmentNote extends Model
{
    public const KIND_NOTE = 'note';
    public const KIND_SYSTEM = 'system';
    public const KIND_SUPPLIER = 'supplier';
    public const KIND_CUSTOMER = 'customer';

    public const VISIBLE_INTERNAL = 'internal';
    public const VISIBLE_CUSTOMER = 'customer';

    public const UPDATED_AT = null;

    protected $fillable = ['amendment_id', 'user_id', 'kind', 'visibility', 'body', 'meta'];

    protected $casts = ['meta' => 'array'];

    public function amendment(): BelongsTo
    {
        return $this->belongsTo(Amendment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

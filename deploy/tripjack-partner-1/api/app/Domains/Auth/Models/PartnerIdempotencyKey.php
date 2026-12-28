<?php

namespace App\Domains\Auth\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The first answer to a partner's hold, confirm or cancel, stored under the
 * Idempotency-Key the partner sent (see EnsurePartnerIdempotency). A row with
 * no status_code is a request still running.
 */
class PartnerIdempotencyKey extends Model
{
    protected $fillable = [
        'api_partner_credential_id',
        'idempotency_key',
        'request_hash',
        'status_code',
        'response_body',
    ];

    protected $casts = [
        'status_code' => 'integer',
    ];
}

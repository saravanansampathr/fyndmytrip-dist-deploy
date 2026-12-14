<?php

namespace App\Domains\Cards\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Details printed on a user's ID card and business card (see StaffCardController). */
class StaffCard extends Model
{
    public const BLOOD_GROUPS = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

    protected $fillable = [
        'user_id', 'tenant_id', 'employee_code', 'designation', 'department', 'blood_group',
        'emergency_phone', 'card_phone', 'card_email', 'website', 'office_address', 'linkedin',
        'whatsapp', 'joined_on', 'valid_until', 'photo_path', 'verify_token', 'is_revoked',
        'design', 'updated_by',
    ];

    protected $casts = [
        'joined_on' => 'date:Y-m-d',
        'valid_until' => 'date:Y-m-d',
        'is_revoked' => 'boolean',
        'design' => 'array',
    ];

    protected $hidden = ['photo_path'];

    protected static function booted(): void
    {
        static::creating(function (StaffCard $c) {
            $c->verify_token = $c->verify_token ?: Str::random(40);
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** valid, expired or revoked (the user's own account status counts too). */
    public function state(): string
    {
        if ($this->is_revoked || ($this->user && $this->user->status !== User::STATUS_ACTIVE)) {
            return 'revoked';
        }
        if ($this->valid_until && $this->valid_until->endOfDay()->isPast()) {
            return 'expired';
        }

        return 'valid';
    }
}

<?php

namespace App\Domains\Travellers\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One uploaded passport (image or PDF) and what was read from it.
 * extracted = what the machine-readable strip / page said;
 * confirmed = what the traveller checked (and maybe corrected) before booking.
 */
class PassportScan extends Model
{
    public const STATUS_VERIFIED = 'verified';     // MRZ found, every check digit passes

    public const STATUS_REVIEW = 'needs_review';   // MRZ found, something did not pass

    public const STATUS_UNREADABLE = 'unreadable'; // no MRZ: the traveller types the details

    protected $fillable = [
        'uuid', 'tenant_id', 'user_id', 'token_hash', 'booking_id', 'module', 'file_path', 'mime', 'size', 'sha256',
        'status', 'source', 'extracted', 'confirmed', 'checks', 'edited_fields', 'confirmed_at', 'delete_after',
    ];

    protected $casts = [
        'extracted' => 'encrypted:array',
        'confirmed' => 'encrypted:array',
        'checks' => 'array',
        'edited_fields' => 'array',
        'confirmed_at' => 'datetime',
        'delete_after' => 'datetime',
    ];

    protected $hidden = ['token_hash', 'file_path', 'sha256'];

    public function toApi(): array
    {
        return [
            'id' => $this->uuid,
            'status' => $this->status,
            'module' => $this->module,
            'fields' => $this->confirmed ?: ($this->extracted['fields'] ?? []),
            'extracted' => $this->extracted['fields'] ?? [],
            'mrz' => $this->extracted['mrz'] ?? null,
            'checks' => $this->checks ?: [],
            'warnings' => $this->extracted['warnings'] ?? [],
            'uncertain' => $this->extracted['uncertain'] ?? [],
            'edited_fields' => $this->edited_fields ?: [],
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'booking_id' => $this->booking_id,
            'file' => ['mime' => $this->mime, 'size' => $this->size],
            'delete_after' => $this->delete_after?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}

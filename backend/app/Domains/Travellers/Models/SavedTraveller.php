<?php

namespace App\Domains\Travellers\Models;

use Illuminate\Database\Eloquent\Model;

/** A traveller a user books for again and again (themselves, family, staff). */
class SavedTraveller extends Model
{
    public const MAX_PER_USER = 30;

    protected $fillable = [
        'user_id', 'tenant_id', 'title', 'first_name', 'last_name', 'gender', 'dob', 'nationality', 'email', 'phone',
        'passport_number', 'passport_issue_date', 'passport_expiry_date', 'passport_country', 'document_type', 'document_number',
        'frequent_flyer', 'meal_preference', 'seat_preference', 'is_self', 'last_used_at',
    ];

    protected $casts = [
        'dob' => 'date:Y-m-d',
        'passport_issue_date' => 'date:Y-m-d',
        'passport_expiry_date' => 'date:Y-m-d',
        'passport_number' => 'encrypted',
        'document_number' => 'encrypted',
        'frequent_flyer' => 'array',
        'is_self' => 'boolean',
        'last_used_at' => 'datetime',
    ];

    protected $hidden = ['user_id', 'tenant_id'];

    /** API shape; passport/ID numbers are masked unless $full. */
    public function toApi(bool $full = true): array
    {
        $mask = fn (?string $v) => $v ? str_repeat('•', max(0, strlen($v) - 4)).substr($v, -4) : null;
        $age = $this->dob ? $this->dob->age : null;

        return [
            'id' => $this->id,
            'title' => $this->title,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'full_name' => trim(($this->title ? $this->title.' ' : '').$this->first_name.' '.$this->last_name),
            'gender' => $this->gender,
            'dob' => $this->dob?->toDateString(),
            'age' => $age,
            'type' => $age === null ? 'adult' : ($age < 2 ? 'infant' : ($age < 12 ? 'child' : 'adult')),
            'nationality' => $this->nationality,
            'email' => $this->email,
            'phone' => $this->phone,
            'passport_number' => $full ? $this->passport_number : $mask($this->passport_number),
            'passport_issue_date' => $this->passport_issue_date?->toDateString(),
            'passport_expiry_date' => $this->passport_expiry_date?->toDateString(),
            'passport_country' => $this->passport_country,
            'passport_expires_soon' => $this->passport_expiry_date ? $this->passport_expiry_date->lt(now()->addMonths(6)) : false,
            'document_type' => $this->document_type,
            'document_number' => $full ? $this->document_number : $mask($this->document_number),
            'frequent_flyer' => $this->frequent_flyer ?: [],
            'meal_preference' => $this->meal_preference,
            'seat_preference' => $this->seat_preference,
            'is_self' => $this->is_self,
            'last_used_at' => $this->last_used_at,
        ];
    }
}

<?php

namespace App\Domains\Reviews\Models;

use Illuminate\Database\Eloquent\Model;

/** Something a traveller saved for later (a holiday package, hotel or route), with an optional price-drop email. */
class WishlistItem extends Model
{
    public const MAX_PER_USER = 100;

    protected $fillable = [
        'user_id', 'tenant_id', 'module', 'subject_key', 'title', 'subtitle', 'url', 'image_url', 'price_at_save', 'last_price', 'currency',
        'notify_price_drop', 'last_checked_at', 'notified_at',
    ];

    protected $casts = [
        'price_at_save' => 'decimal:2',
        'last_price' => 'decimal:2',
        'notify_price_drop' => 'boolean',
        'last_checked_at' => 'datetime',
        'notified_at' => 'datetime',
    ];

    public function toApi(): array
    {
        $drop = $this->price_at_save && $this->last_price && (float) $this->last_price < (float) $this->price_at_save
            ? round((float) $this->price_at_save - (float) $this->last_price, 2) : 0;

        return $this->only(['id', 'module', 'subject_key', 'title', 'subtitle', 'url', 'image_url', 'currency', 'notify_price_drop']) + [
            'price_at_save' => $this->price_at_save,
            'last_price' => $this->last_price,
            'price_drop' => $drop,
            'last_checked_at' => $this->last_checked_at?->toIso8601String(),
            'notified_at' => $this->notified_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}

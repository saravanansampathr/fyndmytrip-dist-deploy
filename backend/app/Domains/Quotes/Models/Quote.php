<?php

namespace App\Domains\Quotes\Models;

use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Quote extends Model
{
    public const STATUSES = ['draft', 'sent', 'viewed', 'accepted', 'declined', 'expired'];

    protected $fillable = [
        'tenant_id', 'user_id', 'code', 'token', 'title', 'customer_name', 'customer_email', 'customer_phone', 'currency', 'notes',
        'valid_until', 'status', 'net_total', 'markup_total', 'sell_total', 'view_count', 'sent_at', 'viewed_at', 'responded_at',
        'customer_message', 'accepted_item_ids',
    ];

    protected $casts = [
        'valid_until' => 'date:Y-m-d',
        'net_total' => 'decimal:2',
        'markup_total' => 'decimal:2',
        'sell_total' => 'decimal:2',
        'sent_at' => 'datetime',
        'viewed_at' => 'datetime',
        'responded_at' => 'datetime',
        'accepted_item_ids' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $q) {
            $q->token = $q->token ?: Str::random(32);
            $q->code = $q->code ?: 'QT'.now()->format('ymd').strtoupper(Str::random(4));
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(QuoteItem::class)->orderBy('sort')->orderBy('id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** A quote past its valid-until date that the client never answered. */
    public function isExpired(): bool
    {
        return $this->valid_until && $this->valid_until->endOfDay()->isPast() && ! in_array($this->status, ['accepted', 'declined'], true);
    }

    public function effectiveStatus(): string
    {
        return $this->isExpired() ? 'expired' : $this->status;
    }

    public function shareUrl(): string
    {
        $t = $this->tenant;
        $base = rtrim((string) ($t?->custom_domain ? 'https://'.$t->custom_domain : config('app.frontend_url', 'https://demo.fyndmytrip.in')), '/');

        return $base.'/quote/'.$this->token;
    }

    public function recalc(): void
    {
        $items = $this->items()->get();
        $this->net_total = number_format((float) $items->sum('net_amount'), 2, '.', '');
        $this->markup_total = number_format((float) $items->sum('markup_amount'), 2, '.', '');
        $this->sell_total = number_format((float) $items->sum('sell_amount'), 2, '.', '');
    }
}

<?php

namespace App\Domains\Quotes\Models;

use Illuminate\Database\Eloquent\Model;

class QuoteItem extends Model
{
    protected $fillable = [
        'quote_id', 'sort', 'module', 'option_label', 'title', 'subtitle', 'details', 'travel_date', 'pax',
        'net_amount', 'markup_type', 'markup_value', 'markup_amount', 'sell_amount', 'source',
    ];

    protected $casts = [
        'details' => 'array',
        'source' => 'array',
        'travel_date' => 'date:Y-m-d',
        'net_amount' => 'decimal:2',
        'markup_value' => 'decimal:2',
        'markup_amount' => 'decimal:2',
        'sell_amount' => 'decimal:2',
    ];

    /** Markup from type + value on the net price, rounded to whole rupees like OTAs show. */
    public static function price(float $net, string $type, float $value): array
    {
        $markup = $type === 'percent' ? round($net * $value / 100) : round($value);
        $markup = max(0, $markup);

        return [number_format($markup, 2, '.', ''), number_format($net + $markup, 2, '.', '')];
    }
}

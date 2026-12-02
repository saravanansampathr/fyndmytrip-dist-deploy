<?php

namespace App\Domains\Payments\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * International card markup rule (platform-wide). See CardFeeService and
 * the create_card_fee_rules migration.
 */
class CardFeeRule extends Model
{
    public const AUDIENCES = ['all', 'b2c', 'b2b'];

    protected $fillable = [
        'payment_method', 'module', 'currency', 'audience', 'percent',
        'fixed_amount', 'min_fee', 'max_fee', 'is_active', 'notes',
    ];

    protected $casts = [
        'percent' => 'float',
        'fixed_amount' => 'float',
        'min_fee' => 'float',
        'max_fee' => 'float',
        'is_active' => 'boolean',
    ];
}

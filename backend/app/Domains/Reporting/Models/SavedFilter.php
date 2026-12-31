<?php

namespace App\Domains\Reporting\Models;

use Illuminate\Database\Eloquent\Model;

/** A login's own named filter on a list page (gaps-3). */
class SavedFilter extends Model
{
    public const PAGES = ['booking-finder'];

    protected $fillable = ['user_id', 'page', 'name', 'filters'];

    protected $casts = ['filters' => 'array'];
}

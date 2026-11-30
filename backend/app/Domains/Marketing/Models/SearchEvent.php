<?php

namespace App\Domains\Marketing\Models;

use Illuminate\Database\Eloquent\Model;

class SearchEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['tenant_id', 'user_id', 'module', 'query', 'summary', 'travel_date', 'searched_at', 'emailed_at'];

    protected $casts = ['query' => 'array', 'travel_date' => 'date', 'searched_at' => 'datetime', 'emailed_at' => 'datetime'];
}

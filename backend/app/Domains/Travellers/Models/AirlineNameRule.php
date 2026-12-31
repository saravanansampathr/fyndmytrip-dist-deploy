<?php

namespace App\Domains\Travellers\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * How one airline wants the name of a passenger whose passport shows only one
 * name (Dec 31 2026). The row with airline_code "*" is used for every airline
 * without a row of its own. See SingleNameService and Admin → Airline name rules.
 */
class AirlineNameRule extends Model
{
    public const DEFAULT_CODE = '*';

    /** What the traveller ticks on the passenger form. */
    public const CASES = ['no_surname', 'no_first_name'];

    /**
     * How the two name boxes are filled. "name" is the one name in the passport.
     *  repeat       first = name,            last = name
     *  fnu_first    first = first_filler,    last = name     (FNU: first name unknown)
     *  lnu_last     first = name,            last = last_filler (LNU: last name unknown)
     *  title_first  first = MR / MRS / MS / MSTR / MISS, last = name
     *  other_name   the name in its own box; the traveller types another name printed
     *               in the passport (for example the father's name) in the other box
     */
    public const RULES = ['repeat', 'fnu_first', 'lnu_last', 'title_first', 'other_name'];

    public const SOURCE_TYPES = ['airline', 'secondary', 'none'];

    public const CONFIDENCE = ['high', 'medium', 'low'];

    protected $fillable = [
        'airline_code', 'airline_name', 'no_surname_rule', 'no_first_name_rule', 'first_filler',
        'last_filler', 'note', 'source_url', 'source_type', 'confidence', 'is_active', 'updated_by_user_id',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];
}

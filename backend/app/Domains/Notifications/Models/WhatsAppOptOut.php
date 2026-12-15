<?php

namespace App\Domains\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A number that asked not to get WhatsApp messages. scope "marketing" stops
 * offers only (booking and payment updates still go); "all" stops every
 * message. Only a keyed hash of the number is stored.
 */
class WhatsAppOptOut extends Model
{
    protected $table = 'whatsapp_opt_outs';

    protected $fillable = ['phone_hash', 'scope', 'source'];

    public static function hash(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);
        if (strlen($digits) === 10) {
            $digits = '91'.$digits;
        }

        return hash_hmac('sha256', $digits, (string) config('app.key'));
    }

    /** Whether this number may get a message of this kind. */
    public static function blocks(string $phone, bool $marketing): bool
    {
        $row = self::query()->where('phone_hash', self::hash($phone))->first();

        return $row && ($marketing || $row->scope === 'all');
    }

    public static function optOut(string $phone, string $scope = 'marketing', string $source = 'reply_stop'): void
    {
        self::query()->updateOrCreate(['phone_hash' => self::hash($phone)], ['scope' => $scope, 'source' => $source]);
    }

    public static function optIn(string $phone): void
    {
        self::query()->where('phone_hash', self::hash($phone))->delete();
    }
}

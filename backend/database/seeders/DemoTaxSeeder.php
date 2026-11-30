<?php

namespace Database\Seeders;

use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Database\Seeder;

/**
 * DEMO ONLY. Gives the company and every partner account a clearly fake
 * GSTIN/PAN so tax invoices show CGST+SGST (same state as Chennai, Tamil
 * Nadu) or IGST (other states), and switches TDS on commission on at 2%.
 *
 * Every dummy number has "DUMMY" as its PAN letters (e.g. 33DUMMY0001A1Z5),
 * so nobody can mistake it for a real registration. A real GSTIN or PAN is
 * never overwritten; replace the dummies in Platform settings / Accounts.
 *
 *   php artisan db:seed --class=DemoTaxSeeder --force
 */
class DemoTaxSeeder extends Seeder
{
    /** Partner states, in turn: TN (CGST+SGST), then KA, MH, DL (IGST). */
    private const PARTNER_STATES = ['33', '29', '27', '07'];

    public function run(): void
    {
        $n = 0;
        $master = Tenant::query()->where('type', Tenant::TYPE_MASTER)->orderBy('id')->first();
        if ($master) {
            $this->fill($master, '33', ++$n);
        }

        $i = 0;
        Tenant::query()->where('type', '!=', Tenant::TYPE_MASTER)->orderBy('id')
            ->each(function (Tenant $t) use (&$i, &$n) {
                $this->fill($t, self::PARTNER_STATES[$i++ % count(self::PARTNER_STATES)], ++$n);
            });

        app(SettingsService::class)->put('tax', ['tds' => ['enabled' => true, 'rate' => 2]]);
    }

    public static function isDummy(?string $value): bool
    {
        return $value !== null && str_contains(strtoupper($value), 'DUMMY');
    }

    private function fill(Tenant $t, string $state, int $n): void
    {
        $seq = str_pad((string) ($n % 10000), 4, '0', STR_PAD_LEFT);
        $letter = chr(ord('A') + ($n % 26));
        $pan = "DUMMY{$seq}{$letter}";
        $changes = [];
        if (blank($t->business_registration_no) || self::isDummy($t->business_registration_no)) {
            $changes['business_registration_no'] = "{$state}{$pan}1Z5";
        }
        if (blank($t->pan) || self::isDummy($t->pan)) {
            $changes['pan'] = $pan;
        }
        if ($changes) {
            $t->forceFill($changes)->save();
        }
    }
}

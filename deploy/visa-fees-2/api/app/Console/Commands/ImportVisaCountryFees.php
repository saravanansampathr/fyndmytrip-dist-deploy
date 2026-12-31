<?php

namespace App\Console\Commands;

use App\Domains\Visa\Models\VisaCountryFee;
use App\Domains\Visa\Models\VisaProduct;
use App\Domains\Visa\Services\VisaCatalogueProduct;
use App\Domains\Visa\Services\VisaServiceFee;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Loads the official embassy visa fees (database/data/visa_country_fees.json, researched
 * 23 Dec 2026 from embassy and government sites) into CRM → Visa fees by country.
 *
 *   php artisan visa:import-country-fees              shows what would change, changes nothing
 *   php artisan visa:import-country-fees --apply      saves the country fees
 *   php artisan visa:import-country-fees --apply --products
 *       also gives every CRM visa with no embassy fee yet that country's fee, and resets its
 *       price to embassy fee + service charge + GST (config/visa.php), so the site can show the split.
 *       A CRM visa whose embassy fee is still the one this import set before follows the new fee;
 *       its service charge stays as it is.
 *   php artisan visa:import-country-fees --apply --create-products
 *       also adds a platform visa (visa type, stay, processing, document checklist from
 *       resources/visa/checklists.json) for every country with an official fee that has no CRM visa
 *       yet, so it gets Apply now. Countries with no fee or an unconfirmed fee are left alone.
 *
 * A row the visa team has edited in the CRM (updated_by set) is never overwritten.
 */
class ImportVisaCountryFees extends Command
{
    protected $signature = 'visa:import-country-fees {--apply : Save the changes} {--products : Also price CRM visas that have no embassy fee yet, and move imported fees to the new ones}
        {--create-products : Also add a CRM visa for each country with an official fee and none yet}';

    protected $description = 'Load the official embassy visa fees per country into the CRM';

    public function handle(): int
    {
        $path = database_path('data/visa_country_fees.json');
        $data = json_decode((string) file_get_contents($path), true);
        $rows = $data['rows'] ?? [];
        $apply = (bool) $this->option('apply');
        $this->info(($apply ? 'APPLYING' : 'PLAN ONLY (add --apply to save)').': '.count($rows).' countries from '.basename($path));

        // Each country's fee before this run, so CRM visas priced by the last import can follow the change.
        $previousFees = VisaCountryFee::query()->pluck('fee_inr', 'country_code')->map(fn ($v) => $v === null ? null : (float) $v)->all();

        $counts = ['added' => 0, 'updated' => 0, 'kept (edited in CRM)' => 0, 'unchanged' => 0];
        $work = function () use ($rows, $apply, &$counts) {
            foreach ($rows as $row) {
                $cc = strtoupper($row['country_code']);
                $existing = VisaCountryFee::query()->where('country_code', $cc)->first();
                if ($existing && $existing->updated_by) {
                    $counts['kept (edited in CRM)']++;

                    continue;
                }
                $attrs = array_intersect_key($row, array_flip(['status', 'visa_label', 'fee_amount', 'fee_currency', 'fee_inr', 'fx_rate', 'source_url', 'checked_on', 'notes']));
                if (! $existing) {
                    $counts['added']++;
                    $apply && VisaCountryFee::query()->create(['country_code' => $cc] + $attrs);

                    continue;
                }
                $existing->fill($attrs);
                if ($existing->isDirty()) {
                    $counts['updated']++;
                    $apply && $existing->save();
                } else {
                    $counts['unchanged']++;
                }
            }
        };
        $apply ? DB::transaction($work) : $work();
        foreach ($counts as $k => $n) {
            $this->line("  {$k}: {$n}");
        }
        $byStatus = collect($rows)->countBy('status');
        $this->line('  official fee: '.($byStatus['fee'] ?? 0).', no visa fee: '.($byStatus['free'] ?? 0).', not confirmed: '.($byStatus['unconfirmed'] ?? 0));

        if ($this->option('products')) {
            $this->priceProducts($rows, $apply, $previousFees);
        }
        if ($this->option('create-products')) {
            $this->createProducts($rows, $apply);
        }

        return self::SUCCESS;
    }

    /**
     * CRM visas with no embassy fee take the country's fee; those still carrying the fee the last
     * import set follow the new one. Both are repriced by the visa pricing rule.
     */
    protected function priceProducts(array $rows, bool $apply, array $previousFees): void
    {
        $this->info('CRM visas with no embassy fee yet, or still on the previously imported fee:');
        $products = VisaProduct::query()->withoutGlobalScopes()->orderBy('id')->get();
        foreach ($products as $p) {
            $cc = strtoupper((string) $p->destination_country);
            $fee = $this->countryFee($rows, $cc, $apply);
            $current = $p->government_fee === null ? null : (float) $p->government_fee;
            $followsImport = $current !== null && isset($previousFees[$cc]) && abs($current - $previousFees[$cc]) < 0.01;
            if ($current !== null && (! $followsImport || $fee === null || abs($current - $fee) < 0.01)) {
                continue; // set by hand in the CRM, or already on the latest fee
            }
            if ($fee === null) {
                $this->line("  #{$p->id} {$cc} {$p->visa_type}: left as is (official fee not confirmed), price ".$p->sell_price);

                continue;
            }
            $service = $p->service_fee !== null ? (float) $p->service_fee : VisaServiceFee::forCountry($cc);
            $total = VisaServiceFee::total($fee, $service);
            $this->line(sprintf('  #%d %s %s: price %s -> %s (visa fee %s + service %s + GST %s)', $p->id, $cc, $p->visa_type,
                $p->sell_price, number_format($total, 2, '.', ''), number_format($fee, 2, '.', ''), number_format($service, 2, '.', ''),
                number_format(VisaServiceFee::gstOn($service), 2, '.', '')));
            if ($apply) {
                $p->forceFill([
                    'government_fee' => number_format($fee, 2, '.', ''),
                    'service_fee' => number_format($service, 2, '.', ''),
                    'net_price' => number_format($fee, 2, '.', ''),
                    'sell_price' => number_format($total, 2, '.', ''),
                ])->save();
            }
        }
    }

    /** One platform visa for each country with an official fee and no CRM visa of any kind yet. */
    protected function createProducts(array $rows, bool $apply): void
    {
        $catalogue = app(VisaCatalogueProduct::class);
        $this->info('New CRM visas for countries with an official fee and no visa yet:');
        $made = 0;
        foreach ($rows as $row) {
            $cc = strtoupper($row['country_code']);
            $fee = $this->countryFee($rows, $cc, $apply);
            if ($fee === null || $fee <= 0) {
                continue; // no visa fee (visa-free or free on arrival) or not confirmed
            }
            if (VisaProduct::query()->withoutGlobalScopes()->where('destination_country', $cc)->exists()) {
                continue;
            }
            $attrs = $catalogue->attributes($cc);
            if (! $attrs) {
                $this->line("  {$cc}: skipped, the catalogue has no visa type for it");

                continue;
            }
            $service = VisaServiceFee::forCountry($cc);
            $total = VisaServiceFee::total($fee, $service);
            $this->line(sprintf('  %s %s: %s, %s + service %s + GST %s = %s', $cc, $attrs['destination_country_name'], $attrs['visa_type'],
                number_format($fee, 2, '.', ''), number_format($service, 2, '.', ''),
                number_format(VisaServiceFee::gstOn($service), 2, '.', ''), number_format($total, 2, '.', '')));
            $made++;
            if ($apply) {
                VisaProduct::query()->create($attrs + [
                    'tenant_id' => null,
                    'supplier_code' => VisaProduct::SUPPLIER_MANUAL,
                    'government_fee' => number_format($fee, 2, '.', ''),
                    'service_fee' => number_format($service, 2, '.', ''),
                    'net_price' => number_format($fee, 2, '.', ''),
                    'sell_price' => number_format($total, 2, '.', ''),
                    'currency' => 'INR',
                    'status' => VisaProduct::STATUS_ACTIVE,
                ]);
            }
        }
        $this->line("  {$made} visas ".($apply ? 'added' : 'would be added'));
    }

    /** The embassy fee in rupees for a country: 0 when it has none, null when unconfirmed. */
    protected function countryFee(array $rows, string $cc, bool $apply): ?float
    {
        $live = VisaCountryFee::query()->where('country_code', $cc)->first();
        $row = ($apply || ($live && $live->updated_by)) && $live
            ? $live->toArray()
            : (collect($rows)->first(fn ($r) => strtoupper($r['country_code']) === $cc) ?? $live?->toArray());

        return match ($row['status'] ?? null) {
            VisaCountryFee::STATUS_FREE => 0.0,
            VisaCountryFee::STATUS_FEE => isset($row['fee_inr']) ? (float) $row['fee_inr'] : null,
            default => null,
        };
    }
}

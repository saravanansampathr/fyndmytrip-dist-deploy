<?php

namespace App\Console\Commands;

use App\Domains\Visa\Models\VisaCountryFee;
use App\Domains\Visa\Models\VisaProduct;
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
 *
 * A row the visa team has edited in the CRM (updated_by set) is never overwritten.
 */
class ImportVisaCountryFees extends Command
{
    protected $signature = 'visa:import-country-fees {--apply : Save the changes} {--products : Also price CRM visas that have no embassy fee yet}';

    protected $description = 'Load the official embassy visa fees per country into the CRM';

    public function handle(): int
    {
        $path = database_path('data/visa_country_fees.json');
        $data = json_decode((string) file_get_contents($path), true);
        $rows = $data['rows'] ?? [];
        $apply = (bool) $this->option('apply');
        $this->info(($apply ? 'APPLYING' : 'PLAN ONLY (add --apply to save)').': '.count($rows).' countries from '.basename($path));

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
            $this->priceProducts($rows, $apply);
        }

        return self::SUCCESS;
    }

    /** CRM visas with no embassy fee: take the country's fee and reprice by the visa pricing rule. */
    protected function priceProducts(array $rows, bool $apply): void
    {
        $fees = collect($rows)->keyBy(fn ($r) => strtoupper($r['country_code']));
        $this->info('CRM visas with no embassy fee yet:');
        $products = VisaProduct::query()->withoutGlobalScopes()->whereNull('government_fee')->orderBy('id')->get();
        foreach ($products as $p) {
            $cc = strtoupper((string) $p->destination_country);
            $live = VisaCountryFee::query()->where('country_code', $cc)->first();
            $row = $live ? $live->toArray() : $fees->get($cc);
            $fee = match ($row['status'] ?? null) {
                VisaCountryFee::STATUS_FREE => 0.0,
                VisaCountryFee::STATUS_FEE => isset($row['fee_inr']) ? (float) $row['fee_inr'] : null,
                default => null,
            };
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
}

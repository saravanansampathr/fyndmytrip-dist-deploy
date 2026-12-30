<?php

namespace App\Console\Commands;

use App\Domains\Suppliers\Adapters\TripJack\TripJackClient;
use App\Domains\Suppliers\Adapters\TripJack\TripJackHotelDirectory;
use App\Domains\Suppliers\Exceptions\SupplierException;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use Illuminate\Console\Command;

/**
 * TripJack hotel search needs TripJack's own hotel ids, found through its
 * city (region) list. This downloads that list once (and weekly after) so a
 * search for "Goa" knows which TripJack hotels to price. It reads only
 * TripJack's content API: nothing is booked or paid.
 *
 * Uses the first switched-on TRIPJACK connection's keys (or TRIPJACK_API_KEY
 * in .env when there is none). Does nothing while no key is saved.
 */
class SyncTripJackHotelCities extends Command
{
    protected $signature = 'tripjack:hotel-cities';

    protected $description = 'Download TripJack\'s hotel city list (needed before TripJack hotel search works)';

    public function handle(): int
    {
        $credentials = [];
        $supplier = Supplier::query()->where('code', TripJackClient::CODE)->first();
        if ($supplier) {
            $config = TenantSupplierConfig::withoutTenantScope()
                ->where('supplier_id', $supplier->id)->where('is_active', true)->orderBy('id')->first();
            $credentials = (array) ($config?->credentials_encrypted ?? []);
        }
        if (empty($credentials['hotel_api_key']) && empty($credentials['api_key']) && ! config('suppliers.tripjack.api_key')) {
            $this->info('No TripJack key saved yet; nothing to download.');

            return self::SUCCESS;
        }

        try {
            $count = (new TripJackHotelDirectory(new TripJackClient($credentials)))
                ->syncCities(fn (int $pages, int $cities) => $this->output->write("\r{$cities} cities read"));
        } catch (SupplierException $e) {
            $this->error('TripJack city list could not be read: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->newLine();
        $this->info("Saved {$count} TripJack hotel cities.");

        return self::SUCCESS;
    }
}

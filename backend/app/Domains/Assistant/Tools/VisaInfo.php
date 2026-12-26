<?php

namespace App\Domains\Assistant\Tools;

use App\Domains\Visa\Models\VisaCountryFee;
use App\Domains\Visa\Models\VisaProduct;
use App\Domains\Visa\Services\VisaServiceFee;

/**
 * Visa facts the assistant may state: the visa types we sell for a country,
 * the embassy fee entered in CRM (Visa fees by country) and our service
 * charge with GST, the same numbers the Visa page shows. A country with no
 * fee in CRM is "fees on request". Nothing is promised about approval.
 */
class VisaInfo
{
    private const ALIASES = [
        'dubai' => 'AE', 'abu dhabi' => 'AE', 'uae' => 'AE', 'emirates' => 'AE', 'uk' => 'GB', 'england' => 'GB', 'london' => 'GB',
        'britain' => 'GB', 'united kingdom' => 'GB', 'usa' => 'US', 'us' => 'US', 'america' => 'US', 'united states' => 'US',
        'bali' => 'ID', 'singapore' => 'SG', 'thailand' => 'TH', 'bangkok' => 'TH', 'phuket' => 'TH', 'malaysia' => 'MY',
        'vietnam' => 'VN', 'russia' => 'RU', 'south korea' => 'KR', 'korea' => 'KR', 'turkey' => 'TR', 'turkiye' => 'TR',
        'schengen' => 'FR', 'europe' => 'FR', 'maldives' => 'MV', 'sri lanka' => 'LK', 'saudi' => 'SA', 'saudi arabia' => 'SA',
        'hong kong' => 'HK', 'new zealand' => 'NZ', 'czech' => 'CZ',
    ];

    /**
     * The country named anywhere in a message ("dubai visa fee", "fees for
     * thailand visa please"), trying the longest phrases first.
     */
    public function findIn(string $text): ?string
    {
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_values(array_slice($words, 0, 30));
        for ($len = min(3, count($words)); $len >= 1; $len--) {
            for ($i = 0; $i + $len <= count($words); $i++) {
                $phrase = implode(' ', array_slice($words, $i, $len));
                if ($len === 1 && ((mb_strlen($phrase) < 3 && ! isset(self::ALIASES[$phrase])) || in_array($phrase, self::NOT_COUNTRIES, true))) {
                    continue;
                }
                if ($code = $this->exact($phrase)) {
                    return $code;
                }
            }
        }

        return null;
    }

    /** Words that are never a country, so "visa fee" does not match "Fe…". */
    private const NOT_COUNTRIES = ['visa', 'fee', 'fees', 'cost', 'price', 'charge', 'charges', 'how', 'much', 'what', 'the',
        'for', 'and', 'need', 'want', 'apply', 'tourist', 'business', 'documents', 'required', 'process', 'time', 'days',
        'please', 'details', 'info', 'about', 'evisa', 'india', 'indian', 'from', 'us'];

    /** Exact alias or country name only (no prefix guessing). */
    private function exact(string $n): ?string
    {
        if (isset(self::ALIASES[$n])) {
            return self::ALIASES[$n];
        }
        foreach ((array) config('countries') as $code => $country) {
            if (mb_strtolower($country) === $n) {
                return $code;
            }
        }

        return null;
    }

    public function countryCode(?string $name): ?string
    {
        $n = mb_strtolower(trim((string) $name));
        $n = preg_replace('/\b(visa|tourist|business|e-?visa|for|to|the|a|an|me|i|need|want|of)\b/u', ' ', $n) ?? $n;
        $n = trim(preg_replace('/\s+/', ' ', $n) ?? $n);
        if ($n === '') {
            return null;
        }
        if (isset(self::ALIASES[$n])) {
            return self::ALIASES[$n];
        }
        foreach ((array) config('countries') as $code => $country) {
            if (mb_strtolower($country) === $n || (strlen($n) === 2 && strtoupper($n) === $code)) {
                return $code;
            }
        }
        foreach ((array) config('countries') as $code => $country) {
            if (mb_strlen($n) >= 4 && str_starts_with(mb_strtolower($country), $n)) {
                return $code;
            }
        }

        return null;
    }

    /** @return array{country: string, code: string, types: string, fee: ?float, service: float, processing: ?string} */
    public function facts(string $code): array
    {
        $code = strtoupper($code);
        $products = VisaProduct::query()->where('destination_country', $code)->where('status', VisaProduct::STATUS_ACTIVE)
            ->whereNull('tenant_id')->orderBy('id')->limit(4)->get(['visa_type', 'processing_time_label', 'entry_type']);
        $fee = VisaCountryFee::query()->where('country_code', $code)->first()?->knownFeeInr();

        return [
            'country' => (string) (config('countries.'.$code) ?? $code),
            'code' => $code,
            'types' => $products->pluck('visa_type')->filter()->unique()->implode(', ') ?: 'tourist visa',
            'fee' => $fee,
            'service' => VisaServiceFee::forCountry($code),
            'processing' => $products->pluck('processing_time_label')->filter()->first(),
        ];
    }
}

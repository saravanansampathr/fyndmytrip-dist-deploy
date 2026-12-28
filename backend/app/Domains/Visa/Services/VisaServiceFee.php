<?php

namespace App\Domains\Visa\Services;

/**
 * FyndMyTrip's visa service charge and the GST on it (config/visa.php).
 * A visa's customer price is: embassy visa fee + service charge + GST on the service charge.
 */
class VisaServiceFee
{
    /** The default service charge (before GST) for a destination country. */
    public static function forCountry(string $countryCode): float
    {
        $premium = in_array(strtoupper($countryCode), (array) config('visa.premium_countries'), true);

        return (float) config($premium ? 'visa.service_fee.premium' : 'visa.service_fee.standard');
    }

    public static function gstPercent(): float
    {
        return (float) config('visa.service_fee_gst_percent');
    }

    /** GST on a service charge, rounded to the paisa. */
    public static function gstOn(float $serviceFee): float
    {
        return round($serviceFee * self::gstPercent() / 100, 2);
    }

    /** Embassy fee + service charge + GST on the service charge. */
    public static function total(float $governmentFee, float $serviceFee): float
    {
        return round($governmentFee + $serviceFee + self::gstOn($serviceFee), 2);
    }

    /**
     * Split a customer price into its parts for display, given the embassy fee.
     * Whatever sits above the embassy fee is service charge plus its GST.
     *
     * @return array{visa_fee: string, our_service_fee: string, gst_amount: string, gst_percent: string}
     */
    public static function split(float $grossAmount, float $governmentFee): array
    {
        $above = max(0.0, $grossAmount - $governmentFee);
        $service = round($above / (1 + self::gstPercent() / 100), 2);
        $gst = round($above - $service, 2);

        $fmt = fn (float $n) => number_format($n, 2, '.', '');

        return [
            'visa_fee' => $fmt($governmentFee),
            'our_service_fee' => $fmt($service),
            'gst_amount' => $fmt($gst),
            'gst_percent' => $fmt(self::gstPercent()),
        ];
    }
}

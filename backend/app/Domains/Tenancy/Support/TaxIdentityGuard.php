<?php

namespace App\Domains\Tenancy\Support;

use App\Domains\Booking\Services\GstService;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;

/**
 * GSTIN, PAN and legal name of a partner account (gaps-4, like TripJack).
 * Invoices, TDS certificates and GST claims are issued in these details, so:
 *   - a GSTIN must be a real one (15 characters) and carry the account's PAN;
 *   - once the account is verified (config signup.kyc, "verified" by default) and a
 *     value is set, the partner can no longer change it; FyndMyTrip staff still can.
 * Used by every screen that saves them: Account profile, Website & branding, Legal details.
 */
final class TaxIdentityGuard
{
    public const FIELDS = ['business_registration_no' => 'GSTIN', 'pan' => 'PAN', 'legal_name' => 'legal name'];

    /** Normalises $data in place and stops the request with a plain message when it breaks a rule. */
    public static function check(User $user, Tenant $tenant, array &$data): void
    {
        if (isset($data['pan']) && $data['pan'] !== '') {
            $data['pan'] = strtoupper(trim((string) $data['pan']));
        }
        $newGstin = $data['business_registration_no'] ?? null;
        if (is_string($newGstin) && trim($newGstin) !== '' && strtoupper(preg_replace('/\s+/', '', $newGstin)) !== strtoupper((string) $tenant->business_registration_no)) {
            $gstin = GstService::gstin($newGstin);
            abort_unless($gstin, 422, 'That GSTIN does not look right: 15 characters, like 33ABCDE1234F1Z5.');
            $data['business_registration_no'] = $gstin;
            $pan = ($data['pan'] ?? null) ?: $tenant->pan;
            abort_if($pan && substr($gstin, 2, 10) !== strtoupper((string) $pan), 422, 'The GSTIN must carry the account\'s PAN ('.strtoupper((string) $pan).').');
        } elseif (is_string($newGstin) && trim($newGstin) !== '') {
            $data['business_registration_no'] = strtoupper(preg_replace('/\s+/', '', $newGstin));
        }
        if ($user->isPlatformStaff() || $tenant->type === Tenant::TYPE_MASTER || data_get($tenant->config, 'signup.kyc', 'verified') !== 'verified') {
            return;
        }
        foreach (self::FIELDS as $field => $label) {
            if (array_key_exists($field, $data) && (string) $tenant->{$field} !== ''
                && strtoupper(trim((string) $data[$field])) !== strtoupper(trim((string) $tenant->{$field}))) {
                abort(422, "Your {$label} is locked after verification. Raise a support ticket with the new certificate to change it.");
            }
        }
    }
}

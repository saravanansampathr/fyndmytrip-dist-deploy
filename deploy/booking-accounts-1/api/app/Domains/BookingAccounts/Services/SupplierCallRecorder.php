<?php

namespace App\Domains\BookingAccounts\Services;

use App\Domains\BookingAccounts\Models\SupplierCallLog;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Times a supplier call and writes a SupplierCallLog row, whatever the
 * outcome. Recording never changes the call: the result (or the
 * exception) is passed straight through, and a failure to write the log
 * is only logged.
 */
class SupplierCallRecorder
{
    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @param  callable(T): ?string|null  $refFromResult  the supplier reference the call returned (a hold's new ref)
     * @return T
     */
    public static function time(string $action, string $supplierCode, ?int $tenantId, ?string $supplierBookingRef, ?string $externalId, callable $call, ?callable $refFromResult = null): mixed
    {
        $startedAt = now();
        $t0 = hrtime(true);
        try {
            $result = $call();
        } catch (Throwable $e) {
            self::write($action, $supplierCode, $tenantId, $supplierBookingRef, $externalId, false, $t0, $startedAt, $e->getMessage());

            throw $e;
        }

        $ref = $supplierBookingRef;
        if ($refFromResult) {
            try {
                $ref = $refFromResult($result) ?: $ref;
            } catch (Throwable) {
            }
        }
        // A cancel that returns false is a supplier refusal, not a success.
        $ok = ! ($action === SupplierCallLog::ACTION_CANCEL && $result === false);
        self::write($action, $supplierCode, $tenantId, $ref, $externalId, $ok, $t0, $startedAt, $ok ? null : 'Supplier refused the cancellation.');

        return $result;
    }

    protected static function write(string $action, string $supplierCode, ?int $tenantId, ?string $ref, ?string $externalId, bool $ok, int $t0, $startedAt, ?string $error): void
    {
        try {
            SupplierCallLog::query()->create([
                'tenant_id' => $tenantId,
                'supplier_code' => strtoupper($supplierCode),
                'action' => $action,
                'supplier_booking_ref' => $ref !== null ? mb_substr($ref, 0, 120) : null,
                'external_id' => $externalId !== null ? mb_substr($externalId, 0, 191) : null,
                'success' => $ok,
                'duration_ms' => (int) max(0, round((hrtime(true) - $t0) / 1e6)),
                'error_message' => $error !== null ? mb_substr($error, 0, 500) : null,
                'started_at' => $startedAt,
            ]);
        } catch (Throwable $e) {
            Log::warning("Supplier call log ({$supplierCode} {$action}) not written: ".$e->getMessage());
        }
    }
}

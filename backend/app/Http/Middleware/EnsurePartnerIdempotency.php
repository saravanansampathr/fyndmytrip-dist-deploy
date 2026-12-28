<?php

namespace App\Http\Middleware;

use App\Domains\Auth\Models\PartnerIdempotencyKey;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Safe retries for the partner API's hold, confirm and cancel calls.
 *
 * A partner sends an `Idempotency-Key` header (any unique string up to 255
 * characters, such as a UUID) with the request. The first answer is kept
 * for config('partner_api.idempotency_hours'). If the partner's connection
 * drops and it sends the same request again with the same key, it gets that
 * first answer back (header `Idempotent-Replayed: true`) and nothing is
 * booked, paid or cancelled a second time.
 *
 *  - Same key, different request body or address: 422.
 *  - Same key while the first request is still running: 409, try again shortly.
 *  - Server errors (5xx) and answers that can change on a retry (short
 *    wallet 402, busy 409/423, rate limit 429) are not kept, so a retry
 *    after them runs again.
 *  - No header: the call runs as before (partners are told to always send one).
 *
 * Runs after AuthenticatePartnerApi, which sets the partner credential.
 */
class EnsurePartnerIdempotency
{
    public const HEADER = 'Idempotency-Key';

    /**
     * Answers that may change on a retry, so they are not kept: short wallet
     * (402, the partner may top up), timeouts, "busy" locks and rate limits.
     */
    public const NOT_KEPT = [402, 408, 409, 423, 425, 429];

    /** A claim with no answer after this long is from a request that died; it is dropped. */
    public const ABANDONED_AFTER_MINUTES = 5;

    public function handle(Request $request, Closure $next): Response
    {
        $key = trim((string) $request->headers->get(self::HEADER, ''));
        $credential = $request->attributes->get('partner_credential');
        if ($key === '' || ! $credential) {
            return $next($request);
        }
        if (mb_strlen($key) > 255) {
            return response()->json(['message' => 'Idempotency-Key may be at most 255 characters.'], 422);
        }

        $hash = hash('sha256', $request->method().' '.$request->path()."\n".$request->getContent());

        $existing = $this->find($credential->id, $key);
        if ($existing && $existing->status_code === null && $existing->created_at < now()->subMinutes(self::ABANDONED_AFTER_MINUTES)) {
            $existing->delete();
            $existing = null;
        }
        if ($existing) {
            return $this->answerFor($existing, $hash);
        }

        try {
            $claim = PartnerIdempotencyKey::query()->create([
                'api_partner_credential_id' => $credential->id,
                'idempotency_key' => $key,
                'request_hash' => $hash,
            ]);
        } catch (QueryException) {
            // Another copy of this request claimed the key a moment ago.
            $existing = $this->find($credential->id, $key);

            return $existing ? $this->answerFor($existing, $hash) : $this->stillRunning();
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $claim->delete();
            throw $e;
        }

        $status = $response->getStatusCode();
        if ($status >= 500 || in_array($status, self::NOT_KEPT, true)) {
            $claim->delete();
        } else {
            $claim->update(['status_code' => $status, 'response_body' => (string) $response->getContent()]);
        }

        return $response;
    }

    protected function find(int $credentialId, string $key): ?PartnerIdempotencyKey
    {
        return PartnerIdempotencyKey::query()
            ->where('api_partner_credential_id', $credentialId)
            ->where('idempotency_key', $key)
            ->where('created_at', '>=', now()->subHours(max(1, (int) config('partner_api.idempotency_hours', 24))))
            ->first();
    }

    protected function answerFor(PartnerIdempotencyKey $row, string $hash): Response
    {
        if (! hash_equals($row->request_hash, $hash)) {
            return response()->json(['message' => 'This Idempotency-Key was already used for a different request. Use a new key for a new request.'], 422);
        }
        if ($row->status_code === null) {
            return $this->stillRunning();
        }


        return response((string) $row->response_body, $row->status_code)
            ->header('Content-Type', 'application/json')
            ->header('Idempotent-Replayed', 'true');
    }

    protected function stillRunning(): Response
    {
        return response()->json(['message' => 'The first request with this Idempotency-Key is still running. Try again in a few seconds.'], 409)
            ->header('Retry-After', '2');
    }

    /** Deletes keys older than the keep time; run daily from routes/console.php. */
    public static function prune(): int
    {
        return PartnerIdempotencyKey::query()
            ->where('created_at', '<', now()->subHours(max(1, (int) config('partner_api.idempotency_hours', 24))))
            ->delete();
    }
}

<?php

namespace App\Domains\Suppliers\Adapters\TripJack;

use App\Domains\Suppliers\Exceptions\SupplierException;
use App\Support\Security\SupplierEndpoint;
use Illuminate\Support\Facades\Http;

/**
 * HTTP access to TripJack's five APIs (flights, hotels, TripSafe insurance,
 * bus, cabs), as published at https://tripjack.com/page/api-doc.
 *
 * Every call sends the partner key in the `apikey` header. UAT ("test")
 * and production ("live") use different hosts and different keys; the
 * environment comes from the saved supplier credentials, then .env.
 *
 * Two response shapes exist and both are handled here:
 *   flights / hotels:      {"status": {"success": bool}, "errors": [{errCode, message}]}
 *   insurance / bus / cab: {"success": bool, "message": "...", "data": {...}}
 */
class TripJackClient
{
    public const CODE = 'TRIPJACK';

    /** Which API key a host uses: a service may have its own key. */
    private const KEY_FOR = [
        'flight' => 'api_key',
        'hotel_search' => 'hotel_api_key',
        'hotel_book' => 'hotel_api_key',
        'hotel_static' => 'hotel_api_key',
        'insurance' => 'insurance_api_key',
        'bus' => 'bus_api_key',
        'cab' => 'cab_api_key',
    ];

    public function __construct(private readonly array $credentials) {}

    public function credentials(): array
    {
        return $this->credentials;
    }

    public function credential(string $key, mixed $default = null): mixed
    {
        $value = $this->credentials[$key] ?? null;

        return ($value === null || $value === '') ? $default : $value;
    }

    public function environment(): string
    {
        $env = strtolower((string) $this->credential('environment', config('suppliers.tripjack.environment', 'test')));

        return in_array($env, ['live', 'prod', 'production'], true) ? 'live' : 'test';
    }

    public function host(string $service): string
    {
        if ($service === 'flight') {
            $override = $this->credential('base_url', config('suppliers.tripjack.base_url'));
            if ($override) {
                $override = rtrim((string) $override, '/');
                // A partner-typed address may only reach TripJack's own servers (SSRF guard).
                if ($problem = SupplierEndpoint::problem($override, self::CODE)) {
                    throw new SupplierException(self::CODE, 'TripJack API address refused: '.$problem);
                }

                return $override;
            }
        }

        $host = config('suppliers.tripjack.hosts.'.$this->environment().'.'.$service);
        if (! $host) {
            throw new SupplierException(self::CODE, "No TripJack host configured for {$service}.");
        }

        return rtrim((string) $host, '/');
    }

    public function apiKey(string $service): string
    {
        $own = self::KEY_FOR[$service] ?? 'api_key';
        $key = $this->credential($own) ?? $this->credential('api_key') ?? config('suppliers.tripjack.api_key');
        if (! $key) {
            throw new SupplierException(self::CODE, 'No TripJack API key saved yet. Add it in Suppliers once TripJack issues one.');
        }

        return (string) $key;
    }

    public function post(string $service, string $path, array $payload = [], int $timeout = 45): array
    {
        return $this->send('POST', $service, $path, $payload, $timeout);
    }

    public function get(string $service, string $path, array $query = [], int $timeout = 30): array
    {
        return $this->send('GET', $service, $path, $query, $timeout);
    }

    public function delete(string $service, string $path, int $timeout = 30): array
    {
        return $this->send('DELETE', $service, $path, [], $timeout);
    }

    protected function send(string $method, string $service, string $path, array $data, int $timeout): array
    {
        // TripJack: "Endpoints must not end with a trailing slash".
        $url = $this->host($service).'/'.trim($path, '/');
        $request = Http::timeout($timeout)
            ->withOptions(['allow_redirects' => false])
            ->withHeaders(['apikey' => $this->apiKey($service)])
            ->acceptJson();

        try {
            $response = match ($method) {
                'GET' => $request->get($url, $data),
                'DELETE' => $request->delete($url),
                default => $request->asJson()->post($url, $data === [] ? (object) [] : $data),
            };
        } catch (\Throwable $e) {
            throw new SupplierException(self::CODE, "TripJack {$method} {$path} failed: {$e->getMessage()}");
        }

        $json = $response->json();
        $json = is_array($json) ? $json : [];
        if ($response->failed()) {
            $detail = self::errorText($json) ?: mb_substr(strip_tags((string) $response->body()), 0, 300);

            throw new SupplierException(self::CODE, "TripJack {$path} answered HTTP {$response->status()}: {$detail}");
        }

        return $json;
    }

    /** True when either response shape says the call worked. */
    public static function ok(array $response): bool
    {
        if (array_key_exists('success', $response)) {
            return (bool) $response['success'];
        }
        if (isset($response['status']['success'])) {
            return (bool) $response['status']['success'];
        }

        return ! isset($response['errors']);
    }

    public static function errorText(array $response): string
    {
        $parts = [];
        foreach ((array) ($response['errors'] ?? []) as $error) {
            if (is_array($error)) {
                $parts[] = trim(($error['errCode'] ?? $error['code'] ?? '').' '.($error['message'] ?? '').' '.(is_string($error['details'] ?? null) ? $error['details'] : ''));
            }
        }
        if ($parts === [] && ! empty($response['message']) && ! self::ok($response)) {
            $parts[] = (string) $response['message'];
        }
        if ($parts === [] && ! empty($response['error'])) {
            $parts[] = is_string($response['error']) ? $response['error'] : json_encode($response['error']);
        }

        return mb_substr(implode('; ', array_filter($parts)), 0, 400);
    }

    /** Throws a SupplierException unless the response says success. */
    public static function expectOk(array $response, string $what, ?string $reason = null): array
    {
        if (! self::ok($response)) {
            throw new SupplierException(self::CODE, "TripJack {$what} failed: ".(self::errorText($response) ?: 'no reason given'), $reason);
        }

        return $response;
    }

    public static function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}

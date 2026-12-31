<?php

namespace App\Database;

use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * MySQL connector that waits and tries again when the database server is
 * full ("Too many connections", error 1040, or the per-user limit, 1203).
 *
 * Why (30 Dec 2026): the hosting MySQL server is shared by every site on the
 * account and other customers of the host. Its limit is 151 connections for
 * all of them together; it reached that limit thousands of times, and each
 * time a FyndMyTrip page or scheduled job that happened to connect in that
 * second failed. The busy moments last well under a second or two, so a short
 * wait and a second try lets the request go through instead of failing.
 *
 * Tries: config database.connections.mysql.connect_retries (DB_CONNECT_RETRIES, default 4) more times after the first, waiting
 * 0.25 s, 0.5 s, 1 s, 2 s (about 4 s in all at worst). Any other connection
 * error is thrown at once, as before. Registered in AppServiceProvider.
 */
class RetryingMySqlConnector extends MySqlConnector
{
    /** Server full, or this database user's own limit reached. */
    protected const BUSY_CODES = [1040, 1203];

    public function createConnection($dsn, array $config, array $options)
    {
        $retries = max(0, (int) ($config['connect_retries'] ?? 4));
        $waitMs = 250;

        for ($attempt = 0; ; $attempt++) {
            try {
                $pdo = parent::createConnection($dsn, $config, $options);
                if ($attempt > 0) {
                    $this->report('warning', "MySQL was full; connected after {$attempt} extra tries.", $attempt);
                }

                return $pdo;
            } catch (PDOException $e) {
                if (! self::isServerBusy($e) || $attempt >= $retries) {
                    if (self::isServerBusy($e)) {
                        $this->report('error', 'MySQL still full after '.($attempt + 1).' tries.', $attempt);
                    }
                    throw $e;
                }
                $this->pause($waitMs);
                $waitMs *= 2;
            }
        }
    }

    public static function isServerBusy(Throwable $e): bool
    {
        $text = $e->getMessage();
        foreach (self::BUSY_CODES as $code) {
            if ((int) ($e->errorInfo[1] ?? 0) === $code || str_contains($text, "[{$code}]")) {
                return true;
            }
        }

        return str_contains($text, 'Too many connections');
    }

    /** Separate so tests can skip the real wait. */
    protected function pause(int $milliseconds): void
    {
        usleep($milliseconds * 1000);
    }

    protected function report(string $level, string $message, int $attempt): void
    {
        try {
            Log::channel(config('logging.default'))->{$level}($message, ['extra_tries' => $attempt]);
        } catch (Throwable) {
            // Logging must never stop the connection itself.
        }
    }
}

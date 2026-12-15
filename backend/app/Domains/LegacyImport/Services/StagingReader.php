<?php

namespace App\Domains\LegacyImport\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;

/**
 * Reads the staging CSV files that the old portal's exports are turned into
 * (see docs/migration/OLD_PORTAL_IMPORT.md for every file and column).
 *
 * Card data never gets past this class:
 *  - any column whose name looks like a card number, CVV/CVC, card expiry or
 *    PIN is dropped whole (and counted in the report);
 *  - any other value holding a 13-19 digit number that starts like a card
 *    (3-6) and passes the Luhn check is masked to its last 4 digits.
 * Columns that legitimately hold long numbers (ticket numbers, PNRs,
 * gateway ids) are not masked, since an airline ticket number can pass Luhn.
 */
class StagingReader
{
    /** Column names that are dropped on sight. */
    public const SENSITIVE_COLUMN = '/(^|_)(card_?(no|num|number)|cc_?(no|num|number)|pan_?number_card|cvv|cvc|cvv2|card_?expiry|expiry_?(month|year|date)?_?card|card_?exp|exp_?(month|year)|pin|otp|password)($|_)/';

    /** Long-number columns that are never masked. */
    public const UNMASKED_COLUMNS = ['ticket_number', 'ticket_numbers', 'supplier_ref', 'pnr', 'gateway_txn_id', 'legacy_id', 'booking_legacy_id', 'owner_legacy_id', 'agent_legacy_id', 'customer_legacy_id', 'parent_legacy_id', 'booked_by_legacy_id', 'site_legacy_id', 'booking_code', 'invoice_number', 'phone', 'contact_phone', 'password_hash'];

    public array $stats = ['dropped_columns' => [], 'masked_values' => 0];

    public function __construct(protected string $dir) {}

    public function has(string $name): bool
    {
        return is_readable($this->path($name));
    }

    public function path(string $name): string
    {
        return rtrim($this->dir, '/').'/'.$name.'.csv';
    }

    /**
     * @return array<int, array<string, string>> rows keyed by normalised
     *                                           header, with "_line" = the
     *                                           line number in the file
     */
    public function rows(string $name): array
    {
        if (! $this->has($name)) {
            return [];
        }
        $fh = fopen($this->path($name), 'r');
        $head = fgetcsv($fh, 0, ',', '"', '\\');
        if (! $head) {
            fclose($fh);

            return [];
        }
        $head = array_map(fn ($h) => self::normaliseHeader((string) $h), $head);
        $keep = [];
        foreach ($head as $i => $h) {
            if ($h === '' || $h === 'password_hash') {
                $keep[$i] = $h;

                continue;
            }
            if (preg_match(self::SENSITIVE_COLUMN, $h)) {
                $this->stats['dropped_columns'][$name.'.'.$h] = true;

                continue;
            }
            $keep[$i] = $h;
        }

        $out = [];
        $line = 1;
        while (($row = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
            $line++;
            if ($row === [null] || count(array_filter($row, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $r = ['_line' => (string) $line];
            foreach ($keep as $i => $h) {
                if ($h === '') {
                    continue;
                }
                $v = trim((string) ($row[$i] ?? ''));
                if ($v !== '' && ! in_array($h, self::UNMASKED_COLUMNS, true)) {
                    $v = $this->maskCards($v);
                }
                $r[$h] = $v;
            }
            $out[] = $r;
        }
        fclose($fh);

        return $out;
    }

    public static function normaliseHeader(string $h): string
    {
        $h = preg_replace('/^\xEF\xBB\xBF/', '', $h);
        $h = strtolower(trim($h));

        return trim(preg_replace('/[^a-z0-9]+/', '_', $h), '_');
    }

    public function maskCards(string $v): string
    {
        return preg_replace_callback('/(?<![0-9])[3-6](?:[ -]?[0-9]){12,18}(?![0-9])/', function ($m) {
            $digits = preg_replace('/\D/', '', $m[0]);
            if (strlen($digits) < 13 || strlen($digits) > 19 || ! self::luhn($digits)) {
                return $m[0];
            }
            $this->stats['masked_values']++;

            return 'XXXX'.substr($digits, -4);
        }, $v);
    }

    public static function luhn(string $digits): bool
    {
        $sum = 0;
        $alt = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $n = (int) $digits[$i];
            if ($alt) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $alt = ! $alt;
        }

        return $sum % 10 === 0;
    }

    /** "1,23,456.50", "₹ 500", "INR 99" -> "123456.50"; null for empty; throws on anything else. */
    public static function money(?string $v, bool $allowNegative = false): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        $clean = preg_replace('/^(INR|Rs\.?|₹)\s*/iu', '', $v);
        $clean = str_replace([',', ' ', '₹'], '', $clean);
        if (preg_match('/^\((\d+(\.\d+)?)\)$/', $clean, $m)) {
            $clean = '-'.$m[1];
        }
        if (! preg_match('/^-?\d+(\.\d{1,2})?$/', $clean)) {
            throw new \InvalidArgumentException("not a money amount: \"{$v}\" (2 decimals at most)");
        }
        $d = BigDecimal::of($clean)->toScale(2, RoundingMode::UNNECESSARY);
        if (! $allowNegative && $d->isNegative()) {
            throw new \InvalidArgumentException("negative amount not allowed here: \"{$v}\"");
        }

        return (string) $d;
    }

    /** Old portal dates are Indian style (day first). Times are IST, the app's own time zone. */
    public static function date(?string $v): ?Carbon
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        $formats = ['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d\TH:i:s', 'Y-m-d\TH:i:sP', 'Y-m-d', 'd/m/Y H:i:s', 'd/m/Y H:i', 'd/m/Y h:i A', 'd/m/Y',
            'd-m-Y H:i:s', 'd-m-Y H:i', 'd-m-Y h:i A', 'd-m-Y', 'd-M-Y H:i', 'd-M-Y', 'd M Y H:i', 'd M Y', 'd M Y h:i A', 'd.m.Y'];
        foreach ($formats as $f) {
            $c = \DateTime::createFromFormat('!'.$f, $v, new \DateTimeZone(config('app.timezone')));
            $errors = \DateTime::getLastErrors();
            if ($c !== false && (! $errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return Carbon::instance($c);
            }
        }
        throw new \InvalidArgumentException("not a date: \"{$v}\"");
    }
}

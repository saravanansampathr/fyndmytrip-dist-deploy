<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\WhatsApp\Models\WhatsAppConversation;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Adds many WhatsApp contacts at once from a CSV file (Broadcasts tab).
 *
 * Columns, by header name in any order: name, phone, type (traveller or
 * agent), consent (yes or no) and consent_source (how they agreed, such as
 * "website sign-up form").
 *
 * A contact gets offers only when the file says consent = yes. Anyone who
 * sent STOP stays opted out whatever the file says, and nobody is messaged
 * by the import itself.
 */
class ContactImport
{
    public const MAX_ROWS = 5000;

    public function __construct(protected Conversations $conversations)
    {
    }

    /** @return array{rows: int, added: int, updated: int, opted_in: int, kept_opted_out: int, bad_numbers: int, bad_rows: array<int, int>} */
    public function import(UploadedFile $file, NotificationGatewayConfig $gateway, ?int $tenantId, string $defaultCountryCode = '91'): array
    {
        $fh = fopen($file->getRealPath(), 'r');
        if (! $fh) {
            throw new RuntimeException('The file could not be read.');
        }
        $header = fgetcsv($fh);
        if (! $header) {
            throw new RuntimeException('The file is empty.');
        }
        $cols = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header);
        $at = fn (string $name) => array_search($name, $cols, true);
        if ($at('phone') === false) {
            throw new RuntimeException('The first row must name the columns, with at least "phone" (and name, type, consent, consent_source).');
        }

        $out = ['rows' => 0, 'added' => 0, 'updated' => 0, 'opted_in' => 0, 'kept_opted_out' => 0, 'bad_numbers' => 0, 'bad_rows' => []];
        $line = 1;
        while (($row = fgetcsv($fh)) !== false) {
            $line++;
            if ($row === [null] || ! array_filter($row, fn ($v) => trim((string) $v) !== '')) {
                continue; // blank line
            }
            if (++$out['rows'] > self::MAX_ROWS) {
                fclose($fh);
                throw new RuntimeException('Please split the file: at most '.self::MAX_ROWS.' contacts at a time.');
            }
            $cell = fn (string $name) => $at($name) === false ? '' : trim((string) ($row[$at($name)] ?? ''));

            $waId = $this->number($cell('phone'), $defaultCountryCode);
            if (! $waId) {
                $out['bad_numbers']++;
                if (count($out['bad_rows']) < 20) {
                    $out['bad_rows'][] = $line;
                }

                continue;
            }

            $existed = WhatsAppConversation::query()->where('tenant_id', $tenantId)->where('wa_id', $waId)->exists();
            $conv = $this->conversations->conversation($gateway, $waId, $tenantId);
            $existed ? $out['updated']++ : $out['added']++;

            $name = mb_substr(strip_tags(preg_replace('/\s+/u', ' ', $cell('name'))), 0, 80);
            if ($name !== '' && ! $conv->profile_name) {
                $conv->profile_name = $name;
            }
            $type = strtolower($cell('type'));
            if (in_array($type, ['agent', 'partner', 'b2b'], true)) {
                $conv->contact_type = WhatsAppConversation::CONTACT_AGENT;
            } elseif (in_array($type, ['traveller', 'traveler', 'customer', 'pax', 'b2c'], true) && ! $conv->contact_type) {
                $conv->contact_type = WhatsAppConversation::CONTACT_CUSTOMER;
            }

            if (in_array(strtolower($cell('consent')), ['yes', 'y', '1', 'true', 'agreed'], true)) {
                if ($conv->opted_out_at !== null) {
                    $out['kept_opted_out']++; // they sent STOP: only they can undo it, with START
                } else {
                    if ($conv->marketing_opt_in_at === null) {
                        $conv->marketing_opt_in_at = now();
                        $conv->marketing_opt_in_source = mb_substr('Import: '.(strip_tags($cell('consent_source')) ?: 'consent given'), 0, 120);
                    }
                    $out['opted_in']++;
                }
            }
            $conv->save();
        }
        fclose($fh);

        return $out;
    }

    /** A WhatsApp number in international form (digits only), or null if it can't be one. */
    public function number(string $raw, string $defaultCountryCode = '91'): ?string
    {
        $digits = preg_replace('/\D/', '', $raw);
        if (str_starts_with(trim($raw), '00')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1); // 09840594820
        }
        if (strlen($digits) === 10 && ! str_starts_with(trim($raw), '+')) {
            $digits = $defaultCountryCode.$digits;
        }

        return preg_match('/^[1-9]\d{9,14}$/', $digits) ? $digits : null;
    }
}

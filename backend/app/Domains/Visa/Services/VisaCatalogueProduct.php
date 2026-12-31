<?php

namespace App\Domains\Visa\Services;

/**
 * Turns one country of the visa catalogue (resources/visa/checklists.json) into the
 * fields of a CRM visa, so a country with a confirmed embassy fee can be applied for
 * like the hand-made ones: visa type, entry, stay, validity, processing time and the
 * document checklist.
 *
 * The catalogue often lists several visas for a country while the embassy fee we hold
 * is for its plain tourist visa, so pick() takes the tourist, single-entry one.
 */
class VisaCatalogueProduct
{
    protected ?array $catalogue = null;

    public const INCLUDED = ['Application review by a visa expert', 'Embassy / e-visa portal submission', 'Status updates by email and WhatsApp'];

    public const EXCLUDED = ['Visa centre, biometrics or appointment charges, if any', 'Travel insurance, if the embassy asks for it', 'Courier charges'];

    /** The catalogue entry for a country, or null. */
    public function country(string $countryCode): ?array
    {
        $this->catalogue ??= json_decode((string) @file_get_contents(resource_path('visa/checklists.json')), true) ?: [];

        return $this->catalogue[strtoupper($countryCode)] ?? null;
    }

    /**
     * The visa the embassy fee is for: the plain single-entry one, tourist first, never an urgent,
     * express, transit or business one. When the country lists only multi-entry visas the fee may
     * not fit them, so there is no pick, unless that is the only visa it has.
     */
    public function pick(array $types): ?array
    {
        if (count($types) === 1) {
            return $types[0];
        }
        $plain = array_values(array_filter($types, fn ($t) => ! preg_match('/urgent|express|transit|business/i', $t['name'] ?? '')
            && stripos($t['entry'] ?? '', 'single') !== false));
        foreach ($plain as $t) {
            if (stripos($t['name'] ?? '', 'tourist') !== false) {
                return $t;
            }
        }

        return $plain[0] ?? null;
    }

    /** VisaProduct fields for the country, without prices; null when the catalogue has no visa for it. */
    public function attributes(string $countryCode): ?array
    {
        $country = $this->country($countryCode);
        $type = $country ? $this->pick($country['types'] ?? []) : null;
        if (! $type) {
            return null;
        }

        $docs = [];
        foreach ($country['docs'] ?? [] as $group) {
            foreach ($group['items'] ?? [] as $item) {
                $line = trim($item['name'] ?? '');
                if ($line === '') {
                    continue;
                }
                $note = trim($item['note'] ?? '');
                $docs[] = $line.(! empty($item['optional']) ? ' (if applicable)' : '').($note !== '' && strcasecmp($note, $line) !== 0 ? ': '.$note : '');
            }
        }

        $processing = trim(rtrim($type['processing'] ?? '', '.'));

        return [
            'destination_country' => strtoupper($countryCode),
            'destination_country_name' => $country['name'],
            'visa_type' => mb_substr(trim($type['name']), 0, 150),
            'entry_type' => stripos($type['entry'] ?? '', 'single') !== false ? 'single'
                : (preg_match('/multi|double/i', $type['entry'] ?? '') ? 'multiple' : null),
            'stay_days' => self::days($type['stay'] ?? null),
            'validity_days' => self::days($type['validity'] ?? null),
            'processing_time_label' => $processing === '' || preg_match('/depend/i', $processing) ? null : mb_substr('in '.$processing, 0, 100),
            'documents_required' => $docs,
            'included_services' => self::INCLUDED,
            'excluded_services' => self::EXCLUDED,
            'notes' => implode("\n", array_slice($country['notes'] ?? [], 0, 3)) ?: null,
        ];
    }

    /** "30 days", "06 month", "Up to 6 months", "1 Year", "10 year" in days; null for "As per embassy" or a range we can't read. */
    public static function days(?string $text): ?int
    {
        if (! $text || ! preg_match('/(\d+)\s*(?:-\s*\d+\s*)?(day|week|month|year|hour)/i', $text, $m)) {
            return null;
        }
        $n = (int) $m[1];
        $days = match (strtolower($m[2])) {
            'hour' => (int) ceil($n / 24),
            'week' => $n * 7,
            'month' => $n * 30,
            'year' => $n * 365,
            default => $n,
        };

        return $days > 0 && $days <= 65535 ? $days : null;
    }
}

<?php

namespace App\Domains\Travellers\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Travellers\Models\PassportScan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Stores uploaded passports (encrypted, private disk), checks what was read
 * from them, links them to bookings and deletes them on schedule.
 */
class PassportScanService
{
    public const FIELDS = ['first_name', 'last_name', 'passport_number', 'dob', 'gender', 'passport_issue_date', 'passport_expiry_date', 'issuing_country', 'nationality'];

    public function __construct(private MrzParser $parser) {}

    /**
     * @param  string|null  $ocrText  what the device read (MRZ lines + page text)
     * @return array{0: PassportScan, 1: ?string} the scan and, for guests, its one-time access token
     */
    public function store(UploadedFile $file, ?User $user, ?int $tenantId, ?string $module, ?string $ocrText, ?string $travelDate = null): array
    {
        $bytes = (string) file_get_contents($file->getRealPath());
        $mime = $this->sniffMime($bytes);
        $uuid = (string) Str::uuid();
        $path = trim(config('passport.folder'), '/').'/'.now()->format('Y/m').'/'.$uuid.'.bin';
        Storage::disk(config('passport.disk'))->put($path, Crypt::encryptString(base64_encode($bytes)));

        $source = 'device';
        $ocrText = $ocrText !== null ? mb_substr($ocrText, 0, 12000) : null;
        if (! $this->parser->parseText((string) $ocrText) && ($server = $this->serverOcr($bytes, $mime)) !== null) {
            [$ocrText, $source] = [$server, 'server'];
        }
        $result = $this->analyse((string) $ocrText, $travelDate);

        $token = $user ? null : Str::random(40);
        $scan = PassportScan::create([
            'uuid' => $uuid,
            'tenant_id' => $tenantId ?? $user?->tenant_id,
            'user_id' => $user?->id,
            'token_hash' => $token ? hash('sha256', $token) : null,
            'module' => $module,
            'file_path' => $path,
            'mime' => $mime,
            'size' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'status' => $result['status'],
            'source' => $source,
            'extracted' => ['fields' => $result['fields'], 'mrz' => $result['mrz'], 'warnings' => $result['warnings'], 'uncertain' => $result['uncertain'] ?? []],
            'checks' => $result['checks'],
            'delete_after' => now()->addHours(max(1, (int) config('passport.unlinked_hours'))),
        ]);

        return [$scan, $token];
    }

    /** Parses OCR text into fields, checks and plain-English warnings. */
    public function analyse(string $text, ?string $travelDate = null): array
    {
        $parsed = $this->parser->parseText($text);
        if (! $parsed) {
            return ['status' => PassportScan::STATUS_UNREADABLE, 'fields' => (object) [], 'mrz' => null, 'checks' => [], 'warnings' => [
                'We could not find the two-line code at the bottom of the photo page. Please type the details in, or try a clearer photo or PDF.',
            ]];
        }

        $fields = $parsed['fields'];
        $fields['passport_issue_date'] = $this->parser->findIssueDate($text, $fields['dob'], $fields['passport_expiry_date']);
        $checks = $parsed['checks'];
        $warnings = [];
        $labels = ['passport_number' => 'passport number', 'dob' => 'date of birth', 'expiry' => 'expiry date', 'personal_number' => 'personal number', 'composite' => 'overall code', 'issuing_country' => 'issuing country', 'nationality' => 'nationality'];
        foreach ($labels as $key => $label) {
            if (isset($checks[$key]) && ! $checks[$key]) {
                $warnings[] = "The {$label} did not pass the passport's own check. Please compare it with your passport.";
            }
        }
        if ($parsed['uncertain'] ?? []) {
            $warnings[] = 'Part of the passport number was hard to read. Please compare it carefully with your passport.';
        }
        if ($parsed['name_truncated']) {
            $warnings[] = 'Your name is longer than the code strip allows, so it may be cut short. Please type your full name as printed on the passport.';
        }
        if (! $fields['passport_issue_date']) {
            $warnings[] = 'The date of issue is not in the code strip. Please type it from your passport.';
        } else {
            $warnings[] = 'The date of issue was read from the page text. Please check it.';
        }
        if ($exp = $fields['passport_expiry_date']) {
            $expiry = CarbonImmutable::parse($exp);
            $from = $travelDate ? CarbonImmutable::parse($travelDate) : CarbonImmutable::today();
            if ($expiry->lt(CarbonImmutable::today())) {
                $warnings[] = 'This passport has expired.';
            } elseif ($expiry->lt($from->addMonths(6))) {
                $warnings[] = 'This passport expires within 6 months of your travel date. Most countries and airlines need 6 months validity.';
            }
        }

        return [
            'status' => $parsed['verified'] ? PassportScan::STATUS_VERIFIED : PassportScan::STATUS_REVIEW,
            'fields' => $fields,
            'mrz' => $parsed['mrz'],
            'uncertain' => $parsed['uncertain'] ?? [],
            'checks' => $checks,
            'warnings' => $warnings,
        ];
    }

    /** Records what the traveller checked (and which fields they corrected). */
    public function confirm(PassportScan $scan, array $confirmed): PassportScan
    {
        $extracted = $scan->extracted['fields'] ?? [];
        $clean = [];
        $edited = [];
        foreach (self::FIELDS as $key) {
            if (! array_key_exists($key, $confirmed)) {
                continue;
            }
            $value = $confirmed[$key] === null ? null : trim((string) $confirmed[$key]);
            $value = $value === '' ? null : $value;
            if (in_array($key, ['passport_number', 'issuing_country', 'nationality'], true) && $value) {
                $value = strtoupper(preg_replace('/\s+/', '', $value));
            }
            $clean[$key] = $value;
            $before = $extracted[$key] ?? null;
            if ($before !== null && strcasecmp((string) $before, (string) $value) !== 0) {
                $edited[] = $key;
            }
        }
        $scan->forceFill(['confirmed' => $clean, 'edited_fields' => $edited, 'confirmed_at' => now()])->save();

        return $scan;
    }

    /**
     * Links the scans named in a booking's traveller list to that booking
     * and moves their deletion date to after the trip. Only scans this
     * booker uploaded (or a guest's, still unclaimed) can be claimed.
     *
     * @param  array<int, array>  $travellers
     */
    public function attachToBooking(Booking $booking, array $travellers, ?User $user): void
    {
        $ids = collect($travellers)->pluck('passport_scan_id')->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return;
        }
        $end = $booking->travel_date_end ?? $booking->travel_date_start;
        $deleteAfter = ($end ? CarbonImmutable::parse($end) : CarbonImmutable::now())->addDays(max(1, (int) config('passport.days_after_travel')));

        PassportScan::query()->whereIn('uuid', $ids)->whereNull('booking_id')
            ->where(fn ($q) => $q->whereNull('user_id')->when($user, fn ($q) => $q->orWhere('user_id', $user->id)))
            ->get()
            ->each(fn (PassportScan $scan) => $scan->forceFill([
                'booking_id' => $booking->id,
                'module' => $scan->module ?: $booking->module,
                'user_id' => $scan->user_id ?? $user?->id,
                'tenant_id' => $scan->tenant_id ?? $booking->tenant_id,
                'delete_after' => $deleteAfter,
            ])->save());
    }

    /** Validation rules every booking form adds for its travellers. */
    public static function travellerRules(string $prefix): array
    {
        return [
            "{$prefix}.passport_scan_id" => ['nullable', 'uuid'],
        ];
    }

    public function fileContents(PassportScan $scan): ?string
    {
        $disk = Storage::disk(config('passport.disk'));
        if (! $scan->file_path || ! $disk->exists($scan->file_path)) {
            return null;
        }

        return base64_decode(Crypt::decryptString($disk->get($scan->file_path)));
    }

    public function delete(PassportScan $scan): void
    {
        if ($scan->file_path) {
            Storage::disk(config('passport.disk'))->delete($scan->file_path);
        }
        $scan->delete();
    }

    /** Deletes every scan past its delete_after date. Returns how many. */
    public function purge(): int
    {
        $count = 0;
        PassportScan::query()->where('delete_after', '<=', now())->orderBy('id')->chunkById(200, function ($scans) use (&$count) {
            foreach ($scans as $scan) {
                $this->delete($scan);
                $count++;
            }
        });

        return $count;
    }

    public function canView(PassportScan $scan, ?User $user, ?string $token): bool
    {
        if ($token && $scan->token_hash && hash_equals($scan->token_hash, hash('sha256', $token))) {
            return true;
        }
        if (! $user) {
            return false;
        }
        if ($scan->user_id && (int) $scan->user_id === (int) $user->id) {
            return true;
        }
        if ($user->isPlatformStaff()) {
            return true;
        }

        // A white-label partner's admins and staff see their own customers' scans.
        return in_array($user->role, [User::ROLE_PARTNER_ADMIN, User::ROLE_STAFF_USER], true)
            && $scan->tenant_id && (int) $scan->tenant_id === (int) $user->tenant_id;
    }

    public static function isStaff(User $user): bool
    {
        return $user->isPlatformStaff() || in_array($user->role, [User::ROLE_PARTNER_ADMIN, User::ROLE_STAFF_USER], true);
    }

    /** Checks the file really is an image or PDF by its first bytes. */
    public function sniffMime(string $bytes): string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($bytes, '%PDF-') => 'application/pdf',
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            substr($bytes, 4, 8) === 'ftypheic' || substr($bytes, 4, 8) === 'ftypmif1' || substr($bytes, 4, 8) === 'ftypheix' => 'image/heic',
            default => 'application/octet-stream',
        };
    }

    /** Optional server-side read with a local tesseract binary. */
    private function serverOcr(string $bytes, string $mime): ?string
    {
        $bin = (string) config('passport.server_ocr_binary');
        if ($bin === '' || ! str_starts_with($mime, 'image/') || ! is_executable($bin)) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'pp');
        file_put_contents($tmp, $bytes);
        try {
            $process = new Process([$bin, $tmp, 'stdout', '--psm', '6']);
            $process->setTimeout(30);
            $process->run();

            return $process->isSuccessful() ? $process->getOutput() : null;
        } catch (\Throwable) {
            return null;
        } finally {
            @unlink($tmp);
        }
    }
}

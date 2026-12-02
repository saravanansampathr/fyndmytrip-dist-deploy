<?php

namespace App\Console\Commands;

use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Brings customers over from the old FyndMyTrip app (the white-label vendor's
 * system) so they can sign in to the new app with the same email.
 *
 * CSV with a header row. Columns (any order, extra columns ignored):
 *   email (required), name, phone, password_hash (optional)
 *
 * password_hash: only a bcrypt hash ($2y$ / $2a$ / $2b$) is kept, and then the
 * customer's old password keeps working. Anything else (or none) gives the
 * account an unusable random password: the customer taps "Forgot password?"
 * in the app or website to set one. No email is sent by this command.
 *
 * An email that already has an account on that site is skipped, never
 * changed. Run with --dry-run first.
 */
class ImportCustomers extends Command
{
    protected $signature = 'customers:import
        {file : CSV file (header: email,name,phone[,password_hash])}
        {--tenant= : Tenant id to import into (default: the FyndMyTrip master site)}
        {--dry-run : Only report what would happen}';

    protected $description = 'Import customer accounts from the old app (CSV)';

    public function handle(): int
    {
        $file = (string) $this->argument('file');
        if (! is_readable($file)) {
            $this->error("Cannot read {$file}");

            return self::FAILURE;
        }

        $tenant = $this->option('tenant')
            ? Tenant::query()->find($this->option('tenant'))
            : Tenant::query()->where('type', Tenant::TYPE_MASTER)->first();
        if (! $tenant) {
            $this->error('Tenant not found.');

            return self::FAILURE;
        }

        $fh = fopen($file, 'r');
        $head = fgetcsv($fh, 0, ',', '"', '\\');
        if (! $head) {
            $this->error('The file is empty.');

            return self::FAILURE;
        }
        // Strip a UTF-8 BOM (Excel) and normalise header names.
        $head = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $head);
        if (! in_array('email', $head, true)) {
            $this->error('The header row needs an "email" column.');
            fclose($fh);

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $n = ['created' => 0, 'with_password' => 0, 'exists' => 0, 'invalid' => 0, 'phone_dropped' => 0];
        $seen = [];
        $line = 1;

        while (($row = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
            $line++;
            if ($row === [null] || count(array_filter($row, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $r = [];
            foreach ($head as $i => $key) {
                $r[$key] = trim((string) ($row[$i] ?? ''));
            }

            $email = strtolower($r['email'] ?? '');
            if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191) {
                $n['invalid']++;
                $this->line("  line {$line}: skipped, not a valid email");

                continue;
            }
            if (isset($seen[$email]) || User::query()->where('tenant_id', $tenant->id)->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                $n['exists']++;

                continue;
            }
            $seen[$email] = true;

            $name = Str::limit($r['name'] ?? '', 191, '') ?: Str::before($email, '@');
            $phone = preg_replace('/[^0-9+]/', '', $r['phone'] ?? '') ?: null;
            // users has a unique (tenant_id, phone): keep the account, drop a clashing phone.
            if ($phone && (strlen($phone) > 20 || User::query()->where('tenant_id', $tenant->id)->where('phone', $phone)->exists() || isset($seen['phone:'.$phone]))) {
                $phone = null;
                $n['phone_dropped']++;
            }
            if ($phone) {
                $seen['phone:'.$phone] = true;
            }

            $hash = $this->bcrypt($r['password_hash'] ?? '');
            $n['created']++;
            if ($hash) {
                $n['with_password']++;
            }
            if ($dry) {
                continue;
            }

            DB::transaction(function () use ($tenant, $email, $name, $phone, $hash) {
                $user = User::create([
                    'tenant_id' => $tenant->id,
                    'name' => $name,
                    'email' => $email,
                    'phone' => $phone,
                    'password_hash' => $hash ?: Hash::make(Str::random(40)),
                    'role' => User::ROLE_CUSTOMER,
                    'status' => User::STATUS_ACTIVE,
                ]);
                Wallet::create([
                    'tenant_id' => $tenant->id,
                    'owner_type' => Wallet::OWNER_USER,
                    'owner_id' => $user->id,
                ]);
            });
        }
        fclose($fh);

        $verb = $dry ? 'Would create' : 'Created';
        $this->info("{$verb} {$n['created']} customers ({$n['with_password']} keep their old password; the rest use \"Forgot password?\").");
        $this->info("Skipped: {$n['exists']} already have an account, {$n['invalid']} without a valid email. Phone left empty for {$n['phone_dropped']} (already used or invalid).");

        return self::SUCCESS;
    }

    /** A bcrypt hash Laravel can check, or null. */
    protected function bcrypt(string $h): ?string
    {
        if (! preg_match('/^\$2[aby]\$\d\d\$[.\/A-Za-z0-9]{53}$/', $h)) {
            return null;
        }

        // $2a$ / $2b$ (Node, Python, older PHP) verify the same as $2y$.
        return '$2y$'.substr($h, 4);
    }
}

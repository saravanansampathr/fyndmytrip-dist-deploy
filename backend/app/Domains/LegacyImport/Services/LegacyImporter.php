<?php

namespace App\Domains\LegacyImport\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingStatusHistory;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Imports the old portal's agents, customers, bookings, payments and wallet
 * history from staging CSVs (docs/migration/OLD_PORTAL_IMPORT.md).
 *
 * Rules that keep money safe:
 *  - The whole run is ONE database transaction. If any wallet does not
 *    reconcile to the paisa, or any row is invalid, nothing is written.
 *    A dry run is the same run, rolled back at the end.
 *  - Wallet history goes straight into the append-only ledger with its old
 *    dates; every running balance is recomputed and checked against the old
 *    portal's "balance after" (when given) and the closing balance.
 *  - No emails, SMS or WhatsApp: nothing here goes through WalletService or
 *    BookingStatusService, which notify. Imported bookings carry
 *    imported_from so jobs and money actions leave them alone.
 *  - Re-running is safe (legacy_import_map): what is already imported is
 *    skipped, and only new wallet transactions/bookings are added, so the
 *    same command does the final sync at cut-over.
 */
class LegacyImporter
{
    public const ENTITY_TENANT = 'tenant';

    public const ENTITY_USER = 'user';

    public const ENTITY_BOOKING = 'booking';

    public const ENTITY_PAYMENT = 'payment';

    public const ENTITY_LEDGER = 'ledger';

    public const ENTITY_WALLET = 'wallet';

    public const ENTITY_ACTIVITY = 'activity';

    public const STATUS_MAP = [
        'confirmed' => Booking::STATUS_CONFIRMED, 'booked' => Booking::STATUS_CONFIRMED, 'success' => Booking::STATUS_CONFIRMED, 'successful' => Booking::STATUS_CONFIRMED,
        'ticketed' => Booking::STATUS_TICKETED, 'issued' => Booking::STATUS_TICKETED, 'completed' => Booking::STATUS_TICKETED,
        'cancelled' => Booking::STATUS_CANCELLED, 'canceled' => Booking::STATUS_CANCELLED,
        'refunded' => Booking::STATUS_REFUNDED,
        'failed' => Booking::STATUS_FAILED, 'rejected' => Booking::STATUS_FAILED,
        // An unpaid hold on the old portal cannot be paid here (no supplier hold behind it).
        'held' => Booking::STATUS_CANCELLED, 'hold' => Booking::STATUS_CANCELLED, 'pending' => Booking::STATUS_CANCELLED, 'blocked' => Booking::STATUS_CANCELLED,
    ];

    public const LEDGER_TYPES = [
        'topup' => WalletLedgerEntry::REF_TOPUP, 'deposit' => WalletLedgerEntry::REF_TOPUP, 'recharge' => WalletLedgerEntry::REF_TOPUP, 'credit' => WalletLedgerEntry::REF_TOPUP,
        'booking' => WalletLedgerEntry::REF_BOOKING_PAYMENT, 'booking_payment' => WalletLedgerEntry::REF_BOOKING_PAYMENT, 'ticket' => WalletLedgerEntry::REF_BOOKING_PAYMENT,
        'refund' => WalletLedgerEntry::REF_REFUND, 'cancellation' => WalletLedgerEntry::REF_REFUND,
        'cashback' => WalletLedgerEntry::REF_CASHBACK,
        'commission' => WalletLedgerEntry::REF_COMMISSION_PAYOUT, 'commission_payout' => WalletLedgerEntry::REF_COMMISSION_PAYOUT,
        'offline_payment' => WalletLedgerEntry::REF_OFFLINE_PAYMENT, 'bank' => WalletLedgerEntry::REF_OFFLINE_PAYMENT, 'cash' => WalletLedgerEntry::REF_OFFLINE_PAYMENT,
        'adjustment' => WalletLedgerEntry::REF_ADJUSTMENT,
    ];

    protected StagingReader $reader;

    protected Tenant $master;

    protected int $batchId = 0;

    /** @var array<string, int> "entity|legacy_id" => new id, filled as we go */
    protected array $map = [];

    public array $report = [
        'counts' => [],
        'errors' => [],
        'warnings' => [],
        'wallets' => [],
    ];

    public function __construct(
        protected string $dir,
        protected string $source = 'multiicon',
        protected bool $dryRun = true,
        protected array $options = [],
    ) {
        $this->reader = new StagingReader($dir);
    }

    /** Runs everything in one transaction. Returns the report; ok=false means nothing was written. */
    public function run(): array
    {
        $master = Tenant::query()->where('type', Tenant::TYPE_MASTER)->first();
        if (! $master) {
            return $this->fail('No FyndMyTrip master account found.');
        }
        $this->master = $master;

        $batch = DB::table('legacy_import_batches')->insertGetId([
            'source' => $this->source, 'label' => $this->options['label'] ?? null, 'status' => 'running',
            'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->batchId = $batch;
        $this->loadMap();

        DB::beginTransaction();
        try {
            $this->agents();
            $this->agentUsers();
            $this->customers();
            $this->bookings();
            $this->payments();
            $this->wallets();
            $this->activity();
        } catch (\Throwable $e) {
            $this->report['errors'][] = 'Stopped: '.$e->getMessage();
        }

        $this->report['card_data'] = [
            'dropped_columns' => array_keys($this->reader->stats['dropped_columns']),
            'masked_values' => $this->reader->stats['masked_values'],
        ];
        $ok = empty($this->report['errors']);
        $this->report['ok'] = $ok;
        $this->report['dry_run'] = $this->dryRun;
        $this->report['batch_id'] = $batch;

        if ($ok && ! $this->dryRun) {
            DB::commit();
            DB::table('legacy_import_batches')->where('id', $batch)->update(['status' => 'done', 'summary' => json_encode($this->summary()), 'finished_at' => now(), 'updated_at' => now()]);
        } else {
            DB::rollBack();
            DB::table('legacy_import_batches')->where('id', $batch)->update([
                'status' => $this->dryRun ? 'dry_run' : 'failed', 'summary' => json_encode($this->summary()), 'finished_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $this->report;
    }

    protected function summary(): array
    {
        return ['counts' => $this->report['counts'], 'errors' => array_slice($this->report['errors'], 0, 50), 'wallets' => count($this->report['wallets'])];
    }

    protected function fail(string $msg): array
    {
        $this->report['errors'][] = $msg;
        $this->report['ok'] = false;

        return $this->report;
    }

    // ------------------------------------------------------------------ map

    protected function loadMap(): void
    {
        DB::table('legacy_import_map')->where('source', $this->source)->orderBy('id')
            ->each(function ($r) {
                $this->map[$r->entity.'|'.$r->legacy_id] = (int) $r->new_id;
            });
    }

    protected function mapped(string $entity, string $legacyId): ?int
    {
        return $this->map[$entity.'|'.$legacyId] ?? null;
    }

    protected function remember(string $entity, string $legacyId, int $newId, ?array $row = null, bool $createdNew = true): void
    {
        DB::table('legacy_import_map')->updateOrInsert(
            ['source' => $this->source, 'entity' => $entity, 'legacy_id' => $legacyId],
            ['batch_id' => $this->batchId, 'new_id' => $newId, 'checksum' => $row ? self::checksum($row) : null, 'created_new' => $createdNew, 'created_at' => now(), 'updated_at' => now()],
        );
        $this->map[$entity.'|'.$legacyId] = $newId;
    }

    protected function checksumOf(string $entity, string $legacyId): ?string
    {
        return DB::table('legacy_import_map')->where('source', $this->source)->where('entity', $entity)->where('legacy_id', $legacyId)->value('checksum');
    }

    public static function checksum(array $row): string
    {
        unset($row['_line']);
        ksort($row);

        return sha1(json_encode($row));
    }

    protected function count(string $key, int $n = 1): void
    {
        $this->report['counts'][$key] = ($this->report['counts'][$key] ?? 0) + $n;
    }

    protected function error(string $file, array $row, string $msg): void
    {
        $this->report['errors'][] = "{$file}.csv line ".($row['_line'] ?? '?').": {$msg}";
    }

    protected function warn(string $file, array $row, string $msg): void
    {
        $this->report['warnings'][] = "{$file}.csv line ".($row['_line'] ?? '?').": {$msg}";
    }

    // --------------------------------------------------------------- people

    protected function agents(): void
    {
        $rows = $this->reader->rows('agents');
        // Parents before their sub-agents, whatever order the export used.
        $pending = $rows;
        for ($pass = 0; $pass < 10 && $pending; $pass++) {
            $next = [];
            foreach ($pending as $r) {
                $parent = $r['parent_legacy_id'] ?? '';
                if ($parent !== '' && ! $this->mapped(self::ENTITY_TENANT, $parent) && $this->inFile($rows, $parent)) {
                    $next[] = $r;

                    continue;
                }
                $this->agent($r);
            }
            $pending = $next;
        }
        foreach ($pending as $r) {
            $this->error('agents', $r, 'parent agent chain could not be resolved');
        }
    }

    protected function inFile(array $rows, string $legacyId): bool
    {
        foreach ($rows as $r) {
            if (($r['legacy_id'] ?? '') === $legacyId) {
                return true;
            }
        }

        return false;
    }

    protected function agent(array $r): void
    {
        $id = $r['legacy_id'] ?? '';
        if ($id === '') {
            $this->error('agents', $r, 'legacy_id is empty');

            return;
        }
        if ($this->mapped(self::ENTITY_TENANT, $id)) {
            $this->count('agents_already_imported');

            return;
        }
        $name = $r['company_name'] ?? '';
        $email = strtolower($r['email'] ?? '');
        if ($name === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('agents', $r, 'company_name and a valid email are required');

            return;
        }
        $type = $r['type'] ?? '' ?: Tenant::TYPE_AGENT;
        if (! in_array($type, [Tenant::TYPE_AGENT, Tenant::TYPE_SUB_AGENT, Tenant::TYPE_WHITE_LABEL, Tenant::TYPE_API_PARTNER], true)) {
            $this->error('agents', $r, "unknown type \"{$type}\"");

            return;
        }
        $parent = $this->master;
        if (($r['parent_legacy_id'] ?? '') !== '') {
            $pid = $this->mapped(self::ENTITY_TENANT, $r['parent_legacy_id']);
            if (! $pid) {
                $this->error('agents', $r, "parent agent {$r['parent_legacy_id']} not found");

                return;
            }
            $parent = Tenant::query()->findOrFail($pid);
        } elseif ($type === Tenant::TYPE_SUB_AGENT) {
            $this->error('agents', $r, 'a sub_agent needs parent_legacy_id');

            return;
        }

        try {
            $created = $this->parseDate($r['created_at'] ?? '');
            $credit = StagingReader::money($r['credit_limit'] ?? '');
        } catch (\InvalidArgumentException $e) {
            $this->error('agents', $r, $e->getMessage());

            return;
        }
        $pan = strtoupper($r['pan'] ?? '');
        if ($pan !== '' && ! preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', $pan)) {
            $this->warn('agents', $r, "PAN \"{$pan}\" is not valid; left empty");
            $pan = '';
        }
        $gstin = strtoupper(preg_replace('/\s+/', '', $r['gstin'] ?? ''));
        if ($gstin !== '' && ! preg_match('/^[0-9]{2}[A-Z0-9]{13}$/', $gstin)) {
            $this->warn('agents', $r, "GSTIN \"{$gstin}\" is not valid; left empty");
            $gstin = '';
        }
        $status = $this->accountStatus($r['status'] ?? '');

        $tenant = app(TenantService::class)->createTenant(array_filter([
            'type' => $type,
            'name' => Str::limit($name, 191, ''),
            'legal_name' => ($r['legal_name'] ?? '') ?: null,
            'support_email' => $email,
            'support_phone' => $this->phone($r['phone'] ?? '', 30),
            'business_address' => ($r['address'] ?? '') ?: null,
            'business_registration_no' => $gstin ?: null,
            'pan' => $pan ?: null,
            'status' => $status === User::STATUS_ACTIVE ? Tenant::STATUS_ACTIVE : Tenant::STATUS_SUSPENDED,
            'config' => ['legacy' => ['source' => $this->source, 'id' => $id, 'code' => ($r['agent_code'] ?? '') ?: null]],
        ], fn ($v) => $v !== null), $parent);
        if ($created) {
            $tenant->forceFill(['created_at' => $created])->saveQuietly();
        }
        $this->remember(self::ENTITY_TENANT, $id, $tenant->id, $r);

        $admin = $this->createUser($tenant, User::assignableRolesFor($tenant->type)[0], [
            'name' => ($r['contact_name'] ?? '') ?: $name, 'email' => $email, 'phone' => $r['phone'] ?? '',
            'password_hash' => $r['password_hash'] ?? '', 'status' => $status, 'created_at' => $created,
        ]);
        $this->remember(self::ENTITY_USER, 'agent:'.$id, $admin->id, $r);

        $wallet = Wallet::withoutTenantScope()->firstOrCreate(['tenant_id' => $tenant->id, 'owner_type' => Wallet::OWNER_TENANT, 'owner_id' => $tenant->id]);
        if ($credit !== null) {
            $wallet->forceFill(['credit_limit' => $credit])->save();
        }
        $this->count('agents_created');
    }

    protected function agentUsers(): void
    {
        foreach ($this->reader->rows('agent_users') as $r) {
            $id = $r['legacy_id'] ?? '';
            if ($id === '' || $this->mapped(self::ENTITY_USER, 'agent_user:'.$id)) {
                $id === '' ? $this->error('agent_users', $r, 'legacy_id is empty') : $this->count('agent_users_already_imported');

                continue;
            }
            $tid = $this->mapped(self::ENTITY_TENANT, $r['agent_legacy_id'] ?? '');
            $email = strtolower($r['email'] ?? '');
            if (! $tid || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->error('agent_users', $r, 'needs a known agent_legacy_id and a valid email');

                continue;
            }
            $tenant = Tenant::query()->findOrFail($tid);
            $allowed = User::assignableRolesFor($tenant->type);
            $role = in_array($r['role'] ?? '', $allowed, true) ? $r['role'] : ($allowed[1] ?? $allowed[0]);
            $existing = User::query()->where('tenant_id', $tid)->whereRaw('LOWER(email) = ?', [$email])->first();
            if ($existing) {
                $this->remember(self::ENTITY_USER, 'agent_user:'.$id, $existing->id, $r, false);
                $this->count('agent_users_linked_existing');

                continue;
            }
            try {
                $created = $this->parseDate($r['created_at'] ?? '');
            } catch (\InvalidArgumentException $e) {
                $this->error('agent_users', $r, $e->getMessage());

                continue;
            }
            $u = $this->createUser($tenant, $role, [
                'name' => $r['name'] ?? '', 'email' => $email, 'phone' => $r['phone'] ?? '', 'password_hash' => $r['password_hash'] ?? '',
                'status' => $this->accountStatus($r['status'] ?? ''), 'created_at' => $created,
            ]);
            $this->remember(self::ENTITY_USER, 'agent_user:'.$id, $u->id, $r);
            $this->count('agent_users_created');
        }
    }

    protected function customers(): void
    {
        foreach ($this->reader->rows('customers') as $r) {
            $id = $r['legacy_id'] ?? '';
            if ($id === '') {
                $this->error('customers', $r, 'legacy_id is empty');

                continue;
            }
            if ($this->mapped(self::ENTITY_USER, 'customer:'.$id)) {
                $this->count('customers_already_imported');

                continue;
            }
            $tenant = $this->master;
            if (($r['site_legacy_id'] ?? '') !== '') {
                $tid = $this->mapped(self::ENTITY_TENANT, $r['site_legacy_id']);
                if (! $tid) {
                    $this->error('customers', $r, "site {$r['site_legacy_id']} not found");

                    continue;
                }
                $tenant = Tenant::query()->findOrFail($tid);
            }
            $email = strtolower($r['email'] ?? '');
            if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->warn('customers', $r, "email \"{$email}\" is not valid; left empty");
                $email = '';
            }
            $phone = $this->phone($r['phone'] ?? '', 20);
            if ($email === '' && ! $phone) {
                $this->error('customers', $r, 'needs an email or a phone number');

                continue;
            }
            $existing = $email !== '' ? User::query()->where('tenant_id', $tenant->id)->whereRaw('LOWER(email) = ?', [$email])->first() : null;
            $existing ??= ($email === '' && $phone) ? User::query()->where('tenant_id', $tenant->id)->where('phone', $phone)->first() : null;
            if ($existing) {
                if ($existing->role !== User::ROLE_CUSTOMER) {
                    $this->error('customers', $r, "{$email} already belongs to a {$existing->role} login on this site");

                    continue;
                }
                $this->remember(self::ENTITY_USER, 'customer:'.$id, $existing->id, $r, false);
                $this->ensureUserWallet($existing);
                $this->count('customers_linked_existing');

                continue;
            }
            try {
                $created = $this->parseDate($r['created_at'] ?? '');
            } catch (\InvalidArgumentException $e) {
                $this->error('customers', $r, $e->getMessage());

                continue;
            }
            $u = $this->createUser($tenant, User::ROLE_CUSTOMER, [
                'name' => $r['name'] ?? '', 'email' => $email, 'phone' => $phone ?? '', 'password_hash' => $r['password_hash'] ?? '',
                'status' => $this->accountStatus($r['status'] ?? ''), 'created_at' => $created,
            ]);
            $this->ensureUserWallet($u);
            $this->remember(self::ENTITY_USER, 'customer:'.$id, $u->id, $r);
            $this->count('customers_created');
        }
    }

    protected function createUser(Tenant $tenant, string $role, array $a): User
    {
        $email = $a['email'] !== '' ? $a['email'] : null;
        $phone = $this->phone($a['phone'] ?? '', 20);
        if ($phone && User::query()->where('tenant_id', $tenant->id)->where('phone', $phone)->exists()) {
            $phone = null;
            $this->count('phones_left_empty_already_used');
        }
        $hash = self::bcrypt($a['password_hash'] ?? '');
        $hash ? $this->count('logins_keep_old_password') : $this->count('logins_need_password_reset');

        $u = User::create([
            'tenant_id' => $tenant->id,
            'name' => Str::limit(($a['name'] ?? '') ?: ($email ? Str::before($email, '@') : 'Customer'), 191, ''),
            'email' => $email,
            'phone' => $phone,
            'password_hash' => $hash ?: Hash::make(Str::random(40)),
            'role' => $role,
            'status' => $a['status'] ?? User::STATUS_ACTIVE,
        ]);
        if (! empty($a['created_at'])) {
            $u->forceFill(['created_at' => $a['created_at']])->saveQuietly();
        }

        return $u;
    }

    protected function ensureUserWallet(User $u): Wallet
    {
        return Wallet::withoutTenantScope()->firstOrCreate(['tenant_id' => $u->tenant_id, 'owner_type' => Wallet::OWNER_USER, 'owner_id' => $u->id]);
    }

    public static function bcrypt(string $h): ?string
    {
        return preg_match('/^\$2[aby]\$\d\d\$[.\/A-Za-z0-9]{53}$/', $h) ? '$2y$'.substr($h, 4) : null;
    }

    protected function accountStatus(string $s): string
    {
        return in_array(strtolower($s), ['inactive', 'blocked', 'suspended', 'disabled', '0', 'no'], true) ? User::STATUS_SUSPENDED : User::STATUS_ACTIVE;
    }

    protected function phone(string $p, int $max): ?string
    {
        $p = preg_replace('/[^0-9+]/', '', $p);

        return ($p !== '' && strlen($p) <= $max) ? $p : null;
    }

    protected function parseDate(string $v): ?Carbon
    {
        return StagingReader::date($v);
    }

    // ------------------------------------------------------------- bookings

    protected function bookings(): void
    {
        $passengers = [];
        foreach ($this->reader->rows('passengers') as $p) {
            $passengers[$p['booking_legacy_id'] ?? ''][] = $p;
        }
        $segments = [];
        foreach ($this->reader->rows('segments') as $s) {
            $segments[$s['booking_legacy_id'] ?? ''][] = $s;
        }
        $history = [];
        foreach ($this->reader->rows('status_history') as $h) {
            $history[$h['booking_legacy_id'] ?? ''][] = $h;
        }

        foreach ($this->reader->rows('bookings') as $r) {
            $id = $r['legacy_id'] ?? '';
            if ($id === '') {
                $this->error('bookings', $r, 'legacy_id is empty');

                continue;
            }
            try {
                $existing = $this->mapped(self::ENTITY_BOOKING, $id);
                if ($existing) {
                    $this->updateBooking($existing, $r, $passengers[$id] ?? [], $segments[$id] ?? []);

                    continue;
                }
                $this->createBooking($r, $passengers[$id] ?? [], $segments[$id] ?? [], $history[$id] ?? []);
            } catch (\InvalidArgumentException $e) {
                $this->error('bookings', $r, $e->getMessage());
            }
        }
    }

    /** @return array{0: Tenant, 1: User, 2: string} tenant, booked-by user, channel */
    protected function bookingOwner(array $r): array
    {
        if (($r['agent_legacy_id'] ?? '') !== '') {
            $tid = $this->mapped(self::ENTITY_TENANT, $r['agent_legacy_id']);
            if (! $tid) {
                throw new \InvalidArgumentException("agent {$r['agent_legacy_id']} not found (import agents first)");
            }
            $tenant = Tenant::query()->findOrFail($tid);
            $uid = (($r['booked_by_legacy_id'] ?? '') !== '' ? $this->mapped(self::ENTITY_USER, 'agent_user:'.$r['booked_by_legacy_id']) : null)
                ?? $this->mapped(self::ENTITY_USER, 'agent:'.$r['agent_legacy_id']);

            return [$tenant, User::query()->findOrFail($uid), Booking::channelForTenant($tenant)];
        }
        if (($r['customer_legacy_id'] ?? '') !== '') {
            $uid = $this->mapped(self::ENTITY_USER, 'customer:'.$r['customer_legacy_id']);
            if (! $uid) {
                throw new \InvalidArgumentException("customer {$r['customer_legacy_id']} not found (import customers first)");
            }
            $u = User::query()->findOrFail($uid);
            $tenant = Tenant::query()->findOrFail($u->tenant_id);

            return [$tenant, $u, Booking::channelForTenant($tenant->type === Tenant::TYPE_MASTER ? null : $tenant)];
        }
        // A guest booking: attach it to the customer with that email so they
        // see it in My Trips, otherwise keep it on a guest record.
        $email = strtolower($r['contact_email'] ?? '');
        if ($email !== '' && ($u = User::query()->where('tenant_id', $this->master->id)->where('role', User::ROLE_CUSTOMER)->whereRaw('LOWER(email) = ?', [$email])->first())) {
            $this->count('guest_bookings_matched_to_customer');

            return [$this->master, $u, Booking::CHANNEL_DIRECT];
        }
        $guest = new User(['tenant_id' => $this->master->id, 'name' => Str::limit(($r['contact_name'] ?? '') ?: 'Guest', 191, ''), 'email' => null, 'phone' => null,
            'password_hash' => null, 'role' => User::ROLE_CUSTOMER, 'status' => User::STATUS_ACTIVE]);
        $guest->is_guest = true;
        $guest->save();
        $this->ensureUserWallet($guest);
        $this->remember(self::ENTITY_USER, 'guest:'.$r['legacy_id'], $guest->id);
        $this->count('guest_bookings');

        return [$this->master, $guest, Booking::CHANNEL_DIRECT];
    }

    /** Booking money fields from the staging row, all strings with 2 decimals. */
    protected function amounts(array $r): array
    {
        $total = StagingReader::money($r['total_amount'] ?? '');
        if ($total === null) {
            throw new \InvalidArgumentException('total_amount is required');
        }
        $extras = StagingReader::money($r['extras_amount'] ?? '') ?? '0.00';
        $discount = StagingReader::money($r['discount_amount'] ?? '') ?? '0.00';
        $markup = StagingReader::money($r['markup_amount'] ?? '') ?? '0.00';
        $commission = StagingReader::money($r['commission_amount'] ?? '') ?? '0.00';
        $gross = BigDecimal::of($total)->minus($extras)->plus($discount);
        if ($gross->isNegative()) {
            throw new \InvalidArgumentException('total_amount is smaller than extras minus discount');
        }
        $net = StagingReader::money($r['supplier_amount'] ?? '') ?? (string) $gross->minus($markup)->toScale(2);
        if (BigDecimal::of($net)->isNegative()) {
            throw new \InvalidArgumentException('markup_amount is larger than the fare');
        }

        return [
            'gross_amount' => (string) $gross->toScale(2), 'supplier_net_amount' => $net, 'markup_amount' => $markup, 'commission_amount' => $commission,
            'extras_amount' => $extras, 'discount_amount' => $discount, 'total_amount' => $total,
        ];
    }

    protected function status(array $r): string
    {
        $raw = strtolower(trim($r['status'] ?? ''));
        $s = self::STATUS_MAP[$raw] ?? null;
        if (! $s) {
            throw new \InvalidArgumentException("unknown status \"{$raw}\"");
        }

        return $s;
    }

    protected function legacyMeta(array $r, ?string $status): array
    {
        return array_filter([
            'source' => $this->source,
            'id' => $r['legacy_id'],
            'code' => ($r['booking_code'] ?? '') ?: null,
            'status' => $r['status'] ?? null,
            'supplier' => ($r['supplier'] ?? '') ?: null,
            'invoice_number' => ($r['invoice_number'] ?? '') ?: null,
            'ticket_numbers' => ($r['ticket_numbers'] ?? '') ?: null,
            'refund_amount' => ($r['refund_amount'] ?? '') ?: null,
            'cancelled_at' => ($r['cancelled_at'] ?? '') ?: null,
            'notes' => ($r['notes'] ?? '') ?: null,
            'held_on_old_portal' => in_array(strtolower($r['status'] ?? ''), ['held', 'hold', 'pending', 'blocked'], true) ?: null,
        ], fn ($v) => $v !== null);
    }

    protected function createBooking(array $r, array $pax, array $segs, array $hist): void
    {
        $module = strtolower($r['module'] ?? '');
        if (! in_array($module, Tenant::ALL_MODULES, true)) {
            throw new \InvalidArgumentException("service \"{$module}\" is not one we sell (".implode(', ', Tenant::ALL_MODULES).')');
        }
        $status = $this->status($r);
        $money = $this->amounts($r);
        $bookedAt = $this->parseDate($r['booked_at'] ?? '') ?? throw new \InvalidArgumentException('booked_at is required');
        $start = $this->parseDate($r['travel_date_start'] ?? '');
        if (! $start) {
            $start = $bookedAt->copy();
            $this->warn('bookings', $r, 'no travel_date_start; booking date used');
        }
        $end = $this->parseDate($r['travel_date_end'] ?? '');
        if ($end && $end->lt($start)) {
            throw new \InvalidArgumentException('travel_date_end is before travel_date_start');
        }
        $cancelledAt = $this->parseDate($r['cancelled_at'] ?? '');
        $currency = strtoupper(($r['currency'] ?? '') ?: 'INR');
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new \InvalidArgumentException("currency \"{$currency}\" is not a 3-letter code");
        }

        [$tenant, $by, $channel] = $this->bookingOwner($r);

        $code = Str::limit(preg_replace('/[^A-Za-z0-9\-\/_]/', '', $r['booking_code'] ?? ''), 40, '');
        if ($code === '' || Booking::withoutTenantScope()->withTrashed()->where('booking_code', $code)->exists()) {
            $code = Str::limit('OLD-'.preg_replace('/[^A-Za-z0-9\-]/', '', $r['legacy_id']), 40, '');
        }

        $b = new Booking(array_merge($money, [
            'tenant_id' => $tenant->id,
            'agent_tenant_id' => in_array($tenant->type, [Tenant::TYPE_AGENT, Tenant::TYPE_SUB_AGENT], true) ? $tenant->id : null,
            'booking_code' => $code,
            'channel' => $channel,
            'created_by_user_id' => $by->id,
            'module' => $module,
            'is_international' => in_array(strtolower($r['is_international'] ?? ''), ['1', 'yes', 'true', 'y', 'international'], true),
            'supplier_code' => 'LEGACY',
            'supplier_booking_ref' => Str::limit(($r['supplier_ref'] ?? '') ?: '', 100, '') ?: null,
            'status' => $status,
            'currency' => $currency,
            'travel_date_start' => $start->toDateString(),
            'travel_date_end' => $end?->toDateString(),
            'passenger_count' => max(1, count($pax)),
            'contact_email' => Str::limit(strtolower($r['contact_email'] ?? ''), 191, '') ?: null,
            'contact_phone' => $this->phone($r['contact_phone'] ?? '', 30),
            'metadata' => array_filter([
                'legacy' => $this->legacyMeta($r, $status),
                'silent' => true,
                'fraud_checked_at' => 'imported',
                'origin' => ($r['origin'] ?? '') ?: null,
                'destination' => ($r['destination'] ?? '') ?: null,
                'carrier' => ($r['carrier'] ?? '') ?: null,
                'supplier_name' => ($r['supplier'] ?? '') ?: null,
            ], fn ($v) => $v !== null),
        ]));
        $b->booking_reference = (string) Str::uuid();
        $b->imported_from = $this->source;
        $b->created_at = $bookedAt;
        $b->updated_at = $cancelledAt ?? $bookedAt;
        $b->saveQuietly();

        $this->writePassengers($b, $pax, $start, $end);
        $this->writeSegments($b, $r, $segs);
        $this->writeHistory($b, $status, $bookedAt, $cancelledAt, $hist);

        $this->remember(self::ENTITY_BOOKING, $r['legacy_id'], $b->id, $r);
        $this->count('bookings_created');
        $this->count('bookings_'.$module);
    }

    protected function updateBooking(int $bookingId, array $r, array $pax, array $segs): void
    {
        if ($this->checksumOf(self::ENTITY_BOOKING, $r['legacy_id']) === self::checksum($r)) {
            $this->count('bookings_unchanged');

            return;
        }
        $b = Booking::withoutTenantScope()->withTrashed()->findOrFail($bookingId);
        if ($b->imported_from !== $this->source) {
            throw new \InvalidArgumentException('mapped booking is not an imported booking; left alone');
        }
        $status = $this->status($r);
        $money = $this->amounts($r);
        $cancelledAt = $this->parseDate($r['cancelled_at'] ?? '');
        $from = $b->status;
        $meta = $b->metadata ?? [];
        $meta['legacy'] = $this->legacyMeta($r, $status);
        $b->forceFill(array_merge($money, [
            'status' => $status,
            'supplier_booking_ref' => Str::limit(($r['supplier_ref'] ?? '') ?: '', 100, '') ?: $b->supplier_booking_ref,
            'metadata' => $meta,
            'updated_at' => $cancelledAt ?? now(),
        ]))->saveQuietly();
        if ($from !== $status) {
            BookingStatusHistory::query()->insert([
                'booking_id' => $b->id, 'from_status' => $from, 'to_status' => $status, 'changed_by' => null,
                'reason' => 'Updated on old portal', 'created_at' => $cancelledAt ?? now(),
            ]);
        }
        if ($pax) {
            $b->passengers()->delete();
            $this->writePassengers($b, $pax, $b->travel_date_start, $b->travel_date_end);
            $b->forceFill(['passenger_count' => max(1, count($pax))])->saveQuietly();
        }
        if ($segs) {
            $b->segments()->delete();
            $this->writeSegments($b, $r, $segs);
        }
        $this->remember(self::ENTITY_BOOKING, $r['legacy_id'], $b->id, $r);
        $this->count('bookings_updated');
    }

    protected function writePassengers(Booking $b, array $pax, $start, $end): void
    {
        // Passport details are kept only for trips still to come: a past
        // trip does not need them, so we do not take them (data minimisation).
        $upcoming = ($end ?? $start) && Carbon::parse($end ?? $start)->endOfDay()->gte(now()) || ! empty($this->options['keep_past_passports']);
        foreach ($pax as $p) {
            $first = $p['first_name'] ?? '';
            $last = $p['last_name'] ?? '';
            $name = trim(($p['name'] ?? '') ?: trim($first.' '.$last));
            if ($name === '') {
                $this->warn('passengers', $p, 'passenger without a name skipped');

                continue;
            }
            if ($first === '' && $last === '') {
                $parts = preg_split('/\s+/', $name, 2);
                $first = $parts[0];
                $last = $parts[1] ?? '';
            }
            $type = strtolower($p['type'] ?? '');
            $gender = strtolower($p['gender'] ?? '');
            $gender = ['m' => 'male', 'male' => 'male', 'f' => 'female', 'female' => 'female', 'o' => 'other', 'other' => 'other'][$gender] ?? 'unspecified';
            $row = [
                'title' => Str::limit($p['title'] ?? '', 10, '') ?: null,
                'name' => Str::limit($name, 191, ''),
                'first_name' => Str::limit($first, 100, ''),
                'last_name' => Str::limit($last, 100, ''),
                'passenger_type' => in_array($type, ['adult', 'child', 'infant'], true) ? $type : 'adult',
                'gender' => $gender,
                'dob' => $this->parseDate($p['dob'] ?? '')?->toDateString(),
                'seat_number' => Str::limit($p['seat'] ?? '', 5, '') ?: null,
            ];
            if ($upcoming && ($p['passport_number'] ?? '') !== '') {
                $row['passport_number'] = Str::limit($p['passport_number'], 20, '');
                $row['passport_expiry_date'] = $this->parseDate($p['passport_expiry'] ?? '')?->toDateString();
                $row['passport_country'] = strlen($p['passport_country'] ?? '') === 2 ? strtoupper($p['passport_country']) : null;
            } elseif (($p['passport_number'] ?? '') !== '') {
                $this->count('past_trip_passports_not_kept');
            }
            $b->passengers()->create($row);
        }
    }

    protected function writeSegments(Booking $b, array $r, array $segs): void
    {
        if (! $segs && (($r['origin'] ?? '') !== '' || ($r['destination'] ?? '') !== '')) {
            $segs = [['sequence' => 1, 'origin' => $r['origin'] ?? '', 'destination' => $r['destination'] ?? '', 'carrier' => $r['carrier'] ?? '',
                'departure_at' => $r['travel_date_start'] ?? '', 'flight_number' => $r['flight_number'] ?? '']];
        }
        foreach (array_values($segs) as $i => $s) {
            $b->segments()->create([
                'sequence' => (int) (($s['sequence'] ?? '') ?: $i + 1),
                'origin' => Str::limit($s['origin'] ?? '', 100, '') ?: null,
                'destination' => Str::limit($s['destination'] ?? '', 100, '') ?: null,
                'departure_at' => $this->parseDate($s['departure_at'] ?? ''),
                'arrival_at' => $this->parseDate($s['arrival_at'] ?? ''),
                'carrier_or_provider' => Str::limit(trim(($s['carrier'] ?? '').' '.($s['flight_number'] ?? '')), 100, '') ?: null,
                'fare_basis' => Str::limit($s['fare_basis'] ?? '', 50, '') ?: null,
            ]);
        }
    }

    protected function writeHistory(Booking $b, string $status, Carbon $bookedAt, ?Carbon $cancelledAt, array $hist): void
    {
        $rows = [];
        if ($hist) {
            $prev = null;
            usort($hist, fn ($a, $c) => strcmp((string) $this->parseDate($a['changed_at'] ?? ''), (string) $this->parseDate($c['changed_at'] ?? '')));
            foreach ($hist as $h) {
                $to = self::STATUS_MAP[strtolower($h['status'] ?? '')] ?? null;
                if (! $to) {
                    continue;
                }
                $rows[] = ['from' => $prev, 'to' => $to, 'at' => $this->parseDate($h['changed_at'] ?? '') ?? $bookedAt, 'reason' => Str::limit('Old portal: '.(($h['remark'] ?? '') ?: $h['status']), 255, '')];
                $prev = $to;
            }
        }
        if (! $rows) {
            if (in_array($status, [Booking::STATUS_CANCELLED, Booking::STATUS_REFUNDED], true) && ! ($b->metadata['legacy']['held_on_old_portal'] ?? false)) {
                $rows[] = ['from' => null, 'to' => Booking::STATUS_CONFIRMED, 'at' => $bookedAt, 'reason' => 'Booked on old portal'];
                $rows[] = ['from' => Booking::STATUS_CONFIRMED, 'to' => $status, 'at' => $cancelledAt ?? $bookedAt, 'reason' => 'Cancelled on old portal'];
            } else {
                $rows[] = ['from' => null, 'to' => $status, 'at' => $bookedAt, 'reason' => 'Booked on old portal'];
            }
        }
        foreach ($rows as $row) {
            BookingStatusHistory::query()->insert([
                'booking_id' => $b->id, 'from_status' => $row['from'], 'to_status' => $row['to'], 'changed_by' => null,
                'reason' => $row['reason'], 'created_at' => $row['at'],
            ]);
        }
    }

    // ------------------------------------------------------------- payments

    protected function payments(): void
    {
        foreach ($this->reader->rows('payments') as $r) {
            $id = $r['legacy_id'] ?? '';
            if ($id === '') {
                $this->error('payments', $r, 'legacy_id is empty');

                continue;
            }
            try {
                $this->payment($r);
            } catch (\InvalidArgumentException $e) {
                $this->error('payments', $r, $e->getMessage());
            }
        }
    }

    protected function payment(array $r): void
    {
        $status = strtolower($r['status'] ?? '');
        $status = ['success' => 'success', 'successful' => 'success', 'paid' => 'success', 'captured' => 'success', 'completed' => 'success',
            'failed' => 'failed', 'failure' => 'failed', 'cancelled' => 'failed', 'pending' => 'failed', 'initiated' => 'failed', 'abandoned' => 'failed',
            'refunded' => 'refunded'][$status] ?? throw new \InvalidArgumentException("unknown payment status \"{$status}\"");
        $existing = $this->mapped(self::ENTITY_PAYMENT, $r['legacy_id']);
        if ($existing) {
            if ($this->checksumOf(self::ENTITY_PAYMENT, $r['legacy_id']) !== self::checksum($r)) {
                PaymentTransaction::withoutTenantScope()->whereKey($existing)->update(['status' => $status]);
                $this->remember(self::ENTITY_PAYMENT, $r['legacy_id'], $existing, $r);
                $this->count('payments_updated');
            } else {
                $this->count('payments_unchanged');
            }

            return;
        }
        $amount = StagingReader::money($r['amount'] ?? '') ?? throw new \InvalidArgumentException('amount is required');
        $paidAt = $this->parseDate($r['paid_at'] ?? '') ?? throw new \InvalidArgumentException('paid_at is required');

        $booking = null;
        if (($r['booking_legacy_id'] ?? '') !== '') {
            $bid = $this->mapped(self::ENTITY_BOOKING, $r['booking_legacy_id']) ?? throw new \InvalidArgumentException("booking {$r['booking_legacy_id']} not found");
            $booking = Booking::withoutTenantScope()->findOrFail($bid);
        }
        $tenantId = $booking?->tenant_id;
        if (! $tenantId) {
            $tenantId = match ($r['owner_type'] ?? '') {
                'agent' => $this->mapped(self::ENTITY_TENANT, $r['owner_legacy_id'] ?? ''),
                'customer' => User::query()->whereKey($this->mapped(self::ENTITY_USER, 'customer:'.($r['owner_legacy_id'] ?? '')))->value('tenant_id'),
                default => null,
            } ?? throw new \InvalidArgumentException('needs booking_legacy_id or a known owner_type/owner_legacy_id');
        }
        $last4 = preg_replace('/\D/', '', $r['card_last4'] ?? '');
        $p = new PaymentTransaction([
            'booking_id' => $booking?->id,
            'tenant_id' => $tenantId,
            'gateway' => Str::limit(strtolower(($r['gateway'] ?? '') ?: 'legacy'), 30, ''),
            'gateway_txn_id' => null,
            'gateway_payment_id' => Str::limit($r['gateway_txn_id'] ?? '', 191, '') ?: null,
            'amount' => $amount,
            'currency' => strtoupper(($r['currency'] ?? '') ?: 'INR'),
            'status' => $status,
            'method' => Str::limit(strtolower($r['method'] ?? ''), 30, '') ?: null,
            'is_live' => false,
            'raw_gateway_response' => ['legacy' => array_filter([
                'source' => $this->source, 'id' => $r['legacy_id'],
                'card_last4' => strlen($last4) === 4 ? $last4 : null,
                'note' => ($r['notes'] ?? '') ?: null,
            ])],
        ]);
        $p->created_at = $paidAt;
        $p->updated_at = $paidAt;
        $p->saveQuietly();
        $this->remember(self::ENTITY_PAYMENT, $r['legacy_id'], $p->id, $r);
        $this->count('payments_created');
    }

    // -------------------------------------------------------------- wallets

    protected function wallets(): void
    {
        $txns = [];
        foreach ($this->reader->rows('wallet_transactions') as $t) {
            $txns[($t['owner_type'] ?? '').':'.($t['owner_legacy_id'] ?? '')][] = $t;
        }
        $balances = [];
        foreach ($this->reader->rows('wallet_balances') as $b) {
            $key = ($b['owner_type'] ?? '').':'.($b['owner_legacy_id'] ?? '');
            if (isset($balances[$key])) {
                $this->error('wallet_balances', $b, "{$key} is listed twice");

                continue;
            }
            $balances[$key] = $b;
        }
        $asOf = ! empty($this->options['as_of']) ? StagingReader::date($this->options['as_of']) : now();

        foreach (array_unique(array_merge(array_keys($txns), array_keys($balances))) as $key) {
            $this->wallet($key, $txns[$key] ?? [], $balances[$key] ?? null, $asOf);
        }
    }

    protected function ownerWallet(string $type, string $legacyId): ?array
    {
        if ($type === 'agent') {
            $tid = $this->mapped(self::ENTITY_TENANT, $legacyId);
            if (! $tid) {
                return null;
            }
            $t = Tenant::query()->findOrFail($tid);

            return [Wallet::withoutTenantScope()->firstOrCreate(['tenant_id' => $tid, 'owner_type' => Wallet::OWNER_TENANT, 'owner_id' => $tid]), $t->name];
        }
        if ($type === 'customer') {
            $uid = $this->mapped(self::ENTITY_USER, 'customer:'.$legacyId);
            if (! $uid) {
                return null;
            }
            $u = User::query()->findOrFail($uid);

            return [$this->ensureUserWallet($u), $u->name.($u->email ? " <{$u->email}>" : '')];
        }

        return null;
    }

    protected function wallet(string $key, array $txns, ?array $bal, Carbon $asOf): void
    {
        [$type, $legacyId] = array_pad(explode(':', $key, 2), 2, '');
        $found = $this->ownerWallet($type, $legacyId);
        if (! $found) {
            $this->report['errors'][] = "wallet {$key}: owner not found (owner_type must be agent or customer, and the agent/customer must be imported)";

            return;
        }
        [$wallet, $label] = $found;
        $wallet = Wallet::withoutTenantScope()->lockForUpdate()->findOrFail($wallet->id);

        try {
            $expected = $bal ? StagingReader::money($bal['balance'] ?? '', true) : null;
            $credit = $bal ? StagingReader::money($bal['credit_limit'] ?? '') : null;
        } catch (\InvalidArgumentException $e) {
            $this->error('wallet_balances', $bal ?? [], $e->getMessage());

            return;
        }
        if ($bal && $expected === null) {
            $this->error('wallet_balances', $bal, 'balance is empty');

            return;
        }
        $currency = strtoupper(($bal['currency'] ?? '') ?: 'INR');
        if ($currency !== $wallet->currency) {
            $this->report['errors'][] = "wallet {$key}: old balance is in {$currency} but the wallet here is {$wallet->currency}";

            return;
        }

        $foreign = WalletLedgerEntry::query()->where('wallet_id', $wallet->id)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('legacy_import_map')
                ->where('legacy_import_map.entity', self::ENTITY_LEDGER)->whereColumn('legacy_import_map.new_id', 'wallet_ledger_entries.id'))
            ->count();
        if ($foreign > 0) {
            $this->report['errors'][] = "wallet {$key} ({$label}): already has {$foreign} entries made on the new portal; old history cannot be put underneath them. Import before go-live, or move the difference by hand.";

            return;
        }

        $running = BigDecimal::of((string) ($wallet->ledgerEntries()->orderByDesc('id')->value('running_balance') ?? '0'))->toScale(2);
        $lastAt = $wallet->ledgerEntries()->max('created_at');
        $hadHistory = $wallet->ledgerEntries()->exists();

        // Oldest first; same-second rows keep the export's order.
        $parsed = [];
        foreach ($txns as $i => $t) {
            try {
                $amount = StagingReader::money($t['amount'] ?? '', true);
                $at = StagingReader::date($t['created_at'] ?? '');
                $after = StagingReader::money($t['balance_after'] ?? '', true);
            } catch (\InvalidArgumentException $e) {
                $this->error('wallet_transactions', $t, $e->getMessage());

                continue;
            }
            $dir = strtolower($t['entry_type'] ?? '');
            if ($amount !== null && BigDecimal::of($amount)->isNegative()) {
                $amount = (string) BigDecimal::of($amount)->abs();
                $dir = $dir === '' ? 'debit' : $dir;
            }
            $dir = ['cr' => 'credit', 'credit' => 'credit', 'dr' => 'debit', 'debit' => 'debit'][$dir] ?? null;
            if (($t['legacy_id'] ?? '') === '' || $amount === null || ! $at || ! $dir) {
                $this->error('wallet_transactions', $t, 'needs legacy_id, amount, created_at and entry_type credit/debit');

                continue;
            }
            $parsed[] = ['row' => $t, 'amount' => BigDecimal::of($amount), 'at' => $at, 'after' => $after, 'dir' => $dir, 'i' => $i];
        }
        usort($parsed, fn ($a, $b) => [$a['at']->getTimestamp(), $a['i']] <=> [$b['at']->getTimestamp(), $b['i']]);

        $new = array_values(array_filter($parsed, fn ($p) => ! $this->mapped(self::ENTITY_LEDGER, $p['row']['legacy_id'])));
        $skipped = count($parsed) - count($new);
        if ($new && $lastAt && $new[0]['at']->lt(Carbon::parse($lastAt))) {
            $this->report['errors'][] = "wallet {$key} ({$label}): transaction {$new[0]['row']['legacy_id']} is older than the last one already imported; history would be out of order";

            return;
        }

        $entries = 0;
        $mismatch = [];
        $post = function (string $dir, BigDecimal $amount, string $refType, ?int $refId, string $remarks, Carbon $at, ?string $legacyId) use ($wallet, &$running, &$entries) {
            if ($amount->isZero()) {
                return;
            }
            $running = $dir === WalletLedgerEntry::CREDIT ? $running->plus($amount) : $running->minus($amount);
            $id = DB::table('wallet_ledger_entries')->insertGetId([
                'wallet_id' => $wallet->id, 'entry_type' => $dir, 'amount' => (string) $amount->toScale(2), 'running_balance' => (string) $running->toScale(2),
                'reference_type' => $refType, 'reference_id' => $refId, 'remarks' => Str::limit($remarks, 255, ''), 'created_by' => null, 'created_at' => $at,
            ]);
            $this->remember(self::ENTITY_LEDGER, $legacyId ?? ('wallet'.$wallet->id.':'.Str::uuid()), $id);
            $entries++;
        };

        if (! $hadHistory && $new) {
            // History may not start at zero (e.g. the export only covers recent years).
            $f = $new[0];
            if ($f['after'] !== null) {
                $opening = BigDecimal::of($f['after'])->{$f['dir'] === 'credit' ? 'minus' : 'plus'}($f['amount']);
                if (! $opening->isZero()) {
                    $post($opening->isNegative() ? 'debit' : 'credit', $opening->abs(), WalletLedgerEntry::REF_ADJUSTMENT, null, 'Opening balance on old portal', $f['at']->copy()->subSecond(), null);
                    $this->count('wallet_opening_balances');
                }
            }
        }
        foreach ($new as $p) {
            $t = $p['row'];
            $refType = self::LEDGER_TYPES[strtolower($t['type'] ?? '')] ?? WalletLedgerEntry::REF_ADJUSTMENT;
            $refId = ($t['booking_legacy_id'] ?? '') !== '' ? $this->mapped(self::ENTITY_BOOKING, $t['booking_legacy_id']) : null;
            $ref = ($t['reference'] ?? '') !== '' ? ' ['.$t['reference'].']' : '';
            $post($p['dir'], $p['amount'], $refType, $refId, 'Old portal: '.(($t['remarks'] ?? '') ?: ucfirst(str_replace('_', ' ', $refType))).$ref, $p['at'], $t['legacy_id']);
            if ($p['amount']->isZero()) {
                $this->remember(self::ENTITY_LEDGER, $t['legacy_id'], 0);
                $this->count('wallet_zero_rows_skipped');
            }
            if ($p['after'] !== null && ! $running->isEqualTo(BigDecimal::of($p['after']))) {
                $mismatch[] = "{$t['legacy_id']} (old portal says {$p['after']}, sum gives {$running})";
            }
        }
        if ($mismatch && empty($this->options['ignore_running_balance'])) {
            $this->report['errors'][] = "wallet {$key} ({$label}): running balance differs from the old portal at ".count($mismatch).' row(s), first: '.implode('; ', array_slice($mismatch, 0, 3));
        }

        if (! $hadHistory && ! $new && $expected !== null && ! BigDecimal::of($expected)->isZero()) {
            $e = BigDecimal::of($expected);
            $post($e->isNegative() ? 'debit' : 'credit', $e->abs(), WalletLedgerEntry::REF_ADJUSTMENT, null, 'Balance brought forward from old portal', $asOf, null);
            $this->count('wallet_balances_brought_forward');
        }

        $status = 'ok';
        $diff = $expected !== null ? BigDecimal::of($expected)->minus($running) : BigDecimal::zero();
        if ($expected === null) {
            $status = 'no closing balance given';
            $this->report['warnings'][] = "wallet {$key} ({$label}): no closing balance in wallet_balances.csv, so it could not be checked";
        } elseif (! $diff->isZero()) {
            if (! empty($this->options['allow_balance_adjustment'])) {
                $post($diff->isNegative() ? 'debit' : 'credit', $diff->abs(), WalletLedgerEntry::REF_ADJUSTMENT, null, 'Correction to match old portal closing balance', $asOf, null);
                $status = "adjusted by {$diff}";
                $this->report['warnings'][] = "wallet {$key} ({$label}): history sums to ".($running->minus($diff))." but closing balance is {$expected}; correction of {$diff} posted";
            } else {
                $status = 'MISMATCH';
                $this->report['errors'][] = "wallet {$key} ({$label}): history sums to {$running} but the old portal's closing balance is {$expected} (difference {$diff})";
            }
        }

        $update = ['balance' => (string) $running->toScale(2)];
        if ($credit !== null) {
            $update['credit_limit'] = $credit;
        }
        if ($running->isNegative() && BigDecimal::of((string) ($credit ?? $wallet->credit_limit))->isLessThan($running->abs())) {
            $this->report['warnings'][] = "wallet {$key} ({$label}): balance {$running} is below zero and more than its credit limit; new bookings will be blocked until it is topped up";
        }
        $wallet->forceFill($update)->save();
        $this->remember(self::ENTITY_WALLET, $key, $wallet->id, ['balance' => (string) $running]);

        $this->report['wallets'][] = [
            'owner' => $key, 'name' => $label, 'wallet_id' => $wallet->id, 'old_balance' => $expected, 'new_balance' => (string) $running->toScale(2),
            'entries_added' => $entries, 'already_imported' => $skipped, 'status' => $status,
        ];
        $this->count('wallets_checked');
        $this->count('wallet_entries_added', $entries);
    }

    // ------------------------------------------------------------- activity

    protected function activity(): void
    {
        foreach ($this->reader->rows('activity') as $r) {
            $id = $r['legacy_id'] ?? '';
            if ($id === '' || $this->mapped(self::ENTITY_ACTIVITY, $id)) {
                $id === '' ? $this->error('activity', $r, 'legacy_id is empty') : $this->count('activity_already_imported');

                continue;
            }
            $type = $r['owner_type'] ?? '';
            $tenantId = null;
            $userId = null;
            if ($type === 'agent') {
                $tenantId = $this->mapped(self::ENTITY_TENANT, $r['owner_legacy_id'] ?? '');
                $userId = $this->mapped(self::ENTITY_USER, 'agent:'.($r['owner_legacy_id'] ?? ''));
            } elseif ($type === 'customer') {
                $userId = $this->mapped(self::ENTITY_USER, 'customer:'.($r['owner_legacy_id'] ?? ''));
                $tenantId = $userId ? User::query()->whereKey($userId)->value('tenant_id') : null;
            }
            if (! $tenantId) {
                $this->warn('activity', $r, 'owner not found; skipped');

                continue;
            }
            $at = $this->parseDate($r['created_at'] ?? '') ?? now();
            $aid = DB::table('admin_audit_logs')->insertGetId([
                'user_id' => $userId, 'tenant_id' => $tenantId, 'action' => 'legacy', 'subject_type' => $type === 'agent' ? 'tenant' : 'user',
                'subject_id' => $type === 'agent' ? $tenantId : $userId,
                'label' => Str::limit('Old portal: '.(($r['description'] ?? '') ?: ($r['action'] ?? '')), 191, ''),
                'changes' => json_encode(array_filter(['action' => $r['action'] ?? null, 'description' => $r['description'] ?? null])),
                'ip' => Str::limit($r['ip'] ?? '', 45, '') ?: null, 'created_at' => $at,
            ]);
            $this->remember(self::ENTITY_ACTIVITY, $id, $aid);
            $this->count('activity_rows');
        }
    }
}

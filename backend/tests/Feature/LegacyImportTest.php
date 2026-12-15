<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Loyalty\Services\LoyaltyService;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Settings\Services\TaxService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Bringing the old portal (Multiicon "Masters") data over: legacy:import / reconcile / rollback. */
class LegacyImportTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected string $dir;

    protected string $oldHash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->master = $this->createMasterTenant();
        $this->dir = sys_get_temp_dir().'/legacy-'.uniqid();
        mkdir($this->dir);
        $this->oldHash = '$2a$'.substr(password_hash('agentpass1', PASSWORD_BCRYPT, ['cost' => 4]), 4);
        Mail::fake();
        Notification::fake();
    }

    protected function write(string $name, array $rows): void
    {
        $fh = fopen("{$this->dir}/{$name}.csv", 'w');
        fputcsv($fh, array_keys($rows[0]), ',', '"', '\\');
        foreach ($rows as $r) {
            fputcsv($fh, array_values($r), ',', '"', '\\');
        }
        fclose($fh);
    }

    /** A small but complete export: 2 agents (one sub-agent), 2 customers, 4 bookings, payments, wallet history. */
    protected function fixture(): void
    {
        $past = now()->subDays(60);
        $future = now()->addDays(20);
        $this->write('agents', [
            ['legacy_id' => 'A1', 'type' => 'agent', 'parent_legacy_id' => '', 'company_name' => 'Sri Balaji Travels', 'contact_name' => 'Balaji', 'email' => 'Balaji@Example.test',
                'phone' => '+91 98400 11111', 'gstin' => '33ABCDE1234F1Z5', 'pan' => 'ABCDE1234F', 'address' => 'Chennai', 'status' => 'active', 'credit_limit' => '5,000.00',
                'password_hash' => $this->oldHash, 'created_at' => '15/03/2024 10:30', 'Card Number' => '4111 1111 1111 1111'],
            // Sub-agent listed BEFORE its parent row would be fine too; here it comes after.
            ['legacy_id' => 'A2', 'type' => 'sub_agent', 'parent_legacy_id' => 'A1', 'company_name' => 'Kumar Tours', 'contact_name' => 'Kumar', 'email' => 'kumar@example.test',
                'phone' => '9840022222', 'gstin' => 'bad', 'pan' => '', 'address' => '', 'status' => 'inactive', 'credit_limit' => '',
                'password_hash' => 'md5:xyz', 'created_at' => '2024-05-01', 'Card Number' => ''],
        ]);
        $this->write('customers', [
            ['legacy_id' => 'C1', 'name' => 'Asha Rao', 'email' => 'asha@example.test', 'phone' => '9000000001', 'password_hash' => '', 'status' => 'active', 'created_at' => '2024-01-02 09:00:00'],
            ['legacy_id' => 'C2', 'name' => 'Already Here', 'email' => 'here@example.test', 'phone' => '', 'password_hash' => '', 'status' => 'active', 'created_at' => ''],
        ]);
        $this->write('bookings', [
            ['legacy_id' => 'B1', 'booking_code' => 'MI-FL-1001', 'agent_legacy_id' => 'A1', 'customer_legacy_id' => '', 'module' => 'flight', 'status' => 'Ticketed',
                'booked_at' => $past->format('d/m/Y H:i'), 'travel_date_start' => $past->copy()->addDays(5)->format('d/m/Y'), 'travel_date_end' => '', 'origin' => 'MAA', 'destination' => 'DEL',
                'carrier' => 'AI', 'supplier' => 'Akbar Travels', 'supplier_ref' => 'PNR123', 'ticket_numbers' => '0981234567897', 'currency' => 'INR', 'supplier_amount' => '4500',
                'markup_amount' => '300', 'commission_amount' => '50', 'discount_amount' => '0', 'extras_amount' => '200', 'total_amount' => '5000.00',
                'contact_email' => 'pax@example.test', 'contact_phone' => '9000011111', 'invoice_number' => 'INV/23-24/0042', 'cancelled_at' => '', 'notes' => 'paid by card 4111-1111-1111-1111'],
            ['legacy_id' => 'B2', 'booking_code' => '', 'agent_legacy_id' => '', 'customer_legacy_id' => 'C1', 'module' => 'hotel', 'status' => 'confirmed',
                'booked_at' => now()->subDays(3)->format('Y-m-d H:i:s'), 'travel_date_start' => $future->toDateString(), 'travel_date_end' => $future->copy()->addDays(2)->toDateString(), 'origin' => '', 'destination' => 'Goa',
                'carrier' => '', 'supplier' => 'TBO', 'supplier_ref' => 'H-77', 'ticket_numbers' => '', 'currency' => 'INR', 'supplier_amount' => '',
                'markup_amount' => '500', 'commission_amount' => '', 'discount_amount' => '100', 'extras_amount' => '', 'total_amount' => '7,900.00',
                'contact_email' => 'asha@example.test', 'contact_phone' => '', 'invoice_number' => '', 'cancelled_at' => '', 'notes' => ''],
            ['legacy_id' => 'B3', 'booking_code' => 'MI-BU-7', 'agent_legacy_id' => 'A2', 'customer_legacy_id' => '', 'module' => 'bus', 'status' => 'cancelled',
                'booked_at' => '2024-06-01 08:00', 'travel_date_start' => '2024-06-10', 'travel_date_end' => '', 'origin' => 'Chennai', 'destination' => 'Madurai',
                'carrier' => 'SRS', 'supplier' => '', 'supplier_ref' => '', 'ticket_numbers' => '', 'currency' => 'INR', 'supplier_amount' => '',
                'markup_amount' => '', 'commission_amount' => '', 'discount_amount' => '', 'extras_amount' => '', 'total_amount' => '900',
                'contact_email' => '', 'contact_phone' => '', 'invoice_number' => '', 'cancelled_at' => '2024-06-02 10:00', 'notes' => ''],
            // Guest booking whose email matches an imported customer: lands in her My Trips.
            ['legacy_id' => 'B4', 'booking_code' => '', 'agent_legacy_id' => '', 'customer_legacy_id' => '', 'module' => 'visa', 'status' => 'pending',
                'booked_at' => '2024-07-01', 'travel_date_start' => '2024-08-01', 'travel_date_end' => '', 'origin' => '', 'destination' => '',
                'carrier' => '', 'supplier' => '', 'supplier_ref' => '', 'ticket_numbers' => '', 'currency' => 'INR', 'supplier_amount' => '',
                'markup_amount' => '', 'commission_amount' => '', 'discount_amount' => '', 'extras_amount' => '', 'total_amount' => '2500',
                'contact_email' => 'ASHA@example.test', 'contact_phone' => '', 'invoice_number' => '', 'cancelled_at' => '', 'notes' => ''],
        ]);
        $this->write('passengers', [
            ['booking_legacy_id' => 'B1', 'title' => 'Mr', 'first_name' => 'Ravi', 'last_name' => 'Kumar', 'name' => '', 'type' => 'adult', 'dob' => '01/01/1990', 'gender' => 'M',
                'passport_number' => 'P1234567', 'passport_expiry' => '2030-01-01', 'passport_country' => 'IN', 'seat' => '12A'],
            ['booking_legacy_id' => 'B2', 'title' => '', 'first_name' => '', 'last_name' => '', 'name' => 'Asha Rao', 'type' => '', 'dob' => '', 'gender' => 'F',
                'passport_number' => 'Z7654321', 'passport_expiry' => '2031-01-01', 'passport_country' => 'IN', 'seat' => ''],
        ]);
        $this->write('payments', [
            ['legacy_id' => 'P1', 'booking_legacy_id' => 'B2', 'owner_type' => '', 'owner_legacy_id' => '', 'gateway' => 'Razorpay', 'gateway_txn_id' => 'pay_ABC123', 'amount' => '7900',
                'currency' => 'INR', 'method' => 'card', 'status' => 'Captured', 'paid_at' => now()->subDays(3)->format('Y-m-d H:i:s'), 'card_last4' => '1111', 'cvv' => '123'],
            ['legacy_id' => 'P2', 'booking_legacy_id' => '', 'owner_type' => 'agent', 'owner_legacy_id' => 'A1', 'gateway' => 'bank', 'gateway_txn_id' => 'UTR998877', 'amount' => '10000',
                'currency' => 'INR', 'method' => 'netbanking', 'status' => 'success', 'paid_at' => '2024-04-01 11:00', 'card_last4' => '', 'cvv' => ''],
        ]);
        $this->write('wallet_transactions', [
            ['legacy_id' => 'T1', 'owner_type' => 'agent', 'owner_legacy_id' => 'A1', 'entry_type' => 'credit', 'amount' => '10000', 'balance_after' => '12000', 'type' => 'topup', 'booking_legacy_id' => '', 'remarks' => 'Bank deposit', 'reference' => 'UTR998877', 'created_at' => '2024-04-01 11:00'],
            ['legacy_id' => 'T2', 'owner_type' => 'agent', 'owner_legacy_id' => 'A1', 'entry_type' => 'Dr', 'amount' => '5000', 'balance_after' => '7000', 'type' => 'booking', 'booking_legacy_id' => 'B1', 'remarks' => 'Ticket MAA-DEL', 'reference' => '', 'created_at' => $past->format('Y-m-d H:i:s')],
            ['legacy_id' => 'T3', 'owner_type' => 'agent', 'owner_legacy_id' => 'A1', 'entry_type' => 'credit', 'amount' => '50', 'balance_after' => '7050', 'type' => 'commission', 'booking_legacy_id' => 'B1', 'remarks' => '', 'reference' => '', 'created_at' => $past->copy()->addMinute()->format('Y-m-d H:i:s')],
            ['legacy_id' => 'T4', 'owner_type' => 'agent', 'owner_legacy_id' => 'A2', 'entry_type' => 'debit', 'amount' => '900', 'balance_after' => '-900', 'type' => 'booking', 'booking_legacy_id' => 'B3', 'remarks' => '', 'reference' => '', 'created_at' => '2024-06-01 08:00'],
            ['legacy_id' => 'T5', 'owner_type' => 'agent', 'owner_legacy_id' => 'A2', 'entry_type' => 'credit', 'amount' => '900', 'balance_after' => '0', 'type' => 'refund', 'booking_legacy_id' => 'B3', 'remarks' => 'Cancelled', 'reference' => '', 'created_at' => '2024-06-02 10:00'],
            ['legacy_id' => 'T6', 'owner_type' => 'customer', 'owner_legacy_id' => 'C1', 'entry_type' => 'credit', 'amount' => '150.50', 'balance_after' => '', 'type' => 'cashback', 'booking_legacy_id' => '', 'remarks' => 'Cashback', 'reference' => '', 'created_at' => '2024-02-01'],
        ]);
        $this->write('wallet_balances', [
            ['owner_type' => 'agent', 'owner_legacy_id' => 'A1', 'balance' => '7050.00', 'credit_limit' => '5000', 'currency' => 'INR'],
            ['owner_type' => 'agent', 'owner_legacy_id' => 'A2', 'balance' => '0', 'credit_limit' => '', 'currency' => 'INR'],
            ['owner_type' => 'customer', 'owner_legacy_id' => 'C1', 'balance' => '150.50', 'credit_limit' => '', 'currency' => 'INR'],
            ['owner_type' => 'customer', 'owner_legacy_id' => 'C2', 'balance' => '75', 'credit_limit' => '', 'currency' => 'INR'],
        ]);
    }

    protected function import(array $extra = []): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('legacy:import', array_merge(['dir' => $this->dir, '--commit' => true, '--skip-backup' => true], $extra));
    }

    protected function a1(): Tenant
    {
        return Tenant::query()->where('name', 'Sri Balaji Travels')->firstOrFail();
    }

    public function test_dry_run_checks_everything_and_writes_nothing(): void
    {
        $this->fixture();
        $tenants = Tenant::query()->count();

        $this->artisan('legacy:import', ['dir' => $this->dir])
            ->expectsOutputToContain('All checks passed. Nothing was written (dry run)')
            ->assertSuccessful();

        $this->assertSame($tenants, Tenant::query()->count());
        $this->assertSame(0, Booking::withoutTenantScope()->count());
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(0, DB::table('legacy_import_map')->count());
        $this->assertSame('dry_run', DB::table('legacy_import_batches')->value('status'));
    }

    public function test_import_brings_agents_customers_bookings_payments_and_wallets_over_exactly(): void
    {
        $this->fixture();
        $here = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'here@example.test', 'name' => 'Signed up already']);

        $this->import()->expectsOutputToContain('Every wallet matches the old portal to the paisa')->assertSuccessful();

        // Agents: hierarchy, status, tax ids, login with the old bcrypt password.
        $a1 = $this->a1();
        $a2 = Tenant::query()->where('name', 'Kumar Tours')->firstOrFail();
        $this->assertSame(Tenant::TYPE_AGENT, $a1->type);
        $this->assertSame((int) $this->master->id, (int) $a1->parent_tenant_id);
        $this->assertSame((int) $a1->id, (int) $a2->parent_tenant_id);
        $this->assertSame(Tenant::STATUS_SUSPENDED, $a2->status);
        $this->assertSame('33ABCDE1234F1Z5', $a1->business_registration_no);
        $this->assertNull($a2->business_registration_no);
        $this->assertSame('2024-03-15 10:30:00', $a1->created_at->format('Y-m-d H:i:s'));
        $this->assertTrue(DB::table('tenant_hierarchy_closure')->where('ancestor_tenant_id', $a1->id)->where('descendant_tenant_id', $a2->id)->where('depth', 1)->exists());
        $admin = User::query()->where('tenant_id', $a1->id)->firstOrFail();
        $this->assertSame('balaji@example.test', $admin->email);
        $this->assertSame(User::ROLE_AGENT, $admin->role);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('agentpass1', $admin->password_hash));
        $this->postJson('/api/auth/login', ['email' => 'balaji@example.test', 'password' => 'agentpass1'])->assertOk();

        // Customer who already signed up here is linked, not duplicated.
        $this->assertSame(1, User::query()->whereRaw('LOWER(email) = ?', ['here@example.test'])->count());
        $this->assertSame('Signed up already', $here->fresh()->name);

        // Wallets: every balance, every entry, running balances, old dates, no notifications.
        $w1 = Wallet::withoutTenantScope()->where('owner_type', Wallet::OWNER_TENANT)->where('owner_id', $a1->id)->firstOrFail();
        $this->assertSame('7050.00', (string) $w1->balance);
        $this->assertSame('5000.00', (string) $w1->credit_limit);
        $e = WalletLedgerEntry::query()->where('wallet_id', $w1->id)->orderBy('id')->get();
        // Opening 2000 (history starts at 12000 after a 10000 deposit), then T1, T2, T3.
        $this->assertSame(['credit:2000.00:2000.00', 'credit:10000.00:12000.00', 'debit:5000.00:7000.00', 'credit:50.00:7050.00'],
            $e->map(fn ($x) => "{$x->entry_type}:{$x->amount}:{$x->running_balance}")->all());
        $this->assertSame(WalletLedgerEntry::REF_ADJUSTMENT, $e[0]->reference_type);
        $this->assertSame('Opening balance on old portal', $e[0]->remarks);
        $this->assertSame('2024-04-01 11:00:00', $e[1]->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('Old portal: Bank deposit [UTR998877]', $e[1]->remarks);
        $b1 = Booking::withoutTenantScope()->where('booking_code', 'MI-FL-1001')->firstOrFail();
        $this->assertSame(WalletLedgerEntry::REF_BOOKING_PAYMENT, $e[2]->reference_type);
        $this->assertSame((int) $b1->id, (int) $e[2]->reference_id);
        $this->assertSame(WalletLedgerEntry::REF_COMMISSION_PAYOUT, $e[3]->reference_type);
        $w2 = Wallet::withoutTenantScope()->where('owner_type', Wallet::OWNER_TENANT)->where('owner_id', $a2->id)->firstOrFail();
        $this->assertSame('0.00', (string) $w2->balance);
        $this->assertSame(['-900.00', '0.00'], WalletLedgerEntry::query()->where('wallet_id', $w2->id)->orderBy('id')->pluck('running_balance')->map(fn ($v) => (string) $v)->all());
        $asha = User::query()->where('email', 'asha@example.test')->firstOrFail();
        $this->assertSame('150.50', (string) Wallet::withoutTenantScope()->where('owner_type', 'user')->where('owner_id', $asha->id)->value('balance'));
        // C2 had no history: one "brought forward" entry on the existing account.
        $hereWallet = Wallet::withoutTenantScope()->where('owner_type', 'user')->where('owner_id', $here->id)->firstOrFail();
        $this->assertSame('75.00', (string) $hereWallet->balance);
        $this->assertSame('Balance brought forward from old portal', WalletLedgerEntry::query()->where('wallet_id', $hereWallet->id)->value('remarks'));
        foreach (Wallet::withoutTenantScope()->get() as $w) {
            $this->assertSame((string) $w->balance, app(WalletService::class)->reconcileBalance($w), "wallet {$w->id} ledger must add up");
        }
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();

        // Bookings: owner, money, dates, history, passengers.
        $this->assertSame((int) $a1->id, (int) $b1->tenant_id);
        $this->assertSame((int) $a1->id, (int) $b1->agent_tenant_id);
        $this->assertSame(Booking::CHANNEL_AGENT, $b1->channel);
        $this->assertSame((int) $admin->id, (int) $b1->created_by_user_id);
        $this->assertSame('multiicon', $b1->imported_from);
        $this->assertSame(Booking::STATUS_TICKETED, $b1->status);
        $this->assertSame(['4800.00', '4500.00', '300.00', '50.00', '200.00', '5000.00'],
            [(string) $b1->gross_amount, (string) $b1->supplier_net_amount, (string) $b1->markup_amount, (string) $b1->commission_amount, (string) $b1->extras_amount, (string) $b1->total_amount]);
        $this->assertSame('INV/23-24/0042', $b1->metadata['legacy']['invoice_number']);
        $this->assertSame('0981234567897', $b1->metadata['legacy']['ticket_numbers'], 'ticket numbers are never masked');
        $this->assertSame('paid by card XXXX1111', $b1->metadata['legacy']['notes'], 'card numbers inside text are masked');
        $this->assertSame('MAA', $b1->segments()->first()->origin);
        $pax = $b1->passengers()->first();
        $this->assertSame(['Ravi', 'Kumar', 'male'], [$pax->first_name, $pax->last_name, $pax->gender]);
        $this->assertNull($pax->passport_number, 'past trip: passport not kept');
        $b2 = Booking::withoutTenantScope()->where('created_by_user_id', $asha->id)->where('module', 'hotel')->firstOrFail();
        $this->assertSame('OLD-B2', $b2->booking_code);
        $this->assertSame('Z7654321', $b2->passengers()->first()->passport_number, 'upcoming trip: passport kept (encrypted)');
        $this->assertSame('8000.00', (string) $b2->gross_amount);
        $this->assertSame(Booking::CHANNEL_DIRECT, $b2->channel);
        $b3 = Booking::withoutTenantScope()->where('booking_code', 'MI-BU-7')->firstOrFail();
        $this->assertSame(Booking::STATUS_CANCELLED, $b3->status);
        $this->assertSame([[null, 'confirmed'], ['confirmed', 'cancelled']], $b3->statusHistory()->orderBy('id')->get()->map(fn ($h) => [$h->from_status, $h->to_status])->all());
        $this->assertSame('2024-06-01', $b3->created_at->toDateString());
        $b4 = Booking::withoutTenantScope()->where('module', 'visa')->firstOrFail();
        $this->assertSame((int) $asha->id, (int) $b4->created_by_user_id, 'guest booking found its customer by email');
        $this->assertSame(Booking::STATUS_CANCELLED, $b4->status, 'unpaid hold on the old portal cannot be paid here');

        // Payments: no card data, just last 4.
        $p1 = PaymentTransaction::withoutTenantScope()->where('booking_id', $b2->id)->firstOrFail();
        $this->assertSame(['razorpay', 'success', 'pay_ABC123', '1111'], [$p1->gateway, $p1->status, $p1->gateway_payment_id, $p1->raw_gateway_response['legacy']['card_last4']]);
        $this->assertStringNotContainsString('123', json_encode(array_diff_key($p1->raw_gateway_response['legacy'], ['id' => 1])));
        $this->assertSame((int) $a1->id, (int) PaymentTransaction::withoutTenantScope()->where('gateway_payment_id', 'UTR998877')->value('tenant_id'));

        // Agent sees their bookings and wallet statement in the new portal.
        Sanctum::actingAs($admin, ['*']);
        $codes = collect($this->getJson('/api/my-bookings')->assertOk()->json('data'))->pluck('booking_code')->all();
        $this->assertContains('MI-FL-1001', $codes);
        $this->assertContains('MI-BU-7', $codes, 'parent agent sees the sub-agent booking');
        $this->getJson('/api/wallet/tenant/statement')->assertOk()->assertJsonFragment(['remarks' => 'Old portal: Bank deposit [UTR998877]']);

        // Customer sees her history, marked as from the old portal.
        Sanctum::actingAs($asha, ['*']);
        $rows = collect($this->getJson('/api/my-bookings')->assertOk()->json('data'));
        $this->assertCount(2, $rows);
        $hotel = $rows->firstWhere('module', 'hotel');
        $this->assertTrue($hotel['from_old_portal']);
        $this->assertNull($hotel['invoice_url']);
        $this->assertFalse($hotel['can_cancel']);
    }

    public function test_rerun_is_idempotent_and_final_sync_adds_only_what_is_new(): void
    {
        $this->fixture();
        $this->import()->assertSuccessful();
        $counts = fn () => [Tenant::query()->count(), User::query()->count(), Booking::withoutTenantScope()->count(), PaymentTransaction::withoutTenantScope()->count(), WalletLedgerEntry::query()->count()];
        $before = $counts();

        $this->import()->assertSuccessful();
        $this->assertSame($before, $counts(), 'second run changes nothing');

        // Cut-over day: the agent made one more booking, was charged, and B2 got cancelled + refunded.
        $bookings = array_map(fn ($r) => str_getcsv($r, ',', '"', '\\'), file("{$this->dir}/bookings.csv", FILE_IGNORE_NEW_LINES));
        $head = array_shift($bookings);
        $rows = array_map(fn ($r) => array_combine($head, $r), $bookings);
        $new = $rows[0];
        $new['legacy_id'] = 'B5';
        $new['booking_code'] = 'MI-FL-1002';
        $new['booked_at'] = now()->subHour()->format('Y-m-d H:i:s');
        $new['total_amount'] = '3000';
        $new['supplier_amount'] = '2800';
        $new['extras_amount'] = '0';
        $rows[] = $new;
        $rows[1]['status'] = 'cancelled';
        $rows[1]['cancelled_at'] = now()->subMinutes(30)->format('Y-m-d H:i:s');
        $this->write('bookings', $rows);
        $tx = array_map(fn ($r) => str_getcsv($r, ',', '"', '\\'), file("{$this->dir}/wallet_transactions.csv", FILE_IGNORE_NEW_LINES));
        $th = array_shift($tx);
        $txRows = array_map(fn ($r) => array_combine($th, $r), $tx);
        $txRows[] = ['legacy_id' => 'T7', 'owner_type' => 'agent', 'owner_legacy_id' => 'A1', 'entry_type' => 'debit', 'amount' => '3000', 'balance_after' => '4050', 'type' => 'booking', 'booking_legacy_id' => 'B5', 'remarks' => '', 'reference' => '', 'created_at' => now()->subHour()->format('Y-m-d H:i:s')];
        $txRows[] = ['legacy_id' => 'T8', 'owner_type' => 'customer', 'owner_legacy_id' => 'C1', 'entry_type' => 'credit', 'amount' => '7900', 'balance_after' => '8050.50', 'type' => 'refund', 'booking_legacy_id' => 'B2', 'remarks' => '', 'reference' => '', 'created_at' => now()->subMinutes(30)->format('Y-m-d H:i:s')];
        $this->write('wallet_transactions', $txRows);
        $this->write('wallet_balances', [
            ['owner_type' => 'agent', 'owner_legacy_id' => 'A1', 'balance' => '4050', 'credit_limit' => '5000', 'currency' => 'INR'],
            ['owner_type' => 'agent', 'owner_legacy_id' => 'A2', 'balance' => '0', 'credit_limit' => '', 'currency' => 'INR'],
            ['owner_type' => 'customer', 'owner_legacy_id' => 'C1', 'balance' => '8050.50', 'credit_limit' => '', 'currency' => 'INR'],
            ['owner_type' => 'customer', 'owner_legacy_id' => 'C2', 'balance' => '75', 'credit_limit' => '', 'currency' => 'INR'],
        ]);

        $this->import()->assertSuccessful();
        [$t, $u, $b, $p, $l] = $counts();
        $this->assertSame([$before[0], $before[1], $before[2] + 1, $before[3], $before[4] + 2], [$t, $u, $b, $p, $l]);
        $this->assertSame('4050.00', (string) Wallet::withoutTenantScope()->where('owner_type', 'tenant')->where('owner_id', $this->a1()->id)->value('balance'));
        $b2 = Booking::withoutTenantScope()->where('booking_code', 'OLD-B2')->firstOrFail();
        $this->assertSame(Booking::STATUS_CANCELLED, $b2->status);
        $this->assertSame('cancelled', $b2->statusHistory()->reorder()->latest('id')->value('to_status'));

        $this->artisan('legacy:reconcile', ['dir' => $this->dir])->expectsOutputToContain('Everything matches the old portal export')->assertSuccessful();
    }

    public function test_a_wallet_that_does_not_add_up_stops_the_whole_import(): void
    {
        $this->fixture();
        $this->write('wallet_balances', [
            ['owner_type' => 'agent', 'owner_legacy_id' => 'A1', 'balance' => '7050.01', 'credit_limit' => '', 'currency' => 'INR'],
        ]);
        $tenants = Tenant::query()->count();

        $this->import()
            ->expectsOutputToContain('history sums to 7050.00 but the old portal\'s closing balance is 7050.01')
            ->expectsOutputToContain('Nothing was written')
            ->assertFailed();
        $this->assertSame($tenants, Tenant::query()->count());
        $this->assertSame(0, Booking::withoutTenantScope()->count());
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame('failed', DB::table('legacy_import_batches')->value('status'));

        // Explicitly allowed: a dated correction entry makes it match, and says so.
        $this->import(['--allow-balance-adjustment' => true])->assertSuccessful();
        $w = Wallet::withoutTenantScope()->where('owner_type', 'tenant')->where('owner_id', $this->a1()->id)->firstOrFail();
        $this->assertSame('7050.01', (string) $w->balance);
        $this->assertSame('Correction to match old portal closing balance', WalletLedgerEntry::query()->where('wallet_id', $w->id)->latest('id')->value('remarks'));
    }

    public function test_a_wrong_running_balance_in_the_history_stops_the_import(): void
    {
        $this->fixture();
        $this->write('wallet_transactions', [
            ['legacy_id' => 'T1', 'owner_type' => 'agent', 'owner_legacy_id' => 'A1', 'entry_type' => 'credit', 'amount' => '7000', 'balance_after' => '7000', 'type' => 'topup', 'booking_legacy_id' => '', 'remarks' => '', 'reference' => '', 'created_at' => '2024-04-01'],
            ['legacy_id' => 'T2', 'owner_type' => 'agent', 'owner_legacy_id' => 'A1', 'entry_type' => 'credit', 'amount' => '50', 'balance_after' => '7100', 'type' => 'topup', 'booking_legacy_id' => '', 'remarks' => '', 'reference' => '', 'created_at' => '2024-04-02'],
        ]);
        $this->write('wallet_balances', [['owner_type' => 'agent', 'owner_legacy_id' => 'A1', 'balance' => '7050', 'credit_limit' => '', 'currency' => 'INR']]);

        $this->import()->expectsOutputToContain('running balance differs from the old portal at 1 row(s), first: T2')->assertFailed();
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_bad_rows_are_reported_and_nothing_is_written(): void
    {
        $this->fixture();
        $this->write('bookings', [
            ['legacy_id' => 'X1', 'agent_legacy_id' => 'A9', 'module' => 'flight', 'status' => 'ticketed', 'booked_at' => '2024-01-01', 'total_amount' => '100', 'travel_date_start' => '2024-01-02'],
            ['legacy_id' => 'X2', 'agent_legacy_id' => 'A1', 'module' => 'recharge', 'status' => 'ticketed', 'booked_at' => '2024-01-01', 'total_amount' => '100', 'travel_date_start' => '2024-01-02'],
            ['legacy_id' => 'X3', 'agent_legacy_id' => 'A1', 'module' => 'flight', 'status' => 'weird', 'booked_at' => '2024-01-01', 'total_amount' => '100', 'travel_date_start' => '2024-01-02'],
            ['legacy_id' => 'X4', 'agent_legacy_id' => 'A1', 'module' => 'flight', 'status' => 'ticketed', 'booked_at' => '2024-01-01', 'total_amount' => '10.555', 'travel_date_start' => '2024-01-02'],
        ]);
        $this->write('wallet_transactions', [['legacy_id' => 'T1', 'owner_type' => 'agent', 'owner_legacy_id' => 'A1', 'entry_type' => 'credit', 'amount' => '7050', 'balance_after' => '', 'type' => 'topup', 'booking_legacy_id' => '', 'remarks' => '', 'reference' => '', 'created_at' => '2024-04-01']]);
        $this->write('wallet_balances', [['owner_type' => 'agent', 'owner_legacy_id' => 'A1', 'balance' => '7050', 'credit_limit' => '', 'currency' => 'INR']]);

        $this->import()
            ->expectsOutputToContain('agent A9 not found')
            ->expectsOutputToContain('service "recharge" is not one we sell')
            ->expectsOutputToContain('unknown status "weird"')
            ->expectsOutputToContain('not a money amount: "10.555"')
            ->assertFailed();
        $this->assertSame(0, Booking::withoutTenantScope()->count());
    }

    public function test_wallet_already_used_on_the_new_portal_is_not_overwritten(): void
    {
        $this->fixture();
        $this->import()->assertSuccessful();
        $w = Wallet::withoutTenantScope()->where('owner_type', 'tenant')->where('owner_id', $this->a1()->id)->firstOrFail();
        app(WalletService::class)->credit($w, '100.00', WalletLedgerEntry::REF_TOPUP, null, 'new portal top-up');
        $this->write('wallet_transactions', [['legacy_id' => 'T9', 'owner_type' => 'agent', 'owner_legacy_id' => 'A1', 'entry_type' => 'credit', 'amount' => '1', 'balance_after' => '', 'type' => 'topup', 'booking_legacy_id' => '', 'remarks' => '', 'reference' => '', 'created_at' => now()->toDateTimeString()]]);
        $this->write('wallet_balances', [['owner_type' => 'agent', 'owner_legacy_id' => 'A1', 'balance' => '7051', 'credit_limit' => '', 'currency' => 'INR']]);

        $this->import()->expectsOutputToContain('already has 1 entries made on the new portal')->assertFailed();
        $this->assertSame('7150.00', (string) $w->fresh()->balance);
    }

    public function test_imported_bookings_are_left_alone_by_jobs_and_money_actions(): void
    {
        $this->fixture();
        // Trips that end today/tomorrow so every job would normally pick them up.
        $rows = [['legacy_id' => 'J1', 'customer_legacy_id' => 'C1', 'module' => 'flight', 'status' => 'ticketed', 'booked_at' => now()->subDays(10)->toDateTimeString(),
            'travel_date_start' => now()->addDay()->toDateString(), 'total_amount' => '4000', 'supplier_ref' => 'PNRJ1', 'invoice_number' => 'OLD-77'],
            ['legacy_id' => 'J2', 'customer_legacy_id' => 'C1', 'module' => 'hotel', 'status' => 'confirmed', 'booked_at' => now()->subDays(20)->toDateTimeString(),
                'travel_date_start' => now()->subDays(9)->toDateString(), 'total_amount' => '3000', 'supplier_ref' => 'H1', 'invoice_number' => '']];
        $this->write('bookings', $rows);
        unlink("{$this->dir}/passengers.csv");
        unlink("{$this->dir}/payments.csv");
        $this->import()->assertSuccessful();
        $asha = User::query()->where('email', 'asha@example.test')->firstOrFail();
        $j1 = Booking::withoutTenantScope()->where('booking_code', 'OLD-J1')->firstOrFail();

        // Jobs: no reminders/review mails/points/auto-ticketing/stuck alerts.
        $j2 = Booking::withoutTenantScope()->where('booking_code', 'OLD-J2')->firstOrFail();
        foreach (['notifications:trip-reminders', 'reviews:send-requests', 'loyalty:credit-trips', 'bookings:ticketing-alerts', 'payments:reconcile', 'bookings:expire-holds', 'notifications:payment-pending', 'workflows:run'] as $cmd) {
            $this->artisan($cmd)->assertSuccessful();
        }
        $this->assertSame(0, app(LoyaltyService::class)->creditCompletedTrips(45));
        $this->assertSame(0, DB::table('loyalty_points')->count());
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
        $this->assertSame(Booking::STATUS_TICKETED, $j1->fresh()->status);
        $this->assertArrayNotHasKey('trip_reminder_sent_at', $j1->fresh()->metadata);
        $this->assertArrayNotHasKey('review_requested_at', $j2->fresh()->metadata);
        // Proof the jobs would have picked these trips up if they were new-portal bookings.
        Booking::withoutTenantScope()->whereIn('id', [$j1->id, $j2->id])->update(['imported_from' => null]);
        $this->artisan('notifications:trip-reminders')->assertSuccessful();
        $this->artisan('reviews:send-requests')->assertSuccessful();
        $this->assertArrayHasKey('trip_reminder_sent_at', $j1->fresh()->metadata);
        $this->assertArrayHasKey('review_requested_at', $j2->fresh()->metadata);
        Booking::withoutTenantScope()->whereIn('id', [$j1->id, $j2->id])->update(['imported_from' => 'multiicon']);
        $j1 = $j1->fresh();

        // No new GST invoice number, ever.
        $this->assertThrows(fn () => app(TaxService::class)->invoiceFor($j1), \App\Domains\LegacyImport\Exceptions\ImportedBookingInvoiceException::class);
        $this->assertSame(0, DB::table('invoice_documents')->count());
        Sanctum::actingAs($asha, ['*']);
        $this->getJson("/api/bookings/{$j1->id}/invoice.pdf")->assertStatus(409)->assertJsonFragment(['legacy_invoice_number' => 'OLD-77']);

        // No online self-cancel refund.
        $this->postJson("/api/my-bookings/{$j1->id}/cancel")->assertStatus(422)->assertJsonFragment(['message' => 'This booking was made on our old website. Please raise a support ticket and our team will cancel it for you.']);
        $this->assertSame(Booking::STATUS_TICKETED, $j1->fresh()->status);
        $this->assertSame('150.50', (string) Wallet::withoutTenantScope()->where('owner_type', 'user')->where('owner_id', $asha->id)->value('balance'));

        // A partner admin cannot refund it either; FyndMyTrip staff can still act (deliberately).
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL);
        $partner = $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN);
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        Sanctum::actingAs($partner, ['*']);
        $this->postJson("/api/reports/bookings/{$j1->id}/refunds", ['method' => 'wallet', 'amount' => 100])
            ->assertStatus(422)->assertJsonFragment(['message' => 'This booking was made on our old website. Please ask FyndMyTrip support to change, cancel or refund it.']);
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        Sanctum::actingAs($staff, ['*']);
        $res = $this->postJson("/api/reports/bookings/{$j1->id}/refunds", ['method' => 'bank_transfer', 'amount' => 0]);
        $this->assertNotSame('This booking was made on our old website. Please ask FyndMyTrip support to change, cancel or refund it.', $res->json('message'), 'staff are not blocked');
    }

    public function test_imported_bookings_open_in_detail_and_documents_without_errors(): void
    {
        $this->fixture();
        $this->import()->assertSuccessful();
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $admin = User::query()->where('email', 'balaji@example.test')->firstOrFail();
        $b1 = Booking::withoutTenantScope()->where('booking_code', 'MI-FL-1001')->firstOrFail();
        Sanctum::actingAs($admin, ['*']);
        $this->getJson("/api/reports/bookings/{$b1->id}")->assertOk()->assertJsonFragment(['booking_code' => 'MI-FL-1001']);
        $pdf = $this->get("/api/flights/bookings/{$b1->id}/ticket.pdf");
        $this->assertContains($pdf->status(), [200, 404, 409, 422], 'ticket PDF must not crash: '.$pdf->status());

        $asha = User::query()->where('email', 'asha@example.test')->firstOrFail();
        $b2 = Booking::withoutTenantScope()->where('booking_code', 'OLD-B2')->firstOrFail();
        Sanctum::actingAs($asha, ['*']);
        $v = $this->get("/api/hotels/bookings/{$b2->id}/voucher.pdf");
        $this->assertContains($v->status(), [200, 404, 409, 422], 'voucher PDF must not crash: '.$v->status());
        $m = $this->getJson("/api/my-bookings/{$b2->id}/manage")->assertOk();
        $this->assertNull($m->json('data.invoice_url') ?? $m->json('invoice_url'));
        // The way to change/cancel an old booking: a request to our support team.
        $type = collect($m->json('data.change_types') ?? $m->json('change_types') ?? [])->pluck('type')->first() ?? 'other';
        $cr = $this->postJson("/api/my-bookings/{$b2->id}/change-requests", ['type' => $type, 'details' => 'Please move my old booking', 'new_date' => now()->addDays(40)->toDateString()]);
        $this->assertLessThan(300, $cr->status(), 'change request to support works: '.$cr->getContent());
    }

    public function test_card_columns_are_dropped_and_card_numbers_masked(): void
    {
        $this->fixture();
        $this->artisan('legacy:import', ['dir' => $this->dir])
            ->expectsOutputToContain('Card columns dropped (never imported): agents.card_number, payments.cvv')
            ->expectsOutputToContain('Card numbers masked inside other fields: 1')
            ->assertSuccessful();

        $r = new \App\Domains\LegacyImport\Services\StagingReader($this->dir);
        $this->assertSame('card XXXX4444 ok', $r->maskCards('card 5555 5555 5555 4444 ok'));
        $this->assertSame('card XXXX4444 ok', $r->maskCards('card 5555-5555-5555-4444 ok'));
        $this->assertSame('phone 9840012345 ok', $r->maskCards('phone 9840012345 ok'));
        $this->assertSame('ref 4111111111111112', $r->maskCards('ref 4111111111111112'), 'fails Luhn: not a card');
    }

    public function test_rollback_removes_exactly_what_the_batch_created(): void
    {
        $this->fixture();
        $here = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'here@example.test']);
        $before = [Tenant::query()->count(), User::query()->count()];
        $this->import()->assertSuccessful();
        $batch = (int) DB::table('legacy_import_batches')->where('status', 'done')->value('id');

        $this->artisan('legacy:rollback', ['batch' => $batch])->expectsOutputToContain('Add --force')->assertSuccessful();
        $this->assertGreaterThan(0, Booking::withoutTenantScope()->count());

        $this->artisan('legacy:rollback', ['batch' => $batch, '--force' => true])->assertSuccessful();
        $this->assertSame($before, [Tenant::query()->count(), User::query()->count()]);
        $this->assertSame(0, Booking::withoutTenantScope()->withTrashed()->count());
        $this->assertSame(0, PaymentTransaction::withoutTenantScope()->count());
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertNotNull($here->fresh(), 'a linked account that existed before is never deleted');
        $this->assertSame('0.00', (string) Wallet::withoutTenantScope()->where('owner_type', 'user')->where('owner_id', $here->id)->value('balance'));
        $this->assertSame(0, DB::table('legacy_import_map')->count());

        // And it can be imported again cleanly.
        $this->import()->assertSuccessful();
    }
}

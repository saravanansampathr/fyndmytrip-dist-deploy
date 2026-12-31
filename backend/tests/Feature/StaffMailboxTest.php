<?php

namespace Tests\Feature;

use App\Domains\Mailbox\Models\StaffMailbox;
use App\Domains\Mailbox\Support\ImapClient;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Staff mailbox inside the portal (Dec 31 2026): own webmail only, password never shown. */
class StaffMailboxTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected User $owner;

    protected User $staff;

    protected User $agent;

    protected FakeImap $imap;

    protected FakeSmtp $smtp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $master = $this->createMasterTenant();
        $this->owner = $this->createUserForTenant($master, User::ROLE_SUPER_ADMIN);
        $this->staff = $this->createUserForTenant($master, User::ROLE_STAFF, ['name' => 'Amirtha']);
        $this->agent = $this->createUserForTenant($this->createChildTenant($master, Tenant::TYPE_AGENT), User::ROLE_AGENT);
        $this->imap = new FakeImap;
        $this->smtp = new FakeSmtp;
        $this->app->instance('mailbox.imap', $this->imap);
        $this->app->instance('mailbox.smtp', $this->smtp);
    }

    protected function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user->fresh(), ['*']);

        return $this;
    }

    protected function connectStaff(): void
    {
        $this->as($this->owner)->putJson('/api/mailbox/defaults', ['imap_host' => 'mail.fyndmytrip.com', 'smtp_host' => 'mail.fyndmytrip.com'])->assertOk();
        $this->as($this->staff)->putJson('/api/mailbox/settings', ['email' => 'amirtha@fyndmytrip.com', 'password' => 'right-pass'])->assertOk();
    }

    public function test_staff_connects_own_mailbox_and_the_password_is_never_shown(): void
    {
        $this->as($this->owner)->putJson('/api/mailbox/defaults', ['imap_host' => 'mail.fyndmytrip.com', 'smtp_host' => 'mail.fyndmytrip.com'])->assertOk();
        $this->as($this->staff)->putJson('/api/mailbox/defaults', ['imap_host' => 'evil.example.com'])->assertForbidden();

        $this->as($this->staff)->putJson('/api/mailbox/settings', ['email' => 'amirtha@fyndmytrip.com', 'password' => 'wrong'])->assertStatus(422)
            ->assertJsonPath('message', 'The mail server did not accept the email address or password.');
        $this->assertSame(0, StaffMailbox::query()->count());

        $res = $this->as($this->staff)->putJson('/api/mailbox/settings', ['email' => 'amirtha@fyndmytrip.com', 'password' => 'right-pass'])->assertOk();
        $this->assertStringNotContainsString('right-pass', $res->getContent());
        $this->assertSame('mail.fyndmytrip.com', $res->json('data.imap_host'));
        $box = StaffMailbox::query()->firstOrFail();
        $this->assertNotSame('right-pass', $box->getRawOriginal('password_encrypted')); // encrypted at rest
        $this->assertSame('right-pass', $box->password_encrypted);
        $get = $this->as($this->staff)->getJson('/api/mailbox/settings')->assertOk()->assertJsonPath('data.password_set', true);
        $this->assertStringNotContainsString('right-pass', $get->getContent());

        // Changing the signature keeps the saved password.
        $this->as($this->staff)->putJson('/api/mailbox/settings', ['email' => 'amirtha@fyndmytrip.com', 'signature' => 'Amirtha, FyndMyTrip'])->assertOk();
        $this->assertSame('right-pass', $box->fresh()->password_encrypted);
    }

    public function test_only_mail_ports_and_listed_servers_are_used(): void
    {
        $this->as($this->staff)->putJson('/api/mailbox/settings', ['email' => 'a@b.com', 'password' => 'right-pass', 'imap_host' => 'mail.b.com', 'imap_port' => 6379, 'smtp_host' => 'mail.b.com'])->assertStatus(422);
        $this->as($this->staff)->putJson('/api/mailbox/settings', ['email' => 'a@b.com', 'password' => 'right-pass', 'imap_host' => '127.0.0.1', 'smtp_host' => 'mail.b.com'])->assertStatus(422);
        $this->as($this->staff)->putJson('/api/mailbox/settings', ['email' => 'a@b.com', 'password' => 'right-pass', 'imap_host' => 'mail.b.com', 'smtp_host' => 'mail.b.com', 'imap_encryption' => 'none'])->assertStatus(422);
        $this->as($this->owner)->putJson('/api/mailbox/defaults', ['allowed_hosts' => ['mail.fyndmytrip.com']])->assertOk();
        $this->as($this->staff)->putJson('/api/mailbox/settings', ['email' => 'a@b.com', 'password' => 'right-pass', 'imap_host' => 'mail.b.com', 'smtp_host' => 'mail.b.com'])->assertStatus(422)
            ->assertJsonFragment(['message' => 'This mail server is not on the list your admin allows: mail.fyndmytrip.com.']);
    }

    public function test_reading_folders_messages_and_attachments_is_own_mailbox_only(): void
    {
        $this->connectStaff();
        $this->as($this->staff)->getJson('/api/mailbox/folders')->assertOk()->assertJsonPath('data.0.role', 'inbox')->assertJsonPath('data.1.role', 'sent');
        $this->as($this->staff)->getJson('/api/mailbox/messages?folder=INBOX')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.subject', 'Refund for FMT01')->assertJsonPath('data.0.seen', false);
        $this->as($this->staff)->getJson('/api/mailbox/messages/5?folder=INBOX')->assertOk()->assertJsonPath('data.text', 'Please refund.')
            ->assertJsonPath('data.attachments.0.filename', 'ticket.pdf');
        $this->assertContains(['seen', 5], $this->imap->log);
        $file = $this->as($this->staff)->get('/api/mailbox/messages/5/attachments/0?folder=INBOX')->assertOk();
        $this->assertSame('%PDF', $file->getContent());
        $this->assertStringContainsString('attachment;', $file->headers->get('Content-Disposition'));

        // Nobody else reads it: the super admin and the agent have no mailbox, and there is no route to someone else's mail.
        $this->as($this->owner)->getJson('/api/mailbox/messages?folder=INBOX')->assertNotFound();
        $this->as($this->agent)->getJson('/api/mailbox/messages?folder=INBOX')->assertNotFound();
        $traveller = $this->createUserForTenant(Tenant::query()->where('type', Tenant::TYPE_MASTER)->first(), User::ROLE_CUSTOMER);
        $this->as($traveller)->getJson('/api/mailbox/settings')->assertForbidden();
    }

    public function test_send_goes_through_own_smtp_and_is_kept_in_sent(): void
    {
        $this->connectStaff();
        $this->as($this->staff)->postJson('/api/mailbox/send', ['to' => 'not an address', 'subject' => 'x', 'body' => 'y'])->assertStatus(422);
        $this->as($this->staff)->postJson('/api/mailbox/send', ['to' => 'Ravi <ravi@example.com>', 'cc' => 'ops@fyndmytrip.com', 'subject' => 'Re: Refund for FMT01',
            'body' => 'Refund started.', 'in_reply_to' => '<m1@example.com>', 'reply_to_uid' => 5, 'reply_to_folder' => 'INBOX'])->assertOk();
        $this->assertCount(1, $this->smtp->sent);
        $raw = $this->smtp->sent[0];
        $this->assertStringContainsString('From: Amirtha <amirtha@fyndmytrip.com>', $raw);
        $this->assertStringContainsString('In-Reply-To: <m1@example.com>', $raw);
        $this->assertSame('INBOX.Sent', $this->imap->appended[0][0] ?? null);
        $this->assertContains(['answered', 5], $this->imap->log);
    }

    public function test_admin_sets_up_a_login_but_cannot_read_it(): void
    {
        $this->as($this->owner)->putJson('/api/mailbox/defaults', ['imap_host' => 'mail.fyndmytrip.com', 'smtp_host' => 'mail.fyndmytrip.com'])->assertOk();
        $this->as($this->owner)->putJson("/api/mailbox/accounts/{$this->staff->id}", ['email' => 'amirtha@fyndmytrip.com', 'password' => 'right-pass'])->assertOk();
        $list = $this->as($this->owner)->getJson('/api/mailbox/accounts')->assertOk();
        $this->assertStringNotContainsString('right-pass', $list->getContent());
        $this->assertSame('amirtha@fyndmytrip.com', collect($list->json('data'))->firstWhere('id', $this->staff->id)['mailbox']['email']);
        $this->as($this->owner)->getJson('/api/mailbox/messages?folder=INBOX')->assertNotFound(); // still only its own
        $this->as($this->staff)->getJson('/api/mailbox/messages?folder=INBOX')->assertOk();
        // Staff and other partners can't set up someone else's mailbox.
        $this->as($this->staff)->putJson("/api/mailbox/accounts/{$this->owner->id}", ['email' => 'x@fyndmytrip.com', 'password' => 'right-pass'])->assertForbidden();
        $this->as($this->agent)->putJson("/api/mailbox/accounts/{$this->staff->id}", ['email' => 'x@fyndmytrip.com', 'password' => 'right-pass'])->assertForbidden();
        $this->as($this->owner)->deleteJson("/api/mailbox/accounts/{$this->staff->id}")->assertOk();
        $this->assertSame(0, StaffMailbox::query()->count());
    }
}

/** Scripted mail server for the feature tests. */
class FakeImap extends ImapClient
{
    public array $log = [];

    public array $appended = [];

    public function connect(string $host, int $port, string $encryption): void {}

    public function login(string $username, string $password): void
    {
        if ($password !== 'right-pass') {
            throw new \RuntimeException('The mail server did not accept the email address or password.');
        }
        $this->capabilities = ['IMAP4REV1', 'MOVE', 'UIDPLUS'];
    }

    public function logout(): void {}

    public function folders(): array
    {
        return [
            ['name' => 'INBOX.Trash', 'label' => 'INBOX.Trash', 'flags' => ['\\Trash'], 'delimiter' => '.'],
            ['name' => 'INBOX.Sent', 'label' => 'INBOX.Sent', 'flags' => [], 'delimiter' => '.'],
            ['name' => 'INBOX', 'label' => 'INBOX', 'flags' => [], 'delimiter' => '.'],
        ];
    }

    public function select(string $folder, bool $readOnly = false): array
    {
        return ['exists' => 1, 'uidvalidity' => 1];
    }

    public function search(?string $text = null, bool $unseenOnly = false): array
    {
        return [5];
    }

    public function summaries(array $uids): array
    {
        return [5 => ['uid' => 5, 'flags' => [], 'size' => 900, 'date' => '31-Dec-2026 10:00:00 +0530',
            'headers' => "From: Ravi <ravi@example.com>\r\nSubject: Refund for FMT01\r\nContent-Type: multipart/mixed; boundary=X\r\n"]];
    }

    public function raw(int $uid): ?string
    {
        return $uid !== 5 ? null : "From: Ravi <ravi@example.com>\r\nSubject: Refund for FMT01\r\nMessage-ID: <m1@example.com>\r\nContent-Type: multipart/mixed; boundary=X\r\n\r\n"
            ."--X\r\nContent-Type: text/plain\r\n\r\nPlease refund.\r\n--X\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment; filename=ticket.pdf\r\n\r\n%PDF\r\n--X--\r\n";
    }

    public function setFlags(int $uid, array $flags, bool $on): void
    {
        $this->log[] = [strtolower(ltrim($flags[0], '\\')), $uid];
    }

    public function move(int $uid, string $to): void
    {
        $this->log[] = ['move', $uid, $to];
    }

    public function append(string $folder, string $message): void
    {
        $this->appended[] = [$folder, $message];
    }
}

class FakeSmtp implements TransportInterface
{
    public array $sent = [];

    public function send(RawMessage $message, ?\Symfony\Component\Mailer\Envelope $envelope = null): ?SentMessage
    {
        $this->sent[] = $message->toString();

        return null;
    }

    public function __toString(): string
    {
        return 'fake://';
    }
}

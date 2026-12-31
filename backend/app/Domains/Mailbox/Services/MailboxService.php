<?php

namespace App\Domains\Mailbox\Services;

use App\Domains\Mailbox\Models\StaffMailbox;
use App\Domains\Mailbox\Support\ImapClient;
use App\Domains\Mailbox\Support\MimeMessage;
use App\Domains\Settings\Services\SettingsService;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * The staff mailbox (Dec 31 2026): each login reads and sends its own webmail
 * (cPanel or any IMAP/SMTP host) inside the portal. Only the login itself can open
 * its mail; an admin can set the account up but never read it or see the password.
 *
 * Mail servers are reached only on mail ports, only on public addresses, and,
 * when the super admin lists them (Admin settings > mailbox.allowed_hosts), only
 * on those hosts.
 */
class MailboxService
{
    public const PER_PAGE = 25;

    public function __construct(protected SettingsService $settings) {}

    /** Factory, so tests can hand in a scripted IMAP server. */
    public function imapFactory(): ImapClient
    {
        return app()->bound('mailbox.imap') ? app('mailbox.imap') : new ImapClient;
    }

    public function defaults(): array
    {
        return $this->settings->get('mailbox');
    }

    public function forUser(User $user): StaffMailbox
    {
        $box = StaffMailbox::query()->where('user_id', $user->id)->first();
        abort_unless($box, 404, 'Your mailbox is not set up yet. Add your webmail address and password in Mailbox settings.');

        return $box;
    }

    /** Checks a host the way it will be used: allowed list, public address, mail port. */
    public function assertHost(string $host, int $port, array $ports): void
    {
        $host = strtolower(trim($host));
        abort_unless(in_array($port, $ports, true), 422, 'Use a mail port: '.implode(', ', $ports).'.');
        abort_unless((bool) preg_match('/^(?=.{1,191}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host), 422, 'Enter the mail server name, like mail.yourdomain.com.');
        $allowed = array_filter(array_map(fn ($h) => strtolower(trim((string) $h)), (array) ($this->defaults()['allowed_hosts'] ?? [])));
        abort_if($allowed && ! in_array($host, $allowed, true), 422, 'This mail server is not on the list your admin allows: '.implode(', ', $allowed).'.');
        if (app()->runningUnitTests()) {
            return;
        }
        $ips = @gethostbynamel($host) ?: [];
        abort_unless($ips, 422, "{$host} could not be found. Check the mail server name.");
        foreach ($ips as $ip) {
            abort_unless(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false, 422, 'That mail server is on a private network address and cannot be used.');
        }
    }

    public function open(StaffMailbox $box): ImapClient
    {
        $this->assertHost($box->imap_host, $box->imap_port, StaffMailbox::IMAP_PORTS);
        $imap = $this->imapFactory();
        try {
            $imap->connect($box->imap_host, $box->imap_port, $box->imap_encryption);
            $imap->login($box->username, (string) $box->password_encrypted);
        } catch (RuntimeException $e) {
            $box->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 250)])->save();
            $imap->logout();
            abort(422, $e->getMessage());
        }
        $box->forceFill(['last_checked_at' => now(), 'last_error' => null])->save();

        return $imap;
    }

    /** @template T @param callable(ImapClient): T $fn @return T */
    public function with(StaffMailbox $box, callable $fn): mixed
    {
        $imap = $this->open($box);
        try {
            return $fn($imap);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        } finally {
            $imap->logout();
        }
    }

    /** Folders, with the usual ones first and a role (inbox, sent, drafts, trash, junk, archive). */
    public function folders(ImapClient $imap): array
    {
        $order = ['inbox' => 0, 'sent' => 1, 'drafts' => 2, 'archive' => 3, 'junk' => 4, 'trash' => 5];
        $list = array_map(function ($f) {
            $f['role'] = $this->roleOf($f);

            return $f;
        }, $imap->folders());
        usort($list, fn ($a, $b) => [($order[$a['role']] ?? 9), $a['label']] <=> [($order[$b['role']] ?? 9), $b['label']]);

        return $list;
    }

    public function roleOf(array $folder): ?string
    {
        $flags = array_map('strtolower', $folder['flags']);
        foreach (['sent', 'drafts', 'trash', 'junk', 'archive'] as $r) {
            if (in_array('\\'.$r, $flags, true)) {
                return $r;
            }
        }
        $leaf = strtolower(preg_replace('/^.*[.\/]/', '', $folder['name']));

        return match (true) {
            strtoupper($folder['name']) === 'INBOX' => 'inbox',
            in_array($leaf, ['sent', 'sent items', 'sent messages', 'sent mail'], true) => 'sent',
            in_array($leaf, ['drafts', 'draft'], true) => 'drafts',
            in_array($leaf, ['trash', 'deleted', 'deleted items', 'deleted messages', 'bin'], true) => 'trash',
            in_array($leaf, ['spam', 'junk', 'junk e-mail', 'junk email'], true) => 'junk',
            in_array($leaf, ['archive', 'archives'], true) => 'archive',
            default => null,
        };
    }

    public function folderFor(ImapClient $imap, string $role): ?string
    {
        foreach ($this->folders($imap) as $f) {
            if ($f['role'] === $role) {
                return $f['name'];
            }
        }

        return null;
    }

    public function list(ImapClient $imap, string $folder, int $page, ?string $search, bool $unread): array
    {
        $imap->select($folder, true);
        $uids = $imap->search($search, $unread);
        $total = count($uids);
        $slice = array_slice($uids, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $rows = $imap->summaries($slice);
        $data = [];
        foreach ($slice as $uid) {
            if (! isset($rows[$uid])) {
                continue;
            }
            $r = $rows[$uid];
            $h = MimeMessage::headersOf($r['headers']);
            $data[] = [
                'uid' => $uid, 'from' => $h['from'] ?? '', 'to' => $h['to'] ?? '', 'subject' => $h['subject'] ?? '(no subject)',
                'date' => $this->isoDate($h['date'] ?? $r['date']), 'size' => $r['size'],
                'seen' => in_array('\\Seen', $r['flags'], true), 'flagged' => in_array('\\Flagged', $r['flags'], true),
                'answered' => in_array('\\Answered', $r['flags'], true),
                'has_attachments' => (bool) preg_match('#multipart/(mixed|related)#i', $h['content-type'] ?? ''),
            ];
        }

        return ['data' => $data, 'meta' => ['folder' => $folder, 'page' => $page, 'per_page' => self::PER_PAGE, 'total' => $total, 'last_page' => max(1, (int) ceil($total / self::PER_PAGE))]];
    }

    public function read(ImapClient $imap, string $folder, int $uid, bool $markRead = true): array
    {
        $imap->select($folder);
        $raw = $imap->raw($uid);
        abort_if($raw === null, 404, 'That email is no longer in this folder.');
        if ($markRead) {
            $imap->setFlags($uid, ['\\Seen'], true);
        }
        $m = MimeMessage::parse($raw);

        return [
            'uid' => $uid, 'folder' => $folder,
            'from' => $m->header('from'), 'to' => $m->header('to'), 'cc' => $m->header('cc'), 'reply_to' => $m->header('reply-to'),
            'subject' => $m->header('subject') ?? '(no subject)', 'date' => $this->isoDate($m->header('date')),
            'message_id' => $m->header('message-id'), 'references' => $m->header('references'),
            'text' => $m->text ?? ($m->html !== null ? trim(html_entity_decode(strip_tags(preg_replace('#<(br|/p|/div)[^>]*>#i', "\n", $m->html)))) : ''),
            'html' => $m->htmlWithInlineImages(),
            'attachments' => array_values(array_map(fn ($a) => ['index' => $a['index'], 'filename' => $a['filename'], 'mime' => $a['mime'], 'size' => $a['size'], 'inline' => $a['inline']],
                array_filter($m->attachments, fn ($a) => ! ($a['inline'] && str_starts_with($a['mime'], 'image/') && $a['content_id'])))),
        ];
    }

    public function attachment(ImapClient $imap, string $folder, int $uid, int $index): array
    {
        $imap->select($folder, true);
        $raw = $imap->raw($uid);
        abort_if($raw === null, 404, 'That email is no longer in this folder.');
        $a = collect(MimeMessage::parse($raw)->attachments)->firstWhere('index', $index);
        abort_unless($a, 404, 'That attachment is not in this email.');

        return $a;
    }

    /**
     * Sends through the login's own SMTP account and keeps a copy in its Sent folder.
     *
     * @param  list<UploadedFile>  $files
     */
    public function send(StaffMailbox $box, array $data, array $files = []): string
    {
        $this->assertHost($box->smtp_host, $box->smtp_port, StaffMailbox::SMTP_PORTS);
        $email = (new Email)->from(new Address($box->email, (string) $box->display_name))->subject($data['subject'] ?? '');
        foreach (['to', 'cc', 'bcc'] as $k) {
            $list = $this->addresses($data[$k] ?? '');
            if ($list) {
                $email->{$k}(...$list);
            }
        }
        $body = rtrim((string) ($data['body'] ?? ''));
        if ($box->signature) {
            $body .= "\n\n-- \n".$box->signature;
        }
        $quoted = (string) ($data['quoted'] ?? '');
        $text = $body.($quoted !== '' ? "\n\n".$quoted : '');
        $email->text($text);
        $email->html('<div style="font-family:Arial,sans-serif;font-size:14px">'.nl2br(e($body)).'</div>'
            .($quoted !== '' ? '<blockquote style="margin:12px 0 0;padding-left:10px;border-left:3px solid #cbd5e1;color:#475569">'.nl2br(e($quoted)).'</blockquote>' : ''));
        if (! empty($data['in_reply_to'])) {
            $email->getHeaders()->addIdHeader('In-Reply-To', trim($data['in_reply_to'], '<> '));
            $refs = trim(((string) ($data['references'] ?? '')).' <'.trim($data['in_reply_to'], '<> ').'>');
            $ids = array_values(array_filter(array_map(fn ($r) => trim($r, '<> '), preg_split('/\s+/', $refs))));
            if ($ids) {
                $email->getHeaders()->addIdHeader('References', $ids);
            }
        }
        foreach ($files as $f) {
            $email->attachFromPath($f->getRealPath(), $f->getClientOriginalName(), $f->getMimeType() ?: 'application/octet-stream');
        }

        $transport = $this->transport($box);
        try {
            $transport->send($email);
        } catch (\Throwable $e) {
            abort(422, 'The mail server did not send it: '.mb_substr($e->getMessage(), 0, 200));
        }

        // Keep a copy in Sent (cPanel's SMTP doesn't do it by itself). A failure here doesn't undo the send.
        try {
            $this->with($box, function (ImapClient $imap) use ($email, $data) {
                if ($sent = $this->folderFor($imap, 'sent')) {
                    $imap->append($sent, $email->toString());
                }
                if (! empty($data['reply_to_uid']) && ! empty($data['reply_to_folder'])) {
                    $imap->select($data['reply_to_folder']);
                    $imap->setFlags((int) $data['reply_to_uid'], ['\\Answered'], true);
                }
            });
        } catch (\Throwable $e) {
            report($e);
        }

        return $email->getHeaders()->get('Message-ID')?->getBodyAsString() ?? '';
    }

    /** SMTP for this mailbox; tests bind 'mailbox.smtp' to a fake transport. */
    protected function transport(StaffMailbox $box): \Symfony\Component\Mailer\Transport\TransportInterface
    {
        if (app()->bound('mailbox.smtp')) {
            return app('mailbox.smtp');
        }
        // ssl = TLS from the start (465); tls = STARTTLS, required (587). Passwords never go unencrypted.
        $t = new EsmtpTransport($box->smtp_host, $box->smtp_port, $box->smtp_encryption === 'ssl');
        $t->setRequireTls(true);
        $t->setUsername($box->username);
        $t->setPassword((string) $box->password_encrypted);

        return $t;
    }

    /** "a@b.com, Name <c@d.com>" => [Address…]; refuses anything that isn't an email address. */
    public function addresses(string $value): array
    {
        $out = [];
        foreach (preg_split('/[,;]+(?=(?:[^"]*"[^"]*")*[^"]*$)/', $value) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            try {
                $a = Address::create($part);
            } catch (\Throwable) {
                abort(422, "\"{$part}\" is not an email address.");
            }
            abort_unless(filter_var($a->getAddress(), FILTER_VALIDATE_EMAIL), 422, "\"{$part}\" is not an email address.");
            $out[] = $a;
        }
        abort_if(count($out) > 50, 422, 'Send to at most 50 addresses at a time.');

        return $out;
    }

    protected function isoDate(?string $date): ?string
    {
        if (! $date) {
            return null;
        }
        try {
            return \Illuminate\Support\Carbon::parse(preg_replace('/\s*\([^)]*\)\s*$/', '', $date))->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }
}

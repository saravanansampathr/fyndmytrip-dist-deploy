<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Domains\Mailbox\Models\StaffMailbox;
use App\Domains\Mailbox\Services\MailboxService;
use App\Domains\Mailbox\Support\ImapClient;
use App\Domains\Settings\Services\SettingsService;
use App\Models\User;
use App\Support\Security\SecurityEvents;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Staff mailbox, page /mailbox (Dec 31 2026). Each business login reads and sends
 * its own webmail inside the portal; nobody else can open it.
 *
 *   GET    /mailbox/settings                 own setup (never the password) + company defaults
 *   PUT    /mailbox/settings                 own setup {email, password?, …}; tests the login before saving
 *   DELETE /mailbox/settings                 remove own mailbox
 *   GET    /mailbox/accounts                 admin: which logins have a mailbox (no passwords, no mail)
 *   PUT    /mailbox/accounts/{user}          admin sets up a login's mailbox
 *   DELETE /mailbox/accounts/{user}          admin removes it
 *   GET|PUT /mailbox/defaults                super admin: company mail server
 *   GET    /mailbox/folders
 *   GET    /mailbox/messages?folder=&page=&search=&unread=1
 *   GET    /mailbox/messages/{uid}?folder=
 *   GET    /mailbox/messages/{uid}/attachments/{index}?folder=
 *   POST   /mailbox/messages/{uid}/flags {folder, seen?, flagged?}
 *   POST   /mailbox/messages/{uid}/move {folder, to}
 *   DELETE /mailbox/messages/{uid}?folder=   to Trash, or for good from Trash
 *   POST   /mailbox/send                     {to, cc, bcc, subject, body, quoted, in_reply_to, references, reply_to_uid, reply_to_folder, files[]}
 *
 * Admins: a super admin for FyndMyTrip staff; a partner admin (agent, sub-agent,
 * white-label admin) with "Add and edit users" for its own account's logins.
 */
class MailboxController extends Controller
{
    public function __construct(protected MailboxService $mail) {}

    /* ---------------- Setup ---------------- */

    public function settings(Request $request)
    {
        $user = $this->business($request);
        $box = StaffMailbox::query()->where('user_id', $user->id)->first();
        $d = $this->mail->defaults();

        return response()->json(['data' => $box?->view(), 'meta' => [
            'enabled' => (bool) ($d['enabled'] ?? true), 'login_email' => $user->email,
            'defaults' => array_intersect_key($d, array_flip(['imap_host', 'imap_port', 'imap_encryption', 'smtp_host', 'smtp_port', 'smtp_encryption'])),
            'can_manage_others' => $this->canAdminister($user), 'is_super_admin' => $user->isSuperAdmin(),
        ]]);
    }

    public function saveOwn(Request $request)
    {
        $user = $this->business($request);
        $box = $this->save($request, $user, $user);

        return response()->json(['message' => 'Your mailbox is connected.', 'data' => $box->view()]);
    }

    public function deleteOwn(Request $request)
    {
        $user = $this->business($request);
        StaffMailbox::query()->where('user_id', $user->id)->delete();
        SecurityEvents::record('mailbox_removed', ['label' => $user->email, 'by' => $user->email], $user->id, $user->tenant_id);

        return response()->json(['message' => 'Mailbox removed from your login. Your mail stays on the mail server.']);
    }

    public function accounts(Request $request)
    {
        $acting = $this->business($request);
        abort_unless($this->canAdminister($acting), 403, 'Only an admin can set up mailboxes for other logins.');
        $users = $this->manageable($acting)->orderBy('name')->get(['id', 'name', 'email', 'role', 'tenant_id']);
        $boxes = StaffMailbox::query()->whereIn('user_id', $users->pluck('id'))->get()->keyBy('user_id');

        return response()->json(['data' => $users->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'login_email' => $u->email, 'role' => $u->role,
            'mailbox' => isset($boxes[$u->id]) ? ['email' => $boxes[$u->id]->email, 'last_error' => $boxes[$u->id]->last_error, 'last_checked_at' => $boxes[$u->id]->last_checked_at?->toIso8601String()] : null])]);
    }

    public function saveFor(Request $request, User $user)
    {
        $acting = $this->business($request);
        $this->assertCanManage($acting, $user);
        $box = $this->save($request, $user, $acting);

        return response()->json(['message' => "Mailbox connected for {$user->name}.", 'data' => ['email' => $box->email]]);
    }

    public function deleteFor(Request $request, User $user)
    {
        $acting = $this->business($request);
        $this->assertCanManage($acting, $user);
        StaffMailbox::query()->where('user_id', $user->id)->delete();
        SecurityEvents::record('mailbox_removed', ['label' => $user->email, 'by' => $acting->email], $acting->id, $user->tenant_id);

        return response()->json(['message' => 'Mailbox removed.']);
    }

    public function defaults(Request $request, SettingsService $settings)
    {
        $user = $this->business($request);
        abort_unless($user->isSuperAdmin(), 403, 'Only a super admin can change the company mail server.');
        if ($request->isMethod('get')) {
            return response()->json(['data' => $settings->get('mailbox')]);
        }
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'imap_host' => ['sometimes', 'nullable', 'string', 'max:191'],
            'imap_port' => ['sometimes', 'integer', Rule::in(StaffMailbox::IMAP_PORTS)],
            'imap_encryption' => ['sometimes', Rule::in(StaffMailbox::ENCRYPTIONS)],
            'smtp_host' => ['sometimes', 'nullable', 'string', 'max:191'],
            'smtp_port' => ['sometimes', 'integer', Rule::in(StaffMailbox::SMTP_PORTS)],
            'smtp_encryption' => ['sometimes', Rule::in(StaffMailbox::ENCRYPTIONS)],
            'allowed_hosts' => ['sometimes', 'array', 'max:20'],
            'allowed_hosts.*' => ['string', 'max:191', 'regex:/^[a-z0-9.-]+$/i'],
        ]);
        foreach (['imap_host', 'smtp_host'] as $k) {
            if (array_key_exists($k, $data)) {
                $data[$k] = strtolower(trim((string) $data[$k]));
            }
        }
        $settings->put('mailbox', $data, $user->id);
        SecurityEvents::record('mailbox_defaults_changed', ['fields' => array_keys($data), 'by' => $user->email], $user->id, $user->tenant_id);

        return response()->json(['message' => 'Saved.', 'data' => $settings->get('mailbox')]);
    }

    /* ---------------- Reading and sending (own mailbox only) ---------------- */

    public function folders(Request $request)
    {
        $box = $this->mail->forUser($this->business($request));

        return response()->json(['data' => $this->mail->with($box, fn (ImapClient $i) => $this->mail->folders($i)), 'meta' => ['email' => $box->email]]);
    }

    public function messages(Request $request)
    {
        $f = $request->validate(['folder' => ['nullable', 'string', 'max:200'], 'page' => ['nullable', 'integer', 'min:1'], 'search' => ['nullable', 'string', 'max:100'], 'unread' => ['nullable', 'boolean']]);
        $box = $this->mail->forUser($this->business($request));

        return response()->json($this->mail->with($box, fn (ImapClient $i) => $this->mail->list($i, $f['folder'] ?? 'INBOX', (int) ($f['page'] ?? 1), $f['search'] ?? null, (bool) ($f['unread'] ?? false))));
    }

    public function show(Request $request, int $uid)
    {
        $folder = $this->folderParam($request);
        $box = $this->mail->forUser($this->business($request));

        return response()->json(['data' => $this->mail->with($box, fn (ImapClient $i) => $this->mail->read($i, $folder, $uid))]);
    }

    public function attachment(Request $request, int $uid, int $index)
    {
        $folder = $this->folderParam($request);
        $box = $this->mail->forUser($this->business($request));
        $a = $this->mail->with($box, fn (ImapClient $i) => $this->mail->attachment($i, $folder, $uid, $index));
        $name = preg_replace('/[^\w.\- ()]+/u', '_', $a['filename']);

        // Always a download, never shown in the portal's own page (an attachment could be HTML with scripts).
        return response($a['content'], 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="'.addcslashes($name, '"\\').'"; filename*=UTF-8\'\''.rawurlencode($a['filename']),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function flags(Request $request, int $uid)
    {
        $data = $request->validate(['folder' => ['required', 'string', 'max:200'], 'seen' => ['sometimes', 'boolean'], 'flagged' => ['sometimes', 'boolean']]);
        $box = $this->mail->forUser($this->business($request));
        $this->mail->with($box, function (ImapClient $i) use ($data, $uid) {
            $i->select($data['folder']);
            foreach (['seen' => '\\Seen', 'flagged' => '\\Flagged'] as $k => $flag) {
                if (array_key_exists($k, $data)) {
                    $i->setFlags($uid, [$flag], (bool) $data[$k]);
                }
            }
        });

        return response()->json(['message' => 'Saved.']);
    }

    public function move(Request $request, int $uid)
    {
        $data = $request->validate(['folder' => ['required', 'string', 'max:200'], 'to' => ['required', 'string', 'max:200', 'different:folder']]);
        $box = $this->mail->forUser($this->business($request));
        $this->mail->with($box, function (ImapClient $i) use ($data, $uid) {
            abort_unless(collect($i->folders())->contains('name', $data['to']), 422, 'That folder does not exist.');
            $i->select($data['folder']);
            $i->move($uid, $data['to']);
        });

        return response()->json(['message' => 'Moved.']);
    }

    public function destroy(Request $request, int $uid)
    {
        $folder = $this->folderParam($request);
        $box = $this->mail->forUser($this->business($request));
        $msg = $this->mail->with($box, function (ImapClient $i) use ($folder, $uid) {
            $trash = $this->mail->folderFor($i, 'trash');
            $i->select($folder);
            if ($trash && $trash !== $folder) {
                $i->move($uid, $trash);

                return 'Moved to '.ImapClient::decodeFolder($trash).'.';
            }
            $i->expungeOne($uid);

            return 'Deleted for good.';
        });

        return response()->json(['message' => $msg]);
    }

    public function send(Request $request)
    {
        $data = $request->validate([
            'to' => ['required', 'string', 'max:4000'], 'cc' => ['nullable', 'string', 'max:4000'], 'bcc' => ['nullable', 'string', 'max:4000'],
            'subject' => ['required', 'string', 'max:250'], 'body' => ['required', 'string', 'max:100000'], 'quoted' => ['nullable', 'string', 'max:200000'],
            'in_reply_to' => ['nullable', 'string', 'max:250'], 'references' => ['nullable', 'string', 'max:4000'],
            'reply_to_uid' => ['nullable', 'integer'], 'reply_to_folder' => ['nullable', 'string', 'max:200'],
            'files' => ['nullable', 'array', 'max:10'], 'files.*' => ['file', 'max:10240'],
        ]);
        $files = $request->file('files', []);
        abort_if(collect($files)->sum(fn ($f) => $f->getSize()) > 20 * 1024 * 1024, 422, 'Attachments can add up to 20 MB.');
        $user = $this->business($request);
        $box = $this->mail->forUser($user);
        $id = $this->mail->send($box, $data, $files);
        SecurityEvents::record('mailbox_sent', ['label' => $box->email, 'to_count' => count(preg_split('/[,;]+/', $data['to'].','.($data['cc'] ?? '').','.($data['bcc'] ?? ''), -1, PREG_SPLIT_NO_EMPTY))], $user->id, $user->tenant_id);

        return response()->json(['message' => 'Sent.', 'data' => ['message_id' => $id]]);
    }

    /* ---------------- Helpers ---------------- */

    protected function business(Request $request): User
    {
        $user = $request->user();
        abort_if($user->role === User::ROLE_CUSTOMER, 403, 'The mailbox is for staff logins.');
        abort_unless((bool) ($this->mail->defaults()['enabled'] ?? true), 403, 'The mailbox is switched off. Ask your admin.');

        return $user;
    }

    protected function folderParam(Request $request): string
    {
        return $request->validate(['folder' => ['required', 'string', 'max:200']])['folder'];
    }

    protected function canAdminister(User $u): bool
    {
        return $u->isSuperAdmin() || ($u->hasPermission('tenant.manage_users')
            && in_array($u->role, [User::ROLE_PARTNER_ADMIN, User::ROLE_AGENT, User::ROLE_SUB_AGENT], true));
    }

    protected function manageable(User $acting)
    {
        $q = User::query()->where('role', '!=', User::ROLE_CUSTOMER)->where('status', User::STATUS_ACTIVE);

        return $acting->isSuperAdmin() ? $q->whereIn('role', [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF]) : $q->where('tenant_id', $acting->tenant_id);
    }

    protected function assertCanManage(User $acting, User $user): void
    {
        abort_unless($this->canAdminister($acting), 403, 'Only an admin can set up mailboxes for other logins.');
        abort_unless($this->manageable($acting)->whereKey($user->id)->exists(), 403, 'You can only set up mailboxes for your own account\'s logins.');
    }

    /** Validates, tests the login on the mail server, then saves. The password is kept only if given. */
    protected function save(Request $request, User $owner, User $acting): StaffMailbox
    {
        $d = $this->mail->defaults();
        $existing = StaffMailbox::query()->where('user_id', $owner->id)->first();
        $data = $request->validate([
            'email' => ['required', 'email', 'max:191'],
            'display_name' => ['nullable', 'string', 'max:120'],
            'username' => ['nullable', 'string', 'max:191'],
            'password' => [$existing ? 'nullable' : 'required', 'string', 'max:255'],
            'imap_host' => ['nullable', 'string', 'max:191'],
            'imap_port' => ['nullable', 'integer', Rule::in(StaffMailbox::IMAP_PORTS)],
            'imap_encryption' => ['nullable', Rule::in(StaffMailbox::ENCRYPTIONS)],
            'smtp_host' => ['nullable', 'string', 'max:191'],
            'smtp_port' => ['nullable', 'integer', Rule::in(StaffMailbox::SMTP_PORTS)],
            'smtp_encryption' => ['nullable', Rule::in(StaffMailbox::ENCRYPTIONS)],
            'signature' => ['nullable', 'string', 'max:2000'],
        ]);
        $pick = fn (string $k) => ($data[$k] ?? null) ?: ($existing?->{$k} ?: ($d[$k] ?? null));
        $values = [
            'user_id' => $owner->id, 'tenant_id' => $owner->tenant_id,
            'email' => strtolower(trim($data['email'])), 'display_name' => $data['display_name'] ?? $owner->name,
            'username' => trim((string) (($data['username'] ?? null) ?: $data['email'])),
            'imap_host' => strtolower(trim((string) $pick('imap_host'))), 'imap_port' => (int) ($pick('imap_port') ?: 993), 'imap_encryption' => $pick('imap_encryption') ?: 'ssl',
            'smtp_host' => strtolower(trim((string) $pick('smtp_host'))), 'smtp_port' => (int) ($pick('smtp_port') ?: 465), 'smtp_encryption' => $pick('smtp_encryption') ?: 'ssl',
            'signature' => $data['signature'] ?? $existing?->signature, 'set_by_user_id' => $acting->id,
        ];
        abort_if($values['imap_host'] === '' || $values['smtp_host'] === '', 422, 'Enter the incoming (IMAP) and outgoing (SMTP) mail server names.');
        $this->mail->assertHost($values['imap_host'], $values['imap_port'], StaffMailbox::IMAP_PORTS);
        $this->mail->assertHost($values['smtp_host'], $values['smtp_port'], StaffMailbox::SMTP_PORTS);
        $password = ($data['password'] ?? null) ?: (string) $existing?->password_encrypted;

        // Try the login before saving, so a wrong password is caught now and not on the first read.
        $probe = new StaffMailbox($values + ['password_encrypted' => $password]);
        $imap = $this->mail->imapFactory();
        try {
            $imap->connect($probe->imap_host, $probe->imap_port, $probe->imap_encryption);
            $imap->login($probe->username, $password);
        } catch (\RuntimeException $e) {
            abort(422, $e->getMessage());
        } finally {
            $imap->logout();
        }

        $box = StaffMailbox::query()->updateOrCreate(['user_id' => $owner->id], $values + ['password_encrypted' => $password, 'last_checked_at' => now(), 'last_error' => null]);
        SecurityEvents::record('mailbox_set', ['label' => $owner->email, 'mailbox' => $values['email'], 'password_changed' => ! empty($data['password']), 'by' => $acting->email], $acting->id, $owner->tenant_id);

        return $box;
    }
}

<?php

namespace App\Domains\Mailbox\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * A login's own webmail account (staff mailbox). The password is encrypted at rest
 * and hidden from every JSON answer; only MailboxService reads it, to connect.
 */
class StaffMailbox extends Model
{
    /** ssl = TLS from the start; tls = STARTTLS. No plain-text option: the password would travel unencrypted. */
    public const ENCRYPTIONS = ['ssl', 'tls'];

    /** Ports a mailbox may use (stops the form being used to reach other services). */
    public const IMAP_PORTS = [993, 143];

    public const SMTP_PORTS = [465, 587, 25, 2525];

    protected $fillable = [
        'user_id', 'tenant_id', 'email', 'display_name', 'username', 'password_encrypted',
        'imap_host', 'imap_port', 'imap_encryption', 'smtp_host', 'smtp_port', 'smtp_encryption',
        'signature', 'set_by_user_id', 'last_checked_at', 'last_error',
    ];

    protected $hidden = ['password_encrypted'];

    protected $casts = [
        'password_encrypted' => 'encrypted',
        'imap_port' => 'integer',
        'smtp_port' => 'integer',
        'last_checked_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** What a screen may see: everything but the password. */
    public function view(): array
    {
        return [
            'email' => $this->email, 'display_name' => $this->display_name, 'username' => $this->username, 'password_set' => true,
            'imap_host' => $this->imap_host, 'imap_port' => $this->imap_port, 'imap_encryption' => $this->imap_encryption,
            'smtp_host' => $this->smtp_host, 'smtp_port' => $this->smtp_port, 'smtp_encryption' => $this->smtp_encryption,
            'signature' => $this->signature, 'last_checked_at' => $this->last_checked_at?->toIso8601String(), 'last_error' => $this->last_error,
        ];
    }
}

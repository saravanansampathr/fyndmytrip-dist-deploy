<?php

namespace App\Domains\Mailbox\Support;

use RuntimeException;

/**
 * A small IMAP4rev1 client (RFC 3501) over a socket, for the staff mailbox.
 * The host's PHP has no imap extension (PHP 8.4+ dropped it), so this speaks the
 * protocol itself: login, folders, search, fetch, flags, move, delete and append.
 *
 * Responses are read line by line; a literal {n} is read as n raw bytes and kept
 * in $literals, and the line carries a marker in its place, so the parser can read
 * nested lists, quoted strings and literals alike.
 *
 * Tests replace send() / readLine() / readBytes() with a scripted server.
 */
class ImapClient
{
    /** @var resource|null */
    protected $socket = null;

    protected int $tag = 0;

    /** @var list<string> */
    protected array $literals = [];

    /** @var list<string> */
    public array $capabilities = [];

    public function __construct(protected int $timeout = 20) {}

    public function connect(string $host, int $port, string $encryption): void
    {
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
        $scheme = $encryption === 'ssl' ? 'ssl' : 'tcp';
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client("{$scheme}://{$host}:{$port}", $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $context);
        if (! $socket) {
            throw new RuntimeException("Could not reach the mail server {$host}:{$port} ({$errstr}).");
        }
        stream_set_timeout($socket, $this->timeout);
        $this->socket = $socket;
        $greeting = $this->readLine();
        if (! str_starts_with($greeting, '* OK') && ! str_starts_with($greeting, '* PREAUTH')) {
            throw new RuntimeException('The mail server did not answer like an IMAP server.');
        }
        if ($encryption === 'tls') {
            $this->command('STARTTLS');
            if (! @stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new RuntimeException('Could not start a secure connection with the mail server.');
            }
        }
    }

    public function login(string $username, string $password): void
    {
        try {
            $this->command('LOGIN '.$this->quote($username).' '.$this->quote($password));
        } catch (RuntimeException) {
            throw new RuntimeException('The mail server did not accept the email address or password.');
        }
        $caps = $this->command('CAPABILITY');
        foreach ($caps as $line) {
            if (str_starts_with($line, '* CAPABILITY ')) {
                $this->capabilities = array_map('strtoupper', explode(' ', substr($line, 13)));
            }
        }
    }

    public function logout(): void
    {
        if ($this->socket) {
            try {
                $this->command('LOGOUT');
            } catch (\Throwable) {
            }
            @fclose($this->socket);
            $this->socket = null;
        }
    }

    public function has(string $capability): bool
    {
        return in_array(strtoupper($capability), $this->capabilities, true);
    }

    /** @return list<array{name: string, label: string, flags: list<string>, delimiter: ?string}> */
    public function folders(): array
    {
        $out = [];
        foreach ($this->command('LIST "" "*"') as $line) {
            if (! str_starts_with($line, '* LIST ')) {
                continue;
            }
            $t = $this->parse(substr($line, 7));
            if (count($t) < 3) {
                continue;
            }
            $flags = array_map('strval', is_array($t[0]) ? $t[0] : []);
            if (in_array('\\Noselect', $flags, true) || in_array('\\NonExistent', $flags, true)) {
                continue;
            }
            $name = (string) $t[2];
            $out[] = ['name' => $name, 'label' => self::decodeFolder($name), 'flags' => $flags, 'delimiter' => $t[1] === null ? null : (string) $t[1]];
        }

        return $out;
    }

    /** @return array{exists: int, uidvalidity: ?int} */
    public function select(string $folder, bool $readOnly = false): array
    {
        $info = ['exists' => 0, 'uidvalidity' => null];
        foreach ($this->command(($readOnly ? 'EXAMINE ' : 'SELECT ').$this->quote($folder)) as $line) {
            if (preg_match('/^\* (\d+) EXISTS/i', $line, $m)) {
                $info['exists'] = (int) $m[1];
            } elseif (preg_match('/UIDVALIDITY (\d+)/i', $line, $m)) {
                $info['uidvalidity'] = (int) $m[1];
            }
        }

        return $info;
    }

    /** UIDs in the selected folder, newest first. $text searches sender, subject and body. @return list<int> */
    public function search(?string $text = null, bool $unseenOnly = false): array
    {
        $criteria = $unseenOnly ? 'UNSEEN' : 'ALL';
        if ($text !== null && trim($text) !== '') {
            $q = $this->quote(trim($text));
            $criteria .= " OR OR FROM {$q} SUBJECT {$q} TEXT {$q}";
        }
        $uids = [];
        foreach ($this->command('UID SEARCH CHARSET UTF-8 '.$criteria) as $line) {
            if (str_starts_with($line, '* SEARCH')) {
                foreach (preg_split('/\s+/', trim(substr($line, 8))) as $u) {
                    if (ctype_digit($u)) {
                        $uids[] = (int) $u;
                    }
                }
            }
        }
        rsort($uids);

        return $uids;
    }

    /**
     * Headers, flags, size and date of the given messages.
     *
     * @param  list<int>  $uids
     * @return array<int, array{uid: int, flags: list<string>, size: int, date: ?string, headers: string}>
     */
    public function summaries(array $uids): array
    {
        if (! $uids) {
            return [];
        }
        $lines = $this->command('UID FETCH '.implode(',', array_map('intval', $uids)).' (UID FLAGS RFC822.SIZE INTERNALDATE BODY.PEEK[HEADER.FIELDS (FROM TO CC SUBJECT DATE MESSAGE-ID CONTENT-TYPE)])');
        $out = [];
        foreach ($this->fetchItems($lines) as $item) {
            $uid = (int) ($item['UID'] ?? 0);
            if (! $uid) {
                continue;
            }
            $out[$uid] = [
                'uid' => $uid,
                'flags' => array_map('strval', (array) ($item['FLAGS'] ?? [])),
                'size' => (int) ($item['RFC822.SIZE'] ?? 0),
                'date' => isset($item['INTERNALDATE']) ? (string) $item['INTERNALDATE'] : null,
                'headers' => (string) (collect($item)->first(fn ($v, $k) => str_starts_with((string) $k, 'BODY[HEADER')) ?? ''),
            ];
        }

        return $out;
    }

    /** The whole raw message, without marking it read. */
    public function raw(int $uid): ?string
    {
        foreach ($this->fetchItems($this->command("UID FETCH {$uid} (UID BODY.PEEK[])")) as $item) {
            if ((int) ($item['UID'] ?? 0) === $uid && isset($item['BODY[]'])) {
                return (string) $item['BODY[]'];
            }
        }

        return null;
    }

    /** @param  list<string>  $flags  e.g. ['\\Seen'] */
    public function setFlags(int $uid, array $flags, bool $on): void
    {
        $this->command("UID STORE {$uid} ".($on ? '+' : '-').'FLAGS.SILENT ('.implode(' ', $flags).')');
    }

    public function move(int $uid, string $to): void
    {
        if ($this->has('MOVE')) {
            $this->command("UID MOVE {$uid} ".$this->quote($to));

            return;
        }
        $this->command("UID COPY {$uid} ".$this->quote($to));
        $this->expungeOne($uid);
    }

    public function expungeOne(int $uid): void
    {
        $this->setFlags($uid, ['\\Deleted'], true);
        $this->command($this->has('UIDPLUS') ? "UID EXPUNGE {$uid}" : 'EXPUNGE');
    }

    /** Saves a sent message in a folder (Sent), marked read. */
    public function append(string $folder, string $message): void
    {
        $message = preg_replace("/\r?\n/", "\r\n", $message);
        $tag = $this->nextTag();
        $this->send("{$tag} APPEND ".$this->quote($folder).' (\\Seen) {'.strlen($message)."}\r\n");
        $line = $this->readLine();
        if (! str_starts_with($line, '+')) {
            throw new RuntimeException('The mail server would not save the sent copy.');
        }
        $this->send($message."\r\n");
        $this->readUntilTagged($tag);
    }

    /* ------------------------------------------------------------------ */

    /** @return list<string> untagged lines (literals kept as markers) */
    public function command(string $command): array
    {
        $tag = $this->nextTag();
        $this->send("{$tag} {$command}\r\n");

        return $this->readUntilTagged($tag);
    }

    protected function nextTag(): string
    {
        return 'A'.str_pad((string) ++$this->tag, 4, '0', STR_PAD_LEFT);
    }

    /** @return list<string> */
    protected function readUntilTagged(string $tag): array
    {
        $this->literals = [];
        $lines = [];
        $current = '';
        while (true) {
            $line = $this->readLine();
            // A literal: read its bytes, keep a marker in the line, and carry on with the rest of the line.
            while (preg_match('/\{(\d+)\}$/', $line, $m)) {
                $current .= substr($line, 0, -strlen($m[0]))."\x00".count($this->literals)."\x00";
                $this->literals[] = $this->readBytes((int) $m[1]);
                $line = $this->readLine();
            }
            $current .= $line;
            if (str_starts_with($current, $tag.' ')) {
                $status = strtoupper(substr($current, strlen($tag) + 1, 2));
                if ($status !== 'OK') {
                    throw new RuntimeException('The mail server refused: '.trim(substr($current, strlen($tag) + 1)));
                }

                return $lines;
            }
            $lines[] = $current;
            $current = '';
        }
    }

    protected function send(string $data): void
    {
        if (! $this->socket || @fwrite($this->socket, $data) === false) {
            throw new RuntimeException('The connection to the mail server was lost.');
        }
    }

    protected function readLine(): string
    {
        $line = $this->socket ? fgets($this->socket) : false;
        if ($line === false) {
            throw new RuntimeException('The mail server stopped answering.');
        }

        return rtrim($line, "\r\n");
    }

    protected function readBytes(int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = $this->socket ? fread($this->socket, min(65536, $n - strlen($buf))) : false;
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('The mail server stopped answering.');
            }
            $buf .= $chunk;
        }

        return $buf;
    }

    public function quote(string $s): string
    {
        if (preg_match('/[\r\n\x00]/', $s)) {
            throw new RuntimeException('That text cannot be sent to the mail server.');
        }

        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $s).'"';
    }

    /**
     * Each "* n FETCH (…)" line as a map of item name => value.
     *
     * @param  list<string>  $lines
     * @return list<array<string, mixed>>
     */
    public function fetchItems(array $lines): array
    {
        $items = [];
        foreach ($lines as $line) {
            if (! preg_match('/^\* \d+ FETCH (.*)$/s', $line, $m)) {
                continue;
            }
            $list = $this->parse($m[1]);
            $list = $list[0] ?? [];
            $map = [];
            for ($i = 0; $i + 1 < count($list); $i += 2) {
                $map[strtoupper((string) $list[$i])] = $list[$i + 1];
            }
            $items[] = $map;
        }

        return $items;
    }

    /**
     * Parses IMAP data: atoms, "quoted", literals (markers), NIL and (lists).
     * A section like BODY[HEADER.FIELDS (A B)] is read as one atom.
     *
     * @return list<mixed>
     */
    public function parse(string $s): array
    {
        $pos = 0;

        return $this->parseList($s, $pos, false);
    }

    protected function parseList(string $s, int &$pos, bool $nested): array
    {
        $out = [];
        $len = strlen($s);
        while ($pos < $len) {
            $c = $s[$pos];
            if ($c === ' ') {
                $pos++;
            } elseif ($c === '(') {
                $pos++;
                $out[] = $this->parseList($s, $pos, true);
            } elseif ($c === ')') {
                $pos++;
                if ($nested) {
                    return $out;
                }
            } elseif ($c === '"') {
                $pos++;
                $buf = '';
                while ($pos < $len && $s[$pos] !== '"') {
                    if ($s[$pos] === '\\' && $pos + 1 < $len) {
                        $pos++;
                    }
                    $buf .= $s[$pos++];
                }
                $pos++;
                $out[] = $buf;
            } elseif ($c === "\x00") {
                $end = strpos($s, "\x00", $pos + 1);
                $out[] = $this->literals[(int) substr($s, $pos + 1, $end - $pos - 1)] ?? '';
                $pos = $end + 1;
            } else {
                $start = $pos;
                $depth = 0;
                while ($pos < $len) {
                    $ch = $s[$pos];
                    if ($ch === '[') {
                        $depth++;
                    } elseif ($ch === ']') {
                        $depth--;
                    } elseif ($depth === 0 && ($ch === ' ' || $ch === '(' || $ch === ')')) {
                        break;
                    }
                    $pos++;
                }
                $atom = substr($s, $start, $pos - $start);
                $out[] = strtoupper($atom) === 'NIL' ? null : $atom;
            }
        }

        return $out;
    }

    /** Folder names are sent in modified UTF-7 (RFC 3501 5.1.3). */
    public static function decodeFolder(string $name): string
    {
        if (! str_contains($name, '&')) {
            return $name;
        }
        $decoded = @mb_convert_encoding($name, 'UTF-8', 'UTF7-IMAP');

        return is_string($decoded) && $decoded !== '' ? $decoded : $name;
    }
}

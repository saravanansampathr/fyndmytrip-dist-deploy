<?php

namespace App\Domains\Mailbox\Support;

/**
 * Reads a raw email (RFC 5322 / MIME): headers, the text and HTML bodies and the
 * attachments, all turned into UTF-8. Enough for a webmail screen; no mailparse
 * extension needed.
 */
class MimeMessage
{
    /** @var array<string, string> lower-case name => decoded value (first one) */
    public array $headers = [];

    public ?string $text = null;

    public ?string $html = null;

    /** @var list<array{index: int, filename: string, mime: string, size: int, content_id: ?string, inline: bool, content: string}> */
    public array $attachments = [];

    public static function parse(string $raw): self
    {
        $m = new self;
        [$head, $body] = self::split($raw);
        $m->headers = self::headers($head);
        $m->walk($m->headers, $body);

        return $m;
    }

    /** Headers only (for a list), decoded. @return array<string, string> */
    public static function headersOf(string $rawHeaders): array
    {
        return self::headers(self::split($rawHeaders."\r\n\r\n")[0]);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** The HTML body with inline (cid:) pictures turned into data: URIs, so the screen needs no extra requests. */
    public function htmlWithInlineImages(int $maxBytes = 1048576): ?string
    {
        if ($this->html === null) {
            return null;
        }
        $html = $this->html;
        foreach ($this->attachments as $a) {
            if ($a['content_id'] && str_starts_with($a['mime'], 'image/') && strlen($a['content']) <= $maxBytes) {
                $html = str_ireplace('cid:'.$a['content_id'], 'data:'.$a['mime'].';base64,'.base64_encode($a['content']), $html);
            }
        }

        return $html;
    }

    /* ------------------------------------------------------------------ */

    /** @return array{0: string, 1: string} */
    protected static function split(string $raw): array
    {
        $raw = str_replace("\r\n", "\n", $raw);
        $at = strpos($raw, "\n\n");
        if ($at === false) {
            return [$raw, ''];
        }

        return [substr($raw, 0, $at), substr($raw, $at + 2)];
    }

    /** @return array<string, string> */
    protected static function headers(string $head): array
    {
        $out = [];
        $head = preg_replace("/\n[ \t]+/", ' ', $head); // unfold
        foreach (explode("\n", $head) as $line) {
            $c = strpos($line, ':');
            if ($c === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $c)));
            if ($name === '' || isset($out[$name])) {
                continue;
            }
            $out[$name] = self::decodeWords(trim(substr($line, $c + 1)));
        }

        return $out;
    }

    public static function decodeWords(string $value): string
    {
        if (! str_contains($value, '=?')) {
            return self::toUtf8($value, 'UTF-8');
        }
        // Words split across encoded-words with only space between them join up (RFC 2047 6.2).
        $value = preg_replace('/(=\?[^?]+\?[BbQq]\?[^?]*\?=)\s+(?==\?)/', '$1', $value);
        $decoded = preg_replace_callback('/=\?([^?]+)\?([BbQq])\?([^?]*)\?=/', function ($m) {
            $charset = preg_replace('/\*.*$/', '', $m[1]);
            $text = strtoupper($m[2]) === 'B' ? (string) base64_decode($m[3]) : quoted_printable_decode(str_replace('_', ' ', $m[3]));

            return self::toUtf8($text, $charset);
        }, $value);

        return (string) $decoded;
    }

    public static function toUtf8(string $text, ?string $charset): string
    {
        $charset = strtoupper(trim((string) $charset, " \"'")) ?: 'UTF-8';
        if (in_array($charset, ['UTF-8', 'UTF8', 'US-ASCII', 'ASCII'], true)) {
            return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
        }
        $charset = $charset === 'WINDOWS-1252' || $charset === 'CP1252' ? 'Windows-1252' : $charset;
        try {
            $out = @mb_convert_encoding($text, 'UTF-8', $charset);
        } catch (\ValueError) {
            $out = false;
        }
        if (! is_string($out)) {
            $out = @iconv($charset, 'UTF-8//IGNORE', $text);
        }

        return is_string($out) ? $out : mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
    }

    /** "text/html; charset=utf-8; name=a.pdf" => ['value' => 'text/html', 'charset' => 'utf-8', 'name' => 'a.pdf'] */
    public static function params(?string $header): array
    {
        $parts = ['value' => ''];
        if ($header === null) {
            return $parts;
        }
        $bits = preg_split('/;(?=(?:[^"]*"[^"]*")*[^"]*$)/', $header);
        $parts['value'] = strtolower(trim((string) array_shift($bits)));
        $continued = [];
        foreach ($bits as $bit) {
            $eq = strpos($bit, '=');
            if ($eq === false) {
                continue;
            }
            $k = strtolower(trim(substr($bit, 0, $eq)));
            $v = trim(trim(substr($bit, $eq + 1)), '"');
            // RFC 2231: filename*=utf-8''na%20me, filename*0*=…, filename*1*=…
            if (preg_match('/^([a-z\-]+)\*(\d+)?\*?$/', $k, $m)) {
                $continued[$m[1]][(int) ($m[2] ?? 0)] = [$v, str_ends_with($k, '*')];

                continue;
            }
            $parts[$k] = $v;
        }
        foreach ($continued as $k => $pieces) {
            ksort($pieces);
            $value = '';
            $charset = 'UTF-8';
            foreach ($pieces as $i => [$v, $encoded]) {
                if ($encoded && $i === array_key_first($pieces) && preg_match("/^([^']*)'[^']*'(.*)$/", $v, $m)) {
                    $charset = $m[1] ?: 'UTF-8';
                    $v = $m[2];
                }
                $value .= $encoded ? rawurldecode($v) : $v;
            }
            $parts[$k] = self::toUtf8($value, $charset);
        }

        return $parts;
    }

    protected function walk(array $headers, string $body, int $depth = 0): void
    {
        $type = self::params($headers['content-type'] ?? 'text/plain');
        $mime = $type['value'] ?: 'text/plain';
        if ($depth < 10 && str_starts_with($mime, 'multipart/') && ! empty($type['boundary'])) {
            foreach (self::parts($body, $type['boundary']) as $part) {
                [$h, $b] = self::split($part);
                $this->walk(self::headers($h), $b, $depth + 1);
            }

            return;
        }
        if ($mime === 'message/rfc822' && $depth < 10) {
            $this->addAttachment($headers, $mime, $this->decodeBody($headers, $body), 'message.eml');

            return;
        }

        $disposition = self::params($headers['content-disposition'] ?? null);
        $filename = $disposition['filename'] ?? $type['name'] ?? null;
        $content = $this->decodeBody($headers, $body);
        $isAttachment = $disposition['value'] === 'attachment' || ($filename !== null && ! in_array($mime, ['text/plain', 'text/html'], true))
            || ! in_array($mime, ['text/plain', 'text/html'], true);

        if (! $isAttachment && $mime === 'text/html' && $this->html === null) {
            $this->html = self::toUtf8($content, $type['charset'] ?? 'UTF-8');
        } elseif (! $isAttachment && $mime === 'text/plain' && $this->text === null) {
            $this->text = self::toUtf8($content, $type['charset'] ?? 'UTF-8');
        } else {
            $this->addAttachment($headers, $mime, $content, $filename);
        }
    }

    protected function addAttachment(array $headers, string $mime, string $content, ?string $filename): void
    {
        $cid = isset($headers['content-id']) ? trim($headers['content-id'], " <>") : null;
        $disposition = self::params($headers['content-disposition'] ?? null);
        $name = $filename ?: ($cid ? $cid : 'attachment-'.(count($this->attachments) + 1));
        $name = trim(str_replace(['/', '\\', "\0"], '_', $name)) ?: 'attachment';
        $this->attachments[] = [
            'index' => count($this->attachments), 'filename' => $name, 'mime' => $mime, 'size' => strlen($content),
            'content_id' => $cid, 'inline' => $disposition['value'] === 'inline' || ($cid && $disposition['value'] !== 'attachment'), 'content' => $content,
        ];
    }

    protected function decodeBody(array $headers, string $body): string
    {
        return match (strtolower(trim($headers['content-transfer-encoding'] ?? '7bit'))) {
            'base64' => (string) base64_decode(preg_replace('/\s+/', '', $body)),
            'quoted-printable' => quoted_printable_decode(str_replace("\n", "\r\n", $body)),
            default => $body,
        };
    }

    /** @return list<string> */
    protected static function parts(string $body, string $boundary): array
    {
        $parts = [];
        $delim = '--'.$boundary;
        $chunks = explode("\n".$delim, "\n".$body);
        array_shift($chunks); // preamble
        foreach ($chunks as $chunk) {
            if (str_starts_with($chunk, '--')) {
                break; // closing delimiter
            }
            $nl = strpos($chunk, "\n");
            $parts[] = $nl === false ? '' : substr($chunk, $nl + 1);
        }

        return $parts;
    }
}

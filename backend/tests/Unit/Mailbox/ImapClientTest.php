<?php

namespace Tests\Unit\Mailbox;

use App\Domains\Mailbox\Support\ImapClient;
use App\Domains\Mailbox\Support\MimeMessage;
use PHPUnit\Framework\TestCase;

/** The staff mailbox's own IMAP client and MIME reader, against a scripted server (no network). */
class ImapClientTest extends TestCase
{
    protected function server(array $script): ImapClient
    {
        return new class($script) extends ImapClient
        {
            public array $sent = [];

            private string $buffer = '';

            public function __construct(private array $script)
            {
                parent::__construct();
            }

            protected function send(string $data): void
            {
                $this->sent[] = $data;
                if (preg_match('/^(A\d{4}) /', $data, $m) || $this->buffer === '') {
                    $reply = array_shift($this->script) ?? '';
                    $this->buffer .= str_replace('{TAG}', $m[1] ?? '', $reply);
                }
            }

            protected function readLine(): string
            {
                $at = strpos($this->buffer, "\r\n");
                $line = substr($this->buffer, 0, $at);
                $this->buffer = substr($this->buffer, $at + 2);

                return $line;
            }

            protected function readBytes(int $n): string
            {
                $out = substr($this->buffer, 0, $n);
                $this->buffer = substr($this->buffer, $n);

                return $out;
            }
        };
    }

    public function test_folders_are_listed_with_flags_and_decoded_names(): void
    {
        $imap = $this->server(["* LIST (\\HasNoChildren) \".\" \"INBOX\"\r\n* LIST (\\HasNoChildren \\Sent) \".\" \"INBOX.Sent\"\r\n* LIST (\\Noselect) \".\" \"[Gmail]\"\r\n* LIST () \".\" \"INBOX.&AMk-t&AOk-\"\r\n{TAG} OK done\r\n"]);
        $folders = $imap->folders();
        $this->assertSame(['INBOX', 'INBOX.Sent', 'INBOX.&AMk-t&AOk-'], array_column($folders, 'name'));
        $this->assertSame(['\\HasNoChildren', '\\Sent'], $folders[1]['flags']);
        $this->assertSame('INBOX.Été', $folders[2]['label']);
    }

    public function test_search_and_header_summaries_read_literals(): void
    {
        $h = "From: =?UTF-8?B?UHJpeWEgUmFtYW4=?= <priya@example.com>\r\nSubject: Booking FMT01\r\n\r\n";
        $imap = $this->server([
            "* SEARCH 3 7 12\r\n{TAG} OK SEARCH done\r\n",
            '* 1 FETCH (UID 12 FLAGS (\\Seen) RFC822.SIZE 2048 INTERNALDATE "31-Dec-2026 10:00:00 +0530" BODY[HEADER.FIELDS (FROM TO CC SUBJECT DATE MESSAGE-ID CONTENT-TYPE)] {'.strlen($h)."}\r\n".$h.")\r\n{TAG} OK FETCH done\r\n",
        ]);
        $this->assertSame([12, 7, 3], $imap->search('priya'));
        $this->assertStringContainsString('OR OR FROM "priya" SUBJECT "priya" TEXT "priya"', $imap->sent[0]);
        $rows = $imap->summaries([12]);
        $this->assertSame(['\\Seen'], $rows[12]['flags']);
        $this->assertSame(2048, $rows[12]['size']);
        $headers = MimeMessage::headersOf($rows[12]['headers']);
        $this->assertSame('Priya Raman <priya@example.com>', $headers['from']);
        $this->assertSame('Booking FMT01', $headers['subject']);
    }

    public function test_a_refusal_is_reported_and_quotes_cannot_break_out(): void
    {
        $imap = $this->server(["{TAG} NO [AUTHENTICATIONFAILED] Invalid credentials\r\n"]);
        try {
            $imap->login('me@example.com', 'x');
            $this->fail('Login should fail.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('did not accept', $e->getMessage());
        }
        $this->assertSame('"a\\"b\\\\c"', $imap->quote('a"b\\c'));
        $this->expectException(\RuntimeException::class);
        $imap->quote("x\r\nA0002 DELETE INBOX");
    }

    public function test_mime_reader_takes_text_html_and_attachments(): void
    {
        $raw = "From: Ravi <ravi@example.com>\r\nSubject: =?UTF-8?Q?Ticket_=E2=82=B9500?=\r\nContent-Type: multipart/mixed; boundary=\"AA\"\r\n\r\n"
            ."--AA\r\nContent-Type: multipart/alternative; boundary=BB\r\n\r\n"
            ."--BB\r\nContent-Type: text/plain; charset=ISO-8859-1\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nCaf=E9 is booked=\r\n today.\r\n"
            ."--BB\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>Caf&eacute; <img src=\"cid:logo1\"></p>\r\n--BB--\r\n"
            ."--AA\r\nContent-Type: image/png\r\nContent-ID: <logo1>\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode('PNGDATA')."\r\n"
            ."--AA\r\nContent-Type: application/pdf; name=\"x.pdf\"\r\nContent-Disposition: attachment; filename*=UTF-8''e%CC%81-ticket.pdf\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode('%PDF-1.4')."\r\n--AA--\r\n";
        $m = MimeMessage::parse($raw);
        $this->assertSame('Ticket ₹500', $m->header('subject'));
        $this->assertSame("Café is booked today.", trim(str_replace("\r\n", "\n", $m->text)));
        $this->assertStringContainsString('data:image/png;base64,'.base64_encode('PNGDATA'), $m->htmlWithInlineImages());
        $this->assertCount(2, $m->attachments);
        $this->assertSame("e\u{301}-ticket.pdf", $m->attachments[1]['filename']);
        $this->assertSame('%PDF-1.4', $m->attachments[1]['content']);
        $this->assertTrue($m->attachments[0]['inline']);
    }
}

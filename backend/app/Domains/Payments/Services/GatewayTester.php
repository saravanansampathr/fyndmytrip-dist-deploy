<?php

namespace App\Domains\Payments\Services;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Notifications\Services\AwsSigV4;
use App\Domains\Notifications\Services\ChannelSender;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Support\Security\UrlGuard;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * "Test connection": proves a set of keys works with a harmless read-only
 * call to the provider (no money moves, nothing is sent unless a test
 * recipient is given). A pass marks the keys verified, which is what lets
 * a partner switch to its own account. Error text never includes keys.
 */
class GatewayTester
{
    /** @return array{ok: bool, message: string, live: ?bool} */
    public function testPayment(PaymentGatewayConfig $config): array
    {
        $c = $config->credentials_encrypted ?? [];
        $result = match ($config->gateway) {
            'razorpay' => $this->razorpay($c),
            'stripe' => $this->stripe($c),
            default => ['ok' => false, 'message' => ucfirst($config->gateway).' cannot be used for online checkout yet. Use Razorpay or Stripe.', 'live' => null],
        };

        return $this->save($config, $result);
    }

    /** @return array{ok: bool, message: string, live: ?bool} */
    public function testMessaging(NotificationGatewayConfig $config, ?string $testTo = null, string $brand = 'FyndMyTrip'): array
    {
        $c = $config->credentials_encrypted ?? [];
        if (! in_array($config->provider, PartnerGatewaySettings::OWN_PROVIDERS[$config->channel] ?? [], true)) {
            return $this->save($config, ['ok' => false, 'message' => ucfirst((string) $config->provider).' is not supported for '.$config->channel.'. Use '.implode(', ', PartnerGatewaySettings::OWN_PROVIDERS[$config->channel] ?? []).'.', 'live' => null]);
        }

        $result = match ($config->provider) {
            'msg91' => $this->msg91($c),
            'twilio' => $this->twilio($c),
            'gupshup' => $this->gupshup($c),
            'meta_cloud' => $this->metaCloud($c),
            'wacrm' => $this->wacrm($c),
            'sendgrid' => $this->sendgrid($c),
            'ses' => $this->ses($c),
            'smtp' => $this->smtp($c),
            // Interakt has no read-only check: a test message proves the key.
            'interakt' => $testTo ? ['ok' => true, 'message' => 'Key accepted.', 'live' => true] : ['ok' => false, 'message' => 'Interakt keys can only be checked by sending a test message: enter a phone number to send it to.', 'live' => null],
            default => ['ok' => false, 'message' => 'Unknown provider.', 'live' => null],
        };

        if ($result['ok'] && $testTo && $config->provider === 'msg91') {
            // MSG91 only sends DLT-approved templates; a free-text test would be refused.
            $result['message'] .= ' No test SMS was sent: MSG91 only sends your approved DLT templates.';
            $testTo = null;
        }
        if ($result['ok'] && $testTo) {
            try {
                $isEmail = $config->channel === 'email';
                app(ChannelSender::class)->send($config->channel, $config, $testTo, "Test message from {$brand}",
                    "This is a test message from {$brand}. Your ".($isEmail ? 'email' : strtoupper($config->channel)).' settings work.',
                    // Cloud API: free text only reaches people who wrote to
                    // us in the last 24 hours, so the test uses the
                    // hello_world template Meta puts in every account.
                    in_array($config->provider, ['meta_cloud', 'wacrm'], true) ? 'hello_world' : null,
                    ['__ordered' => in_array($config->provider, ['meta_cloud', 'wacrm'], true) ? [] : [$brand]], ['from_name' => $brand]);
                $result['message'] .= " Test message sent to {$testTo}.";
            } catch (Throwable $e) {
                $result = ['ok' => false, 'message' => 'Keys look right, but the test message failed: '.$this->clean($e->getMessage(), $c), 'live' => null];
            }
        }

        return $this->save($config, $result);
    }

    protected function save($config, array $result): array
    {
        $config->forceFill([
            'last_tested_at' => now(),
            'last_test_status' => $result['ok'] ? 'ok' : 'failed',
            'last_test_message' => mb_substr($result['message'], 0, 300),
            'verified_at' => $result['ok'] ? now() : null,
        ])->save();

        return $result;
    }

    protected function razorpay(array $c): array
    {
        $key = (string) ($c['key_id'] ?? '');
        if (! str_starts_with($key, 'rzp_') || empty($c['key_secret'])) {
            return ['ok' => false, 'message' => 'Enter the Key ID (starts with rzp_live_ or rzp_test_) and the Key secret.', 'live' => null];
        }

        return $this->call(fn () => Http::timeout(15)->withBasicAuth($key, $c['key_secret'])->acceptJson()->get('https://api.razorpay.com/v1/payments', ['count' => 1]),
            'Razorpay', str_starts_with($key, 'rzp_live_'), empty($c['webhook_secret']) ? ' Add the webhook secret too, so payments are recorded if the customer closes the page.' : '');
    }

    protected function stripe(array $c): array
    {
        $key = (string) ($c['secret_key'] ?? '');
        if (! str_starts_with($key, 'sk_')) {
            return ['ok' => false, 'message' => 'Enter the Secret key (starts with sk_live_ or sk_test_).', 'live' => null];
        }

        return $this->call(fn () => Http::timeout(15)->withToken($key)->acceptJson()->get('https://api.stripe.com/v1/balance'),
            'Stripe', str_starts_with($key, 'sk_live_'), empty($c['webhook_secret']) ? ' Add the webhook signing secret too.' : '');
    }

    protected function msg91(array $c): array
    {
        if (empty($c['auth_key'])) {
            return ['ok' => false, 'message' => 'Enter the MSG91 auth key.', 'live' => null];
        }
        try {
            $res = Http::timeout(15)->get('https://control.msg91.com/api/balance.php', ['authkey' => $c['auth_key'], 'type' => 4]);
            $body = trim($res->body());
            if ($res->successful() && is_numeric($body)) {
                return ['ok' => true, 'message' => "MSG91 connected. Transactional SMS balance: {$body}.", 'live' => true];
            }

            return ['ok' => false, 'message' => 'MSG91 did not accept this auth key.', 'live' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Could not reach MSG91: '.$this->clean($e->getMessage(), $c), 'live' => null];
        }
    }

    protected function twilio(array $c): array
    {
        $sid = (string) ($c['account_sid'] ?? '');
        if (! preg_match('/^AC[a-zA-Z0-9]{8,}$/', $sid) || empty($c['auth_token'])) {
            return ['ok' => false, 'message' => 'Enter the Account SID (starts with AC) and the Auth token.', 'live' => null];
        }

        return $this->call(fn () => Http::timeout(15)->withBasicAuth($sid, $c['auth_token'])->acceptJson()->get("https://api.twilio.com/2010-04-01/Accounts/{$sid}.json"), 'Twilio', true);
    }

    protected function gupshup(array $c): array
    {
        if (empty($c['api_key'])) {
            return ['ok' => false, 'message' => 'Enter the Gupshup API key.', 'live' => null];
        }

        return $this->call(fn () => Http::timeout(15)->withHeaders(['apikey' => $c['api_key']])->acceptJson()->get('https://api.gupshup.io/sm/api/v2/wallet/balance'), 'Gupshup', true);
    }

    /** Reads the number's name from Meta: proves the token can use that number. */
    protected function metaCloud(array $c): array
    {
        if (empty($c['phone_number_id']) || empty($c['access_token'])) {
            return ['ok' => false, 'message' => 'Enter the Phone number ID and the permanent access token from Meta.', 'live' => null];
        }
        $version = config('whatsapp_templates.graph_version', 'v23.0');

        return $this->call(fn () => Http::timeout(15)->withToken($c['access_token'])->acceptJson()
            ->get("https://graph.facebook.com/{$version}/{$c['phone_number_id']}", ['fields' => 'display_phone_number,verified_name,quality_rating']), 'WhatsApp Cloud API', true,
            empty($c['app_secret']) ? ' Add the App secret too, so delivery receipts can be checked.' : '');
    }

    protected function wacrm(array $c): array
    {
        $base = rtrim((string) ($c['base_url'] ?? ''), '/');
        if (! preg_match('#^https://#', $base) || empty($c['api_key'])) {
            return ['ok' => false, 'message' => 'Enter the wacrm https address and an API key with the messages:send scope.', 'live' => null];
        }

        return $this->call(fn () => Http::timeout(15)->withToken($c['api_key'])->acceptJson()->get($base.'/api/v1/me'), 'wacrm', true);
    }

    protected function sendgrid(array $c): array
    {
        if (empty($c['api_key']) || empty($c['from_email'])) {
            return ['ok' => false, 'message' => 'Enter the SendGrid API key and the From email address.', 'live' => null];
        }

        return $this->call(fn () => Http::timeout(15)->withToken($c['api_key'])->acceptJson()->get('https://api.sendgrid.com/v3/scopes'), 'SendGrid', true);
    }

    protected function ses(array $c): array
    {
        $region = (string) ($c['region'] ?? 'ap-south-1');
        if (! preg_match('/^[a-z]{2}(-gov)?-[a-z]+-\d$/', $region) || empty($c['access_key_id']) || empty($c['secret_access_key'])) {
            return ['ok' => false, 'message' => 'Enter the AWS access key, secret key and a region such as ap-south-1.', 'live' => null];
        }
        $url = "https://email.{$region}.amazonaws.com/v2/email/account";

        return $this->call(fn () => Http::timeout(15)->withHeaders(AwsSigV4::sign('GET', $url, '', $region, 'ses', $c['access_key_id'], $c['secret_access_key']))->get($url), 'Amazon SES', true);
    }

    protected function smtp(array $c): array
    {
        $host = strtolower(trim((string) ($c['host'] ?? '')));
        $port = (int) ($c['port'] ?? 587);
        if ($host === '' || ! preg_match('/^[a-z0-9.-]+$/', $host)) {
            return ['ok' => false, 'message' => 'Enter the SMTP host name, for example smtp.gmail.com.', 'live' => null];
        }
        if (! in_array($port, [25, 465, 587, 2525], true)) {
            return ['ok' => false, 'message' => 'Use SMTP port 465, 587, 2525 or 25.', 'live' => null];
        }
        // Never let a partner make our server connect into our own network.
        if ($problem = UrlGuard::problem("https://{$host}")) {
            return ['ok' => false, 'message' => $problem, 'live' => null];
        }
        try {
            $transport = new \Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport($host, $port, $port === 465);
            if (! empty($c['username'])) {
                $transport->setUsername((string) $c['username']);
                $transport->setPassword((string) ($c['password'] ?? ''));
            }
            $transport->getStream()->setTimeout(15);
            $transport->start();
            $transport->stop();

            return ['ok' => true, 'message' => 'Signed in to the SMTP server.', 'live' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'SMTP sign-in failed: '.$this->clean($e->getMessage(), $c), 'live' => null];
        }
    }

    protected function call(callable $request, string $name, ?bool $live, string $tip = ''): array
    {
        try {
            $res = $request();
            if ($res->successful()) {
                return ['ok' => true, 'message' => "{$name} connected".($live === false ? ' (test mode: no real money moves).' : '.').$tip, 'live' => $live];
            }
            if (in_array($res->status(), [401, 403], true)) {
                return ['ok' => false, 'message' => "{$name} refused these keys. Check you copied them in full from the {$name} dashboard.", 'live' => null];
            }

            return ['ok' => false, 'message' => "{$name} answered with an error (HTTP {$res->status()}). Try again in a minute.", 'live' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => "Could not reach {$name}. Try again in a minute.", 'live' => null];
        }
    }

    /** Provider error text, minus any of the keys themselves. */
    protected function clean(string $message, array $credentials): string
    {
        foreach ($credentials as $v) {
            if (is_string($v) && strlen($v) >= 4) {
                $message = str_replace($v, '••••', $message);
            }
        }

        return mb_substr($message, 0, 200);
    }
}

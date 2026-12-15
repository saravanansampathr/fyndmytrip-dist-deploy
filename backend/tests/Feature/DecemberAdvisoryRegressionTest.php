<?php

namespace Tests\Feature;

use App\Models\User;
use Composer\InstalledVersions;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Regression tests for the advisories published 7-10 Dec 2026 that turned the
 * `deps` check (composer audit) red (docs/security/DEPENDENCY_ADVISORIES_2026-12-14.md):
 *
 *  - laravel/framework < 12.76: untrusted X-Forwarded-Prefix from a trusted
 *    proxy could move generated URLs to another host (GHSA-mgcq-m6gm-6rf9,
 *    GHSA-584h-q53v-xhgf, GHSA-ghf7-h74p-xxrm); placeholders such as
 *    ":attribute" in wildcard array keys were expanded again inside the
 *    validation message (GHSA-95r9-r7qm-3h5q); enforceSameOrigin() backslash
 *    bypass (GHSA-fm9p-5jp3-v552).
 *  - laravel/framework < 12.77: two-argument whereRelation()/whereNot()/
 *    wherePivot() took an operator-like value as the operator (GHSA-4829-mfp9-g3rr).
 *  - guzzlehttp/guzzle < 7.17.4, laravel/pint < 1.32.2, masterminds/html5 <= 2.11.0.
 */
class DecemberAdvisoryRegressionTest extends TestCase
{
    protected function tearDown(): void
    {
        TrustProxies::flushState();
        parent::tearDown();
    }

    public function test_patched_package_versions_are_installed(): void
    {
        $min = [
            'laravel/framework' => '12.77.0',
            'guzzlehttp/guzzle' => '7.17.4',
            'laravel/pint' => '1.32.2',
            'masterminds/html5' => '2.12.0',
        ];

        foreach ($min as $package => $version) {
            $installed = ltrim((string) InstalledVersions::getPrettyVersion($package), 'v');
            $this->assertTrue(version_compare($installed, $version, '>='), "{$package} {$installed} is below {$version}");
        }
    }

    /** Behind Cloudflare (TRUSTED_PROXIES set), a forged prefix must not change the host of our links. */
    public function test_forged_forwarded_prefix_cannot_move_generated_urls_to_another_host(): void
    {
        TrustProxies::at('*');

        foreach (['//evil.example', '@evil.example', 'evil.example/x'] as $prefix) {
            $request = Request::create('https://api.fyndmytrip.com/api/health', 'GET', [], [], [], [
                'REMOTE_ADDR' => '10.0.0.1',
                'HTTP_X_FORWARDED_PREFIX' => $prefix,
            ]);

            $host = null;
            (new TrustProxies)->handle($request, function (Request $r) use (&$host) {
                URL::setRequest($r);
                $host = parse_url(URL::to('/api/email/unsubscribe'), PHP_URL_HOST);
                $this->assertSame('api.fyndmytrip.com', parse_url(URL::signedRoute('email.unsubscribe', ['e' => 'a@b.c']), PHP_URL_HOST));

                return response('ok');
            });

            $this->assertSame('api.fyndmytrip.com', $host, "prefix {$prefix} changed the link host");
        }
    }

    /** A key like ":input" inside travellers.* must stay text, not pull other values into the message. */
    public function test_placeholders_in_wildcard_keys_are_not_expanded_in_messages(): void
    {
        $v = Validator::make(
            ['items' => [':input:attribute' => ['qty' => 'SECRET-VALUE']]],
            ['items.*.qty' => 'integer'],
        );

        $this->assertTrue($v->fails());
        $message = $v->errors()->first('items.:input:attribute.qty');
        $this->assertStringContainsString(':input:attribute', $message);
        $this->assertLessThan(200, strlen($message));
    }

    public function test_two_argument_where_not_treats_an_operator_like_value_as_a_value(): void
    {
        $sql = User::query()->whereNot('email', '<>')->toRawSql();

        $this->assertStringContainsString("'<>'", $sql);
        $this->assertStringNotContainsString('is not null', strtolower($sql));
    }

    public function test_same_origin_redirect_rejects_a_backslash_host(): void
    {
        $host = request()->getHttpHost();

        foreach (["http://evil.example%5C@{$host}/x", "http://evil.example@{$host}/x", "http://evil.example\\@{$host}/x", "http://{$host}\\@evil.example/x", 'http:\\\\evil.example/x'] as $target) {
            $to = redirect($target)->enforceSameOrigin('/home')->getTargetUrl();

            $this->assertStringNotContainsString('evil.example', $to, "redirect to {$target} was allowed");
        }
    }
}

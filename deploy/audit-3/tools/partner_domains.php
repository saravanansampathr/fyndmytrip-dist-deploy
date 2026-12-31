<?php
/**
 * Partner custom domains before and after audit-3 (only DNS-checked domains are trusted).
 *
 *   php partner_domains.php <api folder> <our site host> list
 *   php partner_domains.php <api folder> <our site host> mark
 *
 * list: every partner with a custom domain, its DNS status and where it points.
 * mark: a partner whose domain is not marked checked but already points at the
 *       same server as <our site host> (so it works today) is marked checked,
 *       exactly as the DNS check in Admin would do. Others are left as they are
 *       and listed, so a domain that never pointed here stops being trusted.
 */
[$api, $ourHost, $mode] = [$argv[1] ?? '', $argv[2] ?? '', $argv[3] ?? 'list'];
require $api.'/vendor/autoload.php';
$app = require $api.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domains\Tenancy\Models\Tenant;

$ips = fn (string $h) => array_values(array_filter(array_map(fn ($r) => $r['ip'] ?? null, @dns_get_record($h, DNS_A) ?: [])));
$ours = $ips($ourHost);
echo "our server ({$ourHost}): ".(implode(', ', $ours) ?: 'no A record found')."\n";

$rows = Tenant::withoutGlobalScopes()->whereNotNull('custom_domain')->where('custom_domain', '!=', '')->orderBy('id')->get();
if ($rows->isEmpty()) {
    echo "no partner has a custom domain\n";
}
foreach ($rows as $t) {
    $points = $ips($t->custom_domain);
    $here = $ours && array_intersect($points, $ours);
    $line = "#{$t->id} {$t->name} | {$t->custom_domain} | status {$t->status} | dns {$t->dns_status} | points to ".(implode(', ', $points) ?: 'nothing');
    if ($mode === 'mark' && $t->dns_status !== Tenant::DNS_VERIFIED && $here) {
        $t->forceFill(['dns_status' => Tenant::DNS_VERIFIED, 'dns_verified_at' => now()])->save();
        $line .= ' -> marked checked (points here)';
    } elseif ($t->dns_status !== Tenant::DNS_VERIFIED) {
        $line .= $here ? ' -> points here, will be marked checked' : ' -> NOT trusted after this release (does not point here)';
    }
    echo $line."\n";
}
Illuminate\Support\Facades\Cache::forget('security:tenant-domains');

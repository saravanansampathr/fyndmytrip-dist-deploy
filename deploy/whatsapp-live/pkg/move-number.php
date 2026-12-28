<?php
// Moves the FyndMyTrip number from demo to live without showing its key.
//   php move-number.php export <demo api>   writes ~/.wa-move (owner-only), turns demo's number off
//   php move-number.php import <live api> <super admin email>   links it on live, deletes ~/.wa-move
[$self, $mode, $api] = $argv;
require "$api/vendor/autoload.php";
$app = require "$api/bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$file = getenv('HOME').'/.wa-move';
if ($mode === 'export') {
    $g = App\Domains\Notifications\Models\NotificationGatewayConfig::query()->where('channel', 'whatsapp')->where('provider', 'meta_cloud')->whereNull('tenant_id')->where('is_active', true)->firstOrFail();
    $c = App\Domains\WhatsApp\Services\MetaCloudClient::creds($g);
    umask(077);
    file_put_contents($file, json_encode(['waba' => $c['waba_id'], 'phone' => $c['phone_number_id'], 'token' => $c['access_token']]));
    chmod($file, 0600);
    $g->forceFill(['is_active' => false])->save();
    echo "EXPORTED number {$c['phone_number_id']} from demo gateway #{$g->id} (now off on demo)\n";
} elseif ($mode === 'import') {
    $d = json_decode((string) @file_get_contents($file), true) ?: exit("NO-EXPORT-FILE\n");
    $by = App\Models\User::query()->where('email', $argv[3])->where('role', 'super_admin')->firstOrFail();
    try {
        $out = app(App\Domains\WhatsApp\Services\NumberConnector::class)->linkWithKey($by, null, $d['token'], $d['waba'], $d['phone'], null);
        echo "LINKED on live: gateway #{$out['gateway']->id}, connection {$out['connection']->status}\n";
        foreach ($out['warnings'] ?? [] as $w) echo "WARNING $w\n";
    } catch (Throwable $e) {
        echo 'LINK-FAILED: '.substr($e->getMessage(), 0, 300)."\n";
    }
    @unlink($file);
    echo file_exists($file) ? "EXPORT-FILE-STILL-THERE\n" : "EXPORT-FILE-DELETED\n";
}

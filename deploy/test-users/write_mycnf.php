<?php
// Writes the API's database login to a private file for mysqldump, so the
// password never appears on the command line or on screen. Run from the API
// folder: php write_mycnf.php <file>. The caller deletes the file afterwards.
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$c = config('database.connections.'.config('database.default'));
$q = fn ($v) => '"'.addcslashes((string) $v, '"\\').'"';
umask(077);
file_put_contents($argv[1], "[client]\nhost=".$q($c['host'] ?? 'localhost')."\nport=".(int) ($c['port'] ?? 3306)."\nuser=".$q($c['username'])."\npassword=".$q($c['password'])."\n");
chmod($argv[1], 0600);
echo $c['database']."\n";

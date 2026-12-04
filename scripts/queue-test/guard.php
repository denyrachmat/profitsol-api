<?php

$root = dirname(__DIR__, 2);
$envFile = $root . DIRECTORY_SEPARATOR . '.env.queue-test';

if (!is_file($envFile)) {
    fwrite(STDERR, "FAIL: .env.queue-test not found" . PHP_EOL);
    exit(1);
}

require $root . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$app = require $root . DIRECTORY_SEPARATOR . 'bootstrap' . DIRECTORY_SEPARATOR . 'app.php';
$app->loadEnvironmentFrom('.env.queue-test');

$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$errors = [];
$passes = [];

$check = function (bool $ok, string $label, string $detail = '') use (&$errors, &$passes): void {
    if ($ok) {
        $passes[] = $label . ($detail !== '' ? ' (' . $detail . ')' : '');
    } else {
        $errors[] = $label . ($detail !== '' ? ' (' . $detail . ')' : '');
    }
};

$expected = [
    'sqlsrv' => ['host' => '(localdb)\CMSQueueTest', 'database' => 'STX_PORTAL_QUEUE_TEST'],
    'sqlsrv_cms' => ['host' => '(localdb)\CMSQueueTest', 'database' => 'STX_CMS_QUEUE_TEST'],
    'sqlsrv_mrs' => ['host' => '(localdb)\CMSQueueTest', 'database' => 'STX_MRS_QUEUE_TEST'],
];

$check(config('app.env') === 'queue-test', 'APP_ENV is queue-test', (string) config('app.env'));

foreach ($expected as $connection => $want) {
    $host = (string) config('database.connections.' . $connection . '.host');
    $database = (string) config('database.connections.' . $connection . '.database');

    $check(stripos($host, $want['host']) !== false, $connection . ' host is LocalDB CMSQueueTest', $host);
    $check($database === $want['database'], $connection . ' configured database', $database);
    $check(stripos($host, 'MEGASERVER') === false, $connection . ' host is not MEGASERVER', $host);
}

$check(in_array(config('queue.default'), ['sync', 'database'], true), 'queue is sync or database', (string) config('queue.default'));
$check(config('broadcasting.default') === 'log', 'broadcast is log', (string) config('broadcasting.default'));
$check(config('mail.default') === 'array', 'mail is array', (string) config('mail.default'));

$rpaUrl = (string) env('RPA_URL');
$socketUrl = (string) env('FE_SOCKET_URL');
$check(str_starts_with($rpaUrl, 'http://127.0.0.1:1'), 'RPA_URL sentinel', $rpaUrl);
$check(str_starts_with($socketUrl, 'http://127.0.0.1:1'), 'FE_SOCKET_URL sentinel', $socketUrl);

if (count($errors) > 0) {
    fwrite(STDERR, "FAIL: refusing to touch any database" . PHP_EOL);
    foreach ($errors as $error) {
        fwrite(STDERR, ' - ' . $error . PHP_EOL);
    }
    exit(1);
}

foreach ($passes as $pass) {
    echo 'PASS: ' . $pass . PHP_EOL;
}

try {
    $actual = [];

    foreach ($expected as $connection => $want) {
        $row = Illuminate\Support\Facades\DB::connection($connection)
            ->select("SELECT DB_NAME() AS db, @@SERVERNAME AS server, CAST(SERVERPROPERTY('IsLocalDB') AS int) AS is_localdb")[0];

        $actual[$connection] = [
            'db' => (string) $row->db,
            'server' => (string) $row->server,
            'is_localdb' => (int) $row->is_localdb,
        ];
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: local database connection failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

foreach ($actual as $connection => $info) {
    $check($info['db'] === $expected[$connection]['database'], $connection . ' actual database', $info['db']);
    $check($info['is_localdb'] === 1, $connection . ' actual server is LocalDB', (string) $info['is_localdb']);
    $check(stripos($info['server'], 'MEGASERVER') === false, $connection . ' actual server is not MEGASERVER', $info['server']);
}

if (count($errors) > 0) {
    fwrite(STDERR, "FAIL: database verification failed" . PHP_EOL);
    foreach ($errors as $error) {
        fwrite(STDERR, ' - ' . $error . PHP_EOL);
    }
    exit(1);
}

foreach ($actual as $connection => $info) {
    echo 'DB ' . $connection . ': ' . $info['db'] . ' @ ' . $info['server'] . PHP_EOL;
}

echo 'GUARD PASS' . PHP_EOL;
exit(0);

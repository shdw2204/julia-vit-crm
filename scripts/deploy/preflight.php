<?php

declare(strict_types=1);

use App\Database\MySQLi\Connection;
use CodeIgniter\Boot;
use Config\Database;
use Config\Migrations;
use Config\Paths;

try {
    $root = __DIR__ . '/../..';
    define('FCPATH', $root . '/public/');
    define('ENVIRONMENT', 'production');
    chdir($root);
    require $root . '/app/Config/Paths.php';
    $paths = new Paths();
    require $paths->systemDirectory . '/Boot.php';
    Boot::bootConsole($paths);

    $db = Database::connect();
    $session = $db->query('SELECT DATABASE() AS db, @@session.time_zone AS tz, @@server_uuid AS uuid')->getRowArray();
    if (! $db instanceof Connection || $session['db'] !== ($argv[1] ?? null) || $session['tz'] !== '+00:00'
        || ! preg_match('/^[0-9a-f-]{36}$/D', $session['uuid'])) {
        throw new RuntimeException('Unexpected database, driver, or timezone.');
    }
    echo "server_uuid={$session['uuid']}\n";
    if (($argv[2] ?? '') === 'identity') {
        exit(0);
    }

    $table = config(Migrations::class)->table;
    if (! $db->tableExists($table)) {
        throw new RuntimeException('Migration history is absent.');
    }
    $expected = [];
    foreach (glob(APPPATH . 'Database/Migrations/*.php') as $file) {
        if (! preg_match('/^(\d{4}-\d{2}-\d{2}-\d{6})_([A-Za-z][A-Za-z0-9_]*)\.php$/D', basename($file), $matches)
            || isset($expected[$matches[1]])) {
            throw new RuntimeException('Migration filename or version is invalid.');
        }
        $expected[$matches[1]] = 'App\\Database\\Migrations\\' . $matches[2];
    }
    if ($expected === []) {
        throw new RuntimeException('No migrations found.');
    }
    foreach ($db->table($table)->get()->getResultArray() as $row) {
        $version = $row['version'];
        if ($row['namespace'] !== 'App' || $row['group'] !== 'default' || ($expected[$version] ?? null) !== ltrim($row['class'], '\\')) {
            throw new RuntimeException('Unexpected or duplicate entry in migration history.');
        }
        unset($expected[$version]);
    }
    foreach (array_keys($expected) as $version) {
        echo "pending=$version\n";
    }
    echo $expected === [] ? "schema=ready\n" : "schema=pending\n";
} catch (Throwable) {
    fwrite(STDERR, "Read-only DB preflight failed. Check identity, UTC, and migration history.\n");
    exit(1);
}

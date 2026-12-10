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

    $expectedDatabase = $argv[1] ?? '';
    $staging = ($argv[2] ?? '') === 'staging';
    $expectedUuid = $argv[3] ?? '';
    $databaseConfig = config(Database::class)->default;
    if ($databaseConfig['database'] !== $expectedDatabase
        || ($staging && ($expectedDatabase !== 'kozer1234_julia_crm_test' || $databaseConfig['DSN'] !== ''))) {
        throw new RuntimeException('Unexpected database configuration.');
    }
    $db = Database::connect();
    $session = $db->query('SELECT DATABASE() AS db, @@session.time_zone AS tz, @@server_uuid AS uuid')->getRowArray();
    if (! $db instanceof Connection || $session['db'] !== $expectedDatabase || $session['tz'] !== '+00:00'
        || ! preg_match('/^[0-9a-f-]{36}$/D', $session['uuid'])
        || ($staging && $session['uuid'] !== $expectedUuid)) {
        throw new RuntimeException('Unexpected database, driver, or timezone.');
    }
    echo "server_uuid={$session['uuid']}\n";
    if ($staging) {
        require_once __DIR__ . '/staging-grants.php';
        $grants = [];
        foreach ($db->query('SHOW GRANTS FOR CURRENT_USER')->getResultArray() as $row) {
            $grants[] = reset($row);
        }
        if (! stagingGrantsAreScoped($grants, $expectedDatabase)) {
            throw new RuntimeException('Staging application grants contain unexpected privileges.');
        }

        // Verify effective isolation on this shared host: reject any additional visible schema.
        $visibleSchemas = [];
        foreach ($db->query('SHOW DATABASES')->getResultArray() as $schemaRow) {
            $visibleSchemas[] = (string) reset($schemaRow);
        }
        $allowedSchemas = ['information_schema', 'performance_schema', 'mysql', 'sys', $expectedDatabase];
        if (array_diff($visibleSchemas, $allowedSchemas) !== []) {
            throw new RuntimeException('Staging account can see an unexpected database.');
        }
        // Probe through the native MySQLi connection so only an explicit MySQL
        // privilege-denial error counts as proof that production is inaccessible.
        // Connection, protocol, syntax, and other failures must fail closed.
        $productionError = 0;
        try {
            $productionResult = $db->connID->query('SHOW TABLES FROM `kozer1234_julia_crm`');
            if ($productionResult !== false) {
                if ($productionResult instanceof mysqli_result) {
                    $productionResult->free();
                }
                throw new RuntimeException('Staging account can access the production database.');
            }
            $productionError = (int) $db->connID->errno;
        } catch (mysqli_sql_exception $error) {
            $productionError = (int) $error->getCode();
        }
        if (! in_array($productionError, [1044, 1142], true)) {
            throw new RuntimeException('Production access probe did not return an explicit MySQL privilege denial.');
        }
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

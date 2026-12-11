<?php

declare(strict_types=1);

use App\Libraries\Finance\FinanceStore;
use App\Libraries\Finance\Robokassa;
use CodeIgniter\Boot;
use Config\Database;
use Config\Paths;

define('FCPATH', dirname(__DIR__, 2) . '/public/');
define('ENVIRONMENT', 'development');
chdir(dirname(__DIR__, 2));
require 'app/Config/Paths.php';
$paths = new Paths();
require $paths->systemDirectory . '/Boot.php';
Boot::bootConsole($paths);

$prefix = $argv[1] ?? '';
$config = config(Database::class)->default;
$ci = $prefix . '_final';
if (PHP_SAPI !== 'cli' || ! preg_match('/^crm_ci_[a-f0-9]{10}$/D', $prefix)
    || $config['hostname'] !== '127.0.0.1' || $config['username'] !== $prefix || $config['database'] !== $ci
    || $config['DSN'] !== '' || $config['failover'] !== []) {
    throw new RuntimeException('Run only with the disposable loopback CI database configuration.');
}

$staging = 'kozer1234_julia_crm_test';
$production = 'kozer1234_julia_crm';
$synthetic = 'crm_test_' . substr($prefix, strlen('crm_ci_'));
$foreign = 'foreign_' . $prefix . '_test';
$key = 'payments.robokassaTestDatabase';
unset($_SERVER[$key], $_ENV[$key]);
putenv($key);
$zone = new DateTimeZone('UTC');
$now = new DateTimeImmutable('now', $zone);

foreach ([
    'exact staging name' => [$staging, $staging, true],
    'synthetic test name' => [$synthetic, $synthetic, true],
    'synthetic CI name' => [$ci, $ci, true],
    'production name even with matching config' => [$production, $production, false],
    'similar name with an extra suffix' => [$staging . '_copy', $staging . '_copy', false],
    'similar name with a different prefix' => ['kozer1234_copy_julia_crm_test', 'kozer1234_copy_julia_crm_test', false],
    'foreign name ending in test' => [$foreign, $foreign, false],
    'mismatched permitted names' => [$staging, $ci, false],
    'case mismatch' => [$staging, strtoupper($staging), false],
    'empty configuration' => [$staging, '', false],
    'missing configuration' => [$staging, null, false],
] as $label => [$schema, $expectedName, $allowed]) {
    if ($expectedName === null) {
        unset($_ENV[$key]);
    } else {
        $_ENV[$key] = $expectedName;
    }
    $db = Database::connect(array_replace($config, ['database' => $schema]), false);
    try {
        if ((new Robokassa(new FinanceStore($db, $zone, $now)))->isolated() !== $allowed) {
            throw new RuntimeException('Unexpected Robokassa isolation result for ' . $label . '.');
        }
    } finally {
        $db->close();
    }
}

$_ENV[$key] = $staging;
$db = Database::connect(array_replace($config, ['database' => $staging]), false);
try {
    $service = new Robokassa(new FinanceStore($db, $zone, $now));
    if (! $service->isolated() || ! $db->connID->select_db($production) || $service->isolated()) {
        throw new RuntimeException('Robokassa must reject a session switched away from the configured schema.');
    }
} finally {
    $db->close();
}
echo "OK: Robokassa schema allowlist and actual MySQL session checked against matching, mismatched and absent configuration.\n";

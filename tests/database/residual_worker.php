<?php
declare(strict_types=1);

use App\Libraries\Finance\{FinanceService,FinanceStore};
use CodeIgniter\Boot;
use Config\Paths;

if (PHP_SAPI !== 'cli' || $argc !== 5 || !preg_match('/^crm_ci_[a-f0-9]{10}_finance$/D', $argv[1])) {
    exit(2);
}
define('FCPATH', dirname(__DIR__, 2).'/public/');
define('ENVIRONMENT', 'development');
chdir(dirname(__DIR__, 2));
require 'app/Config/Paths.php';
$paths = new Paths();
require $paths->systemDirectory.'/Boot.php';
Boot::bootConsole($paths);
$config = config(\Config\Database::class)->default;
if ($config['hostname'] !== '127.0.0.1' || $config['database'] !== $argv[1] || $config['username'].'_finance' !== $argv[1]) {
    exit(2);
}
$db = \Config\Database::connect($config, false);
$db->query('SELECT 1');
echo "READY\n";
flush();
try {
    $zone = new DateTimeZone('Europe/Moscow');
    $service = new FinanceService(new FinanceStore($db, $zone, new DateTimeImmutable($argv[2], $zone)));
    $id = $service->execute('buy', json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR), 1, $argv[4]);
    echo "BOUGHT:$id\n";
} catch (DomainException $e) {
    if (!str_contains($e->getMessage(), 'недостаточно распределённых средств')) throw $e;
    echo "INSUFFICIENT\n";
}

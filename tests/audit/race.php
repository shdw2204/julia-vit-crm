<?php
$root = dirname(__DIR__, 2);
define('FCPATH', $root . '/public/');
define('ENVIRONMENT', 'development');
chdir($root);
require 'app/Config/Paths.php';
$paths = new Config\Paths();
require $paths->systemDirectory . '/Boot.php';
CodeIgniter\Boot::bootConsole($paths);
$dbConfig = config(Config\Database::class)->default;
$db = Config\Database::connect($dbConfig, false);
$zone = new DateTimeZone('Europe/Moscow');
$store = new App\Libraries\Finance\FinanceStore($db, $zone, new DateTimeImmutable('2027-07-12 15:00:00', $zone));
$finance = new App\Libraries\Finance\FinanceService($store);
$execute = static fn ($action, $input) => $finance->execute($action, $input, 1, bin2hex(random_bytes(16)));
if ($argv[1] === 'setup') {
    $id = $db->query(<<<'SQL'
SELECT cp.id FROM calendar_participants cp LEFT JOIN finance_slots s ON s.active_participant_id=cp.id
WHERE s.package_id IS NULL AND cp.preparation_id=2 AND cp.charge_decision='charge' ORDER BY cp.id LIMIT 1
SQL)->getRowArray()['id'];
    $why = ['reason' => 'Проверка двух одновременных запросов'];
    $allocation = $execute('allocate', ['id' => '2', 'preparation_id' => '2', 'amount' => '1000.00'] + $why);
    $execute('buy', ['preparation_id' => '2', 'funding_ids' => (string) $allocation, 'name' => 'Параллельная проверка',
        'amount' => '1000.00', 'lesson_count' => '1', 'validity_days' => '5'] + $why);
    echo $id;
} else {
    echo $execute('post_debit', ['id' => $argv[1]]);
}

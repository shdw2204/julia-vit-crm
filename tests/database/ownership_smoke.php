<?php

declare(strict_types=1);

use App\Libraries\Calendar\CalendarService;
use App\Libraries\Finance\FinanceOwnership;
use App\Libraries\Finance\FinanceStore;
use App\Libraries\Finance\Payments;
use App\Libraries\Ownership;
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
$db = Database::connect(null, false);
if (PHP_SAPI !== 'cli' || $db->getDatabase() !== ($argv[1] ?? '') || ! str_ends_with($db->getDatabase(), '_ownership')) {
    throw new RuntimeException('Run only against the synthetic ownership database.');
}

function denied(callable $operation): void
{
    try {
        $operation();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException('Cross-owner operation unexpectedly succeeded.');
}

$access = new Ownership($db);
$access->requireGroup(25, 1);
denied(fn () => $access->requireGroup(25, 4));
denied(fn () => $access->requireGroup(26, 1));
denied(fn () => $access->requireGroup(27, 1));
denied(fn () => $access->requireGroup(27, 4));
foreach ([1, 4] as $actor) {
    $scope = FinanceOwnership::payment('p', $actor);
    if ($db->query("SELECT p.amount_cents FROM finance_payments p WHERE p.id=1 AND ($scope)")->getRowArray() !== null) {
        throw new RuntimeException('Historical mixed payment is readable.');
    }
}
$store = FinanceStore::connect($db);
$payments = new Payments($store);
$before = $db->query('CHECKSUM TABLE finance_payments,finance_allocations,finance_ledger,notification_inbox,notification_deliveries')->getResultArray();
denied(fn () => $store->transaction(fn () => $payments->correct(1, 1400, 1, 'Synthetic rejection')));
denied(fn () => $store->transaction(fn () => $payments->allocate(1, 14, 100, 4, 'Synthetic rejection')));
if ($before !== $db->query('CHECKSUM TABLE finance_payments,finance_allocations,finance_ledger,notification_inbox,notification_deliveries')->getResultArray()) {
    throw new RuntimeException('A denied payment mutation changed financial or notification records.');
}

$zone = new DateTimeZone('UTC');
$calendar = new CalendarService($db, $zone, new DateTimeImmutable('2027-01-04 09:00:00', $zone));
$calendar->addWorkHours(['weekday'=>'1','from'=>'09:00','to'=>'13:00'], 1);
$calendar->addWorkHours(['weekday'=>'1','from'=>'09:00','to'=>'13:00'], 4);
$base = ['type'=>'personal','starts_at'=>'2027-01-04T10:00','ends_at'=>'2027-01-04T11:00'];
$first = $calendar->create($base + ['title'=>'First tenant'], 1);
$second = $calendar->create($base + ['title'=>'Second tenant'], 4);
if ($first === null || $second === null || $first === $second) {
    throw new RuntimeException('Independent calendars did not accept the same time.');
}
denied(fn () => $access->requireLesson($first, 4));
denied(fn () => $access->requireLesson($second, 1));
echo "OK: upgraded ownership, quarantine, transaction rollback, and independent calendar windows.\n";

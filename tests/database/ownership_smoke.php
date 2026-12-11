<?php

declare(strict_types=1);

use App\Libraries\Calendar\CalendarService;
use App\Libraries\Calendar\CalendarConfirmation;
use App\Libraries\Finance\FinanceOwnership;
use App\Libraries\Finance\FinanceRead;
use App\Libraries\Finance\FinanceService;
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

$finance = new FinanceService($store);
$execute = static fn (int $actor, string $kind, array $fields): int =>
    $finance->execute($kind, $fields, $actor, bin2hex(random_bytes(16)));
$payment = $execute(1,'draft',['amount'=>'100.01','received_on'=>'2026-01-01','reference'=>'Scoped fixture']);
$execute(1,'confirm',['id'=>(string) $payment]);
$execute(1,'allocate',['id'=>(string) $payment,'preparation_id'=>'11','amount'=>'100.01','reason'=>'Scoped funding']);
$tariff = $execute(1,'tariff',['name'=>'Scoped tariff','lesson_count'=>'3','validity_days'=>'30','amount'=>'100.01','reason'=>'Scoped tariff']);
$package = $execute(1,'buy',['preparation_id'=>'11','tariff_id'=>(string) $tariff,'reason'=>'Scoped package']);
$notice = new App\Libraries\Notifications\NotificationStore($db);
if ($notice->history(1,'payment','',0) === [] || $notice->history(4,'payment','',0) !== []) {
    throw new RuntimeException('An owner did not receive their finance notification, or another teacher received it.');
}
$firstRead = new FinanceRead($store,1);
$secondRead = new FinanceRead($store,4);
if (array_map('intval',array_column($firstRead->payments(false,PHP_INT_MAX),'id')) !== [$payment]
    || $secondRead->payments(false,PHP_INT_MAX) !== []
    || count($firstRead->packages()) !== 1 || $secondRead->packages() !== []
    || count($firstRead->tariffs()) !== 1 || $secondRead->tariffs() !== []
    || (int) $firstRead->totals()['received'] !== 10001 || (int) $secondRead->totals()['received'] !== 0
    || (int) $firstRead->totals()['remaining_cents'] !== 10001) {
    throw new RuntimeException('Scope or package cent totals differ from the original financial facts.');
}
$db->table('finance_checks')->insert(['checked_at'=>'2026-01-02 00:00:00',
    'issues'=>json_encode(['receipts'=>['rows'=>[['id'=>$payment],['id'=>1]],'more'=>true]], JSON_THROW_ON_ERROR)]);
$ownIssues = $firstRead->latestCheck()['issues']['receipts'] ?? [];
if (array_map('intval',array_column($ownIssues,'id')) !== [$payment] || $secondRead->latestCheck()['issues'] !== []) {
    throw new RuntimeException('An integrity report exposed an ambiguous payment.');
}
$before = $db->query('CHECKSUM TABLE finance_payments,finance_allocations,finance_packages,finance_tariffs,finance_funding,finance_slots,finance_ledger,finance_requests,notification_inbox,notification_deliveries')->getResultArray();
denied(fn () => $execute(4,'confirm',['id'=>(string) $payment]));
denied(fn () => $execute(1,'allocate',['id'=>(string) $payment,'preparation_id'=>'14','amount'=>'1','reason'=>'Foreign preparation']));
denied(fn () => $execute(4,'tariff',['previous_id'=>(string) $tariff,'name'=>'Foreign tariff','lesson_count'=>'3','validity_days'=>'30','amount'=>'100.01','reason'=>'Foreign tariff']));
denied(fn () => $execute(4,'extend',['id'=>(string) $package,'days'=>'1','reason'=>'Foreign package']));
if ($before !== $db->query('CHECKSUM TABLE finance_payments,finance_allocations,finance_packages,finance_tariffs,finance_funding,finance_slots,finance_ledger,finance_requests,notification_inbox,notification_deliveries')->getResultArray()) {
    throw new RuntimeException('A rejected action changed an owned financial record or queue.');
}
echo "OK: own payment, tariff, package and exact 10001-cent total; foreign operations leave checksums intact.\n";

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
$db->query("INSERT INTO student_groups (id,teacher_id,subject_id,direction_id,exam_year,name,status)
    VALUES (29,4,1,1,2027,'Owned series group','active')");
$db->query("INSERT INTO group_memberships (group_id,preparation_id,student_id,joined_at,created_by)
    VALUES (29,14,14,'2027-01-01',4)");
$seriesInput = ['type'=>'lesson','frequency'=>'weekly','repeat_every'=>'1',
    'starts_at'=>'2027-01-04T11:00','ends_at'=>'2027-01-04T12:00'];
$calendar->create($seriesInput + ['target'=>'group:25','title'=>'Series one'], 1);
$calendar->create($seriesInput + ['target'=>'group:29','title'=>'Series four'], 4);
$series = $db->table('calendar_series')->select('id,teacher_id')->orderBy('teacher_id')->get()->getResultArray();
$firstSeries = (int) $series[0]['id'];
$secondSeries = (int) $series[1]['id'];
$seriesStateQuery = 'CHECKSUM TABLE calendar_series,calendar_entries,calendar_participants,calendar_history,finance_ledger,notification_inbox,notification_deliveries';
$seriesState = $db->query($seriesStateQuery)->getResultArray();
denied(fn () => $calendar->stopSeries($firstSeries,['reason'=>'Foreign series'],4));
denied(fn () => $calendar->reviseSeries($secondSeries,$seriesInput + [
    'scope'=>'unfinished','title'=>'Foreign revision','reason'=>'Foreign series',
    'expected_series'=>(string) $secondSeries,
],1,true));
if ($seriesState !== $db->query($seriesStateQuery)->getResultArray()) {
    throw new RuntimeException('An unauthorized series change affected calendar history or notifications.');
}
$vacation = ['type'=>'vacation','title'=>'Owner vacation','starts_at'=>'2027-01-11T11:00','ends_at'=>'2027-01-11T12:00'];
try {
    $calendar->create($vacation,1);
    throw new RuntimeException('Expected vacation preview.');
} catch (CalendarConfirmation $preview) {
    if (array_map('intval',array_column($preview->lessons,'teacher_id')) !== [1]) {
        throw new RuntimeException('Vacation preview exposed another teacher’s event.');
    }
    $calendar->create($vacation + ['vacation_token'=>$preview->vacationToken],1);
}
$row = $db->table('calendar_entries')->where(['series_id'=>$secondSeries,'starts_at'=>'2027-01-11 11:00:00'])->get()->getRowArray();
if (($row['status'] ?? '') !== 'scheduled') {
    throw new RuntimeException('Vacation changed a different teacher’s schedule.');
}
$future = new CalendarService($db,$zone,new DateTimeImmutable('2027-02-01 09:00:00',$zone));
if ($future->extend() === 0 || $db->query(
    'SELECT e.id FROM calendar_entries e JOIN calendar_series r ON r.id=e.series_id WHERE NOT (e.teacher_id <=> r.teacher_id) LIMIT 1',
)->getRowArray() !== null) {
    throw new RuntimeException('Generated entries did not inherit their series owner.');
}
echo "OK: scoped vacation preview and changes, foreign series mutation denied and generated entries inherit owner.\n";

echo "OK: upgraded ownership, quarantine, transaction rollback, and independent calendar windows.\n";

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
$db->table('finance_packages')->insert([
    'preparation_id'=>14,'name'=>'Foreign diagnostic package','lesson_count'=>1,
    'price_cents'=>500,'validity_days'=>7,'purchased_at'=>'2026-01-01 10:00:00',
]);
$otherPackage = (int) $db->insertID();
$db->table('finance_packages')->insert([
    'preparation_id'=>11,'tariff_id'=>$tariff,'name'=>'Mixed diagnostic package',
    'lesson_count'=>1,'price_cents'=>100,'validity_days'=>7,'purchased_at'=>'2026-01-01 10:00:00',
]);
$mixedPackage = (int) $db->insertID();
$db->table('finance_funding')->insert(['package_id'=>$mixedPackage,'allocation_id'=>1,'preparation_id'=>11,'amount_cents'=>100]);
$learnerRead = new FinanceRead($store);
if (array_map('intval',array_column($learnerRead->packages(10),'id')) !== [$package]) {
    throw new RuntimeException('Student package list included mixed funding.');
}
$notice->publish([2], 'legacy-mixed-package', 'package', 'Synthetic quarantined package', 'Fixture', 'package', $mixedPackage);
$legacyNotice = (int) $db->table('notification_inbox')->select('id')->where('event_key', hash('sha256','legacy-mixed-package'))
    ->get()->getRowArray()['id'];
if ($notice->canDeliver($legacyNotice, 2) || in_array($legacyNotice, array_map('intval',array_column($notice->history(2,'package','',0),'id')),true)) {
    throw new RuntimeException('Mixed package notice remained visible or deliverable.');
}
echo "OK: mixed package remains in history while student balances, lists and delivery omit it.\n";
$slotRows = [['package_id'=>$package,'slot_no'=>2],['package_id'=>$package,'slot_no'=>3],
    ['package_id'=>$otherPackage,'slot_no'=>1],['package_id'=>$mixedPackage,'slot_no'=>1]];
$db->table('finance_checks')->insert(['checked_at'=>'2026-01-02 00:00:00',
    'issues'=>json_encode(['receipts'=>['rows'=>[['id'=>$payment],['id'=>1]],'more'=>true],
        'slot_costs'=>['rows'=>$slotRows,'more'=>true], 'slot_links'=>['rows'=>array_reverse($slotRows),'more'=>true]], JSON_THROW_ON_ERROR)]);
$ownIssues = $firstRead->latestCheck()['issues'];
$otherIssues = $secondRead->latestCheck()['issues'];
$coordinates = static fn (array $rows): array => array_map(
    static fn (array $row): array => [(int) $row['package_id'], (int) $row['slot_no']],
    $rows,
);
if (array_map('intval',array_column($ownIssues['receipts'],'id')) !== [$payment] || isset($otherIssues['receipts'])
    || $coordinates($ownIssues['slot_costs']) !== [[$package,2],[$package,3]]
    || $coordinates($ownIssues['slot_links']) !== [[$package,3],[$package,2]]
    || $coordinates($otherIssues['slot_costs']) !== [[$otherPackage,1]]
    || $coordinates($otherIssues['slot_links']) !== [[$otherPackage,1]]) {
    throw new RuntimeException('Slot diagnostics must use package_id, retain slot numbers and conceal mixed or foreign packages.');
}
echo "OK: slot costs and links filter by package_id, preserve individual slots and conceal mixed payments and sample metadata.\n";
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
$series = $db->table('calendar_series')->select('id,teacher_id')->whereIn('title',['Series one','Series four'])->orderBy('teacher_id')->get()->getResultArray();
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
    'SELECT e.id FROM calendar_entries e JOIN calendar_series r ON r.id=e.series_id
        WHERE e.series_id IN (?,?) AND NOT (e.teacher_id <=> r.teacher_id) LIMIT 1',
    [$firstSeries,$secondSeries],
)->getRowArray() !== null) {
    throw new RuntimeException('Generated entries did not inherit their series owner.');
}
echo "OK: scoped vacation preview and changes, foreign series mutation denied and generated entries inherit owner.\n";

echo "OK: upgraded ownership, quarantine, transaction rollback, and independent calendar windows.\n";

$runtimeSeries = static function (int $id, ?int $owner, ?int $root, int $group) use ($db): void {
    $db->table('calendar_series')->insert(['id'=>$id, 'teacher_id'=>$owner, 'root_series_id'=>$root,
        'group_id'=>$group,'title'=>'Ownership review fixture','anchor_local'=>'2027-02-08 11:00:00',
        'timezone'=>'UTC','duration_minutes'=>60,'frequency'=>'weekly','repeat_every'=>1]);
};
$runtimeSeries(200, 1, null, 25);
$runtimeSeries(201, 4, 200, 29);
$runtimeSeries(202, 1, 200, 25);
$runtimeSeries(210, null, null, 25);
$runtimeSeries(211, 1, 210, 25);
$runtimeSeries(220, 1, null, 25);
$runtimeSeries(221, null, 220, 25);
$runtimeSeries(230, 1, null, 25);
$runtimeSeries(231, 1, 230, 25);
$runtimeSeries(232, 1, 231, 25);
$runtimeSeries(240, 1, null, 25);
$runtimeSeries(241, 1, 240, 25);
$db->table('calendar_series')->where('id',240)->update(['stopped_at'=>'2027-02-01 09:00:00']);
$unchanged = $db->query($seriesStateQuery)->getResultArray();
foreach ([200=>1,201=>4,202=>1,210=>1,211=>1,220=>1,221=>1,230=>1,231=>1,232=>1] as $id=>$owner) {
    denied(fn () => $future->stopSeries($id,['reason'=>'Quarantined series'], $owner));
    denied(fn () => $future->reviseSeries($id, array_replace($seriesInput, [
        'starts_at'=>'2027-02-08T11:00','ends_at'=>'2027-02-08T12:00','title'=>'Quarantined revision',
        'reason'=>'Quarantined series','scope'=>'unfinished','expected_series'=>(string) $id,
    ]),$owner,true));
}
if ($unchanged !== $db->query($seriesStateQuery)->getResultArray()) {
    throw new RuntimeException('Editing a quarantined family changed business records.');
}
$noticeState = $db->query('CHECKSUM TABLE finance_ledger,notification_inbox,notification_deliveries')->getResultArray();
if ($future->extend() === 0
    || $db->table('calendar_entries')->whereIn('series_id',[200,201,202,210,211,220,221,230,231,232])->countAllResults() !== 0
    || $db->table('calendar_entries')->where('series_id',241)->where('teacher_id',1)->countAllResults() === 0
    || $noticeState !== $db->query('CHECKSUM TABLE finance_ledger,notification_inbox,notification_deliveries')->getResultArray()) {
    throw new RuntimeException('CLI mishandled quarantined and valid families.');
}
echo "OK: mixed owners, unknown owners and nested roots block all related series; a valid child still generates.\n";

$events = new App\Libraries\Notifications\NotificationEvents($notice);
$notice->savePreferences(2,['lesson'=>['internal'=>'1','email'=>'1','external'=>'1']],'','');
$deliveryCases = [];
foreach (['confirmed','cancelled'] as $status) {
    foreach (['valid','unknown','mixed'] as $kind) {
        $db->table('calendar_entries')->insert([
            'type'=>'lesson','teacher_id'=>$kind === 'unknown' ? null : 1,'group_id'=>25,'title'=>'Delivery scope fixture',
            'starts_at'=>'2026-01-05 11:00:00','ends_at'=>'2026-01-05 12:00:00','status'=>$status,
            'confirmed_by'=>$status === 'confirmed' ? 1 : null,'confirmed_at'=>$status === 'confirmed' ? '2026-01-05 12:00:00' : null,
        ]);
        $id = (int) $db->insertID();
        $db->table('calendar_participants')->insert(['entry_id'=>$id,'preparation_id'=>11,'student_id'=>10]);
        if ($kind === 'mixed') {
            $db->table('calendar_participants')->insert(['entry_id'=>$id,'preparation_id'=>14,'student_id'=>14]);
        }
        $entry = $calendar->entry($id);
        $published = $kind === 'valid';
        if (array_map('intval',$events->studentHistoryUsers($calendar,$entry)) !== [2]
            || array_map('intval',$events->lessonUsers($calendar,$entry)) !== ($published ? [2] : [])) {
            throw new RuntimeException('History access and publication eligibility were conflated.');
        }
        $notice->transaction(fn () => $events->calendar($calendar,$id,$status,$entry,null));
        $notice->transaction(fn () => $notice->publish([2],"direct:$id",'lesson','Fixture','Direct entry point','lesson',$id));
        $records = $db->table('notification_inbox')->where(['user_id'=>2,'object_type'=>'lesson','object_id'=>$id])->countAllResults();
        if ($records !== ($published ? 2 : 0)) {
            throw new RuntimeException('Lesson produced an incorrect set of new notifications.');
        }
        if (! $published) {
            $db->table('notification_inbox')->insert(['user_id'=>2,'event_key'=>hash('sha256',"legacy:$id"),
                'category'=>'lesson','title'=>'Legacy quarantine notice','message'=>'Historical message','object_type'=>'lesson',
                'object_id'=>$id,'in_app'=>1,'created_at'=>'2026-01-05 12:00:00']);
            $notification = (int) $db->insertID();
            foreach (['internal','email','external'] as $channel) {
                $db->table('notification_deliveries')->insert(['notification_id'=>$notification,'channel'=>$channel,
                    'status'=>$channel === 'internal' ? 'sent' : 'pending','available_at'=>'2026-01-05 12:00:00']);
            }
        }
        $deliveryCases[$id] = $published;
    }
}
$shown = array_map('intval',array_column($notice->history(2,'lesson','',0),'object_id'));
foreach ($deliveryCases as $id=>$allowed) {
    if (in_array($id,$shown,true) !== $allowed) {
        throw new RuntimeException('An internal notification does not match lesson eligibility.');
    }
}
$validLesson = array_key_first(array_filter($deliveryCases));
$db->table('notification_inbox')->insert(['user_id'=>3,'event_key'=>hash('sha256','incorrect-binding'),
    'category'=>'lesson','title'=>'Legacy wrong recipient','message'=>'Historical message','object_type'=>'lesson',
    'object_id'=>$validLesson,'in_app'=>1,'created_at'=>'2026-01-05 12:00:00']);
if ($notice->canDeliver((int) $db->insertID(),3)) {
    throw new RuntimeException('A valid lesson is not sufficient for a wrongly bound recipient.');
}
$sent = [];
$worker = new App\Libraries\Notifications\NotificationWorker($notice,
    static function (string $channel, array $first, array $batch) use (&$sent,$deliveryCases): string {
        foreach ($batch as $row) {
            if (isset($deliveryCases[$row['object_id']])) {
                $sent[$channel][] = (int) $row['object_id'];
            }
        }
        return 'sent';
    });
$worker->run(time() + 600);
foreach (['email','external'] as $channel) {
    $ids = $sent[$channel] ?? [];
    sort($ids);
    $expected = array_keys(array_filter($deliveryCases));
    if ($ids !== [$expected[0],$expected[0],$expected[1],$expected[1]]) {
        throw new RuntimeException("Unexpected transport for $channel.");
    }
}
$cancelled = $db->query("SELECT COUNT(*) AS n FROM notification_delivery_log l
    JOIN notification_deliveries d ON d.id=l.delivery_id JOIN notification_inbox n ON n.id=d.notification_id
    WHERE n.title='Legacy quarantine notice' AND l.outcome='cancelled'")->getRowArray();
if ((int) $cancelled['n'] !== 8 || $db->table('notification_inbox')->where('title','Legacy quarantine notice')->countAllResults() !== 4) {
    throw new RuntimeException('Quarantine failed to retain records and audit rejected delivery.');
}
echo "OK: confirmed and cancelled lessons enforce quarantine across internal, email and external channels while personal history stays accessible.\n";


// Moving a group lesson is allowed to inform a student from the former roster.
$formerStart = gmdate('Y-m-d H:i:s',time()-172800);
$newStart = gmdate('Y-m-d H:i:s',time()+604800);
$db->table('group_memberships')->where(['group_id'=>25,'preparation_id'=>12,'status'=>'active'])
    ->update(['status'=>'ended','left_at'=>gmdate('Y-m-d H:i:s',time()-86400)]);
$db->table('calendar_entries')->insert(['type'=>'lesson','teacher_id'=>1,'group_id'=>25,
    'title'=>'Historical move scope','starts_at'=>$newStart,'ends_at'=>gmdate('Y-m-d H:i:s',time()+608400),'status'=>'scheduled']);
$movedId = (int) $db->insertID();
$moved = $calendar->entry($movedId);
$former = array_replace($moved,['starts_at'=>$formerStart]);
$db->table('calendar_history')->insert(['entity_type'=>'entry','entity_id'=>$movedId,'action'=>'rescheduled','actor_id'=>1,
    'occurred_at'=>gmdate('Y-m-d H:i:s'),'before_state'=>json_encode($former,JSON_THROW_ON_ERROR),'after_state'=>json_encode($moved,JSON_THROW_ON_ERROR)]);
$historyId = (int) $db->insertID();
$notice->transaction(fn () => $events->calendar($calendar,$historyId,'rescheduled',$moved,$former));
$formerStudentNotice = $db->table('notification_inbox')->where(['user_id'=>3,'event_key'=>hash('sha256',"calendar:$historyId")])->get()->getRowArray();
if ($formerStudentNotice === null || ! $notice->canDeliver((int) $formerStudentNotice['id'],3)) {
    throw new RuntimeException('A previously assigned student should receive the recorded reschedule.');
}
echo "OK: validated lesson delivery rejects a wrongly bound student and keeps a legitimate reschedule recipient.\n";

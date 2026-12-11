<?php

declare(strict_types=1);

use App\Libraries\Analytics\Scope;
use App\Libraries\Calendar\CalendarService;
use App\Libraries\Calendar\Schedule;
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
if (PHP_SAPI !== 'cli' || $db->getDatabase() !== ($argv[1] ?? '')
    || ! preg_match('/^crm_ci_[a-f0-9]+_final$/D', $db->getDatabase())) {
    throw new RuntimeException('Run only on the synthetic final CI schema.');
}

$entry = $db->table('calendar_entries')->where(['title'=>'Synthetic nominated group lesson','teacher_id'=>1])
    ->get()->getRowArray() ?? throw new RuntimeException('Missing group lesson from the browser scenario.');
$zone = new DateTimeZone('UTC');
// Advance the domain clock without modifying the scheduled UTC instants.
$now = (new DateTimeImmutable($entry['ends_at'], $zone))->modify('+1 minute');
(new CalendarService($db,$zone,$now,1))->confirm((int) $entry['id'], 1);
$participants = $db->table('calendar_participants')->select('student_id')->where('entry_id',$entry['id'])->get()->getResultArray();
$confirmed = $db->table('calendar_entries')->where('id',$entry['id'])->get()->getRowArray();
if (array_map('intval',array_column($participants,'student_id')) !== [30]
    || $confirmed['status'] !== 'confirmed' || $confirmed['starts_at'] !== $entry['starts_at']
    || $db->table('calendar_history')->where(['entity_type'=>'entry','entity_id'=>$entry['id'],'action'=>'confirmed'])->countAllResults() !== 1) {
    throw new RuntimeException('Group confirmation did not preserve the UTC lesson and freeze its roster.');
}
echo "OK: confirmed the browser-created group lesson with a virtual clock and checked its frozen roster and history.\n";

$berlin = new DateTimeZone('Europe/Berlin');
$boundary = new DateTimeImmutable('2027-01-01 00:01', $berlin);
[$weekStart,$weekEnd] = Schedule::week(null,$boundary);
$month = new Scope($db,1,$berlin,['period'=>'month'],[],$boundary);
$year = new Scope($db,1,$berlin,['period'=>'year'],[],$boundary);
[$springStart,$springEnd] = Schedule::week('2027-03-28',$boundary);
[$autumnStart,$autumnEnd] = Schedule::week('2027-10-31',$boundary);
if (Schedule::utc($weekStart) !== '2026-12-27 23:00:00' || Schedule::utc($weekEnd) !== '2027-01-03 23:00:00'
    || array_slice($month->windows(true),0,2) !== ['2027-01-01','2027-02-01']
    || array_slice($year->windows(true),0,2) !== ['2027-01-01','2028-01-01']
    || $springEnd->getTimestamp()-$springStart->getTimestamp() !== 167*3600
    || $autumnEnd->getTimestamp()-$autumnStart->getTimestamp() !== 169*3600) {
    throw new RuntimeException('Calendar or financial period boundaries no longer match their civil time zones.');
}
echo "OK: UTC projection across New Year and 167/169-hour weeks, with civil month and year finance windows.\n";

$queries = [
    'student cards' => "SELECT id,full_name FROM students WHERE created_by=1 AND status='active' ORDER BY full_name,id LIMIT 31 OFFSET 690",
    'calendar week' => "SELECT id FROM calendar_entries WHERE type='lesson' AND starts_at<'2027-03-29' AND ends_at>'2027-03-22'
        ORDER BY starts_at,id LIMIT 31",
    'finance FIFO' => "SELECT s.package_id,s.slot_no FROM finance_packages k JOIN finance_slots s ON s.package_id=k.id
        WHERE k.preparation_id=11 AND s.active_debit_id IS NULL ORDER BY k.purchased_at,k.id,s.slot_no LIMIT 4",
    'notification queue' => "SELECT id FROM notification_deliveries WHERE status='pending' AND available_at<=UTC_TIMESTAMP()
        ORDER BY id LIMIT 200",
];
foreach ($queries as $name => $sql) {
    $plan = $db->query("EXPLAIN $sql")->getResultArray();
    $started = hrtime(true);
    $rows = $db->query($sql)->getResultArray();
    $elapsed = (hrtime(true) - $started) / 1e6;
    printf("AUDIT PLAN %s: %.2f ms, %d rows returned, %d PHP peak bytes, %s\n",
        $name, $elapsed, count($rows), memory_get_peak_usage(true),
        json_encode(array_map(static fn (array $row): array => array_intersect_key($row,
            array_flip(['table','type','key','rows','Extra'])), $plan), JSON_THROW_ON_ERROR));
}

<?php

declare(strict_types=1);

use App\Libraries\Calendar\CalendarService;
use App\Libraries\Finance\FinanceIntegrity;
use App\Libraries\Finance\FinanceRead;
use App\Libraries\Finance\FinanceService;
use App\Libraries\Finance\FinanceStore;
use App\Libraries\Finance\Money;
use App\Libraries\Finance\Payments;
use CodeIgniter\Boot;
use Config\Paths;

if (PHP_SAPI !== 'cli' || $argc !== 2) {
    fwrite(STDERR, "Usage: php tests/database/finance_smoke.php <empty-migrated-database>\n");
    exit(2);
}
define('FCPATH', dirname(__DIR__, 2) . '/public/');
define('ENVIRONMENT', 'development');
chdir(dirname(__DIR__, 2));
require 'app/Config/Paths.php';
$paths = new Paths();
require $paths->systemDirectory . '/Boot.php';
Boot::bootConsole($paths);
$config = config(\Config\Database::class)->default;
$config['database'] = $argv[1];
$db = \Config\Database::connect($config, false);
foreach (['users', 'students', 'calendar_entries', 'finance_ledger', 'finance_payments'] as $table) {
    if ($db->table($table)->countAllResults() !== 0) {
        throw new RuntimeException("Use an empty migrated test database. Table {$table} contains records.");
    }
}

function verified(bool $condition, string $test): void
{
    if (! $condition) {
        throw new RuntimeException("Failed: {$test}");
    }
    echo "OK: {$test}\n";
}

function rejected(callable $action, string $test, string $type = DomainException::class): void
{
    try {
        $action();
    } catch (Throwable $problem) {
        if (! $problem instanceof $type) {
            throw $problem;
        }
        verified(true, $test);
        return;
    }
    verified(false, $test);
}

$zone = new DateTimeZone('Europe/Moscow');
$store = static fn (string $now): FinanceStore => new FinanceStore($db, $zone, new DateTimeImmutable($now, $zone));
$calendar = static fn (string $now): CalendarService => new CalendarService($db, $zone, new DateTimeImmutable($now, $zone));
$exec = static fn (string $date, string $action, array $payload, ?string $key = null, int $actor = 1): int =>
    (new FinanceService($store($date)))->execute($action, $payload, $actor, $key ?? bin2hex(random_bytes(16)));
$d1 = '2027-07-01 09:00:00';
$d2 = '2027-07-02 09:00:00';
$d3 = '2027-07-03 15:00:00';
$d4 = '2027-07-04 15:00:00';
$d6 = '2027-07-06 15:00:00';
$d7 = '2027-07-07 15:00:00';
$d11 = '2027-07-11 15:00:00';
$why = ['reason' => 'Проверка операции'];
$db->query("INSERT INTO users (id,email,password_hash,role,status)
  VALUES (1,'teacher@example.test','fixture','teacher','active'),(2,'student@example.test','fixture','student','active')");
$db->query("INSERT INTO students (id,user_id,full_name,created_by) VALUES
  (1,2,'Анна',1),(2,NULL,'Борис',1),(3,NULL,'Вера',1)");
$db->query("INSERT INTO subjects (id,name,slug) VALUES (2,'Физика','physics-test')");
$db->query("INSERT INTO preparations (id,student_id,subject_id,direction_id,exam_year,format,created_by) VALUES
  (1,1,1,1,2027,'group',1),(2,2,1,1,2027,'group',1),(3,3,1,1,2027,'individual',1),(4,1,2,1,2027,'individual',1)");
$db->query("INSERT INTO student_groups (id,subject_id,direction_id,exam_year,name,status,teacher_id) VALUES (1,1,1,2027,'Химия','active',1)");
$db->query("INSERT INTO group_memberships (group_id,preparation_id,student_id,joined_at,created_by)
  VALUES (1,1,1,'2027-06-01',1),(1,2,2,'2027-06-01',1)");

verified(Money::cents('10000,00') === 1000000 && Money::label('900719925474099397') === '9 007 199 254 740 993,97 ₽',
    'amounts are parsed and displayed without floating point');
rejected(fn () => Money::cents('0.009'), 'fractional kopecks are rejected');
$draftInput = ['amount' => '15000', 'received_on' => '2027-07-01', 'reference' => 'TEST-001'];
$key = bin2hex(random_bytes(16));
$p1 = $exec($d1, 'draft', $draftInput, $key);
verified($exec($d1, 'draft', $draftInput, $key) === $p1 && $db->table('finance_payments')->countAllResults() === 1,
    'same manual request key returns the original payment without duplicates');
rejected(fn () => $exec($d1, 'draft', array_replace($draftInput, ['amount' => '16000']), $key),
    'a request key cannot be reused with changed data');
rejected(fn () => $exec($d1, 'draft', $draftInput), 'same Robokassa reference cannot create another payment');
rejected(fn () => $exec($d1, 'draft', $draftInput, null, 2), 'student actor cannot write finance');
$payment = new Payments($store($d1));
$allocate = static fn (string $at, int $pay, int $prep, string $sum) =>
    $exec($at, 'allocate', ['id' => (string) $pay, 'preparation_id' => (string) $prep, 'amount' => $sum] + $why);
rejected(fn () => $allocate($d1, $p1, 1, '1.00'), 'draft payments cannot be allocated');
$exec($d1, 'confirm', ['id' => (string) $p1]);
$exec($d1, 'confirm', ['id' => (string) $p1]);
verified($db->table('finance_ledger')->where('kind', 'received')->countAllResults() === 1
    && $payment->paymentBalance($p1) === ['received' => 1500000, 'allocated' => 0],
    'receipt confirmation is intrinsically idempotent and keeps unidentified money unallocated');
$a1 = $allocate($d1, $p1, 1, '10000');
$b1 = $allocate($d1, $p1, 2, '3000');
$a2 = $allocate($d1, $p1, 1, '1000');
verified($payment->paymentBalance($p1)['allocated'] === 1400000
    && (int) (new FinanceRead($store($d1)))->payments(true, PHP_INT_MAX)[0]['id'] === $p1,
    'one payment funds several students and remains in unallocated view with its exact residual');
rejected(fn () => $allocate($d1, $p1, 4, '1000.01'), 'allocation cannot overdraw a payment even by one kopeck');

$p2 = $exec($d1, 'draft', ['amount' => '5000', 'received_on' => '2027-07-01', 'student_id' => '1']);
$exec($d1, 'confirm', ['id' => (string) $p2]);
$a3 = $allocate($d1, $p2, 1, '1500');
$c1 = $allocate($d1, $p2, 3, '2000');
$credit = $allocate($d1, $p2, 4, '100');
$rev = $exec($d1, 'reverse_allocation', ['id' => (string) $credit] + $why);
verified($exec($d1, 'reverse_allocation', ['id' => (string) $credit] + $why) === $rev
    && $payment->paymentBalance($p2)['allocated'] === 350000, 'allocation reversal is a separate idempotent correction');
$exec($d1, 'correct_receipt', ['id' => (string) $p2, 'amount' => '4800'] + $why);
verified($payment->paymentBalance($p2)['received'] === 480000 && (int) $store($d1)->row('finance_payments', $p2)['amount_cents'] === 500000,
    'receipt correction leaves the original confirmation amount immutable');
rejected(fn () => $exec($d1, 'correct_receipt', ['id' => (string) $p2, 'amount' => '3499.99'] + $why),
    'receipt correction cannot invalidate allocations');
rejected(fn () => $exec($d1, 'delete_draft', ['id' => (string) $p2] + $why), 'confirmed payment cannot be deleted through finance');
$draft = $exec($d1, 'draft', ['amount' => '1', 'received_on' => '2027-07-01']);
$delete = $exec($d1, 'delete_draft', ['id' => (string) $draft] + $why);
verified($db->table('finance_payments')->where('id', $draft)->countAllResults() === 0
    && (int) json_decode($store($d1)->row('finance_ledger', $delete)['details'], true)['id'] === $draft,
    'unused draft is physically removed and its original values remain in audit');
rejected(fn () => $db->query('DELETE FROM finance_payments WHERE id=?', [$p2]), 'database forbids deleting confirmed payments', \CodeIgniter\Database\Exceptions\DatabaseException::class);
rejected(fn () => $db->query('UPDATE finance_ledger SET reason=? WHERE id=?', ['rewritten', $delete]),
    'database forbids updating journal facts', \CodeIgniter\Database\Exceptions\DatabaseException::class);

$terms = ['name' => 'Пакет 3', 'amount' => '10000', 'lesson_count' => '3', 'validity_days' => '5'];
$tariff = $exec($d1, 'tariff', $terms + $why);
$pack1 = $exec($d1, 'buy', ['preparation_id' => '1', 'tariff_id' => (string) $tariff, 'funding_ids' => (string) $a1] + $why);
$tariff2 = $exec($d1, 'tariff', ['previous_id' => (string) $tariff, 'amount' => '11000'] + $terms + $why);
$old = $store($d1)->row('finance_packages', $pack1);
verified((int) $old['tariff_id'] === $tariff && (int) $old['price_cents'] === 1000000
    && (int) $store($d1)->row('finance_tariffs', $tariff2)['price_cents'] === 1100000
    && $db->table('finance_ledger')->where('kind', 'tariff_revised')->countAllResults() === 1,
    'tariff revision is audited and does not change purchase conditions');
rejected(fn () => $db->query('UPDATE finance_packages SET price_cents=1 WHERE id=?', [$pack1]),
    'database protects historical package price', \CodeIgniter\Database\Exceptions\DatabaseException::class);
$slots = static fn (int $id): array => $db->table('finance_slots')->where('package_id', $id)->orderBy('slot_no')->get()->getResultArray();
$costs = array_map('intval', array_column($slots($pack1), 'amount_cents'));
verified($costs === [333334, 333333, 333333] && array_sum($costs) === 1000000, 'three slot costs exactly preserve 10,000 rubles');
$purchase = static fn (string $at, int $prep, string $sum, string $lessons, string $days, string $funding) =>
    $exec($at, 'buy', ['preparation_id' => (string) $prep, 'amount' => $sum, 'lesson_count' => $lessons,
        'validity_days' => $days, 'funding_ids' => $funding, 'name' => 'Пакет'] + $why);
rejected(fn () => $purchase($d2, 1, '1', '1.5', '7', (string) $a2), 'fractional number of lessons is rejected');
rejected(fn () => $purchase($d2, 4, '1', '1', '7', (string) $a2), 'same student cannot use funds from another preparation');
rejected(fn () => $exec($d2, 'reverse_allocation', ['id' => (string) $a1] + $why), 'funding cannot be reversed while its package exists');
$pack2 = $purchase($d2, 1, '2500', '2', '30', $a2 . ',' . $a3);
$packB = $purchase($d2, 2, '3000', '1', '1', (string) $b1);

$db->query(<<<'SQL'
CREATE TRIGGER test_fail_finance_purchase BEFORE INSERT ON finance_ledger FOR EACH ROW BEGIN
IF NEW.kind='package_created' AND NEW.preparation_id=3 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Simulated journal failure';
END IF;
END
SQL);
$beforeCounts = array_map(static fn ($table) => $db->table($table)->countAllResults(),
    ['finance_packages', 'finance_slots', 'finance_funding', 'finance_ledger', 'finance_requests']);
$payload = ['preparation_id' => '3', 'amount' => '2000', 'lesson_count' => '3', 'validity_days' => '45',
    'funding_ids' => (string) $c1, 'name' => 'Вера'] + $why;
$retryKey = bin2hex(random_bytes(16));
rejected(fn () => $exec($d2, 'buy', $payload, $retryKey), 'forced late journal failure aborts purchase', RuntimeException::class);
$db->query('DROP TRIGGER test_fail_finance_purchase');
$afterCounts = array_map(static fn ($table) => $db->table($table)->countAllResults(),
    ['finance_packages', 'finance_slots', 'finance_funding', 'finance_ledger', 'finance_requests']);
verified($beforeCounts === $afterCounts, 'MySQL rolled back package, funding, slots, journal and request key');
$packC = $exec($d2, 'buy', $payload, $retryKey);
verified($db->table('finance_funding')->where('package_id', $pack2)->countAllResults() === 2
    && $db->table('finance_slots')->where('package_id', $packC)->countAllResults() === 3,
    'same package may use multiple payments and rolled-back requests can be retried');

$lesson = static function (string $day, string $target, string $hour) use ($calendar, $db): array {
    $id = $calendar('2027-07-01 06:00:00')->create([
        'type' => 'lesson', 'target' => $target, 'title' => 'Финансовая проверка',
        'starts_at' => $day . 'T' . $hour . ':00', 'ends_at' => $day . 'T' . ((int) $hour + 1) . ':00',
    ], 1);
    $calendar($day . ' 15:00:00')->confirm($id, 1);
    return [$id, $db->table('calendar_participants')->where('entry_id', $id)->orderBy('student_id')->get()->getResultArray()];
};
$decide = static function (string $now, int $entry, array $participant, string $prev, string $new) use ($calendar, $why): void {
    $calendar($now)->record($entry, (int) $participant['id'], 'charge_decision', ['previous' => $prev, 'value' => $new] + $why, 1);
};
$debit = static function (int $participant) use ($db): ?array {
    return $db->table('finance_ledger l')->select('l.*')->join('finance_slots s', 's.active_debit_id=l.id')
        ->where('s.active_participant_id', $participant)->get()->getRowArray();
};
[$g1, [$ann, $boris]] = $lesson('2027-07-03', 'group:1', '10');
$db->query(<<<'SQL'
CREATE TRIGGER test_fail_finance_debit BEFORE INSERT ON finance_ledger FOR EACH ROW BEGIN
IF NEW.kind='debit' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Simulated debit failure'; END IF;
END
SQL);
$beforeDecisionHistory = $db->table('calendar_history')->countAllResults();
rejected(fn () => $calendar($d3)->record($g1, (int) $ann['id'], 'attendance', ['previous' => 'pending', 'value' => 'absent'], 1),
    'a debit failure aborts the calendar decision as well', RuntimeException::class);
$db->query('DROP TRIGGER test_fail_finance_debit');
$untouched = $store($d3)->row('calendar_participants', (int) $ann['id']);
verified($untouched['attendance'] === 'pending' && $untouched['charge_decision'] === 'pending'
    && $store($d3)->row('finance_packages', $pack1)['activated_on'] === null
    && $db->table('calendar_history')->countAllResults() === $beforeDecisionHistory
    && $debit((int) $ann['id']) === null, 'calendar history, package activation and slot state roll back together');
$calendar($d3)->record($g1, (int) $ann['id'], 'attendance', ['previous' => 'pending', 'value' => 'absent'], 1);
$annDebit = $debit((int) $ann['id']);
verified((int) $annDebit['package_id'] === $pack1 && (int) $annDebit['amount_cents'] === 333334 && $debit((int) $boris['id']) === null,
    'group absence charges only that participant and oldest package first');
verified($store($d3)->row('finance_packages', $pack1)['activated_on'] === '2027-07-03'
    && $store($d3)->row('finance_packages', $pack1)['expires_before'] === '2027-07-08',
    'first financial debit on absence activates package and counts activation day');
$decide($d3, $g1, $boris, 'pending', 'charge');
$bDebit = $debit((int) $boris['id']);
verified((int) $bDebit['package_id'] === $packB && (int) $bDebit['preparation_id'] === 2
    && $store($d3)->row('finance_packages', $packB)['expires_before'] === '2027-07-04',
    'group participants receive independent debits and one-day validity includes only activation day');
verified($exec($d3, 'post_debit', ['id' => (string) $ann['id']]) === (int) $annDebit['id']
    && $db->table('finance_ledger')->where('kind', 'debit')->where('participant_id', $ann['id'])->countAllResults() === 1,
    'reposting a calendar charge under another request key does not debit twice');

$exec($d4, 'freeze', ['id' => (string) $pack1, 'until' => '2027-07-05'] + $why);
[$g2, [$ann2, $boris2]] = $lesson('2027-07-04', 'group:1', '10');
$calendar($d4)->record($g2, (int) $ann2['id'], 'attendance', ['previous' => 'pending', 'value' => 'absent'], 1);
$decide($d4, $g2, $boris2, 'pending', 'charge');
$secondDebit = $debit((int) $ann2['id']);
verified((int) $secondDebit['package_id'] === $pack2 && $debit((int) $boris2['id']) === null,
    'FIFO skips a frozen older package and an expired package in another preparation');
$calendar($d4)->record($g2, (int) $ann2['id'], 'attendance', ['previous' => 'absent', 'value' => 'present'] + $why, 1);
verified($debit((int) $ann2['id']) === null && $db->table('finance_ledger')->where('reverses_id', $secondDebit['id'])
    ->where('package_id', $pack2)->countAllResults() === 1, 'correcting an automatic absence returns that exact package slot');

$integrity = static fn (string $now): array => (new FinanceIntegrity($store($now)))->daily();
verified($integrity($d6) === [] && $integrity($d6) === []
    && $store($d6)->row('finance_packages', $pack1)['expires_before'] === '2027-07-10',
    'daily check auto-thaws on the configured date and extends exactly for elapsed freeze days');
verified($db->table('finance_ledger')->where(['package_id' => $pack1, 'kind' => 'thaw'])->countAllResults() === 1,
    're-running daily maintenance cannot duplicate thaw journal events or notices');
[$g3, [$ann3]] = $lesson('2027-07-06', 'group:1', '10');
$decide($d6, $g3, $ann3, 'pending', 'charge');
[$g4, [$ann4]] = $lesson('2027-07-07', 'group:1', '10');
$decide($d7, $g4, $ann4, 'pending', 'charge');
$packDebits = $db->table('finance_ledger')->where(['package_id' => $pack1, 'kind' => 'debit'])->get()->getResultArray();
verified(count($packDebits) === 3 && array_sum(array_column($packDebits, 'amount_cents')) === 1000000,
    'FIFO resumes the oldest thawed package and its debit costs sum exactly to its price');
$exec($d7, 'freeze', ['id' => (string) $pack2] + $why);
$exec('2027-07-08 15:00:00', 'thaw', ['id' => (string) $pack2] + $why);
$exec('2027-07-09 15:00:00', 'freeze', ['id' => (string) $pack2] + $why);
$exec($d11, 'thaw', ['id' => (string) $pack2] + $why);
verified($db->table('finance_freezes')->where('package_id', $pack2)->where('ended_before IS NOT NULL')->countAllResults() === 2
    && $store($d11)->row('finance_packages', $pack2)['expires_before'] === '2027-08-06',
    'multiple indefinite freezes extend by elapsed days without resetting package validity');

$refund = $exec($d11, 'refund', ['id' => (string) $annDebit['id']] + $why);
$refundRow = $store($d11)->row('finance_ledger', $refund);
verified((int) $refundRow['package_id'] === $pack1 && (int) $refundRow['slot_no'] === 1
    && (int) $refundRow['amount_cents'] === -333334 && $slots($pack1)[0]['active_debit_id'] === null
    && $store($d11)->row('calendar_participants', (int) $ann['id'])['charge_decision'] === 'no_charge',
    'return restores original expired slot at its original cost and records independent teacher decision');
verified($exec($d11, 'refund', ['id' => (string) $annDebit['id']] + $why) === $refund,
    'a repeat return cannot release another slot');
$summary = (new FinanceRead($store($d11)))->totals();
verified((int) $summary['received'] === 1980000 && (int) $summary['earned'] === 966666
    && (int) $summary['expired_cents'] === 333334,
    'received, earned and expired unused value are separate after an expired-package return');
rejected(fn () => $exec($d11, 'extend', ['id' => (string) $pack1, 'days' => '2']),
    'a teacher must give a reason to extend a package');
$exec($d11, 'extend', ['id' => (string) $pack1, 'days' => '2'] + $why);
verified($store($d11)->row('finance_packages', $pack1)['expires_before'] === '2027-07-13',
    'extension restores expired package from current date with full number of days');
[$g5, [$ann5]] = $lesson('2027-07-11', 'group:1', '10');
$decide($d11, $g5, $ann5, 'pending', 'charge');
$again = $debit((int) $ann5['id']);
verified((int) $again['package_id'] === $pack1 && (int) $again['slot_no'] === 1 && (int) $again['amount_cents'] === 333334,
    'restored original slot is reused in FIFO at the same price');
$exec($d11, 'refund', ['id' => (string) $annDebit['id']] + $why);
verified((int) $debit((int) $ann5['id'])['id'] === (int) $again['id'],
    'replaying the old reversal preserves the later debit occupying its slot');

foreach (['2027-07-04', '2027-07-06', '2027-07-07'] as $day) {
    [$entry, [$vera]] = $lesson($day, 'preparation:3', '13');
    $decide($day . ' 15:00:00', $entry, $vera, 'pending', 'charge');
}
$notices = $db->table('finance_notifications')->where('preparation_id', 3)->where('kind', 'remaining')->orderBy('id')->get()->getResultArray();
verified(array_map('intval', array_column($notices, 'remaining')) === [2, 1, 0],
    'balance thresholds notify once per debit crossing 2, 1 and 0');
verified($integrity($d11) === [] && $integrity($d11) === []
    && $db->table('finance_notifications')->where('preparation_id', 3)->countAllResults() === 3,
    'daily maintenance does not repeat balance notices');
verified($db->table('finance_notifications')->whereIn('kind', ['expiry', 'freeze', 'thaw', 'extension'])->countAllResults() >= 7,
    'expiry, freezing, thaw and extension produce package notices');
$void = $exec($d11, 'void_package', ['id' => (string) $pack2] + $why);
verified($store($d11)->row('finance_ledger', $void)['kind'] === 'package_voided'
    && count($slots($pack2)) === 2, 'package correction releases credit with historical package, funding and slots intact');
$exec($d11, 'reverse_allocation', ['id' => (string) $a2] + $why);
verified($payment->paymentBalance($p1)['allocated'] === 1300000, 'corrected package funding can be returned to the original payment');

$db->query('UPDATE finance_slots SET active_debit_id=NULL,active_participant_id=NULL WHERE active_debit_id=?', [$again['id']]);
verified(isset($integrity($d11)['debits']), 'daily integrity detects a ledger debit without its live slot');
$db->query('UPDATE finance_slots SET active_debit_id=?,active_participant_id=? WHERE package_id=? AND slot_no=?',
    [$again['id'], $ann5['id'], $pack1, 1]);
verified($integrity($d11) === [], 'ledger, receipts, reversals, funding, purchases and slots reconcile');

$db->table('crm_time_settings')->where('id', 1)->update(['finance_timezone' => 'America/New_York']);
$newPayment = $exec($d11, 'draft', ['amount' => '1400', 'received_on' => '2027-07-11']);
$exec($d11, 'confirm', ['id' => (string) $newPayment]);
$newAllocation = $allocate($d11, $newPayment, 4, '1400');
$timezonePackage = $purchase($d11, 4, '1400', '1', '1', (string) $newAllocation);

$berlin = new DateTimeZone('Europe/Berlin');
$teaching = new CalendarService($db, $berlin, new DateTimeImmutable('2027-07-11 08:00:00', $berlin));
$lessonId = $teaching->create([
    'type' => 'lesson', 'target' => 'preparation:4', 'title' => 'Граница даты учёта',
    'starts_at' => '2027-07-11T21:00', 'ends_at' => '2027-07-11T22:00',
], 1);
$instant = new DateTimeImmutable('2027-07-12T00:30:00+02:00');
$teaching = new CalendarService($db, $berlin, $instant);
$teaching->confirm($lessonId, 1);
$cp = $db->table('calendar_participants')->where('entry_id', $lessonId)->get()->getRowArray();
$teaching->record($lessonId, (int) $cp['id'], 'attendance', ['previous' => 'pending', 'value' => 'absent'], 1);
$posted = $debit((int) $cp['id']);
verified($posted['effective_on'] === '2027-07-11' && $posted['occurred_at'] === '2027-07-11 22:30:00.000000'
    && $store($d11)->row('finance_packages', $timezonePackage)['expires_before'] === '2027-07-12',
    'calendar posting uses the accounting day even when the teacher is already on the following local day');
$beforeMidnight = FinanceStore::connect($db, new DateTimeImmutable('2027-07-12T03:59:00Z'));
$afterMidnight = FinanceStore::connect($db, new DateTimeImmutable('2027-07-12T04:01:00Z'));
verified($beforeMidnight->today === '2027-07-11' && $afterMidnight->today === '2027-07-12'
    && (new FinanceIntegrity($beforeMidnight))->daily() === [] && (new FinanceIntegrity($afterMidnight))->daily() === []
    && $db->table('finance_ledger')->where(['package_id' => $timezonePackage, 'kind' => 'expiry', 'effective_on' => '2027-07-12'])->countAllResults() === 1,
    'daily finance check observes midnight in the configured accounting zone');
$db->table('users')->where('id', 1)->update(['timezone' => 'Pacific/Auckland']);
verified($store($d11)->row('finance_ledger', (int) $posted['id']) === $posted
    && $teaching->entry($lessonId)['starts_at'] === '2027-07-11 19:00:00',
    'changing the teacher profile preserves the posted debit and lesson UTC instant');
$db->table('crm_time_settings')->where('id', 1)->update(['finance_timezone' => 'Europe/Moscow']);


// Separate money and integer lessons, with the original immutable ledger as source.
$at = '2027-07-13 15:00:00';
$payment50 = $exec($at,'draft',['amount'=>'15000','received_on'=>'2027-07-13','student_id'=>'1']);
$exec($at,'confirm',['id'=>(string)$payment50]);
$fund50 = $allocate($at,$payment50,4,'15000');
$package50 = $purchase($at,4,'15000','10','90',(string)$fund50);
$assertBalance = static function (string $now,int $count,int $cents) use ($store,$package50): void {
    $reader = new FinanceRead($store($now),1);
    $rows = array_column($reader->packages(1),null,'id');
    $row = $rows[$package50];
    verified((int)$row['unused_lessons']===$count && (int)$row['unused_cents']===$cents
        && (int)$reader->studentMoneyBalances(1)[4]===$cents
        && (int)$reader->preparationBalances([4])[4]['cents']===$cents,
        "package and student money balance = $count lessons / $cents cents");
};
$assertBalance($at,10,1500000);
$events50 = [];
foreach (['half','charge','half','no_charge'] as $i=>$choice) {
    $day = '2027-07-'.(13+$i);
    [$entry,[$cp]] = $lesson($day,'preparation:4','10');
    $events50[] = [$entry,$cp];
    $decide($day.' 15:00:00',$entry,$cp,'pending',$choice);
    [$count,$sum] = [[9,1425000],[8,1275000],[7,1200000],[7,1200000]][$i];
    $assertBalance($day.' 15:00:00',$count,$sum);
}
[$entry,$cp] = $events50[0];
$firstHalf = $debit((int)$cp['id']);
verified((int)$firstHalf['amount_cents']===75000 && (int)$firstHalf['lesson_count']===1
    && (int)json_decode($firstHalf['details'],true)['retained_cents']===75000,'half debit is exactly half price and one integer lesson');
$now = '2027-07-17 15:00:00';
$decide($now,$entry,$cp,'half','charge');
$assertBalance($now,7,1125000);
$decide($now,$entry,$cp,'charge','half');
$assertBalance($now,7,1200000);
$decide($now,$entry,$cp,'half','no_charge');
$assertBalance($now,8,1275000);
$decide($now,$entry,$cp,'no_charge','charge');
$assertBalance($now,7,1125000);
$decide($now,$entry,$cp,'charge','no_charge');
$assertBalance($now,8,1275000);
$decide($now,$entry,$cp,'no_charge','half');
$assertBalance($now,7,1200000);
$secondHalf = $debit((int)$cp['id']);
$refund50 = $exec($now,'refund',['id'=>(string)$secondHalf['id']]+$why);
$assertBalance($now,8,1275000);
verified($exec($now,'refund',['id'=>(string)$secondHalf['id']]+$why)===$refund50,'half refund idempotent');
$assertBalance($now,8,1275000);
for ($i=0;$i<8;$i++) {
    $day = '2027-07-'.(18+$i);
    [$entry,[$cp]] = $lesson($day,'preparation:4','10');
    $decide($day.' 15:00:00',$entry,$cp,'pending','half');
    $assertBalance($day.' 15:00:00',7-$i,1275000-75000*($i+1));
}
$assertBalance('2027-07-25 15:00:00',0,675000);
verified($integrity('2027-07-25 15:00:00')===[],'half debits and compensating operations reconcile');

// Carry the saved money across purchases on the same preparation, without new debt or a fractional lesson.
$now = '2027-07-26 15:00:00';
$db->table('teaching_conditions')->insert(['preparation_id'=>4,'unit_cents'=>150000,'package_count'=>6,
    'package_cents'=>900000,'minutes'=>90,'revision'=>1]);
$receiptInput = ['preparation_id'=>'4','quantity'=>'6','comment'=>'Перенос сохранённых средств'];
$receiptKey = bin2hex(random_bytes(16));
$db->query("CREATE TRIGGER test_fail_teacher_receipt BEFORE INSERT ON teacher_receipts FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Simulated teacher receipt failure'");
$before = array_map(fn($t)=>$db->table($t)->countAllResults(),['finance_payments','finance_requests','teacher_receipts']);
rejected(fn()=>$exec($now,'draft',$receiptInput,$receiptKey),'receipt failure rolls back payment and idempotency key',RuntimeException::class);
$db->query('DROP TRIGGER test_fail_teacher_receipt');
verified($before===array_map(fn($t)=>$db->table($t)->countAllResults(),['finance_payments','finance_requests','teacher_receipts']),'payment and teacher_receipts are atomic');
$nextPay = $exec($now,'draft',$receiptInput,$receiptKey);
verified((int)$store($now)->row('finance_payments',$nextPay)['amount_cents']===225000
    && $exec($now,'draft',$receiptInput,$receiptKey)===$nextPay,'6750 rubles reduces new 9000 ruble payment and retry is idempotent');
$exec($now,'confirm',['id'=>(string)$nextPay]);
$nextAlloc = $allocate($now,$nextPay,4,'2250');
$nextPackage = $purchase($now,4,'9000','6','90',(string)$nextAlloc);
$balances = array_column((new FinanceRead($store($now),1))->packages(1),null,'id');
verified((int)$balances[$package50]['unused_cents']===0 && (int)$balances[$nextPackage]['unused_cents']===900000
    && (int)(new FinanceRead($store($now),1))->studentMoneyBalances(1)[4]===900000,'old retained money applied once to next package');
$lastHalf = $debit((int)$cp['id']);
$exec($now,'refund',['id'=>(string)$lastHalf['id']]+$why);
$balances = array_column((new FinanceRead($store($now),1))->packages(1),null,'id');
verified((int)$balances[$package50]['unused_cents']===75000 && (int)$balances[$package50]['unused_lessons']===1,
    'refund after transfer restores only actually charged 750 rubles and one lesson');
[$entry,[$cp]] = $lesson('2027-07-26','preparation:4','10');
rejected(fn()=>$decide($now,$entry,$cp,'pending','charge'),'100 percent refused if the FIFO package has only 750 rubles after transfer');
$decide($now,$entry,$cp,'pending','half');
$balances = array_column((new FinanceRead($store($now),1))->packages(1),null,'id');
verified((int)$balances[$package50]['unused_cents']===0 && (int)$balances[$package50]['unused_lessons']===0,
    'half debit from partially funded restored slot uses exactly remaining 750 rubles');
verified($integrity($now)===[],'retained funding and compensating debit reconcile without overdraft');
// An odd-cent discounted package and expiration of its last whole slot.
$oddPay = $exec($now,'draft',['amount'=>'1500.01','received_on'=>'2027-07-26','student_id'=>'3']);
$exec($now,'confirm',['id'=>(string)$oddPay]);
$oddAlloc = $allocate($now,$oddPay,3,'1500.01');
$oddPkg = $purchase($now,3,'1500.01','1','1',(string)$oddAlloc);
[$entry,[$cp]] = $lesson('2027-07-27','preparation:3','13');
$decide('2027-07-27 15:00:00',$entry,$cp,'pending','half');
$oddDebit = $debit((int)$cp['id']);
verified((int)$oddDebit['amount_cents']===75000 && (int)json_decode($oddDebit['details'],true)['retained_cents']===75001,
    'odd kopeck stays on balance, no fractional lesson');
$late = '2027-08-03 15:00:00';
verified($integrity($late)===[] && (int)(new FinanceRead($store($late),1))->studentMoneyBalances(3)[3]===75001,
    'retained money survives expiry of all lessons');
$transferAll = $purchase($late,3,'750.01','1','30','');
verified((int)(new FinanceRead($store($late),1))->studentMoneyBalances(3)[3]===75001,
    'a package can be bought entirely from retained money without zero-valued payment');
$exec($late,'void_package',['id'=>(string)$transferAll]+$why);
verified((int)(new FinanceRead($store($late),1))->studentMoneyBalances(3)[3]===75001 && $integrity($late)===[],
    'voiding unfired target package returns source funding without rewriting history');

// Credit is transferable from an active package even if one untouched slot remains.
$db->table('preparations')->insert(['id'=>5,'student_id'=>3,'subject_id'=>2,'direction_id'=>1,'exam_year'=>2027,'format'=>'individual','created_by'=>1]);
$now = '2027-08-04 15:00:00';
$activePay = $exec($now,'draft',['amount'=>'3000','received_on'=>'2027-08-04','student_id'=>'3']);
$exec($now,'confirm',['id'=>(string)$activePay]);
$activeAlloc = $allocate($now,$activePay,5,'3000');
$activePkg = $purchase($now,5,'3000','2','90',(string)$activeAlloc);
[$entry,[$cp]] = $lesson('2027-08-05','preparation:5','10');
$now = '2027-08-05 15:00:00';
$decide($now,$entry,$cp,'pending','half');
$activePay2 = $exec($now,'draft',['amount'=>'750','received_on'=>'2027-08-05','student_id'=>'3']);
$exec($now,'confirm',['id'=>(string)$activePay2]);
$activeAlloc2 = $allocate($now,$activePay2,5,'750');
$activePkg2 = $purchase($now,5,'1500','1','90',(string)$activeAlloc2);
$activeBalances = array_column((new FinanceRead($store($now),1))->packages(3),null,'id');
verified((int)$activeBalances[$activePkg]['unused_cents']===150000 && (int)$activeBalances[$activePkg]['unused_lessons']===1
    && (int)$activeBalances[$activePkg2]['unused_cents']===150000 && (int)$activeBalances[$activePkg2]['unused_lessons']===1,
    'active package retained money is transferable while unconsumed slot remains intact');
verified($integrity($now)===[],'active package transfer reconciles');

require __DIR__ . "/residual_safety.php";
require __DIR__ . "/group_plan_safety.php";
require __DIR__ . "/audit_history_safety.php";

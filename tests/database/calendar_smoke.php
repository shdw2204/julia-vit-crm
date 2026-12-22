<?php

declare(strict_types=1);

use App\Libraries\Calendar\CalendarConfirmation;
use App\Libraries\Calendar\CalendarService;
use App\Libraries\Calendar\Schedule;
use CodeIgniter\Boot;
use Config\Paths;

if (PHP_SAPI !== 'cli' || $argc !== 2) {
    fwrite(STDERR, "Usage: php tests/database/calendar_smoke.php <empty-migrated-database>\n");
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
foreach (['users', 'students', 'preparations', 'student_groups', 'calendar_history'] as $table) {
    if ($db->table($table)->countAllResults() !== 0) {
        throw new RuntimeException("Use an empty migrated test database. Table {$table} contains records.");
    }
}

function check(bool $passed, string $test): void
{
    if (! $passed) {
        throw new RuntimeException("Failed: {$test}");
    }
    echo "OK: {$test}\n";
}

function rejects(callable $action, string $message, string $test): void
{
    try {
        $action();
    } catch (DomainException $error) {
        check(str_contains($error->getMessage(), $message), $test);
        return;
    }
    check(false, $test);
}

$zone = new DateTimeZone('Europe/Moscow');
$service = static fn (string $now): CalendarService => new CalendarService($db, $zone, new DateTimeImmutable($now, $zone));
$db->query("INSERT INTO users (id, email, password_hash, role, status) VALUES (1, 'teacher@example.test', 'fixture', 'teacher', 'active')");
$db->query("INSERT INTO students (id, full_name, created_by) VALUES (1, 'Ирина', 1), (2, 'Павел', 1), (3, 'Анна', 1)");
$db->query("INSERT INTO subjects (id, name, slug) VALUES (2, 'Информатика', 'cs')");
$db->query("INSERT INTO preparations (id, student_id, subject_id, direction_id, exam_year, format, created_by)
    VALUES (1, 1, 1, 1, 2027, 'individual', 1), (2, 2, 1, 1, 2027, 'group', 1),
           (3, 3, 1, 1, 2027, 'group', 1), (4, 2, 2, 1, 2027, 'individual', 1)");
$db->query("INSERT INTO student_groups (id, subject_id, direction_id, exam_year, name, status, teacher_id)
    VALUES (1, 1, 1, 2027, 'Группа А', 'active', 1), (2, 1, 1, 2027, 'Группа Б', 'active', 1)");
$db->query("INSERT INTO group_memberships (group_id, preparation_id, student_id, joined_at, created_by)
    VALUES (1, 2, 2, '2027-01-01 09:00:00', 1), (1, 3, 3, '2027-01-01 09:00:00', 1)");

$calendar = $service('2027-02-01 08:00:00');
$entryInput = static fn (string $start, string $end, array $other = []): array => $other + [
    'type' => 'lesson', 'target' => 'preparation:1', 'title' => 'Занятие', 'starts_at' => $start, 'ends_at' => $end,
];
$calendar->addWorkHours(['weekday' => '1', 'from' => '09:00', 'to' => '13:00'], 1);
$calendar->addWorkHours(['weekday' => '1', 'from' => '13:00', 'to' => '21:00'], 1);
rejects(fn () => $calendar->addWorkHours(['weekday' => '1', 'from' => '12:00', 'to' => '14:00'], 1),
    'пересекаются', 'work-hour overlaps are rejected');
$groupEntry = $calendar->create($entryInput('2027-02-01T10:00', '2027-02-01T11:00', ['target' => 'group:1']), 1);
check($calendar->entry($groupEntry)['starts_at'] === '2027-02-01 07:00:00', 'local times are stored in UTC');
$individual = $calendar->create($entryInput('2027-02-01T11:00', '2027-02-01T12:00'), 1);
check($individual !== null, 'adjacent lessons can be scheduled');
rejects(fn () => $calendar->create($entryInput('2027-02-01T10:30', '2027-02-01T11:30'), 1),
    'Пересечение', 'overlap across individual and group lessons is rejected');
rejects(fn () => $calendar->create($entryInput('2027-02-01T08:30', '2027-02-01T09:30'), 1),
    'рабочие часы', 'out-of-hours lessons require explicit confirmation');
$acrossHours = $calendar->create($entryInput('2027-02-01T12:30', '2027-02-01T13:30'), 1);
check($acrossHours !== null, 'adjacent working windows cover one lesson');
rejects(fn () => $calendar->confirm($groupEntry, 1), 'завершившееся', 'future lessons cannot be confirmed');
$calendar->create($entryInput('2027-02-08T14:00', '2027-02-08T15:00', ['type' => 'personal']), 1);
$holiday = $calendar->create($entryInput('2027-02-15T14:00', '2027-02-15T14:00', [
    'type' => 'holiday', 'all_day' => '1',
]), 1);
check($calendar->entry($holiday)['starts_at'] === '2027-02-14 21:00:00'
    && $calendar->entry($holiday)['ends_at'] === '2027-02-15 21:00:00', 'all-day holiday uses local midnight boundaries');

$calendar->create($entryInput('2027-02-01T14:00', '2027-02-01T15:00', [
    'frequency' => 'weekly', 'repeat_every' => '1',
]), 1);
$rule = $db->table('calendar_series')->get()->getRowArray();
$slots = static fn () => $db->table('calendar_entries')->where('series_id', $rule['id'])
    ->orderBy('occurrence_local')->get()->getResultArray();
$generated = $slots();
check(count($generated) === 13 && end($generated)['occurrence_local'] === '2027-04-26 14:00:00',
    'open series uses an inclusive rolling +90-day horizon');
check($generated[1]['status'] === 'conflict' && $generated[2]['status'] === 'conflict',
    'personal event and full-day holiday produce visible conflicts');
$calendar->reschedule((int) $generated[1]['id'], $entryInput('2027-02-08T15:00', '2027-02-08T16:00', [
    'reason' => 'Свободный интервал после личного события',
]), 1);
$calendar->cancel((int) $generated[2]['id'], ['reason' => 'Праздничный день'], 1);
check($calendar->extend() === 0, 'same-day generation is idempotent');
check($service('2027-02-02 08:00:00')->extend() === 1 && count($slots()) === 14,
    'the horizon adds exactly the next due occurrence');
$regenerated = $slots();
check($regenerated[1]['starts_at'] === '2027-02-08 12:00:00' && $regenerated[1]['status'] === 'scheduled'
    && $regenerated[2]['status'] === 'cancelled', 'extension preserves moved and cancelled occurrences');

$db->query("UPDATE group_memberships SET status = 'ended', left_at = '2027-02-01 08:30:00' WHERE student_id = 2 AND status = 'active'");
$db->query("INSERT INTO group_memberships (group_id, preparation_id, student_id, joined_at, created_by)
    VALUES (2, 2, 2, '2027-02-01 08:30:00', 1)");
$later = $service('2027-02-01 16:00:00');
$later->confirm($groupEntry, 1);
$later->confirm($individual, 1);
$participants = static fn () => $db->table('calendar_participants')->where('entry_id', $groupEntry)
    ->orderBy('student_id')->get()->getResultArray();
$original = $participants();
check(count($original) === 2 && (int) $original[0]['preparation_id'] === 2
    && (int) $original[1]['preparation_id'] === 3 && (int) $original[0]['membership_id'] === 1,
    'confirmation keeps roster at lesson time after a group transfer');
check($db->table('calendar_participants')->where('entry_id', $individual)->countAllResults() === 1,
    'individual confirmation uses its own preparation');
$later->record($groupEntry, (int) $original[0]['id'], 'attendance', ['previous' => 'pending', 'value' => 'absent'], 1);
check($participants()[0]['charge_decision'] === 'charge' && $participants()[0]['charge_source'] === 'default_absence',
    'absence sets a separate default charge decision');
rejects(fn () => $later->record($groupEntry, (int) $original[0]['id'], 'charge_decision', [
    'previous' => 'charge', 'value' => 'charge',
], 1), 'причину', 'financial decisions require a reason');
$later->record($groupEntry, (int) $original[0]['id'], 'charge_decision', [
    'previous' => 'charge', 'value' => 'charge', 'reason' => 'Согласованное правило',
], 1);
rejects(fn () => $later->record($groupEntry, (int) $original[0]['id'], 'attendance', [
    'previous' => 'pending', 'value' => 'present',
], 1), 'изменились', 'stale changes do not overwrite attendance');
$later->record($groupEntry, (int) $original[1]['id'], 'attendance', ['previous' => 'pending', 'value' => 'present'], 1);
$later->record($groupEntry, (int) $original[1]['id'], 'charge_decision', [
    'previous' => 'pending', 'value' => 'no_charge', 'reason' => 'Пробное занятие',
], 1);
$current = $participants();
check($current[0]['attendance'] === 'absent' && $current[0]['charge_decision'] === 'charge'
    && $current[1]['attendance'] === 'present' && $current[1]['charge_decision'] === 'no_charge'
    && (int) $current[0]['preparation_id'] === 2, 'finance decisions are independent and preparation-specific');
$decision = $db->table('calendar_history')->where('entity_type', 'entry')->where('entity_id', $groupEntry)
    ->where('action', 'charge_decision')->orderBy('id')->get()->getRowArray();
check(json_decode($decision['before_state'], true)['charge_source'] === 'default_absence'
    && json_decode($decision['after_state'], true)['charge_decision'] === 'charge'
    && (int) $decision['actor_id'] === 1 && $decision['reason'] === 'Согласованное правило', 'history records before, after, actor and reason');
rejects(fn () => $later->cancel($groupEntry, ['reason' => 'Тест отмены'], 1), 'закрыто',
    'confirmed lessons cannot be cancelled by scheduling actions');
$later->stopSeries((int) $rule['id'], ['reason' => 'Конец программы'], 1);
check($slots()[0]['status'] === 'scheduled' && $slots()[1]['status'] === 'cancelled'
    && $service('2027-02-15 08:00:00')->extend() === 0, 'stopping a series only cancels future slots and prevents extension');

$calendar->create($entryInput('2027-02-22T17:00', '2027-02-22T18:00', [
    'frequency' => 'weekly', 'repeat_every' => '2', 'until_date' => '2027-03-08',
]), 1);
$finite = $db->table('calendar_series')->where('until_date', '2027-03-08')->get()->getRowArray();
check($db->table('calendar_entries')->where('series_id', $finite['id'])->countAllResults() === 2,
    'finite series includes its end date and respects the interval');

$berlin = new DateTimeZone('Europe/Berlin');
rejects(fn () => Schedule::localDateTime('2027-03-28 02:30', $berlin), 'корректные', 'unavailable local clock time is rejected');
rejects(fn () => Schedule::localDateTime('2027-10-31 02:30', $berlin), 'повторяется', 'ambiguous local clock time is rejected');

$march = $service('2027-03-01 08:00:00');
$outOfHours = $entryInput('2027-03-02T10:00', '2027-03-02T11:00');
$countBefore = $db->table('calendar_entries')->countAllResults();
rejects(fn () => $march->create($outOfHours, 1), 'рабочие часы', 'v0.8.1 manual creation gives a warning');
check($db->table('calendar_entries')->countAllResults() === $countBefore, 'v0.8.1 warning makes no writes');
$manual = $march->create($outOfHours + ['accept_outside_hours' => '1'], 1);
check($march->entry($manual)['status'] === 'scheduled', 'v0.8.1 teacher can create outside working hours');
$moveOut = $entryInput('2027-03-02T11:30', '2027-03-02T12:30', ['reason' => 'Просьба ученика']);
rejects(fn () => $march->reschedule($manual, $moveOut, 1), 'рабочие часы', 'v0.8.1 manual move gives a warning');
check($march->entry($manual)['starts_at'] === '2027-03-02 07:00:00', 'v0.8.1 an unconfirmed move preserves old time');
$march->reschedule($manual, $moveOut + ['accept_outside_hours' => '1'], 1);
check($march->entry($manual)['starts_at'] === '2027-03-02 08:30:00'
    && $db->table('calendar_history')->where('entity_type', 'entry')->where('entity_id', $manual)
        ->where('action', 'outside_hours')->countAllResults() === 2, 'v0.8.1 confirmed move succeeds and both decisions are audited');

$info = $march->create($entryInput('2027-03-01T10:30', '2027-03-01T12:00', [
    'type' => 'personal', 'personal_mode' => 'informational',
]), 1);
$withInfo = $march->create($entryInput('2027-03-01T11:00', '2027-03-01T12:00'), 1);
$march->reschedule($info, $entryInput('2027-03-01T11:15', '2027-03-01T11:45', [
    'reason' => 'Уточнено время',
]), 1);
check((bool) $march->entry($info)['informational'] && $march->entry($withInfo)['status'] === 'scheduled',
    'v0.8.2 informational personal events can be booked and moved across lessons in either order');
rejects(fn () => $march->reschedule($info, $entryInput('2027-03-01T11:15', '2027-03-01T11:45', [
    'reason' => 'Попытка сменить вид', 'personal_mode' => 'blocking',
]), 1), 'Пересечение', 'v0.8.2 converting an overlapping personal event into a blocker is rejected');
$march->create($entryInput('2027-03-01T13:00', '2027-03-01T14:00', ['type' => 'personal']), 1);
rejects(fn () => $march->create($entryInput('2027-03-01T13:00', '2027-03-01T14:00'), 1),
    'Пересечение', 'v0.8.2 blocking personal events still block lessons');

function previewVacation(CalendarService $calendar, array $input): CalendarConfirmation
{
    try {
        $calendar->create($input, 1);
    } catch (CalendarConfirmation $preview) {
        return $preview;
    }
    throw new RuntimeException('Expected vacation preview.');
}

$vacation = $entryInput('2027-03-01T10:00', '2027-03-01T13:00', ['type' => 'vacation', 'title' => 'Отпуск']);
$preview = previewVacation($march, $vacation);
check($preview->canConfirm && array_map('intval', array_column($preview->lessons, 'id')) === [$withInfo]
    && $march->entry($withInfo)['status'] === 'scheduled'
    && $db->table('calendar_entries')->where('type', 'vacation')->countAllResults() === 0,
    'v0.8.5 vacation preview includes lessons only and writes nothing');
$newConflict = $march->create($entryInput('2027-03-01T12:00', '2027-03-01T13:00', ['target' => 'group:1']), 1);
$refreshed = previewVacation($march, $vacation + ['vacation_token' => $preview->vacationToken]);
check(count($refreshed->lessons) === 2 && $refreshed->vacationToken !== $preview->vacationToken
    && $march->entry($newConflict)['status'] === 'scheduled', 'v0.8.5 stale preview requires a new confirmation after schedule changes');
$vacationId = $march->create($vacation + ['vacation_token' => $refreshed->vacationToken], 1);
check($march->entry($vacationId)['status'] === 'scheduled' && $march->entry($withInfo)['status'] === 'conflict'
    && $march->entry($newConflict)['status'] === 'conflict'
    && $db->table('calendar_history')->where('action', 'vacation_conflict')->countAllResults() === 2,
    'v0.8.5 confirmed vacation reserves time and audits conflicts without cancelling lessons');
rejects(fn () => $march->create($entryInput('2027-03-01T12:00', '2027-03-01T13:00'), 1),
    'Пересечение', 'v0.8.5 confirmed vacation blocks new bookings');

$march->create($entryInput('2027-03-01T16:00', '2027-03-01T17:00', [
    'title' => 'Серия для редактирования', 'frequency' => 'weekly', 'repeat_every' => '1',
]), 1);
$root = (int) $db->table('calendar_series')->where('title', 'Серия для редактирования')->get()->getRowArray()['id'];
$seriesEntries = static fn (int $series) => $db->table('calendar_entries')->where('series_id', $series)
    ->orderBy('occurrence_local')->get()->getResultArray();
$base = $seriesEntries($root);
$first = (int) $base[0]['id'];
$single = (int) $base[1]['id'];
$cancelled = (int) $base[2]['id'];
$selected = (int) $base[3]['id'];
$afterFirst = $service('2027-03-01 18:30:00');
$afterFirst->confirm($first, 1);
$afterFirst->cancel($cancelled, ['reason' => 'Личное обстоятельство'], 1);
$afterFirst->reschedule($single, $entryInput('2027-03-08T15:00', '2027-03-08T16:00', [
    'title' => 'Отдельное занятие', 'reason' => 'Изменить один слот',
]), 1);
check($afterFirst->entry($single)['occurrence_local'] === $base[1]['occurrence_local']
    && $afterFirst->entry($single)['title'] === 'Отдельное занятие'
    && $afterFirst->entry($selected)['title'] === $base[3]['title'], 'v0.8.3 single edit preserves identity and other entries');
$revisionInput = $entryInput('2027-03-22T18:00', '2027-03-22T19:00', [
    'title' => 'Новое правило', 'frequency' => 'weekly', 'repeat_every' => '2', 'scope' => 'following',
    'expected_series' => (string) $root, 'reason' => 'Каждые две недели',
]);
$second = $afterFirst->reviseSeries($selected, $revisionInput, 1);
check($afterFirst->entry($selected)['status'] === 'superseded'
    && (int) $afterFirst->entry($selected)['replacement_series_id'] === $second
    && $afterFirst->entry($single)['status'] === 'scheduled'
    && $seriesEntries($second)[1]['occurrence_local'] === '2027-04-05 18:00:00',
    'v0.8.3 following scope splits on original slot and edits frequency while keeping previous slots');
check($afterFirst->series($root)['generate_before_date'] === '2027-03-22', 'v0.8.3 original rule cannot recreate the replaced tail');
$allInput = $entryInput('2027-03-01T20:00', '2027-03-01T21:00', [
    'title' => 'Все незавершённые', 'frequency' => 'weekly', 'repeat_every' => '1', 'scope' => 'unfinished',
    'expected_series' => (string) $second, 'reason' => 'Обновление всей серии',
]);
$third = $afterFirst->reviseSeries($root, $allInput, 1, true);
check($afterFirst->entry($first)['status'] === 'confirmed' && $afterFirst->entry($cancelled)['status'] === 'cancelled'
    && $afterFirst->entry($single)['status'] === 'superseded' && $seriesEntries($second)[0]['status'] === 'superseded'
    && $seriesEntries($third)[0]['occurrence_local'] === '2027-03-08 20:00:00'
    && $seriesEntries($third)[1]['occurrence_local'] === '2027-03-22 20:00:00',
    'v0.8.3 all unfinished scope spans revisions and skips confirmed and cancelled dates');
rejects(fn () => $afterFirst->reviseSeries($root, $allInput, 1, true), 'Серия изменилась',
    'v0.8.3 stale revision cannot create a duplicate rule');
$afterFirst->extend();
$countBefore = count($seriesEntries($third));
$afterFirst->extend();
check(count($seriesEntries($third)) === $countBefore
    && $db->table('calendar_history')->where('action', 'series_superseded')->where('entity_id', $selected)->countAllResults() === 1,
    'v0.8.3 repeated generation does not duplicate entries and preserves audit history');

$firstParticipant = $db->table('calendar_participants')->where('entry_id', $first)->get()->getRowArray();
$participant = (int) $firstParticipant['id'];
$absence = ['previous' => 'pending', 'value' => 'absent'];
$afterFirst->record($first, $participant, 'attendance', $absence, 1);
$afterFirst->record($first, $participant, 'attendance', ['previous' => 'absent', 'value' => 'present', 'reason' => 'Исправлена отметка'], 1);
$firstState = static fn () => $db->table('calendar_participants')->where('id', $participant)->get()->getRowArray();
check($firstState()['charge_decision'] === 'pending' && $firstState()['charge_source'] === 'unset',
    'v0.8.4 correcting an absence clears the automatic decision');
$afterFirst->record($first, $participant, 'attendance', ['previous' => 'present', 'value' => 'absent', 'reason' => 'Подтверждена неявка'], 1);
$afterFirst->record($first, $participant, 'charge_decision', [
    'previous' => 'charge', 'previous_source' => 'default_absence', 'value' => 'no_charge', 'reason' => 'Исключение преподавателя',
], 1);
check($firstState()['attendance'] === 'absent' && $firstState()['charge_decision'] === 'no_charge', 'v0.8.4 overriding charge leaves the absence');
$afterFirst->record($first, $participant, 'attendance', ['previous' => 'absent', 'value' => 'excused', 'reason' => 'Документ предоставлен'], 1);
check($firstState()['charge_decision'] === 'no_charge' && $firstState()['charge_source'] === 'manual'
    && $db->table('calendar_history')->where('entity_id', $first)->where('action', 'charge_default')->countAllResults() === 3
    && $db->table('calendar_history')->where('entity_id', $first)->where('action', 'charge_decision')->countAllResults() === 1,
    'v0.8.4 manual decisions survive attendance changes and all changes are audited');

$manualSeries = $entryInput('2027-03-02T17:00', '2027-03-02T18:00', [
    'title' => 'Явное исключение для первого слота', 'frequency' => 'daily', 'repeat_every' => '1',
    'until_date' => '2027-03-03',
]);
rejects(fn () => $march->create($manualSeries, 1), 'рабочие часы', 'v0.8.1 a manually chosen first slot also requires confirmation');
$march->create($manualSeries + ['accept_outside_hours' => '1'], 1);
$manualRule = $db->table('calendar_series')->where('title', $manualSeries['title'])->get()->getRowArray();
$manualSlots = $seriesEntries((int) $manualRule['id']);
check(array_column($manualSlots, 'status') === ['scheduled', 'conflict'],
    'v0.8.1 first-slot approval does not grant automatic approval to later slots');

$emptyVacation = $entryInput('2027-03-03T08:00', '2027-03-03T09:00', ['type' => 'vacation']);
$emptyPreview = previewVacation($march, $emptyVacation);
check($emptyPreview->canConfirm && $emptyPreview->lessons === [], 'v0.8.5 even an empty preview precedes vacation creation');
$protectedVacation = $entryInput('2027-03-01T16:00', '2027-03-01T17:00', ['type' => 'vacation']);
$protectedPreview = previewVacation($afterFirst, $protectedVacation);
check(! $protectedPreview->canConfirm && $protectedPreview->lessons[0]['status'] === 'confirmed'
    && $afterFirst->entry($first)['status'] === 'confirmed', 'v0.8.5 a confirmed lesson stays protected in vacation preview');

$berlin = new DateTimeZone('Europe/Berlin');
$berlinCalendar = new CalendarService($db, $berlin, new DateTimeImmutable('2027-03-19 08:00:00', $berlin));
$berlinCalendar->addWorkHours(['weekday' => '7', 'from' => '09:00', 'to' => '11:00'], 1);
$berlinCalendar->addWorkHours(['weekday' => '7', 'from' => '15:00', 'to' => '18:00'], 1);
$utcZone = new DateTimeZone('UTC');
$utcCalendar = new CalendarService($db, $utcZone, new DateTimeImmutable('2027-03-19 07:00:00', $utcZone));
$summer = $utcCalendar->create($entryInput('2027-03-28T07:15', '2027-03-28T08:15'), 1);
check($utcCalendar->entry($summer)['starts_at'] === '2027-03-28 07:15:00'
    && $db->table('calendar_work_hours')->where('timezone', 'Europe/Berlin')->countAllResults() === 2,
    'working hours keep the teacher zone and cover the same event when the editor uses UTC');
$personal = $berlinCalendar->create($entryInput('2027-03-28T12:00', '2027-03-28T12:00', [
    'type' => 'personal', 'all_day' => '1', 'personal_mode' => 'informational',
]), 1);
$personalRow = $utcCalendar->entry($personal);
check($personalRow['event_timezone'] === 'Europe/Berlin' && $personalRow['starts_at'] === '2027-03-27 23:00:00'
    && $personalRow['ends_at'] === '2027-03-28 22:00:00'
    && CalendarService::editZone($personalRow, $utcZone)->getName() === 'Europe/Berlin',
    'personal all-day event preserves its teacher zone and 23-hour DST day after the viewer changes');
$berlinCalendar->create($entryInput('2027-03-21T16:00', '2027-03-21T17:00', [
    'title' => 'Берлинская серия', 'frequency' => 'weekly', 'repeat_every' => '1',
    'until_date' => '2027-04-04',
]), 1);
$spring = $db->table('calendar_series')->where('title', 'Берлинская серия')->get()->getRowArray();
$springEntries = $seriesEntries((int) $spring['id']);
check($spring['timezone'] === 'Europe/Berlin'
    && array_column($springEntries, 'starts_at') === ['2027-03-21 15:00:00', '2027-03-28 14:00:00', '2027-04-04 14:00:00']
    && array_column($springEntries, 'status') === ['scheduled', 'scheduled', 'scheduled'],
    'weekly teaching stays at 16:00 local across spring DST, including working-hour validation');
$fall = array_replace($spring, [
    'anchor_local' => '2027-10-24 16:00:00', 'until_date' => '2027-11-07', 'generate_before_date' => null,
]);
$fallStarts = array_column(iterator_to_array(Schedule::occurrences($fall, new DateTimeImmutable('2027-10-20T08:00Z'))), 0);
check($fallStarts === ['2027-10-24 14:00:00', '2027-10-31 15:00:00', '2027-11-07 15:00:00'],
    'weekly teaching keeps the same local time across autumn DST');
$ambiguous = array_replace($fall, ['anchor_local' => '2027-10-24 02:30:00']);
$ambiguousSlots = iterator_to_array(Schedule::occurrences($ambiguous, new DateTimeImmutable('2027-10-20T08:00Z')));
check($ambiguousSlots['2027-10-31 02:30:00'][2] !== null && count($ambiguousSlots) === 3,
    'the repeated autumn hour is flagged without duplicating a series slot');

require __DIR__.'/personal_calendar.php';

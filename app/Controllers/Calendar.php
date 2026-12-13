<?php

namespace App\Controllers;

use App\Libraries\Calendar\CalendarConfirmation;
use App\Libraries\Calendar\CalendarService;
use App\Libraries\Calendar\Schedule;
use App\Libraries\ListPage;
use App\Libraries\UserTimeZone;
use App\Libraries\Ownership;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Psr\Log\LoggerInterface;
use Throwable;

class Calendar extends BaseController
{
    private BaseConnection $db;
    private DateTimeImmutable $now;
    private DateTimeZone $zone;
    private CalendarService $calendar;

    public function initController(RequestInterface $request, ResponseInterface $response, LoggerInterface $logger)
    {
        parent::initController($request, $response, $logger);
        $this->db = db_connect();
        $this->zone = UserTimeZone::forUser($this->db, (int) session('user_id'));
        $this->now = new DateTimeImmutable('now', $this->zone);
        $this->calendar = new CalendarService($this->db, $this->zone, $this->now, $this->teacher());
    }

    public function index(): string
    {
        $requested = $this->request->getGet('week');
        $selected = $this->now->setTime(0, 0);
        if (is_string($requested)) {
            try {
                $date = Schedule::date($requested, $this->zone);
                if ((int) $date->format('Y') <= 9998) {
                    $selected = $date;
                }
            } catch (DomainException) {
                // Invalid date filters use today's calendar.
            }
        }
        $mode = $this->request->getGet('view');
        $mode = in_array($mode, ['day', 'week', 'month', 'agenda'], true) ? $mode : (is_string($requested) ? 'week' : 'month');
        $month = $selected->modify('first day of this month');
        [$from, $to] = match ($mode) {
            'day' => [$selected, $selected->modify('+1 day')],
            'month' => [$month->modify('monday this week'), $month->modify('last day of this month')->modify('monday this week')->modify('+7 days')],
            default => Schedule::week($selected->format('Y-m-d'), $this->now),
        };
        $status = $this->request->getGet('status');
        $status = is_string($status) && isset(CalendarService::STATUSES[$status]) ? $status : '';

        $query = $this->db->table('calendar_entries e')
            ->select('e.*, g.name AS group_name, s.full_name AS student_name')
            ->join('student_groups g', 'g.id = e.group_id', 'left')
            ->join('preparations p', 'p.id = e.preparation_id', 'left')
            ->join('students s', 's.id = p.student_id', 'left')
            ->where(Ownership::lesson('e', $this->teacher()), null, false)
            ->where('e.starts_at <', Schedule::utc($to))->where('e.ends_at >', Schedule::utc($from));
        $groupId = filter_var($this->request->getGet('group'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $studentId = filter_var($this->request->getGet('student'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $target = $this->request->getGet('target');
        if (is_string($target)) {
            if ($target === '') {
                $groupId = $studentId = false;
            } elseif (preg_match('/^(group|student):([1-9][0-9]{0,17})$/D', $target, $match)) {
                $groupId = $match[1] === 'group' ? (int) $match[2] : false;
                $studentId = $match[1] === 'student' ? (int) $match[2] : false;
            }
        }
        if ($groupId) {
            $query->where('e.group_id', $groupId);
        }
        if ($studentId) {
            $participation = $this->db->table('calendar_participants cp')->select('cp.entry_id')
                ->where('cp.student_id', $studentId);
            $query->groupStart()->where('p.student_id', $studentId)->orWhereIn('e.id', $participation)->groupEnd();
        }
        if ($status !== '') {
            $query->where('e.status', $status);
        } else {
            $query->where('e.status !=', 'superseded');
        }
        $entries = $query->orderBy('e.starts_at')->orderBy('e.id')->get()->getResultArray();

        $groups = $this->db->table('student_groups g')->select('g.id,g.name')
            ->where(Ownership::group('g', $this->teacher()), null, false)->orderBy('g.name')->get()->getResultArray();
        $students = $this->db->table('students')->select('id,full_name')
            ->where('created_by', $this->teacher())->where('status', 'active')->orderBy('full_name')->get()->getResultArray();
        $hours = $this->db->table('calendar_work_hours')->where('teacher_id', $this->teacher())
            ->where('active', 1)->get()->getResultArray();

        return $this->render('workspace', 'Календарь', compact(
            'from', 'to', 'selected', 'month', 'mode', 'status', 'entries', 'groupId', 'studentId', 'groups', 'students', 'hours',
        ) + ['referenceShell' => true]);
    }

    public function create(): string
    {
        $type = $this->request->getGet('type') === 'block' ? 'block' : 'lesson';
        $individuals = $groups = [];
        if ($type === 'lesson') {
            $individuals = $this->db->table('preparations p')
                ->select('p.id, p.exam_year, s.full_name, sub.name AS subject, d.name AS direction')
                ->join('students s', 's.id = p.student_id')->join('subjects sub', 'sub.id = p.subject_id')
                ->join('directions d', 'd.id = p.direction_id')->where('p.format', 'individual')->where(Ownership::preparation('p', $this->teacher()), null, false)
                ->where('p.status', 'active')->where('s.status', 'active')->orderBy('s.full_name')->get()->getResultArray();
            $groups = $this->db->table('student_groups g')
                ->select('g.id, g.name, g.exam_year, sub.name AS subject, d.name AS direction')
                ->join('subjects sub', 'sub.id = g.subject_id')->join('directions d', 'd.id = g.direction_id')
                ->where(Ownership::group('g', $this->teacher()), null, false)->whereIn('g.status', ['forming', 'active'])->orderBy('g.name')->get()->getResultArray();
        }

        return $this->render('create', $type === 'lesson' ? 'Новое занятие' : 'Новое событие',
            compact('type', 'individuals', 'groups') + ['prefill' => $this->editorTimes()]);
    }

    private function editorTimes(): array
    {
        $times = [];
        foreach (['starts_at', 'ends_at'] as $field) {
            $value = $this->request->getGet($field);
            if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $value)) {
                $times[$field] = $value;
            }
        }
        return $times;
    }

    public function store()
    {
        $input = $this->input();
        $back = 'create' . (($input['type'] ?? '') === 'lesson' ? '' : '?type=block');
        return $this->change($back, 'Сохранено.', function (int $actor) use ($input): string {
            $id = $this->calendar->create($input, $actor);
            return $id === null ? 'settings' : (string) $id;
        });
    }

    public function show(int $id): string
    {
        try {
            $entry = $this->calendar->entry($id);
        } catch (DomainException $e) {
            throw PageNotFoundException::forPageNotFound($e->getMessage());
        }

        $open = in_array($entry['status'], ['scheduled', 'conflict'], true);
        $canConfirm = $entry['type'] === 'lesson' && $entry['status'] === 'scheduled'
            && $entry['ends_at'] <= Schedule::utc($this->now);
        $pager = new ListPage($this->request->getGet('page'));
        $participants = $open
            ? $this->calendar->roster($entry, $entry['starts_at'], $pager)
            : $this->db->table('calendar_participants cp')->select('cp.*, s.full_name')
                ->join('students s', 's.id = cp.student_id')
                ->select('fs.active_debit_id')->join('finance_slots fs', 'fs.active_participant_id=cp.id', 'left')
                ->where('cp.entry_id', $id)->orderBy('s.full_name')->orderBy('cp.id')
                ->get($pager->limit(), $pager->offset())->getResultArray();
        $participants = $pager->take($participants);
        $group = $entry['group_id'] === null ? null
            : $this->db->table('student_groups')->select('name')->where('id', $entry['group_id'])->get()->getRowArray();
        $series = $entry['series_id'] === null ? null
            : $this->db->table('calendar_series')->where('id', $entry['series_id'])->get()->getRowArray();

        return $this->render('show', $entry['title'], compact('entry', 'open', 'canConfirm', 'participants', 'group', 'series', 'pager') + ['prefill' => $entry['type'] === 'lesson' ? $this->editorTimes() : []]);
    }

    public function settings(): string
    {
        $hoursPage = new ListPage($this->request->getGet('hours'));
        $seriesPage = new ListPage($this->request->getGet('series'));
        $hours = $this->db->table('calendar_work_hours')->where('teacher_id', $this->teacher())->where('active', 1)
            ->orderBy('weekday')->orderBy('starts_at')->orderBy('id')
            ->get($hoursPage->limit(), $hoursPage->offset())->getResultArray();
        $seriesQuery = $this->db->table('calendar_series r')->where(Ownership::series('r',$this->teacher()),null,false)
            ->where('stopped_at', null)->where('generate_before_date', null);

        // Group the bounded set of time zones by their current civil date.
        $dates = [];
        $zones = (clone $seriesQuery)->select('timezone')->distinct()->get()->getResultArray();
        foreach ($zones as $row) {
            $zone = $row['timezone'];
            $dates[$this->now->setTimezone(new DateTimeZone($zone))->format('Y-m-d')][] = $zone;
        }
        $seriesQuery->groupStart()->where('until_date', null);
        foreach ($dates as $date => $names) {
            $seriesQuery->orGroupStart()->whereIn('timezone', $names)->where('until_date >=', $date)->groupEnd();
        }
        $series = $seriesQuery->groupEnd()->orderBy('id', 'DESC')
            ->get($seriesPage->limit(), $seriesPage->offset())->getResultArray();
        $hours = $hoursPage->take($hours);
        $series = $seriesPage->take($series);
        return $this->render('settings', 'Настройки расписания', compact('hours', 'series', 'hoursPage', 'seriesPage'));
    }

    public function series(int $id): string
    {
        $series = $this->findSeries($id);
        $versions = $this->calendar->seriesVersions($series);
        $latest = end($versions);
        $pager = new ListPage($this->request->getGet('page'));
        $entries = $this->db->table('calendar_entries e')->whereIn('e.series_id', array_column($versions, 'id'))
            ->where(Ownership::lesson('e', $this->teacher()), null, false)
            ->where('status !=', 'superseded')->where('ends_at >=', Schedule::utc($this->now))
            ->orderBy('starts_at')->orderBy('id')->get($pager->limit(), $pager->offset())->getResultArray();
        $entries = $pager->take($entries);
        return $this->render('series', $latest['title'], compact('series', 'versions', 'latest', 'entries', 'pager'));
    }

    public function editSeries(int $id, string $context): string
    {
        $entry = null;
        if ($context === 'entry') {
            try {
                $entry = $this->calendar->entry($id);
            } catch (DomainException $e) {
                throw PageNotFoundException::forPageNotFound($e->getMessage());
            }
            if ($entry['series_id'] === null || ! in_array($entry['status'], ['scheduled', 'conflict'], true)) {
                throw PageNotFoundException::forPageNotFound('Занятие закрыто для редактирования серии.');
            }
        }
        $series = $this->findSeries($entry === null ? $id : (int) $entry['series_id']);
        $versions = $this->calendar->seriesVersions($series);
        $latest = end($versions);
        if ($latest['stopped_at'] !== null) {
            throw PageNotFoundException::forPageNotFound('Серия завершена.');
        }
        $rule = $entry === null ? $latest : $series;
        $ruleZone = new DateTimeZone($rule['timezone']);
        $anchor = new DateTimeImmutable($entry['occurrence_local'] ?? $rule['anchor_local'], $ruleZone);
        if ($entry === null || $anchor <= $this->now) {
            foreach (Schedule::occurrences($rule, $this->now) as [$nextStart]) {
                $anchor = Schedule::fromUtc($nextStart, $ruleZone);
                break;
            }
        }
        if ($anchor <= $this->now) {
            $anchor = $this->now->setTimezone($ruleZone)->modify('tomorrow')->setTime(10, 0);
        }
        $start = $anchor->setTimezone($this->zone);
        $end = $start->setTimestamp($start->getTimestamp() + (int) $rule['duration_minutes'] * 60);
        $path = $entry === null ? 'series/' . $id . '/edit' : $id . '/edit-series';

        return $this->render('edit_series', 'Редактировать серию', compact('entry', 'rule', 'latest', 'start', 'end', 'path'));
    }

    public function saveSeries(int $id, string $context)
    {
        $fromSeries = $context === 'series';
        $back = $fromSeries ? 'series/' . $id . '/edit' : $id . '/edit-series';
        return $this->change($back, 'Серия обновлена.', function (int $actor) use ($id, $fromSeries): string {
            return 'series/' . $this->calendar->reviseSeries($id, $this->input(), $actor, $fromSeries);
        });
    }

    private function findSeries(int $id): array
    {
        try {
            return $this->calendar->series($id);
        } catch (DomainException $e) {
            throw PageNotFoundException::forPageNotFound($e->getMessage());
        }
    }

    public function history(): string
    {
        $type = $this->request->getGet('entity');
        $id = filter_var($this->request->getGet('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $before = filter_var($this->request->getGet('before'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $query = $this->db->table('calendar_history h')->select('h.*, u.email AS actor')
            ->join('users u', 'u.id = h.actor_id', 'left');
        $owner = $this->teacher();
        $lesson = Ownership::lesson('e', $owner);
        $series = Ownership::series('s', $owner);
        $query->where("(h.actor_id IS NULL OR h.actor_id=$owner)", null, false)
            ->where("((h.entity_type='entry' AND EXISTS (SELECT 1 FROM calendar_entries e WHERE e.id=h.entity_id AND $lesson))
             OR (h.entity_type='series' AND EXISTS (SELECT 1 FROM calendar_series s WHERE s.id=h.entity_id AND ($series)))
             OR (h.entity_type='work_hours' AND EXISTS (SELECT 1 FROM calendar_work_hours w WHERE w.id=h.entity_id AND w.teacher_id=$owner)))", null, false);
        $type = in_array($type, ['entry', 'series', 'work_hours'], true) ? $type : null;
        if ($type !== null) {
            $query->where('h.entity_type', $type);
            if ($id !== false) {
                $query->where('h.entity_id', $id);
            }
        }
        if ($before !== false) {
            $query->where('h.id <', $before);
        }
        $records = $query->orderBy('h.id', 'DESC')->get(51)->getResultArray();
        $next = count($records) > 50;
        if ($next) {
            array_pop($records);
        }

        return $this->render('history', 'История календаря', compact('records', 'next', 'type', 'id'));
    }

    public function move(int $id)
    {
        return $this->change((string) $id, 'Событие перенесено.',
            fn (int $actor) => $this->calendar->reschedule($id, $this->input(), $actor));
    }

    public function cancel(int $id)
    {
        return $this->change((string) $id, 'Событие отменено.',
            fn (int $actor) => $this->calendar->cancel($id, $this->input(), $actor));
    }

    public function confirm(int $id)
    {
        return $this->change((string) $id, 'Проведение подтверждено.',
            fn (int $actor) => $this->calendar->confirm($id, $actor));
    }

    public function record(int $entry, int $participant, string $kind)
    {
        $field = $kind === 'attendance' ? 'attendance' : 'charge_decision';
        return $this->change((string) $entry, 'Отметка сохранена.',
            fn (int $actor) => $this->calendar->record($entry, $participant, $field, $this->input(), $actor));
    }

    public function addHours()
    {
        return $this->change('settings', 'Рабочий интервал добавлен.',
            fn (int $actor) => $this->calendar->addWorkHours($this->input(), $actor));
    }

    public function endHours(int $id)
    {
        return $this->change('settings', 'Рабочий интервал отключён.',
            fn (int $actor) => $this->calendar->endWorkHours($id, $actor));
    }

    public function stopSeries(int $id)
    {
        return $this->change('settings', 'Серия завершена.',
            fn (int $actor) => $this->calendar->stopSeries($id, $this->input(), $actor));
    }

    private function teacher(): int
    {
        return (int) session('user_id');
    }

    private function input(): array
    {
        return array_filter($this->request->getPost(), 'is_string');
    }

    private function render(string $view, string $pageTitle, array $data = []): string
    {
        return view('calendar/' . $view, $data + ['pageTitle' => $pageTitle, 'zone' => $this->zone, 'now' => $this->now]);
    }

    private function change(string $back, string $message, callable $action): ResponseInterface
    {
        try {
            $destination = $action((int) session('user_id'));
            return redirect()->to(site_url('teacher/calendar/' . ($destination ?? $back)))->with('success', $message);
        } catch (CalendarConfirmation $confirmation) {
            $input = $this->input();
            unset($input[csrf_token()], $input['vacation_token'], $input['accept_outside_hours']);
            return $this->response->setBody($this->render('confirmation', 'Подтверждение расписания', [
                'warning' => $confirmation, 'input' => $input, 'back' => $back, 'action' => current_url(),
            ]));
        } catch (DomainException $e) {
            $message = $e->getMessage();
        } catch (Throwable $e) {
            log_message('error', 'Calendar operation failed: {exception}', ['exception' => $e]);
            $message = 'Не удалось сохранить изменение календаря.';
        }
        $redirect = redirect()->to(site_url('teacher/calendar/' . $back))->with('error', $message);
        if (count($this->input()) === count($this->request->getPost())) {
            $redirect->withInput();
        }
        return $redirect;
    }
}

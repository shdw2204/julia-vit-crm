<?php

namespace App\Controllers;

use App\Libraries\Calendar\CalendarConfirmation;
use App\Libraries\Calendar\CalendarService;
use App\Libraries\Calendar\Schedule;
use App\Libraries\ListPage;
use App\Libraries\UserTimeZone;
use App\Libraries\Ownership;
use App\Libraries\Teaching;
use App\Libraries\Finance\FinanceStore;
use App\Libraries\Finance\Packages;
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
            ->select('e.*, g.name AS group_name, g.color AS group_color, s.id AS color_student_id, s.full_name AS student_name')
            ->join('student_groups g', 'g.id = e.group_id', 'left')
            ->join('preparations p', 'p.id = e.preparation_id', 'left')
            ->join('students s', 's.id = p.student_id', 'left')
            ->where(Ownership::lesson('e', $this->teacher()), null, false)
            ->groupStart()->groupStart()->where('e.starts_at <', Schedule::utc($to))->where('e.ends_at >', Schedule::utc($from))->groupEnd()
            ->orGroupStart()->where(['e.type'=>'personal','e.all_day'=>1])
            ->where('e.starts_at <',Schedule::utc($to->modify('+2 days')))->where('e.ends_at >',Schedule::utc($from->modify('-2 days')))
            ->groupEnd()->groupEnd();
        $hidePersonal=$this->request->getGet('hide_personal')==='1';
        if ($hidePersonal) $query->where('e.type !=','personal');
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
        // A multi-selection is a union; legacy student+group links retain intersection semantics.
        $selectedTargets = [];
        $multi = is_array($target);
        if ($multi) {
            foreach (array_slice($target, 0, 1000) as $item) {
                if (is_string($item) && ($item === 'personal' || $item === 'combined'
                    || preg_match('/^(group|student):([1-9][0-9]{0,17})$/D', $item))) {
                    $selectedTargets[$item] = $item;
                }
            }
            $selectedTargets = array_values($selectedTargets);
            if ($selectedTargets !== ['combined']) {
                $studentId = $groupId = false;
                $selectedTargets = array_values(array_diff($selectedTargets, ['combined']));
            }
        }
        if ($multi && $selectedTargets && $selectedTargets !== ['combined']) {
            $studentIds = $groupIds = [];
            foreach ($selectedTargets as $item) {
                if (str_starts_with($item, 'student:')) $studentIds[] = (int) substr($item, 8);
                if (str_starts_with($item, 'group:')) $groupIds[] = (int) substr($item, 6);
            }
            $query->groupStart();
            if ($studentIds) {
                $participation = $this->db->table('calendar_participants cp')->select('cp.entry_id')
                    ->whereIn('cp.student_id', $studentIds);
                $query->groupStart()->whereIn('p.student_id', $studentIds)->orWhereIn('e.id', $participation)->groupEnd();
            }
            if ($groupIds) $query->orWhereIn('e.group_id', $groupIds);
            if (in_array('personal', $selectedTargets, true)) $query->orWhere('e.type !=', 'lesson');
            $query->groupEnd();
        } else {
            if ($groupId) $query->where('e.group_id', $groupId);
            if ($studentId) {
                $participation = $this->db->table('calendar_participants cp')->select('cp.entry_id')
                    ->where('cp.student_id', $studentId);
                $query->groupStart()->where('p.student_id', $studentId)->orWhereIn('e.id', $participation)->groupEnd();
            }
            if (!$multi) {
                if ($studentId && $groupId) $selectedTargets[] = 'combined';
                elseif ($studentId) $selectedTargets[] = 'student:' . $studentId;
                elseif ($groupId) $selectedTargets[] = 'group:' . $groupId;
            }
        }
        if ($status !== '') {
            $query->where('e.status', $status);
        } else {
            $query->where('e.status !=', 'superseded')->where("NOT (e.type='personal' AND e.status='cancelled')",null,false);
        }
        $entries = $query->orderBy('e.starts_at')->orderBy('e.id')->get()->getResultArray();
        foreach (array_chunk(array_column($entries,'id'),500) as $chunk) {
            $keys = array_map(fn($id)=>'lesson:'.$id,$chunk);
            foreach ($this->db->table('teaching_notes')->select('reference_key,preparation_id,topic')->whereIn('reference_key',$keys)
                ->where('topic !=','')->get()->getResultArray() as $n) {
                $titles[$n['reference_key']][$n['preparation_id']] = $n['topic'];
            }
        }
        foreach ($entries as &$event) {
            if ($event['type'] !== 'lesson') continue;
            $name = $event['group_name'] ?? $event['student_name'] ?? '';
            $topic = $titles['lesson:'.$event['id']][$event['preparation_id']] ?? '';
            if ($event['group_id'] !== null) {
                $topics = array_unique($titles['lesson:'.$event['id']] ?? []);
                if (count($topics) === 1) $topic = reset($topics);
            }
            $custom = trim($event['title']);
            $event['caption'] = implode(' · ',array_unique(array_filter([$custom==='Занятие' || $custom===$name ? '' : $custom,$topic], 'strlen')));
            $parts = array_filter([$name, $custom === 'Занятие' ? '' : $custom, $topic], 'strlen');
            if ($parts) $event['title'] = implode(' · ',array_unique($parts));
        }
        unset($event);

        $groups = $this->db->table('student_groups g')->select('g.id,g.name')
            ->where(Ownership::group('g', $this->teacher()), null, false)->orderBy('g.name')->get()->getResultArray();
        $students = $this->db->table('students')->select('id,full_name,school_grade')
            ->where('created_by', $this->teacher())->where('status', 'active')->orderBy('full_name')->get()->getResultArray();
        $hours = $this->db->table('calendar_work_hours')->where('teacher_id', $this->teacher())
            ->where('active', 1)->get()->getResultArray();

        return $this->render('workspace', 'Календарь', compact(
            'from', 'to', 'selected', 'month', 'mode', 'status', 'entries', 'groupId', 'studentId', 'groups', 'students', 'hours', 'selectedTargets','hidePersonal',
        ) + ['referenceShell' => true]);
    }

    public function create(): string
    {
        $type = $this->request->getGet('type') === 'block' ? 'block' : 'lesson';
        $individuals = $groups = $weeks = [];
        if ($type === 'lesson') {
            $individuals = $this->db->table('preparations p')
                ->select('p.id, p.exam_year, s.full_name, sub.name AS subject, d.name AS direction,tc.minutes,tc.unit_cents')
                ->join('teaching_conditions tc','tc.preparation_id=p.id','left')
                ->join('students s', 's.id = p.student_id')->join('subjects sub', 'sub.id = p.subject_id')
                ->join('directions d', 'd.id = p.direction_id')->where('p.format', 'individual')->where(Ownership::preparation('p', $this->teacher()), null, false)
                ->where('p.status', 'active')->where('s.status', 'active')->orderBy('s.full_name')->get()->getResultArray();
            $groups = $this->db->table('student_groups g')
                ->select('g.id, g.name, g.exam_year, sub.name AS subject, d.name AS direction')
                ->join('subjects sub', 'sub.id = g.subject_id')->join('directions d', 'd.id = g.direction_id')
                ->where(Ownership::group('g', $this->teacher()), null, false)->whereIn('g.status', ['forming', 'active'])->orderBy('g.name')->get()->getResultArray();
            $targets = [...array_map(fn($p) => 'preparation:'.$p['id'], $individuals),
                ...array_map(fn($g) => 'group:'.$g['id'], $groups)];
            foreach (array_chunk($targets, 500) as $chunk) {
                foreach ($this->db->table('teaching_weeks')->select('target, settings, revision')
                    ->where('teacher_id', $this->teacher())->whereIn('target', $chunk)->get()->getResultArray() as $row) {
                    $settings = json_decode($row['settings'], true, 512, JSON_THROW_ON_ERROR);
                    $settings['existing'] = array_keys($settings['entries'] ?? []);
                    unset($settings['entries']);
                    $weeks[$row['target']] = $settings + ['revision' => (int)$row['revision']];
                }
            }
        }

        return $this->render('create', $type === 'lesson' ? 'Новое занятие' : 'Новое событие',
            compact('type', 'individuals', 'groups', 'weeks') + ['prefill' => $this->editorTimes()]);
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
        if (($input['type'] ?? '') === 'lesson' && ($input['frequency'] ?? '') === 'fixed_week') {
            return $this->change('create', 'Расписание сохранено.', function (int $actor) use ($input): string {
                try {
                    $date = (new Teaching($this->db,$actor))->configureCalendarWeek($input);
                } catch (CalendarConfirmation $warning) {
                    // Weekly forms already have a checkbox for hours; keep the error in the original drawer.
                    throw new DomainException($warning->getMessage().' Отметьте разрешение на занятия вне рабочих часов.');
                }
                return '?view=week&week='.$date;
            });
        }
        $back = isset($input['personal_editor']) ? 'create' : 'create' . (($input['type'] ?? '') === 'lesson' ? '' : '?type=block');
        return $this->change($back, 'Сохранено.', function (int $actor) use ($input): string {
            $id = $this->calendar->withScheduleWrite(function () use ($input,$actor) {
                $id = $this->calendar->create($input,$actor);
                if ($id && ($input['type'] ?? '')==='lesson') {
                    $entry = $this->calendar->entry($id,$actor);
                    $notes = new Teaching($this->db,$actor);
                    if ($entry['group_id'] && ($input['frequency'] ?? 'once') === 'once') {
                        $notes->link('group:'.$entry['group_id'], [['id'=>$id]], true);
                    }
                    foreach ($this->calendar->roster($entry,$entry['starts_at']) as $person) {
                        $pid = (int)$person['preparation_id'];
                        $cost = $entry['group_id'] ? null : Teaching::cents($input['lesson_price'] ?? '');
                        if ($cost !== null || !empty($input['private_note'])) {
                            $notes->annotate($pid,'lesson:'.$id,['private_note'=>$input['private_note'] ?? '', 'unit_cents'=>$cost],0);
                        }
                    }
                }
                return $id;
            });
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
        $cards = $entry['type']==='lesson' && in_array($entry['status'],['confirmed','scheduled'],true) ? $this->lessonCards($entry) : [];
        $balances = (new \App\Libraries\Finance\FinanceRead(\App\Libraries\Finance\FinanceStore::connect($this->db),$this->teacher()))
            ->preparationBalances(array_unique(array_merge(array_keys($cards),array_column($participants,'preparation_id'))));
        $group = $entry['group_id'] === null ? null
            : $this->db->table('student_groups')->select('name')->where('id', $entry['group_id'])->get()->getRowArray();
        $series = $entry['series_id'] === null ? null
            : $this->db->table('calendar_series')->where('id', $entry['series_id'])->get()->getRowArray();

        $latestId=null;
        if ($entry['type']==='personal' && $series) {
            $versions=$this->calendar->seriesVersions($series);
            $latestId=end($versions)['id'];
        }
        $context = [];
        if ($entry['type'] === 'lesson') {
            $ids = array_unique(array_merge(array_keys($cards),array_column($participants,'preparation_id')));
            if ($ids) {
                foreach ($this->db->table('preparations p')->select('p.id,p.exam_year,s.school_grade,sub.name AS subject,d.name AS direction')->join('students s','s.id=p.student_id')
                    ->join('subjects sub','sub.id=p.subject_id')->join('directions d','d.id=p.direction_id')
                    ->where(Ownership::preparation('p',$this->teacher()),null,false)->whereIn('p.id',$ids)->get()->getResultArray() as $row) {
                    $context[$row['id']] = $row + ['plans'=>[]];
                }
                // Historical upgrade smoke tests serve intermediate schemas before learning migrations.
                // Keep lesson context available without inventing a linked plan.
                if ($this->db->tableExists('learning_plan_lessons') && $this->db->tableExists('learning_assignments')) {
                    $links = $this->db->table('learning_plan_lessons r')->select('a.id,a.preparation_id,a.start_date,a.target_date,v.title,n.title AS topic,parent.title AS section')
                        ->join('learning_assignments a','a.id=r.assignment_id')->join('learning_programs prog','prog.id=a.program_id')
                        ->join('learning_versions v','v.id=a.version_id')
                        ->join('learning_nodes n','n.version_id=a.version_id AND n.node_key=r.node_key','left')
                        ->join('learning_nodes parent','parent.version_id=n.version_id AND parent.node_key=n.parent_key','left')
                        ->where('prog.teacher_id',$this->teacher())->where('r.entry_id',$id)->whereIn('a.preparation_id',$ids)->get()->getResultArray();
                    foreach ($links as $link) if (isset($context[$link['preparation_id']])) $context[$link['preparation_id']]['plans'][] = $link;
                }
            }
        }
        $recipient = $group['name'] ?? ($cards ? reset($cards)['full_name'] : ($participants[0]['full_name'] ?? $entry['title']));
        return $this->render('show', $entry['title'], compact('latestId','context','recipient','balances','cards','entry', 'open', 'canConfirm', 'participants', 'group', 'series', 'pager') + ['prefill' => $this->editorTimes()]);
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
        if (isset($series['personal_options'])) throw PageNotFoundException::forPageNotFound();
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
        $input=$this->input();
        if (isset($input['personal_editor'])) {
            return $this->change((string)$id,'Сохранено.',function (int $actor) use ($id,$input) {
                $this->calendar->editPersonal($id,$input,$actor);
                return (string)$id;
            });
        }
        return $this->change((string) $id, 'Событие перенесено.',
            fn (int $actor) => $this->calendar->reschedule($id, $this->input(), $actor));
    }

    public function cancel(int $id)
    {
        return $this->change((string) $id, 'Событие отменено.',
            fn (int $actor) => $this->calendar->cancel($id, $this->input(), $actor));
    }

    private function lessonCards(array $entry): array
    {
        $id = (int)$entry['id'];
        $people = $entry['status'] === 'confirmed'
            ? $this->db->query('SELECT cp.*,s.full_name FROM calendar_participants cp JOIN students s ON s.id=cp.student_id WHERE cp.entry_id=? ORDER BY cp.id',[$id])->getResultArray()
            : $this->calendar->roster($entry,$entry['starts_at']);
        $service = new Teaching($this->db,$this->teacher());
        $packages = new Packages(FinanceStore::connect($this->db));
        $cards = [];
        foreach ($people as $p) {
            $pid = (int)$p['preparation_id'];
            (new Ownership($this->db))->requirePreparation($pid,$this->teacher());
            $note = $service->note($pid,'lesson:'.$id);
            $terms = $this->db->table('teaching_conditions')->where('preparation_id',$pid)->get()->getRowArray();
            $slot = isset($p['id']) ? $this->db->table('finance_slots')->where('active_participant_id',$p['id'])->get()->getRowArray() : null;
            $candidate = $slot ?? ($packages->debitCandidates($pid,$this->teacher())[0] ?? null);
            $cost = $note['unit_cents'] ?? $terms['unit_cents'] ?? $candidate['amount_cents'] ?? null;
            $half = intdiv((int)($candidate['amount_cents'] ?? 0),2);
            if ($slot && ($p['charge_decision'] ?? '')==='half') {
                $activeDebit = $this->db->table('finance_ledger')->where('id',$slot['active_debit_id'])->get()->getRowArray();
                if ($activeDebit) $half = (int)$activeDebit['amount_cents'];
            }

            $fingerprint = hash('sha256',json_encode([$entry['starts_at'],$entry['ends_at'],$entry['status'],$p['id'] ?? null,
                $p['attendance'] ?? null,$p['charge_decision'] ?? null,$p['charge_source'] ?? null,$note['revision'],$cost,
                $candidate['package_id'] ?? null,$candidate['slot_no'] ?? null,$candidate['amount_cents'] ?? null],JSON_THROW_ON_ERROR));
            $cards[$pid] = $p + ['note'=>$note,'price'=>$cost,'amount'=>$candidate['amount_cents'] ?? null,'half_amount'=>$half,'check'=>$fingerprint];
        }
        return $cards;
    }

    public function completeLesson(int $id)
    {
        $input = $this->request->getPost();
        return $this->change((string)$id,'Результаты сохранены.',function (int $teacher) use ($id,$input) {
            $this->calendar->withScheduleWrite(function () use ($teacher,$id,$input) {
                $entry = $this->calendar->entry($id,$teacher);
                $cards = $this->lessonCards($entry);
                $values = $input['people'] ?? null;
                if (!$cards || !is_array($values) || count($values)!==count($cards) || $entry['type']!=='lesson'
                    || !in_array($entry['status'],['scheduled','confirmed'],true)) throw new DomainException('Состав или статус изменился.');
                foreach ($cards as $pid=>$card) {
                    if (($values[$pid]['check'] ?? null) !== $card['check']) throw new DomainException('Условия изменились. Обновите карточку.');
                }
                $shared = $entry['group_id'] !== null && array_key_exists('group_topic',$input);
                if ($shared && !is_string($input['group_topic'])) {
                    throw new DomainException('Проверьте тему группы.');
                }
                $conduct = ($input['conduct'] ?? '') === '1';
                if ($conduct && $entry['status']==='scheduled') $this->calendar->confirm($id,$teacher);
                $service = new Teaching($this->db,$teacher);
                foreach ($cards as $pid=>$card) {
                    $v = $values[$pid];
                    if ($shared) {
                        $topic = trim($input['group_topic']);
                        $v['topic'] = $topic === '' && isset($input['keep_topics']) ? $card['note']['topic'] : $topic;
                    }
                    $service->annotate($pid,'lesson:'.$id,['topic'=>$v['topic'] ?? '', 'private_note'=>$v['private_note'] ?? '',
                        'unit_cents'=>Teaching::cents($v['price'] ?? '')],(int)$card['note']['revision']);
                    if (!$conduct) continue;
                    $row = $this->db->table('calendar_participants')->where(['entry_id'=>$id,'preparation_id'=>$pid])->get()->getRowArray();
                    if (!$row) throw new DomainException('Состав занятия изменился.');
                    $decision = $v['decision'] ?? '';
                    $attendance = $v['attendance'] ?? '';
                    if (!in_array($decision,['charge','half','no_charge','unpaid'],true) || !in_array($attendance,['present','absent','excused'],true)) {
                        throw new DomainException('Выберите посещаемость и решение об оплате.');
                    }
                    $reason = $entry['status']==='confirmed' ? ($input['reason'] ?? '') : 'Проведение занятия';
                    if ($row['charge_decision'] !== $decision || $row['charge_source'] !== 'manual') {
                        $this->calendar->record($id,(int)$row['id'],'charge_decision',[
                            'value'=>$decision,'previous'=>$row['charge_decision'],'reason'=>$reason],$teacher);
                    }
                    if (in_array($decision,['charge','half'],true)) {
                        $debit = $this->db->table('finance_slots')->where('active_participant_id',$row['id'])->get()->getRowArray();
                        if (!$debit || (int)$debit['amount_cents'] !== (int)$card['amount']) {
                            throw new DomainException('Нет доступного занятия в пакете или сумма изменилась. Списание отменено.');
                        }
                    }
                    $this->calendar->record($id,(int)$row['id'],'attendance',[
                        'previous'=>$row['attendance'],'value'=>$attendance,'reason'=>$reason],$teacher);
                }
            });
            return (string)$id;
        }, true);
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
        $input=array_filter($this->request->getPost(), 'is_string');
        if (isset($input['personal_editor'])) {
            $input['type']='personal';
            $input['title']=$input['personal_title'] ?? '';
            $input['frequency']=$input['personal_repeat'] ?? 'once';
            $input['personal_mode']=isset($input['blocking'])?'blocking':'informational';
            foreach (['starts_at','ends_at'] as $key) {
                $input[$key]=($input[$key.'_date'] ?? '').'T'.($input[$key.'_time'] ?? '');
            }
        }
        return $input;
    }

    private function render(string $view, string $pageTitle, array $data = []): string
    {
        return view('calendar/' . $view, $data + ['pageTitle' => $pageTitle, 'zone' => $this->zone, 'now' => $this->now]);
    }

    private function change(string $back, string $message, callable $action, bool $preserveNestedInput = false): ResponseInterface
    {
        try {
            $destination = $action((int) session('user_id'));
            $next = $destination ?? $back;
            $url = str_starts_with($next, '?') ? site_url('teacher/calendar').$next : site_url('teacher/calendar/'.$next);
            return redirect()->to($url)->with('success', $message);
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
        if ($preserveNestedInput || $this->request->getPost('personal_editor') || count($this->input()) === count($this->request->getPost())) {
            $redirect->withInput();
        }
        return $redirect;
    }
}

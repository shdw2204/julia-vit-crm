<?php

declare(strict_types=1);

namespace App\Libraries\Learning;

use App\Libraries\Calendar\CalendarService;
use App\Libraries\Calendar\Schedule;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

final class PlanGeneration
{
    private const LIMIT = 200;

    public function __construct(private readonly LearningStore $store, private readonly DateTimeZone $zone)
    {
    }

    public function topics(array $plan): array
    {
        $tree = (new LearningAssignments($this->store))->tree((int) $plan['version_id'], (int) $plan['id']);
        $flatten = static function (string $parent = '', string $section = '') use (&$flatten, $tree): array {
            $result = [];
            foreach ($tree[$parent] ?? [] as $node) {
                if (! $node['effective']) {
                    continue;
                }
                $key = $node['node_key'];
                if ((int) $node['depth'] > 1) {
                    $result[$key] = $node + ['section'=>$section];
                }
                $result += $flatten($key, (int) $node['depth'] === 1 ? $key : $section);
            }
            return $result;
        };

        return $flatten();
    }

    public function preview(array $plan, array $input): array
    {
        if ($plan['archived_at'] !== null) {
            throw new DomainException('Архивный план недоступен для генерации.');
        }
        $from = Schedule::date(LearningStore::date($input['from'] ?? null) ?? '', $this->zone);
        $through = Schedule::date(LearningStore::date($input['through'] ?? null) ?? '', $this->zone);
        $now = new DateTimeImmutable('now', $this->zone);
        if ($from > $through || $from->diff($through)->days > 365 || $through < $now->setTime(0,0)) {
            throw new DomainException('Выберите будущий период не длиннее 366 календарных дней.');
        }
        if ($plan['start_date'] !== null && $from->format('Y-m-d') < $plan['start_date']) {
            throw new DomainException('Период генерации начинается раньше учебного плана.');
        }
        if ($plan['target_date'] !== null && $through->format('Y-m-d') > $plan['target_date']) {
            throw new DomainException('Период генерации выходит за срок учебного плана.');
        }
        $reserve = LearningStore::number($input['reserve'] ?? null, 0, 50);
        $recalculate = ($input['mode'] ?? '') === 'recalculate';
        $start = Schedule::utc(max($from,$now));
        $end = Schedule::utc($through->modify('+1 day'));
        $topics = $this->topics($plan);
        $rules = $input['topics'] ?? [];
        if (! is_array($rules) || count($rules) > count($topics)) {
            throw new DomainException('Проверьте параметры тем выбранной программы.');
        }
        $service = new LearningPlanLessons($this->store);
        $allStored = $this->store->db->table('learning_plan_lessons')->where('assignment_id',(int) $plan['id'])
            ->orderBy('position')->get()->getResultArray();
        $visible = array_column($service->rows($plan, true), null, 'id');
        $stored = [];
        foreach ($allStored as $item) {
            if ($item['entry_id'] === null) {
                if ($item['node_key'] !== null) {
                    unset($topics[$item['node_key']]);
                }
                continue;
            }
            $stored[$item['entry_id']] = $item;
        }
        $covered = [];
        $replaceable = [];
        foreach ($stored as $id=>$row) {
            $entry = $visible[$id] ?? null;
            $allocation = json_decode($row['topic_minutes'] ?? 'null', true);
            $keys = $allocation === null ? [$row['node_key']] : array_column($allocation,'node');
            $protected = array_intersect(['done','in_progress'], array_map(static fn ($key) => $topics[$key]['status'] ?? null, $keys));
            if ($recalculate && $row['automatically_planned'] && $protected === [] && $entry !== null
                && $entry['status'] === 'scheduled' && $entry['starts_at'] >= $start && $entry['ends_at'] <= $end) {
                $replaceable[$id] = $row;
                continue;
            }
            if ($entry === null || ! in_array($entry['status'], ['scheduled','confirmed'], true)) {
                continue;
            }
            foreach ($allocation ?? [['node'=>$row['node_key'],'minutes'=>$this->minutes($entry)]] as $part) {
                if ($part['node'] !== null) {
                    $covered[$part['node']] = ($covered[$part['node']] ?? 0) + $part['minutes'];
                }
            }
        }

        $slots = [];
        foreach ($service->futureSlots($plan, $start, $end) as $entry) {
            $id = (int) $entry['id'];
            if (isset($stored[$id]) && ! isset($replaceable[$id])) {
                continue;
            }
            $slots[] = ['id'=>$id, 'start'=>$entry['starts_at'], 'end'=>$entry['ends_at'],
                'capacity'=>intdiv($this->minutes($entry) * (100 - $reserve), 100), 'parts'=>[], 'input'=>null];
        }

        [$newSlots, $unavailable] = $this->additionalSlots($plan, $from, $through, $now, $input, $reserve);
        $limits = array_sum(array_column($slots,'capacity')) + array_sum(array_column($newSlots,'capacity'));
        $mandatory = $optional = $names = [];
        foreach ($topics as $key=>$node) {
            if (in_array($node['status'], ['done','skipped','in_progress'], true)) {
                continue;
            }
            $rule = $rules[$key] ?? [];
            if (! is_array($rule)) {
                throw new DomainException('Проверьте параметры темы.');
            }
            $minimum = LearningStore::number($rule['minimum'] ?? max(1,(int) $node['duration_minutes']),1,1440);
            $desired = LearningStore::number($rule['desired'] ?? $minimum,$minimum,1440);
            $topic = ['node'=>$key, 'section'=>$node['section'], 'weight'=>LearningStore::number($rule['weight'] ?? 1,1,10),
                'minimum'=>max(0,$minimum - ($covered[$key] ?? 0)), 'desired'=>max(0,$desired - ($covered[$key] ?? 0))];
            if ($topic['desired'] === 0) {
                continue;
            }
            $names[$key] = $node['title'];
            if (($rule['optional'] ?? '') === '1') {
                $optional[$key] = $topic;
            } else {
                $mandatory[$key] = $topic;
            }
        }
        $settings = ['split'=>($input['split'] ?? '') === '1', 'sections'=>($input['sections'] ?? '') === '1'];
        // Mandatory minima take precedence. Distribute spare time by weight, bounded by the recommendations.
        $remaining = $limits - array_sum(array_column($mandatory,'minimum'));
        if ($remaining < 0) {
            throw new DomainException('Недостаточно времени для обязательных тем с указанным резервом.');
        }
        $ranked = $mandatory;
        uasort($ranked, static fn ($a,$b) => $b['weight'] <=> $a['weight']);
        $allocation = array_column($mandatory,'minimum','node');
        foreach ($ranked as $node) {
            $extra = min($remaining,$node['desired'] - $node['minimum']);
            $allocation[$node['node']] += $extra;
            $remaining -= $extra;
        }
        $original = [...$slots, ...$newSlots];
        $planned = $this->allocate($original, $mandatory, $allocation, $settings);
        if ($planned === null) {
            $allocation = array_column($mandatory,'minimum','node');
            $planned = $this->allocate($original, $mandatory, $allocation, $settings);
        }
        if ($planned === null) {
            throw new DomainException('Обязательные темы не помещаются по занятиям. Проверьте длительность и разрешение делить темы.');
        }
        uasort($optional, static fn ($a,$b) => $b['weight'] <=> $a['weight']);
        $omitted = [];
        foreach ($optional as $key=>$topic) {
            $proposal = $this->allocate($original, $mandatory + [$key=>$topic],
                $allocation + [$key=>$topic['minimum']], $settings);
            if ($proposal === null) {
                $omitted[] = $names[$key];
                continue;
            }
            $mandatory[$key] = $topic;
            $allocation[$key] = $topic['minimum'];
            $planned = $proposal;
        }
        $planned = array_values(array_filter($planned, static fn ($slot) => $slot['parts'] !== []));
        $newRows = count(array_filter($planned, static fn ($slot) => ! isset($stored[$slot['id']])));
        if (count($allStored) + $newRows > self::LIMIT) {
            throw new DomainException('Превышен лимит в 200 строк. Сократите период генерации.');
        }

        return ['revision'=>(int) $plan['revision'], 'slots'=>$planned, 'replaced'=>array_values(array_keys($replaceable)),
            'names'=>$names,'omitted'=>$omitted,'unavailable'=>$unavailable,'reserve'=>$reserve,'mode'=>$recalculate ? 'recalculate' : 'generate'];
    }

    private function allocate(array $slots, array $topics, array $amounts, array $settings): ?array
    {
        $index = 0;
        $section = '';
        foreach ($topics as $key=>$topic) {
            $left = $amounts[$key];
            while ($left > 0) {
                if (! isset($slots[$index])) {
                    return null;
                }
                $slot = &$slots[$index];
                $room = $slot['capacity'] - array_sum(array_column($slot['parts'],'minutes'));
                if ($room === 0 || (! $settings['split'] && $room < $left)
                    || ($settings['sections'] && $slot['parts'] !== [] && $section !== $topic['section'])) {
                    unset($slot);
                    ++$index;
                    continue;
                }
                $minutes = min($left,$room);
                $slot['parts'][] = ['node'=>$key,'minutes'=>$minutes];
                $left -= $minutes;
                $section = $topic['section'];
                unset($slot);
            }
        }
        return $slots;
    }

    private function additionalSlots(array $plan, DateTimeImmutable $from, DateTimeImmutable $through,
        DateTimeImmutable $now, array $input, int $reserve): array
    {
        if (($input['add_to_calendar'] ?? '') !== '1') {
            return [[],0];
        }
        $group = $plan['group_id'];
        if ($group === null) {
            $activeGroups = $this->store->db->table('group_memberships')->select('group_id')
                ->where(['preparation_id'=>$plan['preparation_id'],'student_id'=>$plan['student_id'],'status'=>'active'])
                ->get(2)->getResultArray();
            if (count($activeGroups) > 1) {
                throw new DomainException('Для создания занятий выберите план конкретной группы.');
            }
            $group = $activeGroups[0]['group_id'] ?? null;
        }
        $target = $group === null ? 'preparation:' . $plan['preparation_id'] : 'group:' . $group;
        $weekday = LearningStore::number($input['weekday'] ?? null,1,7);
        $duration = LearningStore::number($input['duration'] ?? null,15,480);
        $time = $input['time'] ?? '';
        if (! is_string($time) || ! preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$time)) {
            throw new DomainException('Укажите время нового занятия.');
        }
        $calendar = new CalendarService($this->store->db,$this->zone,$now,(int) $plan['teacher_id']);
        $result = [];
        $unavailable = 0;
        for ($day = max($from,$now->setTime(0,0)); $day <= $through; $day = $day->modify('+1 day')) {
            if ((int) $day->format('N') !== $weekday) {
                continue;
            }
            try {
                $start = Schedule::localDateTime($day->format('Y-m-d') . 'T' . $time,$this->zone);
                $end = $start->setTimestamp($start->getTimestamp() + $duration * 60);
                if ($end->format('Y-m-d') !== $day->format('Y-m-d')) {
                    throw new DomainException('Новое занятие должно завершиться в день начала.');
                }
                $localStart = $start->format('Y-m-d\TH:i');
                $localEnd = $end->format('Y-m-d\TH:i');
                if ($group !== null && ! $this->store->db->table('group_memberships')->where([
                    'group_id'=>$group,'preparation_id'=>$plan['preparation_id'],'student_id'=>$plan['student_id'],
                ])->where('joined_at <=',Schedule::utc($start))->groupStart()->where('left_at',null)
                    ->orWhere('left_at >',Schedule::utc($start))->groupEnd()->countAllResults()) {
                    throw new DomainException('Ученик не входит в группу на выбранную дату.');
                }
                $calendar->previewLesson($target,$localStart,$localEnd,(int) $plan['teacher_id']);
            } catch (DomainException) {
                ++$unavailable;
                continue;
            }
            $result[] = ['id'=>0,'start'=>Schedule::utc($start),'end'=>Schedule::utc($end),
                'capacity'=>intdiv($duration * (100 - $reserve),100),'parts'=>[],
                'input'=>['type'=>'lesson','target'=>$target,'starts_at'=>$localStart,'ends_at'=>$localEnd,'frequency'=>'once']];
        }
        return [$result,$unavailable];
    }

    private function minutes(array $entry): int
    {
        return intdiv(Schedule::fromUtc($entry['ends_at'],$this->zone)->getTimestamp()
            - Schedule::fromUtc($entry['starts_at'],$this->zone)->getTimestamp(),60);
    }

    public function apply(int $teacher, int $assignment, array $input, array $expected): void
    {
        $calendar = new CalendarService($this->store->db,$this->zone,new DateTimeImmutable('now',$this->zone),$teacher);
        $calendar->withScheduleWrite(function () use ($teacher,$assignment,$input,$expected,$calendar): void {
            $plan = (new LearningAssignments($this->store))->find($teacher,true,$assignment,true);
            $proposal = $this->preview($plan,$input);
            if ($proposal !== $expected) {
                throw new DomainException('План или календарь изменился. Откройте свежий предварительный просмотр.');
            }
            if ($proposal['slots'] === [] && $proposal['replaced'] === []) {
                throw new DomainException('Нет занятий, которые нужно изменить.');
            }
            $table = $this->store->db->table('learning_plan_lessons');
            $before = $table->where('assignment_id',$assignment)->orderBy('position')->get()->getResultArray();
            $existing = array_column($before,null,'entry_id');
            $position = max([0,...array_column($before,'position')]);
            $changes = [];
            $slots = $proposal['slots'];
            usort($slots, static fn ($a,$b) => [$a['start'],$a['id']] <=> [$b['start'],$b['id']]);
            foreach ($slots as $entry) {
                $node = $entry['parts'][0]['node'];
                $id = $entry['id'];
                if ($id === 0) {
                    $title = mb_substr($proposal['names'][$node],0,150);
                    $id = $calendar->create($entry['input'] + ['title'=>$title],$teacher);
                }
                $row = ['node_key'=>$node, 'topic_minutes'=>json_encode($entry['parts'],JSON_THROW_ON_ERROR),'automatically_planned'=>1];
                $where = ['assignment_id'=>$assignment,'entry_id'=>$id];
                if (isset($existing[$id])) {
                    $this->store->update('learning_plan_lessons',$where,$row);
                } else {
                    $this->store->insert('learning_plan_lessons',$where + $row + ['position'=>++$position]);
                }
                $changes[$id] = $row;
            }
            foreach (array_diff($proposal['replaced'],array_keys($changes)) as $id) {
                $this->store->update('learning_plan_lessons',['assignment_id'=>$assignment,'entry_id'=>$id],
                    ['node_key'=>null,'topic_minutes'=>null]);
            }
            $this->store->update('learning_assignments',['id'=>$assignment],['revision'=>(int) $plan['revision'] + 1]);
            $this->store->record((int) $plan['program_id'],$teacher,'lesson_' . $proposal['mode'],
                ['lessons'=>$before],['lessons'=>$table->where('assignment_id',$assignment)->orderBy('position')->get()->getResultArray()],$assignment);
        });
    }
}

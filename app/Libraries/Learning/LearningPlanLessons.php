<?php

declare(strict_types=1);

namespace App\Libraries\Learning;

use App\Libraries\Calendar\StudentSchedule;
use App\Libraries\Ownership;
use CodeIgniter\Database\BaseBuilder;
use DomainException;
use RuntimeException;

final class LearningPlanLessons
{
    private const LIMIT = 200;

    public function __construct(private readonly LearningStore $store)
    {
    }

    private function calendar(array $plan, bool $teacher): BaseBuilder
    {
        $prep = (int) $plan['preparation_id'];
        $student = (int) $plan['student_id'];
        $owner = (int) $plan['teacher_id'];
        $query = $teacher ? $this->store->db->table('calendar_entries e')
            ->select('e.id,e.starts_at,e.ends_at,e.status,e.title')
            ->where(Ownership::lesson('e', $owner), null, false) : StudentSchedule::lessons();
        return $query->select('e.group_id')->where('e.teacher_id', $owner)->where('e.type', 'lesson')
            ->where("(
                (e.status IN ('confirmed','cancelled') AND EXISTS (
                    SELECT 1 FROM calendar_participants cp WHERE cp.entry_id=e.id
                    AND cp.preparation_id=$prep AND cp.student_id=$student))
                OR (e.status IN ('scheduled','conflict') AND (
                    e.preparation_id=$prep OR EXISTS (
                        SELECT 1 FROM group_memberships m WHERE m.group_id=e.group_id
                        AND m.preparation_id=$prep AND m.student_id=$student
                        AND m.joined_at<=e.starts_at AND (m.left_at IS NULL OR m.left_at>e.starts_at))
                ))
            )", null, false);
    }

    public function rows(array $plan, bool $teacher): array
    {
        $fields = 'r.position,r.node_key,r.automatically_planned,r.topic_minutes' . ($teacher ? ',r.teacher_comment' : '');
        return $this->calendar($plan, $teacher)->select($fields)
            ->join('learning_plan_lessons r', 'r.entry_id=e.id')
            ->where('r.assignment_id', (int) $plan['id'])->orderBy('r.position')->orderBy('e.id')
            ->get()->getResultArray();
    }

    public function futureSlots(array $plan, string $from, string $through): array
    {
        return $this->calendar($plan, true)->where('e.status', 'scheduled')
            ->where('e.starts_at >=', $from)->where('e.ends_at <=', $through)
            ->orderBy('e.starts_at')->orderBy('e.id')->get(self::LIMIT)->getResultArray();
    }

    public function available(array $plan): array
    {
        $assigned = $this->store->db->table('learning_plan_lessons')->select('entry_id')
            ->where('assignment_id', (int) $plan['id']);
        return $this->calendar($plan, true)->whereNotIn('e.id', $assigned)
            ->whereIn('e.status', ['scheduled', 'confirmed', 'conflict'])
            ->orderBy('e.starts_at', 'DESC')->orderBy('e.id', 'DESC')->get(100)->getResultArray();
    }

    public function change(int $teacher, int $id, string $action, array $input): void
    {
        $this->store->transaction(function () use ($teacher, $id, $action, $input): void {
            $plans = new LearningAssignments($this->store);
            $plan = $plans->find($teacher, true, $id, true);
            if ($plan['archived_at'] !== null || (int) $plan['revision'] !== LearningStore::number($input['assignment_revision'] ?? null)) {
                throw new DomainException('План изменился или архивирован. Обновите страницу.');
            }

            $table = $this->store->db->table('learning_plan_lessons');
            $rows = $table->where('assignment_id', $id)->orderBy('position')->orderBy('entry_id')->get()->getResultArray();
            foreach ($rows as &$stored) {
                $stored['assignment_id'] = (int) $stored['assignment_id'];
                $stored['entry_id'] = (int) $stored['entry_id'];
                $stored['position'] = (int) $stored['position'];
                $stored['automatically_planned'] = (int) $stored['automatically_planned'];
            }
            unset($stored);
            $before = array_column($rows, null, 'entry_id');
            $after = $before;
            if ($action === 'remove') {
                $selected = $input['lessons'] ?? null;
                if (! is_array($selected) || $selected === [] || count($selected) > self::LIMIT) {
                    throw new DomainException('Выберите занятия, которые нужно исключить из плана.');
                }
                foreach ($selected as $value) {
                    $entryId = LearningStore::number($value);
                    if (! isset($before[$entryId])) {
                        throw new DomainException('Выбранное занятие отсутствует в плане.');
                    }
                    unset($after[$entryId]);
                }
            } else {
                $entryId = LearningStore::number($input['entry_id'] ?? null);
                $editing = $action === 'edit';
                if ($editing !== isset($before[$entryId]) || (! $editing && count($before) >= self::LIMIT)) {
                    throw new DomainException('Занятие уже добавлено, отсутствует в плане или достигнут лимит строк.');
                }
                $eligible = $this->calendar($plan, true)->where('e.id', $entryId);
                if (! $editing) {
                    $eligible->whereIn('e.status', ['scheduled', 'confirmed', 'conflict']);
                }
                if (! $eligible->get(1)->getRowArray()) {
                    throw new DomainException('Занятие не относится к этой подготовке.');
                }
                $node = $input['node_key'] ?? '';
                if ($node !== '') {
                    $node = LearningStore::key($node);
                    $topic = $plans->activeNode($plan, $node);
                    if ((int) $topic['depth'] === 1) {
                        throw new DomainException('Выберите тему или подтему.');
                    }
                }
                $position = $editing ? LearningStore::number($input['position'] ?? null, 1, count($before)) : count($before) + 1;
                $row = ['assignment_id'=>$id, 'entry_id'=>$entryId, 'position'=>$position, 'node_key'=>$node ?: null,
                    'teacher_comment'=>LearningStore::text($input['teacher_comment'] ?? null, 500)];
                if ($editing) {
                    $sameTopic = ($before[$entryId]['node_key'] ?? '') === $node;
                    $row['topic_minutes'] = $sameTopic ? $before[$entryId]['topic_minutes'] : null;
                    $row['automatically_planned'] = ($input['keep_automatic'] ?? '') === '1' && $row['topic_minutes'] !== null ? 1 : 0;
                } else {
                    $row += ['automatically_planned'=>0, 'topic_minutes'=>null];
                }
                unset($after[$entryId]);
                $after = array_slice($after, 0, $position - 1, true) + [$entryId=>$row] + array_slice($after, $position - 1, null, true);
            }

            $position = 0;
            foreach ($after as &$row) {
                $row['position'] = ++$position;
            }
            unset($row);
            if ($before === $after) {
                return;
            }
            foreach (array_diff_key($before, $after) as $entryId => $_) {
                if (! $table->where(['assignment_id'=>$id, 'entry_id'=>$entryId])->delete()) {
                    throw new RuntimeException('Plan lesson could not be removed.');
                }
            }
            foreach ($after as $entryId => $row) {
                if (! isset($before[$entryId])) {
                    $this->store->insert('learning_plan_lessons', $row);
                } elseif ($before[$entryId] !== $row) {
                    $this->store->update('learning_plan_lessons', ['assignment_id'=>$id, 'entry_id'=>$entryId],
                        array_intersect_key($row, array_flip(['position', 'node_key', 'teacher_comment', 'automatically_planned', 'topic_minutes'])));
                }
            }
            $this->store->update('learning_assignments', ['id'=>$id], ['revision'=>(int) $plan['revision'] + 1]);
            $this->store->record((int) $plan['program_id'], $teacher, 'lesson_' . $action,
                ['lessons'=>array_values($before)], ['lessons'=>array_values($after)], $id);
        });
    }
}

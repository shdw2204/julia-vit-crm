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
    // Existing routes use calendar ids. Give unscheduled rows a separate numeric range.
    private const UNDATED = 8000000000000000;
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
        $rows = $this->calendar($plan, $teacher)->select($fields)
            ->join('learning_plan_lessons r', 'r.entry_id=e.id')
            ->where('r.assignment_id', (int) $plan['id'])->orderBy('r.position')->orderBy('e.id')
            ->get()->getResultArray();
        $pending = $this->store->db->table('learning_plan_lessons r')->select('r.row_id,'.$fields)
            ->where('assignment_id',$plan['id'])->where('entry_id',null)->get()->getResultArray();
        foreach ($pending as $item) {
            $rows[] = $item + ['id'=>self::UNDATED + (int) $item['row_id'],'group_id'=>$plan['group_id'],
                'title'=>'Без темы','status'=>'pending','starts_at'=>null,'ends_at'=>null];
        }
        $keys = array_map(fn($r) => 'lesson:'.$r['id'],$rows);
        $notes = $keys ? array_column($this->store->db->table('teaching_notes')
            ->select($teacher ? '*' : 'reference_key,topic')->where('preparation_id',$plan['preparation_id'])
            ->whereIn('reference_key',$keys)->get()->getResultArray(),null,'reference_key') : [];
        foreach ($rows as &$lesson) {
            $note = $notes['lesson:'.$lesson['id']] ?? [];
            $lesson['free_topic'] = $note['topic'] ?? '';
            if ($teacher) {
                $lesson['note_revision'] = (int)($note['revision'] ?? 0);
                $lesson['teacher_comment'] = $note['private_note'] ?? $lesson['teacher_comment'];
            }
        }
        unset($lesson);
        usort($rows,static fn ($a,$b) => $a['position'] <=> $b['position']);
        return $rows;
    }

    public function futureSlots(array $plan, string $from, string $through): array
    {
        return $this->calendar($plan, true)->where('e.status', 'scheduled')
            ->where('e.starts_at >=', $from)->where('e.ends_at <=', $through)
            ->orderBy('e.starts_at')->orderBy('e.id')->get(self::LIMIT)->getResultArray();
    }

    public function available(array $plan): array
    {
        $assigned = $this->store->db->table('learning_plan_lessons')->select('entry_id')->where('entry_id IS NOT NULL',null,false)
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
            $before = [];
            foreach ($rows as $stored) {
                $stored['assignment_id'] = (int) $stored['assignment_id'];
                $key = $stored['entry_id'] === null ? self::UNDATED + (int) $stored['row_id'] : (int) $stored['entry_id'];
                $stored['position'] = (int) $stored['position'];
                $stored['automatically_planned'] = (int) $stored['automatically_planned'];
                $before[$key] = $stored;
            }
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
            } elseif ($action === 'move') {
                $key = LearningStore::number($input['entry_id'] ?? null);
                $position = LearningStore::number($input['position'] ?? null,1,count($before));
                $row = $before[$key] ?? throw new DomainException('Строка не найдена.');
                unset($after[$key]);
                $after = array_slice($after,0,$position-1,true) + [$key=>$row] + array_slice($after,$position-1,null,true);
            } else {
                $editing = $action === 'edit';
                $key = $editing ? LearningStore::number($input['entry_id'] ?? null) : 0;
                if (($editing && !isset($before[$key])) || (!$editing && count($before) >= self::LIMIT)) {
                    throw new DomainException('Строка отсутствует или достигнут лимит строк.');
                }
                $oldLink = $before[$key]['entry_id'] ?? null;
                $link = $editing ? ($input['calendar_id'] ?? '') : ($input['entry_id'] ?? '');
                $entryId = $oldLink ?? ($link === '' ? null : LearningStore::number($link,1,self::UNDATED-1));
                if ($entryId !== null) {
                    $eligible = $this->calendar($plan,true)->where('e.id',$entryId);
                    if ($oldLink === null) {
                        if (isset($before[$entryId])) {
                            throw new DomainException('Занятие уже добавлено.');
                        }
                        $eligible->whereIn('e.status',['scheduled','confirmed','conflict']);
                    }
                    if (!$eligible->get(1)->getRowArray()) {
                        throw new DomainException('Занятие не относится к этой подготовке.');
                    }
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
                    $old = $before[$key];
                    $row['row_id'] = $old['row_id'];
                    $row['topic_minutes'] = ($old['node_key'] ?? '') === $node ? $old['topic_minutes'] : null;
                    $row['automatically_planned'] = ($input['keep_automatic'] ?? '') === '1' && $row['topic_minutes'] !== null ? 1 : 0;
                } else {
                    $row += ['automatically_planned'=>0, 'topic_minutes'=>null];
                }
                unset($after[$key]);
                $after = array_slice($after,0,$position-1,true) + [$key=>$row] + array_slice($after,$position-1,null,true);
            }

            $position = 0;
            foreach ($after as &$row) {
                $row['position'] = ++$position;
            }
            unset($row);
            $changedNote = false;
            if ($action === 'edit' && isset($input['note_revision'])) {
                $notes = new \App\Libraries\Teaching($this->store->db,$teacher);
                $prep = (int)$plan['preparation_id'];
                $source = $notes->note($prep,'lesson:'.$key);
                if ((int)$source['revision'] !== LearningStore::number($input['note_revision'],0)) {
                    throw new DomainException('Ячейка уже изменена. Скопируйте текст и обновите страницу.');
                }
                $destination = $after[$key]['entry_id'] ?? $key;
                $target = $notes->note($prep,'lesson:'.$destination);
                if ($destination != $key && $target['revision'] && ($target['topic'] || $target['private_note'])) {
                    throw new DomainException('У занятия уже есть записи. Выберите занятие без заметок.');
                }
                $notes->annotate($prep,'lesson:'.$destination,[
                    'topic'=>$input['free_topic'] ?? $source['topic'],
                    'private_note'=>$after[$key]['teacher_comment']],(int)$target['revision']);
                $changedNote = true;
            }
            if (!$changedNote && $before === $after) {
                return;
            }
            foreach (array_diff_key($before,$after) as $removed) {
                if (!$table->where(['assignment_id'=>$id,'row_id'=>$removed['row_id']])->delete()) {
                    throw new RuntimeException('Plan lesson could not be removed.');
                }
            }
            foreach ($after as $key=>$row) {
                if (!isset($before[$key])) {
                    $after[$key]['row_id'] = $this->store->insert('learning_plan_lessons',$row);
                } elseif ($before[$key] != $row) {
                    $this->store->update('learning_plan_lessons',['assignment_id'=>$id,'row_id'=>$row['row_id']],
                        array_diff_key($row,['assignment_id'=>true,'row_id'=>true]));
                }
            }
            $this->store->update('learning_assignments', ['id'=>$id], ['revision'=>(int) $plan['revision'] + 1]);
            $this->store->record((int) $plan['program_id'], $teacher, 'lesson_' . $action,
                ['lessons'=>array_values($before)], ['lessons'=>array_values($after)], $id);
        });
    }
}

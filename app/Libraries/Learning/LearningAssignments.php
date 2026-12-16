<?php

declare(strict_types=1);

namespace App\Libraries\Learning;

use App\Libraries\Ownership;
use App\Libraries\Calendar\Schedule;
use DateTimeZone;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;

final class LearningAssignments
{
    public const STATES = ['pending'=>'Не начато','in_progress'=>'В процессе','done'=>'Завершено','skipped'=>'Пропущено'];

    public function __construct(private readonly LearningStore $store)
    {
    }

    public function find(int $actor, bool $teacher, int $id, bool $lock = false): array
    {
        $scope = $teacher ? 'p.created_by=? AND s.created_by=p.created_by AND pr.teacher_id=?' : 's.user_id=?';
        return $this->store->db->query("SELECT a.*,v.title,v.description,v.number,v.exam_year,v.subject_id,v.direction_id,
            s.full_name,s.user_id AS student_user,pr.teacher_id,pr.archived_at,g.group_id,g.created_at AS group_date,sg.name AS group_name
            FROM learning_assignments a JOIN preparations p ON p.id=a.preparation_id
            JOIN students s ON s.id=a.student_id JOIN learning_versions v ON v.id=a.version_id
            JOIN learning_programs pr ON pr.id=a.program_id LEFT JOIN learning_groups g ON g.id=a.group_assignment_id
            LEFT JOIN student_groups sg ON sg.id=g.group_id WHERE a.id=? AND $scope" . ($lock ? ' FOR UPDATE OF a' : ''),
            $teacher ? [$id,$actor,$actor] : [$id,$actor])->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
    }

    public function roster(int $teacher, array $version): array
    {
        $params = [$teacher,$version['subject_id'],$version['direction_id'],$version['exam_year']];
        $eligible = $this->store->db->query("SELECT p.id,p.student_id,s.full_name FROM preparations p JOIN students s ON s.id=p.student_id
            WHERE p.created_by=? AND s.created_by=p.created_by AND p.subject_id=? AND p.direction_id=? AND p.exam_year=? AND p.status='active'
            AND s.status='active' ORDER BY s.full_name,p.id",$params)->getResultArray();
        $groupScope = Ownership::group('g',$teacher);
        $groups = $this->store->db->query("SELECT g.id,g.name FROM student_groups g WHERE ($groupScope) AND EXISTS (
            SELECT 1 FROM group_memberships m JOIN preparations p ON p.id=m.preparation_id
            WHERE m.group_id=g.id AND m.status='active' AND p.created_by=?)
            AND g.subject_id=? AND g.direction_id=? AND g.exam_year=? AND g.status IN ('active','forming') ORDER BY g.name",$params)->getResultArray();
        return ['preparations'=>$eligible,'groups'=>$groups];
    }

    public function list(int $actor, bool $teacher, array $filters, int $limit, int $offset): array
    {
        $scope = [$teacher ? 'p.created_by=? AND s.created_by=p.created_by AND pr.teacher_id=?' : 's.user_id=?'];
        $bind = $teacher ? [$actor,$actor] : [$actor];
        foreach (['student'=>'a.student_id','preparation'=>'a.preparation_id','group'=>'g.group_id','batch'=>'g.id','program'=>'a.program_id'] as $name=>$column) {
            if (($filters[$name] ?? 0) > 0) {
                $scope[] = "$column=?";
                $bind[] = $filters[$name];
            }
        }
        $where = implode(' AND ',$scope);
        return $this->store->db->query("SELECT a.*,pr.archived_at,v.title,v.number,s.full_name,g.group_id,sg.name AS group_name
            FROM learning_assignments a JOIN preparations p ON p.id=a.preparation_id
            JOIN students s ON s.id=a.student_id JOIN learning_versions v ON v.id=a.version_id
            JOIN learning_programs pr ON pr.id=a.program_id LEFT JOIN learning_groups g ON g.id=a.group_assignment_id
            LEFT JOIN student_groups sg ON sg.id=g.group_id WHERE $where ORDER BY a.id DESC LIMIT ? OFFSET ?",[...$bind,$limit,$offset])->getResultArray();
    }

    public function filterChoices(int $teacher): array
    {
        $db = $this->store->db;
        $owned = 'FROM learning_assignments a JOIN preparations p ON p.id=a.preparation_id
            JOIN students s ON s.id=a.student_id JOIN learning_programs pr ON pr.id=a.program_id
            LEFT JOIN learning_groups g ON g.id=a.group_assignment_id';
        $scope = 'WHERE p.created_by=? AND s.created_by=p.created_by AND pr.teacher_id=?';
        $groupScope=\App\Libraries\Ownership::group('sg',$teacher);
        return [
            'student' => $db->query("SELECT DISTINCT s.id AS id,s.full_name AS name,s.school_grade $owned $scope ORDER BY name,id",
                [$teacher,$teacher])->getResultArray(),
            'preparation' => $db->query("SELECT DISTINCT p.id AS id,CONCAT(s.full_name,' · ',sub.name,' · ',d.name,' · ',p.exam_year) AS name
                $owned JOIN subjects sub ON sub.id=p.subject_id JOIN directions d ON d.id=p.direction_id $scope ORDER BY name,id",
                [$teacher,$teacher])->getResultArray(),
            'group' => $db->query("SELECT DISTINCT sg.id AS id,sg.name $owned JOIN student_groups sg ON sg.id=g.group_id
                $scope AND ($groupScope) ORDER BY name,id", [$teacher,$teacher])->getResultArray(),
            'program' => $db->query("SELECT DISTINCT pr.id AS id,v.title AS name $owned JOIN learning_versions v
                ON v.program_id=pr.id AND v.number=(SELECT MAX(x.number) FROM learning_versions x WHERE x.program_id=pr.id)
                $scope ORDER BY name,id", [$teacher,$teacher])->getResultArray(),
        ];
    }

    private function matches(array $prep, array $version): bool
    {
        foreach (['subject_id','direction_id','exam_year'] as $field) {
            if ((int) $prep[$field] !== (int) $version[$field]) {
                return false;
            }
        }
        return true;
    }

    public function assign(int $teacher, int $program, array $input, bool $inactiveCopy=false): array
    {
        $target = $input['target_type'] ?? '';
        if (! in_array($target,['student','preparation','group'],true)) {
            throw new DomainException('Выберите получателя программы.');
        }
        $id = LearningStore::number($input[$target . '_id'] ?? null);
        $dates = LearningStore::dates($input);
        $programs = new LearningPrograms($this->store);
        return $this->store->transaction(function () use ($teacher,$program,$target,$id,$dates,$programs,$inactiveCopy): array {
            $template = $programs->program($teacher,$program,true);
            $published = $programs->version($program,true);
            if ($template['archived_at'] !== null || $published === null) {
                throw new DomainException('Для назначения нужна действующая опубликованная версия.');
            }
            $db = $this->store->db;
            $batch = null;
            if ($target === 'group') {
                $group = $db->query('SELECT * FROM student_groups WHERE id=? FOR UPDATE',[$id])->getRowArray()
                    ?? throw PageNotFoundException::forPageNotFound();
                try {
                    (new Ownership($db))->requireGroup($id,$teacher);
                } catch (DomainException) {
                    throw new DomainException('У группы не установлен владелец или в ней есть чужая подготовка.');
                }
                $saved = $db->table('learning_groups')->where(['program_id'=>$program,'group_id'=>$id])->get()->getRowArray();
                if ($saved !== null) {
                    return ['batch'=>(int) $saved['id']];
                }
                $rows = $db->query("SELECT p.*,s.user_id AS student_user,s.status AS student_status,s.created_by AS card_owner,m.id AS membership
                    FROM group_memberships m JOIN preparations p ON p.id=m.preparation_id JOIN students s ON s.id=m.student_id
                    WHERE m.group_id=? AND m.status='active' AND m.joined_at<=UTC_TIMESTAMP(6)
                    AND (m.left_at IS NULL OR m.left_at>UTC_TIMESTAMP(6)) ORDER BY m.id FOR UPDATE",[$id])->getResultArray();
                if (! $this->matches($group,$published) || ! in_array($group['status'],['active','forming'],true) || $rows === []) {
                    throw new DomainException('Группа пуста или не соответствует программе.');
                }
                foreach ($rows as $row) {
                    if ((int) $row['created_by'] !== $teacher || (int) $row['card_owner'] !== $teacher || ! $this->matches($row,$published)
                        || $row['status'] !== 'active' || $row['student_status'] !== 'active') {
                        throw new DomainException('В группе есть чужая, закрытая или несовместимая подготовка. Назначение не создано.');
                    }
                    if (!$inactiveCopy && $db->query('SELECT a.id FROM learning_assignments a JOIN learning_programs pr ON pr.id=a.program_id
                        WHERE a.preparation_id=? AND pr.archived_at IS NULL LIMIT 1 FOR UPDATE',[$row['id']])->getRowArray()) {
                        throw new DomainException('У одного из участников уже есть действующий план для этой подготовки.');
                    }
                }
                $batch = $this->store->insert('learning_groups',['program_id'=>$program,'group_id'=>$id,'created_at'=>$this->store->now()]);
            } else {
                $field = $target === 'student' ? 'p.student_id' : 'p.id';
                $rows = $db->query("SELECT p.*,s.user_id AS student_user FROM preparations p JOIN students s ON s.id=p.student_id
                    WHERE $field=? AND p.created_by=? AND s.created_by=$teacher AND p.subject_id=? AND p.direction_id=? AND p.exam_year=?
                    AND p.status='active' AND s.status='active' FOR UPDATE",
                    [$id,$teacher,$published['subject_id'],$published['direction_id'],$published['exam_year']])->getResultArray();
                if ($rows === []) {
                    throw PageNotFoundException::forPageNotFound();
                }
                if (count($rows) !== 1) {
                    throw new DomainException('Выберите конкретную подготовку ученика.');
                }
                $saved = $db->table('learning_assignments')->where(['program_id'=>$program,'preparation_id'=>$rows[0]['id']])->get()->getRowArray();
                if ($saved !== null) {
                    return ['id'=>(int) $saved['id']];
                }
            }

            foreach ($rows as $row) {
                $data = ['program_id'=>$program,'version_id'=>$published['id'],'preparation_id'=>$row['id'],
                    'student_id'=>$row['student_id'],'group_assignment_id'=>$batch,'membership_id'=>$row['membership'] ?? null,
                    'created_at'=>$this->store->now()] + $dates;
                $assignment = $this->store->insert('learning_assignments',$data);
                $event = $this->store->record($program,$teacher,'assigned',null,$data,$assignment);
                if (!$inactiveCopy) $this->store->notify(['id'=>$assignment,'student_user'=>$row['student_user']],$event,'assigned');
            }
            if ($inactiveCopy) $programs->change($teacher,$program,'archive',[]);
            return $batch === null ? ['id'=>$assignment] : ['batch'=>$batch];
        });
    }

    public function change(int $teacher, int $id, string $action, array $input): void
    {
        $this->store->transaction(function () use ($teacher,$id,$action,$input): void {
            $plan = $this->find($teacher,true,$id,true);
            if ((int) $plan['revision'] !== LearningStore::number($input['assignment_revision'] ?? null)) {
                throw new DomainException('Назначение уже изменилось. Обновите страницу.');
            }
            if ($action === 'upgrade') {
                $next = (new LearningPrograms($this->store))->version((int) $plan['program_id'],true);
                if ($plan['archived_at'] !== null || $next === null || (int) $next['number'] <= (int) $plan['number']) {
                    throw new DomainException('Доступной новой версии пока нет.');
                }
                if ((int) $next['id'] !== LearningStore::number($input['target_version'] ?? null)) {
                    throw new DomainException('После открытия формы опубликована другая версия. Проверьте её перед обновлением.');
                }
                if (! $this->matches($plan,$next)) {
                    throw new DomainException('Новая версия относится к другому предмету, направлению или году.');
                }
                $before = ['version_id'=>$plan['version_id']];
                $values = ['version_id'=>$next['id']];
            } else {
                $values = LearningStore::dates($input);
                $before = array_intersect_key($plan,$values);
            }
            if ($before === $values) {
                return;
            }
            $this->store->update('learning_assignments',['id'=>$id],$values + ['revision'=>(int) $plan['revision'] + 1]);
            $log = $this->store->record((int) $plan['program_id'],$teacher,$action,$before,$values,$id);
            if ($action === 'upgrade') {
                $this->store->notify($plan,$log,'upgraded');
            }
        });
    }

    public function tree(int $version, int $assignment = 0): array
    {
        $nodes = $this->store->db->query('SELECT n.*,s.status,s.due_date,s.priority,s.started_at,s.completed_at,
            s.teacher_comment,s.skip_reason,s.revision,s.updated_at,s.author_id FROM learning_nodes n
            LEFT JOIN learning_states s ON s.assignment_id=? AND s.node_key=n.node_key WHERE n.version_id=?
            ORDER BY n.depth,n.position,n.title,n.node_key',[$assignment,$version])->getResultArray();
        $children = [];
        $enabled = [''=>true];
        foreach ($nodes as $node) {
            $parent = $node['parent_key'] ?? '';
            $node['effective'] = (bool) $node['active'] && ($enabled[$parent] ?? false);
            $enabled[$node['node_key']] = $node['effective'];
            $children[$parent][] = $node;
        }
        return $children;
    }

    public function analytics(array $tree, string $today, string $parent = '', ?DateTimeZone $zone = null): array
    {
        $stats = ['total'=>0,'pending'=>0,'in_progress'=>0,'done'=>0,'skipped'=>0,'overdue'=>0,'late_done'=>0];
        foreach ($tree[$parent] ?? [] as $node) {
            if (! $node['effective']) {
                continue;
            }
            if ((int) $node['depth'] > 1) {
                $status = $node['status'] ?? 'pending';
                $stats['total']++;
                $stats[$status]++;
                if ($node['due_date'] !== null) {
                    $stats['overdue'] += $node['due_date'] < $today && in_array($status,['pending','in_progress'],true) ? 1 : 0;
                    if ($status === 'done' && $node['completed_at'] !== null) {
                        $completed = Schedule::fromUtc($node['completed_at'],$zone ?? new DateTimeZone('UTC'))->format('Y-m-d');
                        $stats['late_done'] += $completed > $node['due_date'] ? 1 : 0;
                    }
                }
            }
            foreach ($this->analytics($tree,$today,$node['node_key'],$zone) as $key=>$value) {
                $stats[$key] += $value;
            }
        }
        return $stats;
    }

    public function activeNode(array $plan, string $key): array
    {
        foreach ($this->tree((int) $plan['version_id'],(int) $plan['id']) as $nodes) {
            foreach ($nodes as $node) {
                if ($node['node_key'] === $key && $node['effective']) {
                    return $node;
                }
            }
        }
        throw PageNotFoundException::forPageNotFound();
    }

    public function mark(int $teacher, int $id, string $key, array $input): void
    {
        $status = $input['status'] ?? '';
        $priority = $input['priority'] ?? '';
        if (! is_string($status) || ! isset(self::STATES[$status]) || ! in_array($priority,['normal','high'],true)) {
            throw new DomainException('Выберите допустимые статус и приоритет.');
        }
        $reason = $status === 'skipped' ? LearningStore::text($input['skip_reason'] ?? null,500,true) : '';
        $due = LearningStore::date($input['due_date'] ?? null);
        $comment = LearningStore::text($input['teacher_comment'] ?? null,4000);
        $revision = LearningStore::number($input['revision'] ?? null,0);
        $assignmentRevision = LearningStore::number($input['assignment_revision'] ?? null);
        $this->store->transaction(function () use ($teacher,$id,$key,$status,$priority,$reason,$due,$comment,$revision,$assignmentRevision): void {
            $plan = $this->find($teacher,true,$id,true);
            $node = $this->activeNode($plan,$key);
            $old = $this->store->db->table('learning_states')->where(['assignment_id'=>$id,'node_key'=>$key])->get()->getRowArray();
            if ((int) $plan['revision'] !== $assignmentRevision || (int) ($old['revision'] ?? 0) !== $revision) {
                throw new DomainException('Данные темы изменились. Обновите страницу.');
            }
            $tree = $this->tree((int) $plan['version_id'],$id);
            $was = $this->analytics($tree,gmdate('Y-m-d'));
            $now = $this->store->now();
            $values = ['status'=>$status,'due_date'=>$due,'priority'=>$priority,'teacher_comment'=>$comment,'skip_reason'=>$reason,
                'started_at'=>$old['started_at'] ?? (in_array($status,['in_progress','done'],true) ? $now : null),
                'completed_at'=>$status === 'done' ? ($old['completed_at'] ?? $now) : null];
            if ($old !== null && array_replace($values,array_intersect_key($old,$values)) === $values) {
                return;
            }
            $values += ['author_id'=>$teacher,'updated_at'=>$now,'revision'=>$revision + 1];
            $where = ['assignment_id'=>$id,'node_key'=>$key];
            if ($old === null) {
                $this->store->insert('learning_states',$where + $values);
            } else {
                $this->store->update('learning_states',$where,$values);
            }
            $history = $this->store->record((int) $plan['program_id'],$teacher,'progress',$old,$values + ['title'=>$node['title'],'topic'=>(int) $node['depth'] > 1],$id,$key);
            if ($comment !== '' && $comment !== ($old['teacher_comment'] ?? '')) {
                $this->store->notify($plan,$history,'commented');
            }
            if ($due !== ($old['due_date'] ?? null) && ($priority === 'high' || ($old['priority'] ?? null) === 'high')) {
                $this->store->notify($plan,$history,'deadline');
            }
            if ($status === 'done' && $was['total'] > 0 && $was['done'] + 1 === $was['total'] && (int) $node['depth'] > 1
                && ($old['status'] ?? null) !== 'done') {
                $this->store->notify($plan,$history,'completed');
            }
        });
    }
}



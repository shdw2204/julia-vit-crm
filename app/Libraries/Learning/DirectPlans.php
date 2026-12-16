<?php

declare(strict_types=1);

namespace App\Libraries\Learning;

use DomainException;

final class DirectPlans
{
    public function __construct(private readonly LearningStore $store)
    {
    }

    public function choices(int $teacher): array
    {
        $db = $this->store->db;
        $choices = [];
        $scope = \App\Libraries\Ownership::group('g',$teacher);
        foreach ($db->query("SELECT p.*,s.full_name,sub.name AS subject,d.name AS direction
            FROM preparations p JOIN students s ON s.id=p.student_id JOIN subjects sub ON sub.id=p.subject_id
            JOIN directions d ON d.id=p.direction_id WHERE p.created_by=? AND s.created_by=? AND p.status='active'
            AND s.status='active' ORDER BY s.full_name,p.id",[$teacher,$teacher])->getResultArray() as $row) {
            $row['label'] = $row['full_name'].' · '.$row['subject'].' · '.$row['direction'].' '.$row['exam_year'].' · '.($row['format'] === 'group' ? 'Группа' : 'Индивидуально');
            $choices['preparation:'.$row['id']] = $row;
        }
        foreach ($db->query("SELECT DISTINCT g.* FROM student_groups g JOIN group_memberships m ON m.group_id=g.id
            JOIN preparations p ON p.id=m.preparation_id WHERE ($scope) AND p.created_by=? AND m.status='active'
            AND g.status IN ('active','forming') ORDER BY g.name",[$teacher])->getResultArray() as $row) {
            $row['label'] = 'Группа · '.$row['name'].' · '.$row['exam_year'];
            $choices['group:'.$row['id']] = $row;
        }
        return $choices;
    }

    public function create(int $teacher, array $input): int
    {
        return $this->store->transaction(function () use ($teacher,$input): int {
            $db = $this->store->db;
            $db->query('SELECT id FROM users WHERE id=? FOR UPDATE',[$teacher]);
            $key = LearningStore::key($input['request_key'] ?? null);
            $previous = $db->query('SELECT a.id FROM learning_assignments a JOIN learning_programs pr ON pr.id=a.program_id
                WHERE pr.teacher_id=? AND pr.request_key=? ORDER BY a.id LIMIT 1',[$teacher,$key])->getRowArray();
            $plans = new LearningAssignments($this->store);
            if ($previous) {
                return (int) $plans->find($teacher,true,(int) $previous['id'])['id'];
            }
            $target = LearningStore::text($input['target'] ?? null,60,true);
            $choice = $this->choices($teacher)[$target] ?? throw new DomainException('Выберите доступную подготовку или группу.');
            [$type,$id] = explode(':',$target);
            $sourceId=filter_var($input['source_assignment']??null,FILTER_VALIDATE_INT);
            $condition = $type === 'group' ? 'g.group_id=?' : 'a.preparation_id=?';
            if (!$sourceId && $db->query("SELECT a.id FROM learning_assignments a JOIN learning_programs pr ON pr.id=a.program_id
                LEFT JOIN learning_groups g ON g.id=a.group_assignment_id WHERE pr.teacher_id=? AND pr.archived_at IS NULL
                AND $condition LIMIT 1",[$teacher,$id])->getRowArray()) {
                throw new DomainException('Уже есть действующий план. Откройте его в списке учебных планов.');
            }
            $programs = new LearningPrograms($this->store);
            $sourceProgram=null;
            if ($sourceId) {
                $source=$plans->find($teacher,true,$sourceId);
                foreach (['subject_id','direction_id','exam_year'] as $field) {
                    if ((int)$source[$field] !== (int)$choice[$field]) throw new DomainException('Копирование доступно в пределах того же направления, предмета и года.');
                }
                $sourceProgram=(int)$source['program_id'];
                $programs->program($teacher,$sourceProgram,true);
                if ((int)$programs->version($sourceProgram)['id']!==(int)$source['version_id']) {
                    throw new DomainException('Сохранённая версия плана отличается от последней. Копирование недоступно.');
                }
            }
            $program = $programs->create($teacher,[
                'title'=>$input['title'] ?? '', 'request_key'=>$key, 'exam_year'=>$choice['exam_year'],
                'curriculum'=>$choice['subject_id'].':'.$choice['direction_id'], 'difficulty'=>'basic','duration_hours'=>1,
            ],$sourceProgram);
            $version = $programs->version($program);
            if ($sourceProgram!==null) {
                $this->store->update('learning_versions',['id'=>$version['id']],['title'=>LearningStore::text($input['title']??null,180,true)]);
            }
            $programs->change($teacher,$program,'publish',['version_id'=>$version['id'],'revision'=>$version['revision']]);
            $result = $plans->assign($teacher,$program,['target_type'=>$type,$type.'_id'=>$id,
                'start_date'=>$input['start_date'] ?? '', 'target_date'=>$input['target_date'] ?? ''],$sourceProgram!==null);
            $teaching = new \App\Libraries\Teaching($db,$teacher);
            $week = $db->table('teaching_weeks')->where(['teacher_id'=>$teacher,'target'=>$target])->get()->getRowArray();
            if ($week && $sourceProgram===null) $teaching->link($target,json_decode($week['settings'],true,512,JSON_THROW_ON_ERROR)['entries']);
            return (int) ($result['id'] ?? $db->table('learning_assignments')->where('group_assignment_id',$result['batch'])
                ->orderBy('id')->get(1)->getRowArray()['id']);
        });
    }

    /** Archive preserves every assignment and all lesson/progress history.
     * Reactivation cannot introduce a second active plan or silently change a group roster.
     */
    public function activity(int $teacher,int $assignment,bool $active): void
    {
        $this->store->transaction(function () use ($teacher,$assignment,$active): void {
            $db=$this->store->db;
            $db->query('SELECT id FROM users WHERE id=? FOR UPDATE',[$teacher]);
            $plans=new LearningAssignments($this->store);
            $plan=$plans->find($teacher,true,$assignment);
            $program=(int)$plan['program_id'];
            $programs=new LearningPrograms($this->store);
            $row=$programs->program($teacher,$program,true);
            $plan=$plans->find($teacher,true,$assignment,true);
            if (!$active) {
                $programs->change($teacher,$program,'archive',[]);
                return;
            }
            if ($row['archived_at']===null) return;
            $members=$db->table('learning_assignments a')->select('a.preparation_id,a.membership_id,a.group_assignment_id,p.status,s.status AS student_status,p.created_by,s.created_by AS student_owner')
                ->join('preparations p','p.id=a.preparation_id')->join('students s','s.id=a.student_id')
                ->where('a.program_id',$program)->get()->getResultArray();
            foreach ($members as $member) {
                if ((int)$member['created_by']!==$teacher || (int)$member['student_owner']!==$teacher
                    || $member['status']!=='active' || $member['student_status']!=='active') throw new DomainException('Подготовка или ученик больше не активны.');
            }
            if ($db->query("SELECT a.id FROM learning_assignments a JOIN learning_programs pr ON pr.id=a.program_id
                WHERE pr.teacher_id=? AND pr.archived_at IS NULL AND a.preparation_id IN
                    (SELECT old.preparation_id FROM learning_assignments old WHERE old.program_id=?) LIMIT 1",[$teacher,$program])->getRowArray()) {
                throw new DomainException('Нельзя активировать второй план для той же подготовки.');
            }
            if ($plan['group_id']!==null) {
                $group=(int)$plan['group_id'];
                $scope=\App\Libraries\Ownership::group('g',$teacher);
                $current=$db->query("SELECT m.id FROM group_memberships m JOIN student_groups g ON g.id=m.group_id
                    WHERE ($scope) AND g.id=? AND g.status IN ('active','forming') AND m.status='active'",[$group])->getResultArray();
                $current=array_map('intval',array_column($current,'id'));
                $original=array_map('intval',array_column($members,'membership_id'));
                sort($current);sort($original);
                if ($current!==$original || !$current) throw new DomainException('Состав группы изменился. Создайте новый план для актуального состава.');
                if ($db->query("SELECT a.id FROM learning_assignments a JOIN learning_programs pr ON pr.id=a.program_id
                    JOIN learning_groups g ON g.id=a.group_assignment_id
                    WHERE pr.teacher_id=? AND pr.archived_at IS NULL AND g.group_id=? LIMIT 1",[$teacher,$group])->getRowArray()) {
                    throw new DomainException('В группе уже есть действующий план.');
                }
            }
            $this->store->update('learning_programs',['id'=>$program],['archived_at'=>null,'updated_at'=>$this->store->now()]);
            $this->store->record($program,$teacher,'restored',['archived_at'=>$row['archived_at']],['archived_at'=>null]);
        });
    }

    public function append(int $teacher, int $id, array $input, array $files): void
    {
        $this->store->transaction(function () use ($teacher,$id,$input,$files): void {
            $plans = new LearningAssignments($this->store);
            $programs = new LearningPrograms($this->store);
            $plan = $plans->find($teacher,true,$id);
            $pid = (int) $plan['program_id'];
            $programs->program($teacher,$pid,true);
            $plan = $plans->find($teacher,true,$id,true);
            if ($plan['archived_at'] !== null || (int) $plan['revision'] !== LearningStore::number($input['assignment_revision'] ?? null)) {
                throw new DomainException('План изменился. Обновите страницу.');
            }
            // Branch from this assignment, even when another assignment has a newer snapshot.
            $base = $this->store->db->table('learning_versions')->where('id',$plan['version_id'])->get()->getRowArray();
            $programs->copyVersion($base,$pid,(int) $programs->version($pid)['number'] + 1,$base['title']);
            $draft = $programs->version($pid);
            $data = array_intersect_key($input,array_flip(['parent_key','title','description','duration_minutes','material_url','goal','expected']));
            $programs->editNode($teacher,$pid,$data + ['active'=>'1','position'=>count($programs->nodes((int) $draft['id']))+1,
                'version_id'=>$draft['id'],'revision'=>$draft['revision']],$files);
            $draft = $programs->version($pid);
            $programs->change($teacher,$pid,'publish',['version_id'=>$draft['id'],'revision'=>$draft['revision']]);
            $members = [$plan];
            if ($plan['group_assignment_id'] !== null) {
                $members = $this->store->db->table('learning_assignments')->where('group_assignment_id',$plan['group_assignment_id'])
                    ->orderBy('id')->get()->getResultArray();
            }
            foreach ($members as $member) {
                if ((int) $member['version_id'] !== (int) $base['id']) {
                    throw new DomainException('Участники работают с разными наборами тем. Изменения отменены.');
                }
                $plans->change($teacher,(int) $member['id'],'upgrade',[
                    'assignment_revision'=>$member['revision'],'target_version'=>$draft['id']]);
            }
        });
    }
}


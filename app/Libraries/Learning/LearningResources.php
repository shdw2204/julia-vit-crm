<?php

declare(strict_types=1);

namespace App\Libraries\Learning;

use App\Libraries\Ownership;

use App\Libraries\Homework\HomeworkFiles;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;

final class LearningResources
{
    public const LABELS = ['lesson'=>'Занятие','homework'=>'Домашнее задание','progress'=>'Результат','feedback'=>'Обратная связь'];

    public function __construct(private readonly LearningStore $store)
    {
    }

    public function sources(array $plan, string $kind, ?int $object = null): array
    {
        $prep = (int) $plan['preparation_id'];
        $teacher = (int) $plan['teacher_id'];
        $lessonScope = Ownership::lesson('e',$teacher);
        [$sql,$bindings,$id] = match ($kind) {
            'lesson'=>["SELECT e.id,e.title FROM calendar_participants c JOIN calendar_entries e ON e.id=c.entry_id
                WHERE c.preparation_id=? AND e.type='lesson' AND e.status='confirmed' AND e.confirmed_by=? AND ($lessonScope)",[$prep,$teacher],'e.id'],
            'homework'=>["SELECT a.id,a.title,r.id AS recipient_id FROM homework_recipients r JOIN homework_assignments a ON a.id=r.assignment_id
                WHERE r.student_id=? AND a.teacher_id=? AND a.status<>'draft'
                AND JSON_CONTAINS(r.sources,JSON_OBJECT('preparation_id',CAST(? AS UNSIGNED)))",
                [(int) $plan['student_id'],$teacher,$prep],'a.id'],
            'progress'=>['SELECT r.id,r.title FROM progress_results r WHERE r.preparation_id=? AND r.teacher_id=?',[$prep,$teacher],'r.id'],
            'feedback'=>["SELECT t.id,CONCAT('Обсуждение №',t.id) AS title FROM feedback_threads t
                WHERE t.preparation_id=? AND t.teacher_id=?",[$prep,$teacher],'t.id'],
            default=>throw new DomainException('Укажите допустимый тип связи.'),
        };
        if ($object !== null) {
            $sql .= " AND $id=?";
            $bindings[] = $object;
        }
        return $this->store->db->query($sql . " ORDER BY $id DESC LIMIT 100",$bindings)->getResultArray();
    }

    public function attach(int $teacher, int $assignment, string $key, array $input): void
    {
        $resource = LearningStore::text($input['resource'] ?? null,40,true);
        [$kind,$rawId] = array_pad(explode(':',$resource,2),2,null);
        $object = LearningStore::number($rawId);
        $this->store->transaction(function () use ($teacher,$assignment,$key,$kind,$object,$input): void {
            $assignments = new LearningAssignments($this->store);
            $plan = $assignments->find($teacher,true,$assignment,true);
            if ((int) $plan['revision'] !== LearningStore::number($input['assignment_revision'] ?? null)) {
                throw new DomainException('Версия плана изменилась. Обновите страницу.');
            }
            $assignments->activeNode($plan,$key);
            if ($this->sources($plan,$kind,$object) === []) {
                throw PageNotFoundException::forPageNotFound();
            }
            $scope = ['assignment_id'=>$assignment,'node_key'=>$key,'object_type'=>$kind,'object_id'=>$object];
            if (! $this->store->db->table('learning_links')->where($scope)->countAllResults()) {
                $this->store->insert('learning_links',$scope);
                $this->store->record((int) $plan['program_id'],$teacher,'linked',null,$scope,$assignment,$key);
            }
        });
    }

    public function links(array $plan, string $key, bool $teacher): array
    {
        $rows = $this->store->db->table('learning_links')->where(['assignment_id'=>$plan['id'],'node_key'=>$key])->orderBy('object_type')
            ->orderBy('object_id')->get()->getResultArray();
        $links = [];
        $role = $teacher ? 'teacher' : 'student';
        foreach ($rows as $row) {
            $id = (int) $row['object_id'];
            $kind = $row['object_type'];
            $source = $this->sources($plan,$kind,$id)[0] ?? null;
            if ($source === null) {
                continue;
            }
            $path = match ($kind) {
                'lesson'=>"$role/calendar/$id",
                'homework'=>$teacher ? "teacher/homework/$id/work/" . (int) $source['recipient_id'] : 'student/homework/' . (int) $source['recipient_id'],
                'progress'=>"$role/progress/result/$id",
                'feedback'=>"$role/feedback/$id",
            };
            $links[] = ['path'=>$path,'type'=>self::LABELS[$kind],'title'=>$source['title']];
        }
        return $links;
    }

    public function file(int $version, int $file, ?string $node = null): array
    {
        $query = $this->store->db->table('learning_node_files n')->select('f.*')->join('learning_files f','f.id=n.file_id')
            ->where(['n.version_id'=>$version,'f.id'=>$file]);
        if ($node !== null) {
            $query->where('n.node_key',$node);
        }
        $row = $query->get(1)->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
        $row['path'] = (new HomeworkFiles())->path($row['stored_name']);
        if (! is_file($row['path']) || is_link($row['path']) || filesize($row['path']) !== (int) $row['byte_count']) {
            throw PageNotFoundException::forPageNotFound();
        }
        return $row;
    }
}

<?php

declare(strict_types=1);

namespace App\Libraries\System;

use App\Libraries\Ownership;
use CodeIgniter\Database\BaseConnection;

final class FileCatalog
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function page(int $actor, bool $teacher, array $input): array
    {
        $page = max(1,min(250,(int) ($input['page'] ?? 1)));
        $offset = ($page-1)*40;
        $query = is_string($input['q'] ?? null) ? mb_substr($input['q'],0,100) : '';
        $search = '%'.$this->db->escapeLikeString($query).'%';
        $scope = $teacher ? Ownership::homework('a',$actor)." AND (f.attempt_id IS NULL OR v.submitted_at IS NOT NULL)"
            : "a.status<>'draft' AND EXISTS (SELECT 1 FROM homework_recipients r JOIN students s ON s.id=r.student_id
                WHERE r.assignment_id=a.id AND s.user_id=$actor AND (f.attempt_id IS NULL OR v.recipient_id=r.id))";
        $homework = "SELECT DISTINCT 'homework' AS source,f.id,f.display_name,f.mime_type,f.byte_count,facts.sha256,facts.uploaded_at,
             CONCAT('homework/files/',f.id) AS path
            FROM homework_files f JOIN homework_assignments a ON a.id=f.assignment_id
            LEFT JOIN homework_attempts v ON v.id=f.attempt_id
            LEFT JOIN private_file_facts facts ON facts.source='homework' AND facts.file_id=f.id
            WHERE f.removed_at IS NULL AND ($scope) AND f.display_name LIKE ? ESCAPE '!'";
        if ($teacher) {
            $learning = "SELECT DISTINCT 'learning',f.id,f.display_name,f.mime_type,f.byte_count,facts.sha256,facts.uploaded_at,
                CONCAT('teacher/learning/program/',p.id) AS path
                FROM learning_files f JOIN learning_node_files n ON n.file_id=f.id
                JOIN learning_versions v ON v.id=n.version_id JOIN learning_programs p ON p.id=v.program_id
                LEFT JOIN private_file_facts facts ON facts.source='learning' AND facts.file_id=f.id
                WHERE f.teacher_id=$actor AND p.teacher_id=$actor AND f.display_name LIKE ? ESCAPE '!'";
        } else {
            $learning = "SELECT DISTINCT 'learning',f.id,f.display_name,f.mime_type,f.byte_count,facts.sha256,facts.uploaded_at,
                CONCAT('student/learning/plan/',a.id,'/topic/',n.node_key) AS path
                FROM learning_assignments a JOIN students s ON s.id=a.student_id
                JOIN learning_node_files n ON n.version_id=a.version_id JOIN learning_files f ON f.id=n.file_id
                JOIN learning_nodes topic ON topic.version_id=n.version_id AND topic.node_key=n.node_key AND topic.active=1
                LEFT JOIN learning_nodes parent ON parent.version_id=topic.version_id AND parent.node_key=topic.parent_key
                LEFT JOIN learning_nodes ancestor ON ancestor.version_id=parent.version_id AND ancestor.node_key=parent.parent_key
                JOIN learning_programs p ON p.id=a.program_id AND p.teacher_id=f.teacher_id
                LEFT JOIN private_file_facts facts ON facts.source='learning' AND facts.file_id=f.id
                WHERE s.user_id=$actor AND (topic.parent_key IS NULL OR parent.active=1) AND (parent.parent_key IS NULL OR ancestor.active=1) AND f.display_name LIKE ? ESCAPE '!'";
        }
        $source = $input['source'] ?? '';
        $sql = match ($source) {'homework'=>$homework,'learning'=>$learning,default=>"$homework UNION ALL $learning"};
        $args = in_array($source,['homework','learning'],true) ? [$search] : [$search,$search];
        $rows = $this->db->query("SELECT * FROM ($sql) files ORDER BY id DESC,source,path LIMIT 41 OFFSET $offset",$args)->getResultArray();
        return ['rows'=>array_slice($rows,0,40),'more'=>count($rows)>40,'page'=>$page,'q'=>$query,'source'=>is_string($source) ? $source : ''];
    }
}

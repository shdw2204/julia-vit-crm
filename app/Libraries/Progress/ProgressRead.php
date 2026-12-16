<?php

declare(strict_types=1);

namespace App\Libraries\Progress;

use App\Libraries\Ownership;

use CodeIgniter\Database\BaseConnection;

final class ProgressRead
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    private function homeworkScope(int $user, bool $teacher, array $filters): array
    {
        $scope = [
            'a.status<>\'draft\'',
            $teacher ? 'a.teacher_id=?' : 's.user_id=?',
        ];
        $bind = [$user];
        if ($filters['student'] > 0) {
            $scope[] = 'r.student_id=?';
            $bind[] = $filters['student'];
        }
        if ($filters['lesson'] > 0) {
            $scope[] = 'a.lesson_id=?';
            $bind[] = $filters['lesson'];
        }
        if ($teacher || $filters['preparation'] > 0 || $filters['group'] > 0 || ! empty($filters['subject']) || ! empty($filters['direction'])) {
            // Match preparation and group in the same frozen assignment source.
            $source = "EXISTS (SELECT 1 FROM preparations p WHERE p.student_id=r.student_id";
            if ($teacher) {
                $source .= ' AND ' . Ownership::preparation('p',$user);
            }
            if ($filters['preparation'] > 0) {
                $source .= ' AND p.id=?';
                $bind[] = $filters['preparation'];
            }
            foreach (['subject'=>'subject_id','direction'=>'direction_id'] as $name=>$column) {
                if (! empty($filters[$name])) {
                    $source .= " AND p.$column=?";
                    $bind[] = $filters[$name];
                }
            }
            $match = "JSON_OBJECT('preparation_id',p.id";
            if ($filters['group'] > 0) {
                $match .= ", 'group_id', CAST(? AS UNSIGNED)";
                $bind[] = $filters['group'];
            }
            $scope[] = $source . " AND JSON_CONTAINS(r.sources,$match)))";
        }
        if ($filters['search'] !== '') {
            $scope[] = "(a.title LIKE ? ESCAPE '!' OR s.full_name LIKE ? ESCAPE '!')";
            $search = '%' . $this->db->escapeLikeString($filters['search']) . '%';
            array_push($bind, $search, $search);
        }
        return [implode(' AND ', $scope), $bind];
    }

    private function rows(int $user, bool $teacher, array $filters, string $from, string $until): array
    {
        $groupScope = $teacher ? Ownership::group('g',$user) : '1=1';
        $criteria = [$teacher ? '(r.teacher_id=? AND p.created_by=? AND s.created_by=p.created_by)' : 's.user_id=?', 'r.assessed_at>=?', 'r.assessed_at<?'];
        $bind = $teacher ? [$user, $user, $from, $until] : [$user, $from, $until];
        foreach (['student' => 'student_id', 'preparation' => 'preparation_id', 'group' => 'group_id', 'lesson' => 'lesson_id'] as $filter => $column) {
            if ($filters[$filter] > 0) {
                $criteria[] = "r.$column=?";
                $bind[] = $filters[$filter];
            }
        }
        foreach (['subject'=>'subject_id','direction'=>'direction_id'] as $name=>$column) {
            if (! empty($filters[$name])) {
                $criteria[] = "p.$column=?";
                $bind[] = $filters[$name];
            }
        }
        if ($filters['search'] !== '') {
            $criteria[] = "(r.title LIKE ? ESCAPE '!' OR s.full_name LIKE ? ESCAPE '!')";
            $search = '%' . $this->db->escapeLikeString($filters['search']) . '%';
            array_push($bind, $search, $search);
        }

        $sql = <<<SQL
SELECT 'assessment' AS source,r.id AS source_id,r.student_id,s.full_name,r.preparation_id AS preparation,
       sub.name AS subject,g.name AS group_name,r.lesson_id,r.title,r.scale,r.score AS score,r.max_score,r.score AS raw_grade,
       r.comment,r.strengths,r.focus,r.assessed_at AS happened_at,NULL AS recipient_id,NULL AS assignment_id,NULL AS decision
FROM progress_results r JOIN preparations p ON p.id=r.preparation_id
JOIN students s ON s.id=r.student_id JOIN subjects sub ON sub.id=p.subject_id
LEFT JOIN student_groups g ON g.id=r.group_id AND {$groupScope}
WHERE
SQL;
        [$scope, $homeworkBind] = $this->homeworkScope($user, $teacher, $filters);
        $sql .= ' ' . implode(' AND ', $criteria) . <<<'SQL'

UNION ALL
SELECT 'homework',v.id,r.student_id,s.full_name,NULL,NULL,NULL,a.lesson_id,a.title,v.grade_scale,
       CASE WHEN v.grade_scale IS NOT NULL THEN CAST(v.grade AS DECIMAL(9,2)) ELSE NULL END,
       v.grade_max,v.grade,COALESCE(v.feedback,''),'','',v.reviewed_at,r.id,a.id,v.decision
FROM homework_attempts v JOIN homework_recipients r ON r.id=v.recipient_id
JOIN homework_assignments a ON a.id=r.assignment_id JOIN students s ON s.id=r.student_id
WHERE v.reviewed_at>=? AND v.reviewed_at<? AND
SQL;
        return [$sql . ' ' . $scope, [...$bind, $from, $until, ...$homeworkBind]];
    }

    private function summary(int $user, bool $teacher, array $filters, string $from, string $until): array
    {
        [$rows, $bind] = $this->rows($user, $teacher, $filters, $from, $until);
        $summary = $this->db->query(
            "SELECT COUNT(CASE WHEN source='assessment' THEN 1 END) AS assessed,
                    AVG(CASE WHEN source='assessment' THEN 100.000000 * score / max_score END) AS assessment_average,
                    COUNT(CASE WHEN source='homework' AND decision='accepted' AND max_score IS NOT NULL THEN 1 END) AS scored_homework,
                    AVG(CASE WHEN source='homework' AND decision='accepted' THEN 100.000000 * score / max_score END) AS homework_average
             FROM ($rows) journal",
            $bind,
        )->getRowArray();
        [$scope, $homeBind] = $this->homeworkScope($user, $teacher, $filters);
        $homework = $this->db->query(
            "SELECT COUNT(DISTINCT CASE WHEN v.submitted_at>=? AND v.submitted_at<? THEN r.id END) AS handed_in,
                    COUNT(DISTINCT CASE WHEN v.decision='accepted' AND v.reviewed_at>=? AND v.reviewed_at<? THEN r.id END) AS accepted
             FROM homework_attempts v JOIN homework_recipients r ON r.id=v.recipient_id
             JOIN homework_assignments a ON a.id=r.assignment_id JOIN students s ON s.id=r.student_id
             WHERE ((v.submitted_at>=? AND v.submitted_at<?) OR (v.reviewed_at>=? AND v.reviewed_at<?)) AND $scope",
            [$from, $until, $from, $until, $from, $until, $from, $until, ...$homeBind],
        )->getRowArray();
        return $summary + $homework;
    }

    public function report(int $teacher, array $filters, array $period, array $buckets): array
    {
        $filters += ['student'=>0,'preparation'=>0,'group'=>0,'lesson'=>0,'search'=>''];
        [$start,$end,$previous] = $period;
        [$rows,$bind] = $this->rows($teacher,true,$filters,$start,$end);
        [$windows,$bounds] = $buckets;
        return [
            'current'=>$this->summary($teacher,true,$filters,$start,$end),
            'previous'=>$this->summary($teacher,true,$filters,$previous,$start),
            'series'=>$this->db->query("WITH buckets AS ($windows), grades AS ($rows)
                SELECT b.label, AVG(CASE WHEN g.source='assessment' THEN 100.000000*g.score/g.max_score END) AS assessment,
                   AVG(CASE WHEN g.source='homework' AND g.decision='accepted' THEN 100.000000*g.score/g.max_score END) AS homework
                FROM buckets b LEFT JOIN grades g ON g.happened_at>=b.lo AND g.happened_at<b.hi
                GROUP BY b.label,b.lo ORDER BY b.lo",[...$bounds,...$bind])->getResultArray(),
            'learners'=>array_column($this->db->query("SELECT student_id,
                    AVG(CASE WHEN source='assessment' THEN 100.000000*score/max_score END) AS assessment,
                    AVG(CASE WHEN source='homework' AND decision='accepted' THEN 100.000000*score/max_score END) AS homework
                FROM ($rows) journal GROUP BY student_id",$bind)->getResultArray(),null,'student_id'),
            'items'=>$this->db->query("SELECT source,source_id,full_name,title,happened_at,recipient_id,assignment_id,
                  100.000000*score/NULLIF(max_score,0) AS percentage
                FROM ($rows) journal ORDER BY happened_at DESC,source,source_id DESC LIMIT 50",$bind)->getResultArray(),
        ];
    }

    public function journal(int $user, bool $teacher, array $filters, array $period): array
    {
        [$rows, $bind] = $this->rows($user, $teacher, $filters, $period['start'], $period['end']);
        $order = match ($filters['sort']) {
            'oldest' => 'happened_at ASC,source ASC,source_id ASC',
            'student' => 'full_name ASC,happened_at DESC,source ASC,source_id DESC',
            default => 'happened_at DESC,source ASC,source_id DESC',
        };
        $offset = ($filters['page'] - 1) * 40;
        $results = $this->db->query(
            "SELECT journal.*,100.000000*score/NULLIF(max_score,0) AS percentage
             FROM ($rows) journal ORDER BY $order LIMIT 41 OFFSET $offset",
            $bind,
        )->getResultArray();
        $trends = [
            'current' => $this->summary($user, $teacher, $filters, $period['start'], $period['end']),
            'previous' => $this->summary($user, $teacher, $filters, $period['previous'], $period['start']),
        ];
        $charts = [];
        foreach (['assessment', 'homework'] as $kind) {
            $charts[$kind] = array_reverse($this->db->query(
                "SELECT title,happened_at,100.000000*score/NULLIF(max_score,0) AS percentage
                 FROM ($rows) journal
                 WHERE source=? AND max_score IS NOT NULL AND (source='assessment' OR decision='accepted')
                 ORDER BY happened_at DESC,source_id DESC LIMIT 30",
                [...$bind, $kind],
            )->getResultArray());
        }
        return ['rows' => array_slice($results, 0, 40), 'hasNext' => count($results) > 40, 'trends' => $trends, 'charts' => $charts];
    }

    public function options(int $user, bool $teacher): array
    {
        $scope = $teacher ? Ownership::preparation('p',$user) : 's.user_id=' . $user;
        $preps = $this->db->table('preparations p')->select('p.id,p.student_id,p.status,p.created_by,s.full_name,sub.name AS subject,d.name AS direction,p.exam_year,p.format')->join('directions d','d.id=p.direction_id')
            ->join('students s', 's.id=p.student_id')->join('subjects sub', 'sub.id=p.subject_id')
            ->where($scope,null,false)->orderBy('s.full_name')->orderBy('sub.name')->get()->getResultArray();
        $groups = $this->db->table('group_memberships m')->distinct()->select('g.id,g.name')
            ->join('student_groups g', 'g.id=m.group_id')->join('preparations p', 'p.id=m.preparation_id')
            ->join('students s', 's.id=p.student_id')->where($scope,null,false)->where($teacher ? Ownership::group('g',$user) : '1=1',null,false)->orderBy('g.name')->get()->getResultArray();
        return ['preparations' => $preps, 'groups' => $groups];
    }
}

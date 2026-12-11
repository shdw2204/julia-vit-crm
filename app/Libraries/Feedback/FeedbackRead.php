<?php

declare(strict_types=1);

namespace App\Libraries\Feedback;

use App\Libraries\Ownership;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;

final class FeedbackRead
{
    public const CATEGORIES = ['lesson'=>'Отзыв о занятии', 'recommendation'=>'Рекомендация',
        'progress'=>'Прогресс обучения', 'practice'=>'Дальнейшая работа'];

    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function thread(int $user, bool $teacher, int $id, bool $lock = false): array
    {
        $scope = $teacher ? 't.teacher_id=? AND p.created_by=? AND s.created_by=p.created_by' : 's.user_id=?';
        return $this->db->query("SELECT t.*,s.full_name,s.user_id AS student_user,c.entry_id AS lesson_id,e.title AS lesson_title
            FROM feedback_threads t JOIN preparations p ON p.id=t.preparation_id
            JOIN students s ON s.id=t.student_id LEFT JOIN calendar_participants c ON c.id=t.participant_id
            LEFT JOIN calendar_entries e ON e.id=c.entry_id WHERE t.id=? AND $scope" . ($lock ? ' FOR UPDATE OF t' : ''),
            $teacher ? [$id,$user,$user] : [$id,$user])->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
    }

    public function preparations(int $user, bool $teacher): array
    {
        return $this->db->table('preparations p')->select('p.id,p.student_id,s.full_name,sub.name AS subject')
            ->join('students s', 's.id=p.student_id')->join('subjects sub', 'sub.id=p.subject_id')
            ->where($teacher ? Ownership::preparation('p',$user) : 's.user_id=' . $user,null,false)->orderBy('s.full_name')->orderBy('p.id')->get()->getResultArray();
    }

    public function groups(int $user, bool $teacher): array
    {
        $scope = $teacher ? 'p.created_by' : 's.user_id';
        $groupScope = $teacher ? Ownership::group('g',$user) : '1=1';
        return $this->db->query("SELECT DISTINCT g.id,g.name FROM student_groups g
            JOIN group_memberships m ON m.group_id=g.id JOIN preparations p ON p.id=m.preparation_id
            JOIN students s ON s.id=p.student_id WHERE $scope=? AND ($groupScope) ORDER BY g.name,g.id", [$user])->getResultArray();
    }

    public function lessons(int $user, bool $teacher, int $lesson = 0, bool $byParticipant = false, bool $lock = false): array
    {
        $scope = $teacher ? 'p.created_by=? AND e.teacher_id=e.confirmed_by AND e.confirmed_by=? AND s.created_by=p.created_by' : 's.user_id=? AND p.created_by=e.confirmed_by';
        if ($teacher) {
            $scope .= ' AND ' . Ownership::lesson('e',$user);
        }
        $bind = $teacher ? [$user,$user] : [$user];
        $role = $teacher ? 'teacher' : 'student';
        $field = $byParticipant ? 'c.id' : 'e.id';
        if ($lesson > 0) {
            $scope .= " AND $field=?";
            $bind[] = $lesson;
        }
        return $this->db->query("SELECT c.id,c.entry_id,c.student_id,c.preparation_id,e.group_id,e.title,e.ends_at,s.full_name,
            s.user_id AS student_user,p.created_by AS teacher_id,t.id AS my_thread
            FROM calendar_participants c JOIN calendar_entries e ON e.id=c.entry_id
            JOIN students s ON s.id=c.student_id JOIN preparations p ON p.id=c.preparation_id
            LEFT JOIN feedback_threads t ON t.participant_id=c.id AND t.origin='$role'
            WHERE e.type='lesson' AND e.status='confirmed' AND $scope ORDER BY e.ends_at DESC,c.id DESC"
            . ($lesson === 0 ? ' LIMIT 10' : '') . ($lock ? ' FOR UPDATE OF c' : ''), $bind)->getResultArray();
    }

    public function threads(int $user, bool $teacher, array $filters): array
    {
        $scope = $teacher ? ['t.teacher_id=?','p.created_by=?','s.created_by=p.created_by'] : ['s.user_id=?'];
        $bind = $teacher ? [$user,$user] : [$user];
        foreach (['student'=>'t.student_id','preparation'=>'t.preparation_id','group'=>'t.group_id','lesson'=>'c.entry_id',
            'category'=>'t.category','origin'=>'t.origin'] as $key=>$column) {
            if (! empty($filters[$key])) {
                $scope[] = "$column=?";
                $bind[] = $filters[$key];
            }
        }
        if ($filters['status'] === 'processed') {
            $scope[] = 't.processed_at IS NOT NULL';
        } elseif ($filters['status'] === 'waiting') {
            $scope[] = 't.waiting_for=?';
            $bind[] = $teacher ? 'teacher' : 'student';
        }
        if ($filters['start'] !== '') {
            $scope[] = 't.updated_at>=?';
            $bind[] = $filters['start'];
        }
        if ($filters['end'] !== '') {
            $scope[] = 't.updated_at<?';
            $bind[] = $filters['end'];
        }
        $preview = 'ORDER BY m.id DESC';
        $previewBind = [];
        if ($filters['search'] !== '') {
            $term = '%' . $this->db->escapeLikeString($filters['search']) . '%';
            $scope[] = "(s.full_name LIKE ? ESCAPE '!' OR e.title LIKE ? ESCAPE '!'
                OR EXISTS (SELECT 1 FROM feedback_messages q WHERE q.thread_id=t.id AND q.body LIKE ? ESCAPE '!'))";
            array_push($bind, $term, $term, $term);
            $preview = "ORDER BY (m.body LIKE ? ESCAPE '!') DESC,m.id DESC";
            $previewBind[] = $term;
        }
        if ($filters['before'] > 0) {
            $scope[] = 't.id<?';
            $bind[] = $filters['before'];
        }
        $where = implode(' AND ', $scope);
        return $this->db->query("SELECT t.*,s.full_name,e.title AS lesson_title,sub.name AS subject,
            (SELECT LEFT(m.body,160) FROM feedback_messages m WHERE m.thread_id=t.id $preview LIMIT 1) AS preview
            FROM feedback_threads t JOIN preparations p ON p.id=t.preparation_id JOIN subjects sub ON sub.id=p.subject_id
            JOIN students s ON s.id=t.student_id LEFT JOIN calendar_participants c ON c.id=t.participant_id
            LEFT JOIN calendar_entries e ON e.id=c.entry_id WHERE $where ORDER BY t.id DESC LIMIT 41", [...$previewBind,...$bind])->getResultArray();
    }

    public function conversation(int $thread, int $after): array
    {
        return $this->db->query('SELECT m.*,s.full_name FROM feedback_messages m JOIN feedback_threads t ON t.id=m.thread_id
            JOIN students s ON s.id=t.student_id WHERE m.thread_id=? AND m.id>? ORDER BY m.id LIMIT 51',
            [$thread,$after])->getResultArray();
    }

    public function history(int $thread, array $messages): array
    {
        if ($messages === []) {
            return [];
        }
        return $this->db->table('feedback_history')->where(['thread_id'=>$thread,'action'=>'edited'])
            ->whereIn('message_id', array_column($messages, 'id'))->orderBy('id')->get()->getResultArray();
    }

    public function related(int $user, bool $teacher, int $student, int $preparation): array
    {
        $assess = $teacher ? 'r.teacher_id=? AND p.created_by=? AND s.created_by=p.created_by' : 's.user_id=?';
        $homework = $teacher ? 'a.teacher_id=? AND p.created_by=? AND s.created_by=p.created_by' : 's.user_id=?';
        $owner = $teacher ? [$user,$user] : [$user];
        return $this->db->query("SELECT * FROM (
            SELECT 'progress' AS source,r.id,r.title,r.assessed_at AS happened,NULL AS assignment_id,NULL AS recipient_id
            FROM progress_results r JOIN preparations p ON p.id=r.preparation_id JOIN students s ON s.id=r.student_id
            WHERE $assess AND (?=0 OR r.student_id=?) AND (?=0 OR p.id=?)
                AND (r.comment<>'' OR r.strengths<>'' OR r.focus<>'')
            UNION ALL
            SELECT 'homework',v.id,a.title,v.reviewed_at,a.id,r.id FROM homework_attempts v
            JOIN homework_recipients r ON r.id=v.recipient_id JOIN homework_assignments a ON a.id=r.assignment_id
            JOIN students s ON s.id=r.student_id WHERE (?=0 OR r.student_id=?) AND a.status<>'draft'
                AND v.reviewed_at IS NOT NULL AND COALESCE(v.feedback,'')<>''
                AND EXISTS (SELECT 1 FROM preparations p WHERE $homework AND p.student_id=r.student_id
                    AND (?=0 OR p.id=?) AND JSON_CONTAINS(r.sources,JSON_OBJECT('preparation_id',p.id)))
            ) activity ORDER BY happened DESC,source,id DESC LIMIT 20",
            [...$owner,$student,$student,$preparation,$preparation,$student,$student,...$owner,$preparation,$preparation])->getResultArray();
    }
}

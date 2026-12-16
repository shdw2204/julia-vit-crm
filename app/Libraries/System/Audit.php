<?php

declare(strict_types=1);

namespace App\Libraries\System;

use App\Libraries\Finance\FinanceOwnership;
use App\Libraries\Ownership;
use CodeIgniter\Database\BaseConnection;

final class Audit
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    private function sources(int $actor, bool $teacher, bool $operator): array
    {
        $scope = "(e.owner_id=$actor OR e.actor_id=$actor" . ($operator ? ' OR e.owner_id=0' : '') . ')';
        $sources = ["SELECT e.id,e.occurred_at AS at,e.actor_id,e.category,e.action,e.object_id,e.before_state,
            CASE WHEN e.category IN ('groups','preparations','registration') THEN JSON_SET(COALESCE(e.after_state,JSON_OBJECT()),'$.current_name',
              CASE WHEN e.category='groups' AND e.action<>'membership_ended' THEN
                (SELECT g.name FROM student_groups g WHERE g.id=e.object_id AND g.teacher_id=$actor)
              WHEN e.category='preparations' THEN
                (SELECT CONCAT_WS(' · ',s.full_name,sub.name,p.exam_year) FROM preparations p JOIN students s ON s.id=p.student_id
                 JOIN subjects sub ON sub.id=p.subject_id WHERE p.id=e.object_id AND p.created_by=$actor AND s.created_by=$actor)
              WHEN e.category='registration' AND e.action LIKE 'invitation_%' THEN
                (SELECT s.full_name FROM students s WHERE s.id=e.object_id AND s.created_by=$actor)
              WHEN e.category='registration' AND e.action='registered' THEN
                (SELECT s.full_name FROM students s WHERE s.user_id=e.object_id AND s.created_by=$actor)
              ELSE NULL END)
            ELSE e.after_state END
            FROM system_events e WHERE $scope" . ($teacher ? '' : " AND e.category IN ('security','settings','files')")];
        $notice = \App\Libraries\Notifications\NotificationStore::visibleSql($actor,'n');
        $sources[] = "SELECT d.id,d.occurred_at,NULL,'notifications',d.outcome,n.object_id,NULL,
            JSON_OBJECT('result',d.outcome)
            FROM notification_delivery_log d JOIN notification_deliveries sent ON sent.id=d.delivery_id
            JOIN notification_inbox n ON n.id=sent.notification_id WHERE n.user_id=$actor AND n.in_app=1 AND ($notice)";
        if (! $teacher) {
            return $sources;
        }
        $lesson = Ownership::lesson('ce',$actor);
        $series = Ownership::series('cs',$actor);
        $finance = FinanceOwnership::ledger('l',$actor);
        $prep = Ownership::preparation('p',$actor);
        $homework = Ownership::homework('a',$actor);
        $sources[] = "SELECT l.id,l.occurred_at,l.actor_id,'finance',l.kind,COALESCE(l.package_id,l.payment_id,l.preparation_id),
            NULL,JSON_OBJECT('amount_cents',l.amount_cents,'lessons',l.lesson_count,'reason',l.reason,
                'current_name',COALESCE((SELECT CONCAT_WS(' · ',s.full_name,k.name) FROM finance_packages k
                    JOIN preparations p ON p.id=k.preparation_id JOIN students s ON s.id=p.student_id WHERE k.id=l.package_id),
                    (SELECT s.full_name FROM preparations p JOIN students s ON s.id=p.student_id WHERE p.id=l.preparation_id),
                    (SELECT s.full_name FROM finance_payments pay JOIN students s ON s.id=pay.student_id WHERE pay.id=l.payment_id AND s.created_by=$actor)),
                'retained_cents',JSON_EXTRACT(l.details,'$.retained_cents'))
            FROM finance_ledger l WHERE $finance";
        $sources[] = "SELECT h.id,h.occurred_at,h.actor_id,'calendar',h.action,h.entity_id,
            JSON_OBJECT('title',JSON_EXTRACT(h.before_state,'$.title'),'attendance',JSON_EXTRACT(h.before_state,'$.attendance'),'charge_decision',JSON_EXTRACT(h.before_state,'$.charge_decision'),'status',JSON_EXTRACT(h.before_state,'$.status'),'starts_at',JSON_EXTRACT(h.before_state,'$.starts_at')),
            JSON_OBJECT('reason',h.reason,'title',JSON_EXTRACT(h.after_state,'$.title'),
                'current_name',CASE h.entity_type WHEN 'entry' THEN (SELECT ce.title FROM calendar_entries ce WHERE ce.id=h.entity_id)
                    WHEN 'series' THEN (SELECT cs.title FROM calendar_series cs WHERE cs.id=h.entity_id) ELSE NULL END,'attendance',JSON_EXTRACT(h.after_state,'$.attendance'),'charge_decision',JSON_EXTRACT(h.after_state,'$.charge_decision'),'status',JSON_EXTRACT(h.after_state,'$.status'),'starts_at',JSON_EXTRACT(h.after_state,'$.starts_at'))
            FROM calendar_history h
            WHERE (h.actor_id IS NULL OR h.actor_id=$actor) AND (
                (h.entity_type='entry' AND EXISTS (SELECT 1 FROM calendar_entries ce WHERE ce.id=h.entity_id AND ($lesson)))
                OR (h.entity_type='series' AND EXISTS (SELECT 1 FROM calendar_series cs WHERE cs.id=h.entity_id AND ($series)))
                OR (h.entity_type='work_hours' AND EXISTS (SELECT 1 FROM calendar_work_hours cw WHERE cw.id=h.entity_id AND cw.teacher_id=$actor)))";
        $sources[] = "SELECT h.id,h.created_at,h.actor_user_id,'accounts',h.action,h.target_user_id,
            JSON_OBJECT('status',h.old_status),JSON_OBJECT('status',h.new_status,'student',s.full_name,'reason',h.reason)
            FROM account_action_logs h JOIN students s ON s.user_id=h.target_user_id WHERE s.created_by=$actor AND h.actor_user_id=$actor";
        $sources[] = "SELECT h.id,h.created_at,h.changed_by,'students','profile_changed',h.student_id,JSON_OBJECT('historic_name',JSON_EXTRACT(h.old_values,'$.full_name')),
            JSON_OBJECT('historic_name',JSON_EXTRACT(h.new_values,'$.full_name'),'current_name',s.full_name)
            FROM student_profile_history h JOIN students s ON s.id=h.student_id WHERE s.created_by=$actor AND h.changed_by=$actor";
        $sources[] = "SELECT h.id,h.occurred_at,h.actor_id,'homework',h.action,h.assignment_id,NULL,JSON_OBJECT('historic_name',JSON_EXTRACT(h.details,'$.title'),'current_name',a.title)
            FROM homework_history h JOIN homework_assignments a ON a.id=h.assignment_id WHERE $homework";
        $sources[] = "SELECT h.id,h.occurred_at,h.actor_id,'progress','assessment_changed',h.result_id,
            IF(h.before_state IS NULL,NULL,JSON_OBJECT('score',JSON_EXTRACT(h.before_state,'$.score'),'max_score',JSON_EXTRACT(h.before_state,'$.max_score'))),
            JSON_OBJECT('version',h.version,'score',JSON_EXTRACT(h.after_state,'$.score'),'max_score',JSON_EXTRACT(h.after_state,'$.max_score'),
                'reason',h.reason,'student',s.full_name,'preparation',CONCAT_WS(' · ',sub.name,d.name,p.exam_year,p.format),'author',u.email)
            FROM progress_history h JOIN progress_results r ON r.id=h.result_id JOIN preparations p ON p.id=r.preparation_id
            JOIN students s ON s.id=p.student_id AND s.created_by=$actor
            JOIN subjects sub ON sub.id=p.subject_id JOIN directions d ON d.id=p.direction_id LEFT JOIN users u ON u.id=h.actor_id
            WHERE r.teacher_id=$actor AND p.student_id=r.student_id AND ($prep)";
        $sources[] = "SELECT h.id,h.occurred_at,h.actor_id,'feedback',h.action,h.thread_id,NULL,JSON_OBJECT('student',(SELECT s.full_name FROM students s WHERE s.id=t.student_id),'status',t.category)
            FROM feedback_history h JOIN feedback_threads t ON t.id=h.thread_id JOIN preparations p ON p.id=t.preparation_id
            WHERE t.teacher_id=$actor AND p.student_id=t.student_id AND ($prep)";
        $sources[] = "SELECT h.id,h.occurred_at,h.actor_id,'learning',h.action,h.program_id,
            JSON_OBJECT('historic_name',JSON_EXTRACT(h.before_state,'$.title')),
            JSON_OBJECT('historic_name',JSON_EXTRACT(h.after_state,'$.title'),
                'current_name',(SELECT v.title FROM learning_versions v WHERE v.program_id=h.program_id ORDER BY v.number DESC LIMIT 1))
            FROM learning_history h JOIN learning_programs pr ON pr.id=h.program_id WHERE pr.teacher_id=$actor
            AND (h.assignment_id IS NULL OR EXISTS (SELECT 1 FROM learning_assignments la JOIN preparations p
              ON p.id=la.preparation_id WHERE la.id=h.assignment_id AND la.student_id=p.student_id AND ($prep)))";
        return $sources;
    }

    private function rows(int $actor, bool $teacher, bool $operator, array $filters, int $offset, int $limit): array
    {
        $where = [];
        $args = [];
        foreach (['category','action','actor_id','object_id'] as $field) {
            $value = $filters[$field] ?? '';
            if (is_string($value) && $value !== '' && mb_strlen($value) <= 64) {
                $where[] = "$field=?";
                $args[] = $value;
            }
        }
        foreach (['from'=>'>=','through'=>'<'] as $name=>$op) {
            if (is_string($value = $filters[$name] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)) {
                $day = \DateTimeImmutable::createFromFormat('!Y-m-d',$value,\App\Libraries\UserTimeZone::forUser($this->db,$actor));
                if (!$day || $day->format('Y-m-d') !== $value) continue;
                $where[] = "at $op ?";
                $args[] = ($name === 'from' ? $day : $day->modify('+1 day'))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        }
        if (in_array($filters['source'] ?? '', ['homework','learning','avatar'],true)) {
            $where[] = "category='files' AND JSON_UNQUOTE(JSON_EXTRACT(after_state,'$.source'))=?";
            $args[] = $filters['source'];
        }
        if (is_string($search = $filters['q'] ?? null) && $search !== '' && mb_strlen($search) <= 64) {
            $where[] = "CONCAT(category,' ',action,' ',COALESCE(object_id,'')) LIKE ? ESCAPE '!'";
            $args[] = '%'.$this->db->escapeLikeString($search).'%';
        }
        $condition = $where === [] ? '' : ' WHERE '.implode(' AND ',$where);
        $source = implode(' UNION ALL ',array_map(static fn (string $sql): string =>
            "SELECT id,at,actor_id,
                CONVERT(category USING utf8mb4) COLLATE utf8mb4_0900_ai_ci AS category,
                CONVERT(action USING utf8mb4) COLLATE utf8mb4_0900_ai_ci AS action,object_id,
                CONVERT(before_state USING utf8mb4) COLLATE utf8mb4_0900_ai_ci AS before_state,
                CONVERT(after_state USING utf8mb4) COLLATE utf8mb4_0900_ai_ci AS after_state
             FROM ($sql) AS source_rows (id,at,actor_id,category,action,object_id,before_state,after_state)",
            $this->sources($actor,$teacher,$operator)));
        return $this->db->query("SELECT * FROM ($source) audit$condition
            ORDER BY at DESC,category DESC,id DESC LIMIT $limit OFFSET $offset",$args)->getResultArray();
    }

    public function page(int $actor, bool $teacher, bool $operator, array $filters): array
    {
        $page = max(1,min(250,(int) ($filters['page'] ?? 1)));
        $rows = $this->rows($actor,$teacher,$operator,$filters,($page-1)*40,41);
        $more = count($rows)>40;
        return ['rows'=>array_slice($rows,0,40),'more'=>$more,'page'=>$page,'filters'=>$filters];
    }

    public function csv($out, int $actor, bool $teacher, bool $operator, array $filters): void
    {
        fputcsv($out,['UTC','Категория','Действие','Инициатор','Объект'],';', '"', '');
        foreach ($this->rows($actor,$teacher,$operator,$filters,0,1000) as $row) {
            $fields = array_map(static function (mixed $value): string {
                $text = (string) $value;
                return preg_match('/^[\x00-\x20]*[=+@-]/',$text) ? "'".$text : $text;
            },[$row['at'],EventNames::LABELS[$row['category']] ?? $row['category'],EventNames::action($row['category'],$row['action']),$row['actor_id'],$row['object_id']]);
            fputcsv($out,$fields,';', '"', '');
        }
    }
}


<?php

declare(strict_types=1);

namespace App\Libraries\Analytics;

use App\Libraries\Ownership;
use App\Libraries\Calendar\Schedule;
use App\Libraries\Progress\ProgressRead;
use DateTimeImmutable;

final class AcademicReport
{
    private readonly string $owned;
    private readonly array $args;
    private readonly array $window;
    private readonly array $buckets;
    private readonly string $now;
    private readonly string $today;

    public function __construct(private readonly Scope $scope)
    {
        [$this->owned,$this->args] = $scope->owned();
        $this->window = $scope->windows();
        $this->buckets = $scope->buckets();
        $now = new DateTimeImmutable('now',$scope->zone);
        $this->now = Schedule::utc($now);
        $this->today = $now->format('Y-m-d');
    }

    private function query(string $sql, array $bind = []): array
    {
        return $this->scope->db->query("WITH owned AS ({$this->owned}) " . $sql,[...$this->args,...$bind])->getResultArray();
    }

    public function people(): array
    {
        [$from,$through] = $this->window;
        [$start,$end] = $this->scope->windows(true);
        $group = $this->scope->filters['group'];
        $groupWhere = !$group ? '1=1' : "EXISTS (SELECT 1 FROM group_memberships m WHERE m.group_id=$group
            AND m.preparation_id=p.id AND m.joined_at<? AND (m.left_at IS NULL OR m.left_at>?))";
        $groupArgs = $group ? [$through,$from] : [];
        $standalone = '1=0';
        if (!$group && !$this->scope->filters['preparation'] && !$this->scope->filters['subject'] && !$this->scope->filters['direction']) {
            $standalone = "s.created_by={$this->scope->teacher}";
            if ($this->scope->filters['student']) {
                $standalone .= ' AND s.id=' . $this->scope->filters['student'];
            }
        }
        $rows = $this->query(", roster AS (SELECT p.* FROM owned p WHERE $groupWhere),
            pupils AS (SELECT s.* FROM students s WHERE ($standalone) OR EXISTS (SELECT 1 FROM roster p WHERE p.student_id=s.id))
            SELECT COUNT(*) AS students,COUNT(CASE WHEN status='active' THEN 1 END) AS active_students,
                COUNT(CASE WHEN status='archived' THEN 1 END) AS archived_students,
                COUNT(CASE WHEN created_at>=? AND created_at<? THEN 1 END) AS newcomers,
                (SELECT COUNT(*) FROM roster WHERE status='active') AS preparations,
                (SELECT COUNT(*) FROM roster WHERE status='completed' AND ended_at>=? AND ended_at<?) AS completed
            FROM pupils",[...$groupArgs,$from,$through,$start,$end])[0];
        $roster = $this->query("SELECT p.id,p.student_id,p.status,p.exam_year,s.full_name,sub.name AS subject,d.name AS direction
            FROM owned p JOIN students s ON s.id=p.student_id JOIN subjects sub ON sub.id=p.subject_id JOIN directions d ON d.id=p.direction_id
            WHERE $groupWhere ORDER BY s.full_name,p.id LIMIT 100",$groupArgs);
        return ['counts'=>$rows,'roster'=>$roster];
    }

    public function calendar(): array
    {
        $actor = $this->scope->teacher;
        $group = $this->scope->filters['group'];
        $lessonScope = Ownership::lesson('e', $actor);
        $prefix = !$group ? '1=1' : "e.group_id=$group";
        [$from,$through,$previous] = $this->window;
        [$buckets,$bucketArgs] = $this->buckets;
        $rows = <<<SQL
, moves AS (
    SELECT h.entity_id,h.occurred_at FROM calendar_history h
    WHERE h.entity_type='entry' AND h.action IN ('rescheduled','series_superseded')
      AND h.actor_id=$actor AND h.occurred_at>=? AND h.occurred_at<?
), relevant AS (
    SELECT e.* FROM calendar_entries e WHERE e.type='lesson' AND ($lessonScope) AND $prefix
       AND ((e.starts_at>=? AND e.starts_at<?) OR EXISTS (SELECT 1 FROM moves m WHERE m.entity_id=e.id))
), participants AS (
    SELECT e.id,p.id AS prep,c.attendance FROM relevant e
    JOIN calendar_participants c ON c.entry_id=e.id JOIN owned p ON p.id=c.preparation_id
    WHERE e.status<>'confirmed' OR e.confirmed_by=$actor
    UNION ALL
    SELECT e.id,p.id,NULL FROM relevant e JOIN owned p ON p.id=e.preparation_id
    WHERE e.status IN ('scheduled','conflict','superseded','cancelled') AND NOT EXISTS
        (SELECT 1 FROM calendar_participants c WHERE c.entry_id=e.id)
    UNION ALL
    SELECT e.id,p.id,NULL FROM relevant e JOIN group_memberships m ON m.group_id=e.group_id
        AND m.joined_at<=e.starts_at AND (m.left_at IS NULL OR m.left_at>e.starts_at)
    JOIN owned p ON p.id=m.preparation_id
    WHERE e.status IN ('scheduled','conflict','superseded','cancelled') AND NOT EXISTS
        (SELECT 1 FROM calendar_participants c WHERE c.entry_id=e.id)
), per_lesson AS (
    SELECT e.id,e.status,e.starts_at,TIMESTAMPDIFF(SECOND,e.starts_at,e.ends_at) AS seconds,
        COUNT(CASE WHEN c.attendance='present' THEN 1 END) AS present,
        COUNT(CASE WHEN c.attendance='absent' THEN 1 END) AS absent,
        COUNT(CASE WHEN c.attendance='excused' THEN 1 END) AS excused
    FROM relevant e JOIN participants c ON c.id=e.id GROUP BY e.id,e.status,e.starts_at,e.ends_at
)
SQL;
        $args = [$previous,$through,$previous,$through];
        $columns = <<<'SQL'
COUNT(CASE WHEN e.status='scheduled' THEN 1 END) AS scheduled,
COUNT(CASE WHEN e.status='confirmed' THEN 1 END) AS held,
COUNT(CASE WHEN e.status='cancelled' THEN 1 END) AS cancelled,
COALESCE(SUM(CASE WHEN e.status='confirmed' THEN e.seconds END),0) AS seconds,
COALESCE(SUM(CASE WHEN e.status='confirmed' THEN e.present END),0) AS present,
COALESCE(SUM(CASE WHEN e.status='confirmed' THEN e.absent END),0) AS absent,
COALESCE(SUM(CASE WHEN e.status='confirmed' THEN e.excused END),0) AS excused
SQL;
        $volume = $this->query("$rows, windows AS (
            SELECT 'current' AS frame, ? AS lo, ? AS hi UNION ALL SELECT 'previous', ?, ?
            ) SELECT b.frame,$columns, (SELECT COUNT(DISTINCT m.entity_id) FROM moves m JOIN per_lesson x ON x.id=m.entity_id
                WHERE m.occurred_at>=b.lo AND m.occurred_at<b.hi) AS moved
            FROM windows b LEFT JOIN per_lesson e ON e.starts_at>=b.lo AND e.starts_at<b.hi GROUP BY b.frame,b.lo,b.hi",
            [...$args,$from,$through,$previous,$from]);
        $series = $this->query("$rows, buckets AS ($buckets)
            SELECT b.label,$columns FROM buckets b LEFT JOIN per_lesson e ON e.starts_at>=b.lo AND e.starts_at<b.hi
            GROUP BY b.label,b.lo ORDER BY b.lo",[...$args,...$bucketArgs]);
        $people = $this->query("$rows SELECT a.prep,COUNT(DISTINCT e.id) AS held,
            COUNT(CASE WHEN a.attendance='present' THEN 1 END) AS present,COUNT(CASE WHEN a.attendance='absent' THEN 1 END) AS absent
            FROM participants a JOIN per_lesson e ON e.id=a.id WHERE e.status='confirmed' AND e.starts_at>=? AND e.starts_at<?
            GROUP BY a.prep",[...$args,$from,$through]);
        return compact('series') + ['individual'=>array_column($people,null,'prep')] + array_column($volume,null,'frame');
    }

    public function homework(): array
    {
        $group = $this->scope->filters['group'];
        $source = !$group ? "JSON_OBJECT('preparation_id',p.id)" : "JSON_OBJECT('preparation_id',p.id,'group_id',$group)";
        $teacher = $this->scope->teacher;
        [$from,$until,$previous] = $this->window;
        [$buckets,$bucketArgs] = $this->buckets;
        $rows = <<<SQL
, recipients AS (
    SELECT r.id,r.student_id,r.status,a.status AS task_status,a.due_at,COALESCE(a.published_at,a.created_at) AS assigned_at
    FROM homework_recipients r JOIN homework_assignments a ON a.id=r.assignment_id
    WHERE a.teacher_id=$teacher AND a.status<>'draft' AND EXISTS (
        SELECT 1 FROM owned p WHERE p.student_id=r.student_id AND JSON_CONTAINS(r.sources,$source))
)
SQL;
        $stats = $this->query("$rows, windows AS (
            SELECT 'current' AS frame, ? AS lo, ? AS hi UNION ALL SELECT 'previous', ?, ?
        ), attempts AS (
            SELECT w.frame,v.recipient_id,
                COUNT(CASE WHEN v.submitted_at>=w.lo AND v.submitted_at<w.hi THEN 1 END) AS submitted,
                COUNT(CASE WHEN v.reviewed_at>=w.lo AND v.reviewed_at<w.hi THEN 1 END) AS reviewed,
                COUNT(CASE WHEN v.reviewed_at>=w.lo AND v.reviewed_at<w.hi AND v.decision='accepted' THEN 1 END) AS accepted,
                COUNT(CASE WHEN v.reviewed_at>=w.lo AND v.reviewed_at<w.hi AND v.decision='returned' THEN 1 END) AS returned,
                SUM(CASE WHEN v.reviewed_at>=w.lo AND v.reviewed_at<w.hi AND v.submitted_at<=v.reviewed_at
                    THEN TIMESTAMPDIFF(SECOND,v.submitted_at,v.reviewed_at) END) AS seconds,
                COUNT(CASE WHEN v.reviewed_at>=w.lo AND v.reviewed_at<w.hi AND v.submitted_at<=v.reviewed_at THEN 1 END) AS measured
            FROM windows w JOIN homework_attempts v ON (v.submitted_at>=w.lo AND v.submitted_at<w.hi)
              OR (v.reviewed_at>=w.lo AND v.reviewed_at<w.hi)
            JOIN recipients r ON r.id=v.recipient_id GROUP BY w.frame,v.recipient_id
        )
        SELECT w.frame,COUNT(CASE WHEN r.assigned_at>=w.lo AND r.assigned_at<w.hi THEN 1 END) AS assigned,
            COUNT(CASE WHEN x.submitted>0 THEN 1 END) AS submitted,COALESCE(SUM(x.submitted),0) AS attempts,
            COUNT(CASE WHEN x.reviewed>0 THEN 1 END) AS reviewed,
            COUNT(CASE WHEN x.accepted>0 THEN 1 END) AS accepted,COUNT(CASE WHEN x.returned>0 THEN 1 END) AS returned,
            SUM(x.seconds)/NULLIF(SUM(x.measured),0) AS review_seconds
        FROM windows w LEFT JOIN recipients r ON 1=1 LEFT JOIN attempts x ON x.frame=w.frame AND x.recipient_id=r.id
        GROUP BY w.frame",[$from,$until,$previous,$from]);
        $stock = $this->query("$rows SELECT COUNT(CASE WHEN status='submitted' THEN 1 END) AS waiting,
            COUNT(CASE WHEN due_at<? AND status IN ('assigned','in_progress','returned') THEN 1 END) AS late
            FROM recipients WHERE task_status='published'",[$this->now])[0];
        $series = $this->query("$rows, buckets AS ($buckets), attempts AS (
            SELECT v.id,v.recipient_id,v.submitted_at,v.reviewed_at,v.decision FROM homework_attempts v JOIN recipients r ON r.id=v.recipient_id
        ) SELECT b.label,COUNT(DISTINCT CASE WHEN v.submitted_at>=b.lo AND v.submitted_at<b.hi THEN v.recipient_id END) AS submitted,
          COUNT(DISTINCT CASE WHEN v.decision='accepted' AND v.reviewed_at>=b.lo AND v.reviewed_at<b.hi THEN v.recipient_id END) AS accepted
        FROM buckets b LEFT JOIN attempts v ON (v.submitted_at>=b.lo AND v.submitted_at<b.hi)
            OR (v.reviewed_at>=b.lo AND v.reviewed_at<b.hi)
        GROUP BY b.label,b.lo ORDER BY b.lo",$bucketArgs);
        $learners = $this->query("$rows SELECT r.student_id,
            COUNT(DISTINCT CASE WHEN v.submitted_at>=? AND v.submitted_at<? THEN r.id END) AS submitted,
            COUNT(DISTINCT CASE WHEN v.decision='accepted' AND v.reviewed_at>=? AND v.reviewed_at<? THEN r.id END) AS accepted
            FROM recipients r LEFT JOIN homework_attempts v ON v.recipient_id=r.id GROUP BY r.student_id",[$from,$until,$from,$until]);
        return compact('stock','series') + ['learners'=>array_column($learners,null,'student_id')] + array_column($stats,null,'frame');
    }

    public function progress(): array
    {
        return (new ProgressRead($this->scope->db))->report($this->scope->teacher,$this->scope->filters,$this->window,$this->buckets);
    }

    public function learning(): array
    {
        $group = $this->scope->filters['group'];
        $filter = $group ? "AND g.group_id=$group" : '';
        $actor = $this->scope->teacher;
        $sql = <<<SQL
, plans AS (
    SELECT a.* FROM learning_assignments a JOIN owned p ON p.id=a.preparation_id
    JOIN learning_programs lp ON lp.id=a.program_id LEFT JOIN learning_groups g ON g.id=a.group_assignment_id
    WHERE lp.teacher_id=$actor $filter
), topics AS (
    SELECT a.id AS assignment_id,n.node_key,COALESCE(s.status,'pending') AS status,s.due_date,s.completed_at
    FROM plans a JOIN learning_nodes n ON n.version_id=a.version_id
    JOIN learning_nodes parent ON parent.version_id=n.version_id AND parent.node_key=n.parent_key
    LEFT JOIN learning_nodes grand ON grand.version_id=parent.version_id AND grand.node_key=parent.parent_key
    LEFT JOIN learning_states s ON s.assignment_id=a.id AND s.node_key=n.node_key
    WHERE n.depth>1 AND n.active=1 AND parent.active=1 AND (n.depth=2 OR grand.active=1)
)
SQL;
        [$from,$until,$previous] = $this->window;
        [$buckets,$args] = $this->buckets;
        $today = $this->today;
        $planStats = $this->query("$sql, individual AS (
          SELECT a.id,a.preparation_id,a.target_date,COUNT(t.node_key) AS total,
            COUNT(CASE WHEN t.status='done' THEN 1 END) AS done,
            COUNT(CASE WHEN t.status='skipped' THEN 1 END) AS skipped,
            COUNT(CASE WHEN t.status='in_progress' THEN 1 END) AS working,
            COUNT(CASE WHEN t.status IN ('pending','in_progress') AND t.due_date<? THEN 1 END) AS overdue
          FROM plans a LEFT JOIN topics t ON t.assignment_id=a.id GROUP BY a.id,a.preparation_id,a.target_date
        ) SELECT COUNT(*) AS plans,COUNT(CASE WHEN total>0 AND total=done THEN 1 END) AS completed,
            COUNT(CASE WHEN total>done AND target_date<? THEN 1 END) AS behind,
            COALESCE(SUM(total),0) AS total,COALESCE(SUM(done),0) AS done,COALESCE(SUM(skipped),0) AS skipped,
            COALESCE(SUM(working),0) AS working,COALESCE(SUM(overdue),0) AS overdue
          FROM individual",[$today,$today])[0];
        $history = <<<SQL
, completions AS (
    SELECT h.occurred_at FROM learning_history h JOIN plans p ON p.id=h.assignment_id
    WHERE h.action='progress' AND h.occurred_at>=? AND h.occurred_at<?
      AND JSON_UNQUOTE(JSON_EXTRACT(h.after_state,'$.topic'))='true'
      AND JSON_UNQUOTE(JSON_EXTRACT(h.after_state,'$.status'))='done'
      AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(h.before_state,'$.status')),'pending')<>'done'
)
SQL;
        $series = $this->query("$sql $history, buckets AS ($buckets)
            SELECT b.label,COUNT(h.occurred_at) AS completed FROM buckets b LEFT JOIN completions h
            ON h.occurred_at>=b.lo AND h.occurred_at<b.hi GROUP BY b.label,b.lo ORDER BY b.lo",[$previous,$until,...$args]);
        $changes = $this->query("$sql $history SELECT COUNT(CASE WHEN occurred_at>=? THEN 1 END) AS current_count,
            COUNT(CASE WHEN occurred_at<? THEN 1 END) AS previous_count FROM completions",[$previous,$until,$from,$from])[0];
        $plans = $this->query("$sql
            SELECT a.id,a.preparation_id,a.target_date,s.full_name,v.title,
             COUNT(t.node_key) AS total,COUNT(CASE WHEN t.status='done' THEN 1 END) AS done,
             COUNT(CASE WHEN t.status IN ('pending','in_progress') AND t.due_date<? THEN 1 END) AS overdue
            FROM plans a JOIN students s ON s.id=a.student_id JOIN learning_versions v ON v.id=a.version_id
            LEFT JOIN topics t ON t.assignment_id=a.id
            GROUP BY a.id,a.preparation_id,a.target_date,s.full_name,v.title ORDER BY s.full_name,a.id LIMIT 100",[$today]);
        return compact('planStats','series','changes','plans');
    }

    public function feedback(): array
    {
        [$from,$until] = $this->window;
        $group = $this->scope->filters['group'];
        $filter = !$group ? '' : "AND t.group_id=$group";
        $teacher = $this->scope->teacher;
        return $this->query("SELECT t.id,t.category,t.origin,t.waiting_for,t.processed_at,t.updated_at
            FROM feedback_threads t JOIN owned p ON p.id=t.preparation_id
            WHERE t.teacher_id=$teacher $filter AND t.updated_at>=? AND t.updated_at<?
            ORDER BY t.updated_at DESC,t.id DESC LIMIT 50",[$from,$until]);
    }
}

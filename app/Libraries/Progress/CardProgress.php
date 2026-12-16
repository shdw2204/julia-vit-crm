<?php

declare(strict_types=1);

namespace App\Libraries\Progress;

use App\Libraries\Ownership;
use App\Libraries\Calendar\Schedule;
use CodeIgniter\Database\BaseConnection;
use DateTimeZone;

/** Read-only charts; never combine different scoring scales or fill missing scores with zero. */
final class CardProgress
{
    public function __construct(private BaseConnection $db, private int $teacher, private DateTimeZone $zone)
    {
    }

    public function series(?int $preparation, ?int $group, ?string $start = null, ?string $end = null): array
    {
        if (($preparation === null) === ($group === null)) return [];
        $query = $this->db->table('progress_results r')
            ->select('r.id,r.student_id,r.preparation_id,r.title,r.scale,r.score,r.max_score,r.assessed_at')
            ->join('preparations p','p.id=r.preparation_id AND p.student_id=r.student_id')
            ->where('r.teacher_id',$this->teacher)
            ->where(Ownership::preparation('p',$this->teacher),null,false);
        if ($preparation !== null) {
            $query->where('r.preparation_id',$preparation);
        } else {
            // Frozen result attribution (not a student's current group after transfer).
            $query->join('student_groups g','g.id=r.group_id')
                ->where('r.group_id',$group)->where(Ownership::group('g',$this->teacher),null,false)
                ->where('p.subject_id=g.subject_id',null,false)
                ->where('p.direction_id=g.direction_id',null,false)
                ->where('p.exam_year=g.exam_year',null,false);
        }
        if ($start !== null) $query->where('r.assessed_at >=',$start);
        if ($end !== null) $query->where('r.assessed_at <',$end);
        // Limit by complete local calendar days. Never silently aggregate a truncated day.
        $rows = $query->orderBy('r.assessed_at','DESC')->orderBy('r.id','DESC')->get(5001)->getResultArray();
        $truncated = count($rows) > 5000;
        if ($truncated) {
            $cut = Schedule::fromUtc($rows[5000]['assessed_at'],$this->zone)->format('Y-m-d');
            $rows = array_filter($rows,fn($row)=>Schedule::fromUtc($row['assessed_at'],$this->zone)->format('Y-m-d') > $cut);
        }
        $series = [];
        foreach (array_reverse($rows) as $row) {
            if (!isset(ProgressScore::SCALES[$row['scale']]) || (float)$row['max_score'] <= 0) continue;
            $key = $row['scale'] . ':' . $row['max_score'];
            $date = Schedule::fromUtc($row['assessed_at'],$this->zone)->format('Y-m-d');
            $series[$key]['scale'] = ProgressScore::SCALES[$row['scale']];
            $series[$key]['maximum'] = (float)$row['max_score'];
            if ($group === null) {
                $series[$key]['points'][] = ['date'=>$date,'value'=>(float)$row['score'],'title'=>$row['title'],'id'=>(int)$row['id']];
            } else {
                // Each pupil contributes equally per day, independently of number of results.
                $series[$key]['daily'][$date][(int)$row['student_id']][] = (float)$row['score'];
            }
        }
        if ($preparation !== null) {
            $goals=ProgressGoals::latest((new ProgressGoals($this->db))->history($preparation,$this->teacher,true));
            foreach ($goals as $key=>$kinds) {
                $approved=$kinds['approval']??null;
                if (!$approved || ($approved['minimum_score']===null && $approved['desired_score']===null)) continue;
                $series[$key] ??= ['scale'=>ProgressScore::SCALES[$approved['scale']],'maximum'=>(float)$approved['max_score'],'points'=>[]];
                $series[$key]['goals']=[
                    'minimum'=>$approved['minimum_score']===null?null:(float)$approved['minimum_score'],
                    'desired'=>$approved['desired_score']===null?null:(float)$approved['desired_score'],
                ];
            }
        }
        foreach ($series as &$line) {
            if ($group !== null) {
                foreach ($line['daily'] as $date=>$pupils) {
                    $means = array_map(fn($scores)=>array_sum($scores)/count($scores),$pupils);
                    $line['points'][] = ['date'=>$date,'value'=>array_sum($means)/count($means),'title'=>'Участников с результатами: '.count($means)];
                }
                unset($line['daily']);
            }
        }
        unset($line);
        return ['series'=>array_values($series),'limited'=>$truncated];
    }
}

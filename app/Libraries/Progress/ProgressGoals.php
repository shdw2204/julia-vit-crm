<?php

declare(strict_types=1);

namespace App\Libraries\Progress;

use App\Libraries\Ownership;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;

/** One append-only source for both pupil proposals and teacher-approved goals. */
final class ProgressGoals
{
    public function __construct(private BaseConnection $db) {}

    private function scope(int $actor, bool $teacher): string
    {
        return $teacher ? Ownership::preparation('p',$actor)
            : "s.user_id=$actor AND s.created_by=p.created_by";
    }

    public function history(int $preparation,int $actor,bool $teacher): array
    {
        return $this->db->table('progress_goal_history h')->select('h.*')
            ->join('preparations p','p.id=h.preparation_id')->join('students s','s.id=p.student_id')
            ->where('p.id',$preparation)->where($this->scope($actor,$teacher),null,false)
            ->orderBy('h.id','DESC')->get()->getResultArray();
    }

    /** Latest approved state per exact scale; do not load the complete history for charts. */
    public function approved(int $preparation,int $teacher): array
    {
        $scope=Ownership::preparation('p',$teacher);
        return $this->db->query("SELECT h.* FROM progress_goal_history h JOIN preparations p ON p.id=h.preparation_id
            WHERE h.preparation_id=? AND ($scope) AND h.kind='approval' AND NOT EXISTS (
                SELECT 1 FROM progress_goal_history newer WHERE newer.preparation_id=h.preparation_id
                AND newer.kind='approval' AND newer.scale=h.scale AND newer.max_score=h.max_score AND newer.id>h.id)
            ORDER BY h.id",[$preparation])->getResultArray();
    }

    public static function latest(array $history): array
    {
        $scales=[];
        foreach ($history as $row) {
            $key=$row['scale'].':'.$row['max_score'];
            $scales[$key][$row['kind']] ??= $row;
        }
        return $scales;
    }

    public function save(int $preparation,int $actor,bool $teacher,array $input): void
    {
        $scale=$input['scale']??null;
        $maximum=$input['max_score']??null;
        $minimum=$input['minimum_score']??'';
        $desired=$input['desired_score']??'';
        if (!is_string($minimum)||!is_string($desired)) throw new DomainException('Укажите числовые цели.');
        $minimum=trim($minimum);$desired=trim($desired);
        if (!$teacher && $minimum==='' && $desired==='') throw new DomainException('Укажите хотя бы одну цель.');
        $canonical=ProgressScore::parse($scale,$minimum!==''?$minimum:($desired!==''?$desired:(in_array($scale,['five','ten'],true)?'1':'0')),$maximum);
        $min=$minimum===''?null:ProgressScore::parse($scale,$minimum,$maximum)['score'];
        $want=$desired===''?null:ProgressScore::parse($scale,$desired,$maximum)['score'];
        if ($min!==null && $want!==null && (float)$min>(float)$want) throw new DomainException('Минимальная цель не может превышать желаемую.');
        $kind=$teacher?'approval':'proposal';
        if (!$this->db->transBegin()) throw new DomainException('Не удалось начать сохранение.');
        try {
            // Lock preparation before reading the newest proposal/approval for this scale.
            $scope=$this->scope($actor,$teacher);
            $row=$this->db->query("SELECT p.id,p.status FROM preparations p JOIN students s ON s.id=p.student_id WHERE p.id=? AND ($scope) FOR UPDATE",[$preparation])->getRowArray();
            if (!$row) throw PageNotFoundException::forPageNotFound();
            if ($row['status']!=='active') throw new DomainException('Цели можно изменять только в активной подготовке.');
            $last=$this->db->table('progress_goal_history')->where(['preparation_id'=>$preparation,'scale'=>$scale,'max_score'=>$canonical['max_score']])
                ->orderBy('id','DESC')->get(1)->getRowArray();
            if (!$last || $last['kind']!==$kind || $last['minimum_score']!==$min || $last['desired_score']!==$want) {
                $this->db->table('progress_goal_history')->insert([
                    'preparation_id'=>$preparation,'actor_id'=>$actor,'kind'=>$kind,'scale'=>$scale,'max_score'=>$canonical['max_score'],
                    'minimum_score'=>$min,'desired_score'=>$want,'occurred_at'=>gmdate('Y-m-d H:i:s'),
                ]);
            }
            if (!$this->db->transStatus() || !$this->db->transCommit()) throw new DomainException('Цели не сохранены.');
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }
}

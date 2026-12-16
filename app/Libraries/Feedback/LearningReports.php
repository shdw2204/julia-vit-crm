<?php

declare(strict_types=1);

namespace App\Libraries\Feedback;

use App\Libraries\Calendar\Schedule;
use App\Libraries\Finance\FinanceOwnership;
use App\Libraries\Finance\FinanceRead;
use App\Libraries\Finance\FinanceStore;
use App\Libraries\Ownership;
use App\Libraries\Progress\CardProgress;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

final class LearningReports
{
    public const OPTIONS = [
        'tone'=>['calm'=>'Спокойный','warm'=>'Тёплый','strict'=>'Строгий'],
        'level'=>[''=>'Не указан','initial'=>'Начальный','medium'=>'Средний','high'=>'Высокий'],
        'dynamic'=>[''=>'Не указана','positive'=>'Положительная','stable'=>'Стабильная','negative'=>'Отрицательная'],
        'homework'=>[''=>'Не указано','regular'=>'Выполняет регулярно','irregular'=>'Выполняет нерегулярно','none'=>'Не выполняет'],
    ];
    public const NOTES = [
        'strengths'=>'Сильные стороны','successes'=>'Что получается','difficulties'=>'Что пока не получается',
        'growth'=>'Точки роста','recommendations'=>'Рекомендации','comment'=>'Комментарий преподавателя',
    ];
    public const SECTIONS = ['lessons'=>'Учебный план и занятия','results'=>'Результаты ученика','finance'=>'Оплаты и баланс'];

    public function __construct(private BaseConnection $db, private int $teacher, private DateTimeZone $zone)
    {
    }

    public function listing(int $student, int $prep, string $sort, int $page): array
    {
        $query = $this->db->table('learning_reports r')->select('r.id,r.title,r.preparation_id,r.period_from,r.period_through,r.created_at,r.updated_at,s.full_name,sub.name AS subject,d.name AS direction')
            ->join('preparations p','p.id=r.preparation_id')->join('students s','s.id=p.student_id')
            ->join('subjects sub','sub.id=p.subject_id')->join('directions d','d.id=p.direction_id')
            ->where('r.teacher_id',$this->teacher)->where('r.deleted_at',null)
            ->where(Ownership::preparation('p',$this->teacher),null,false);
        if ($student) $query->where('s.id',$student);
        if ($prep) $query->where('p.id',$prep);
        if ($sort==='name') $query->orderBy('s.full_name');
        $order = $sort==='oldest' ? 'ASC' : 'DESC';
        return $query->orderBy('r.created_at',$order)->orderBy('r.id',$order)->get(31,30*($page-1))->getResultArray();
    }

    public function get(int $id): array
    {
        $row = $this->db->table('learning_reports r')->select('r.*')
            ->join('preparations p','p.id=r.preparation_id')->where('r.id',$id)
            ->where('r.teacher_id',$this->teacher)->where('r.deleted_at',null)
            ->where(Ownership::preparation('p',$this->teacher),null,false)->get()->getRowArray();
        if (!$row) throw PageNotFoundException::forPageNotFound();
        return $row;
    }

    public function preparations(): array
    {
        return $this->db->table('preparations p')->select('p.id,p.student_id,p.created_at,p.exam_year,s.full_name,s.school_grade,sub.name AS subject,d.name AS direction')
            ->join('students s','s.id=p.student_id')->join('subjects sub','sub.id=p.subject_id')->join('directions d','d.id=p.direction_id')
            ->where(Ownership::preparation('p',$this->teacher),null,false)->orderBy('s.full_name')->orderBy('p.id')->get()->getResultArray();
    }

    private function text(mixed $value, int $limit): string
    {
        if (!is_string($value) || !mb_check_encoding($value,'UTF-8') || mb_strlen($value)>$limit) {
            throw new DomainException('Проверьте длину и формат текста.');
        }
        return trim($value);
    }

    public function save(?int $id, array $input): int
    {
        $prepId = filter_var($input['preparation_id'] ?? null,FILTER_VALIDATE_INT);
        $prep = array_column($this->preparations(),null,'id')[$prepId] ?? null;
        if (!$prep) throw new DomainException('Выберите доступную подготовку.');
        $title = $this->text($input['title'] ?? '',180);
        if ($title==='') throw new DomainException('Введите название отчёта.');
        foreach (['from','through'] as $name) {
            if (!is_string($input[$name] ?? null)) throw new DomainException('Укажите период.');
        }
        $from = Schedule::date($input['from'],$this->zone);
        $through = Schedule::date($input['through'],$this->zone);
        if ($through < $from || (int)$through->format('Y')>9998) throw new DomainException('Проверьте период.');
        $settings = [];
        foreach (self::OPTIONS as $key=>$options) {
            $value = $input[$key] ?? '';
            if (!is_string($value) || !array_key_exists($value,$options)) throw new DomainException('Выберите допустимое значение.');
            $settings[$key] = $value;
        }
        foreach (self::NOTES as $key=>$label) $settings[$key] = $this->text($input[$key] ?? '',3000);
        $selected = $input['sections'] ?? [];
        if (!is_array($selected) || array_filter($selected,fn($value)=>!is_string($value) || !isset(self::SECTIONS[$value]))) {
            throw new DomainException('Проверьте разделы отчёта.');
        }
        $settings['sections'] = array_values(array_unique($selected));
        $key = $input['request_key'] ?? '';
        if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D',$key)) throw new DomainException('Обновите форму отчёта.');
        $now = gmdate('Y-m-d H:i:s');
        if (!$this->db->transBegin()) throw new DomainException('Не удалось начать сохранение.');
        try {
            // Serialize report mutations per teacher, including simultaneous retries.
            $this->db->query('SELECT id FROM users WHERE id=? FOR UPDATE',[$this->teacher]);
            $prep = array_column($this->preparations(),null,'id')[$prepId] ?? null;
            if (!$prep) throw new DomainException('Выберите доступную подготовку.');
            // Idempotency for retry of a successful creation.
            if ($id === null) {
                $existing = $this->db->table('learning_reports')->where(['teacher_id'=>$this->teacher,'request_key'=>$key])->get()->getRowArray();
                if ($existing) {
                    if ($existing['deleted_at'] || (int)$existing['preparation_id']!==$prepId ||
                        $existing['title']!==$title || $existing['period_from']!==$from->format('Y-m-d') ||
                        $existing['period_through']!==$through->format('Y-m-d') ||
                        json_decode($existing['settings'],true,512,JSON_THROW_ON_ERROR)!=$settings) {
                        throw new DomainException('Устаревшая форма.');
                    }
                    if (!$this->db->transCommit()) throw new DomainException('Отчёт не сохранён.');
                    return (int)$existing['id'];
                }
            } else {
                $old = $this->get($id);
                if ((int)$old['preparation_id']!==$prepId || filter_var($input['revision'] ?? null,FILTER_VALIDATE_INT)!==(int)$old['revision']) throw new DomainException('Отчёт изменился. Откройте настройки заново.');
            }
            $snapshot = $this->snapshot($prep,$from,$through,$settings);
            $row = ['preparation_id'=>$prepId,'title'=>$title,'period_from'=>$from->format('Y-m-d'),'period_through'=>$through->format('Y-m-d'),
                'settings'=>json_encode($settings,JSON_THROW_ON_ERROR),'snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),'updated_at'=>$now];
            if ($id===null) {
                $this->db->table('learning_reports')->insert($row+['teacher_id'=>$this->teacher,'request_key'=>$key,'created_at'=>$now]);
                $id=(int)$this->db->insertID();
            } else {
                $this->db->table('learning_reports')->where(['id'=>$id,'teacher_id'=>$this->teacher,'revision'=>$old['revision'],'deleted_at'=>null])
                    ->update($row+['revision'=>(int)$old['revision']+1]);
                if ($this->db->affectedRows()!==1) throw new DomainException('Отчёт изменился.');
            }
            if (!$this->db->transStatus() || !$this->db->transCommit()) throw new DomainException('Отчёт не сохранён.');
            return $id;
        } catch (\Throwable $failure) {
            $this->db->transRollback();
            throw $failure;
        }
    }

    private function snapshot(array $prep, DateTimeImmutable $from, DateTimeImmutable $through, array $settings): array
    {
        $pid = (int)$prep['id'];
        $start = Schedule::utc($from);
        $end = Schedule::utc($through->modify('+1 day'));
        $snapshot = ['person'=>array_intersect_key($prep,array_flip(['full_name','school_grade','subject','direction','exam_year'])),
            'zone'=>$this->zone->getName(),'captured_at'=>gmdate('Y-m-d H:i:s')];
        if (in_array('lessons',$settings['sections'],true)) {
            $scope=Ownership::lesson('e',$this->teacher);
            $rows=$this->db->query("SELECT e.id,e.starts_at,e.status,e.group_id,e.title,c.attendance,
                n.title AS topic,parent.title AS section,note.topic AS actual_topic
                FROM calendar_entries e LEFT JOIN calendar_participants c ON c.entry_id=e.id AND c.preparation_id=?
                LEFT JOIN teaching_notes note ON note.reference_key=CONCAT('lesson:',e.id) AND note.preparation_id=?
                LEFT JOIN learning_plan_lessons r ON r.entry_id=e.id AND r.assignment_id IN
                    (SELECT a.id FROM learning_assignments a JOIN learning_programs pr ON pr.id=a.program_id
                     WHERE a.preparation_id=? AND pr.teacher_id=?)
                LEFT JOIN learning_assignments a ON a.id=r.assignment_id
                LEFT JOIN learning_nodes n ON n.version_id=a.version_id AND n.node_key=r.node_key
                LEFT JOIN learning_nodes parent ON parent.version_id=n.version_id AND parent.node_key=n.parent_key
                WHERE ($scope) AND e.type='lesson' AND e.status<>'superseded'
                AND e.starts_at>=? AND e.starts_at<? AND
                (e.preparation_id=? OR c.id IS NOT NULL OR r.assignment_id IS NOT NULL OR
                 (e.status IN ('scheduled','cancelled','conflict') AND EXISTS
                  (SELECT 1 FROM group_memberships m WHERE m.group_id=e.group_id AND m.preparation_id=?
                   AND m.joined_at<=e.starts_at AND (m.left_at IS NULL OR m.left_at>e.starts_at))))
                ORDER BY e.starts_at,e.id",[$pid,$pid,$pid,$this->teacher,$start,$end,$pid,$pid])->getResultArray();
            $events = [];
            foreach ($rows as $item) {
                if (!isset($events[$item['id']])) {
                    $events[$item['id']] = ['date'=>Schedule::fromUtc($item['starts_at'],$this->zone)->format('d.m.Y H:i'),
                        'status'=>$item['status'],'type'=>$item['group_id']?'Групповое':'Индивидуальное','attendance'=>$item['attendance'],
                        'section'=>[],'topic'=>[]];
                }
                $event=&$events[$item['id']];
                if ($item['section']) $event['section'][]=$item['section'];
                if ($item['actual_topic'] ?: $item['topic']) $event['topic'][]=$item['actual_topic'] ?: $item['topic'];
                unset($event);
            }
            foreach ($events as &$event) { $event['section']=array_values(array_unique($event['section'])); $event['topic']=array_values(array_unique($event['topic'])); }
            unset($event);
            $snapshot['lessons']=array_values($events);
            $snapshot['plans']=$this->db->query("SELECT v.title,COUNT(r.row_id) AS total,COALESCE(SUM(e.status='confirmed'),0) AS done
                FROM learning_assignments a JOIN learning_programs pr ON pr.id=a.program_id JOIN learning_versions v ON v.id=a.version_id
                LEFT JOIN learning_plan_lessons r ON r.assignment_id=a.id
                LEFT JOIN calendar_entries e ON e.id=r.entry_id AND ($scope)
                WHERE a.preparation_id=? AND pr.teacher_id=? AND pr.archived_at IS NULL
                GROUP BY a.id,v.title ORDER BY a.id",[$pid,$this->teacher])->getResultArray();
        }
        if (in_array('results',$settings['sections'],true)) {
            $snapshot['chart']=(new CardProgress($this->db,$this->teacher,$this->zone))->series($pid,null,$start,$end);
            $progress = new \App\Libraries\Progress\ProgressRead($this->db);
            $journal=$progress->journal($this->teacher,true,[
                'student'=>(int)$prep['student_id'],'preparation'=>$pid,'group'=>0,'lesson'=>0,'search'=>'','sort'=>'newest','page'=>1,
            ],['start'=>$start,'end'=>$end,'previous'=>$start]);
            $snapshot['homework']=array_intersect_key($journal['trends']['current'],array_flip(['handed_in','accepted']));
        }
        if (in_array('finance',$settings['sections'],true)) {
            $store=FinanceStore::connect($this->db);
            $reader=new FinanceRead($store,$this->teacher);
            $snapshot['finance']=$reader->preparationBalances([$pid])[$pid] ?? ['cents'=>0,'lessons'=>0,'retained_cents'=>0];
            $ledger=FinanceOwnership::ledger('l',$this->teacher);
            $net=FinanceRead::netSql('allocation');
            $snapshot['finance']['zone']=$store->zone->getName();
            $snapshot['finance']['allocated']=$this->db->query("SELECT $net AS value FROM finance_ledger l
                WHERE ($ledger) AND l.preparation_id=? AND l.effective_on BETWEEN ? AND ?",
                [$pid,$from->format('Y-m-d'),$through->format('Y-m-d')])->getRowArray()['value'];
        }
        return $snapshot;
    }

    public function duplicate(int $id, string $key): int
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$key)) throw new DomainException('Обновите страницу.');
        if (!$this->db->transBegin()) throw new DomainException('Не удалось начать сохранение.');
        try {
            $this->db->query('SELECT id FROM users WHERE id=? FOR UPDATE',[$this->teacher]);
            $old=$this->get($id);
            $title=mb_substr('Копия: '.$old['title'],0,180);
            $existing=$this->db->table('learning_reports')->where(['teacher_id'=>$this->teacher,'request_key'=>$key])->get()->getRowArray();
            if ($existing) {
                if ($existing['deleted_at'] || $existing['preparation_id']!==$old['preparation_id'] ||
                    $existing['title']!==$title || $existing['period_from']!==$old['period_from'] ||
                    $existing['period_through']!==$old['period_through'] || $existing['settings']!==$old['settings'] ||
                    $existing['snapshot']!==$old['snapshot']) throw new DomainException('Устаревшая форма.');
                $copy=(int)$existing['id'];
            } else {
                $this->db->table('learning_reports')->insert([
                    'teacher_id'=>$this->teacher,'preparation_id'=>$old['preparation_id'],'request_key'=>$key,
                    'title'=>$title,'period_from'=>$old['period_from'],'period_through'=>$old['period_through'],
                    'settings'=>$old['settings'],'snapshot'=>$old['snapshot'],'created_at'=>gmdate('Y-m-d H:i:s'),'updated_at'=>gmdate('Y-m-d H:i:s'),
                ]);
                $copy=(int)$this->db->insertID();
            }
            if (!$this->db->transStatus() || !$this->db->transCommit()) throw new DomainException('Отчёт не сохранён.');
            return $copy;
        } catch (\Throwable $failure) {
            $this->db->transRollback();
            throw $failure;
        }
    }

    public function delete(int $id): void
    {
        $this->get($id);
        $this->db->table('learning_reports')->where(['id'=>$id,'teacher_id'=>$this->teacher,'deleted_at'=>null])->update(['deleted_at'=>gmdate('Y-m-d H:i:s')]);
    }
}


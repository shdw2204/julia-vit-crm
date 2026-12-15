<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Libraries\Calendar\CalendarService;
use App\Libraries\Calendar\Schedule;
use App\Libraries\Learning\{LearningAssignments,LearningPlanLessons,LearningStore};
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

final class Teaching
{
    private CalendarService $calendar;
    private DateTimeZone $zone;
    private DateTimeImmutable $now;

    public function __construct(private BaseConnection $db, private int $teacher)
    {
        $this->zone = UserTimeZone::forUser($db,$teacher);
        $this->now = new DateTimeImmutable('now',$this->zone);
        $this->calendar = new CalendarService($db,$this->zone,$this->now,$teacher);
    }

    public static function cents(mixed $value): ?int
    {
        if ($value === null || $value === '') return null;
        if (!is_string($value) || !preg_match('/^(\d{1,8})(?:[.,](\d{1,2}))?$/D',trim($value),$m)) {
            throw new DomainException('Укажите стоимость в рублях с точностью до копейки.');
        }
        return (int)$m[1]*100 + (int)str_pad($m[2] ?? '',2,'0');
    }

    public static function rubles(?int $cents): string
    {
        return $cents === null ? '' : intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT);
    }

    private function save(string $table, array $key, array $data, int $revision): void
    {
        $data['revision'] = $revision + 1;
        if ($revision === 0) {
            $this->db->table($table)->insert($key+$data);
        } else {
            $this->db->table($table)->where($key+['revision'=>$revision])->update($data);
            if ($this->db->affectedRows() !== 1) throw new DomainException('Данные уже изменены. Обновите страницу.');
        }
        $this->db->table('teaching_changes')->insert(['teacher_id'=>$this->teacher,
            'scope_key'=>$table.':'.implode(':',$key),'recorded_at'=>gmdate('Y-m-d H:i:s'),
            'payload'=>json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
    }

    public function note(int $prep, string $key): array
    {
        return $this->db->table('teaching_notes')->where(['preparation_id'=>$prep,'reference_key'=>$key])
            ->get()->getRowArray() ?? ['topic'=>'','private_note'=>'','unit_cents'=>null,'revision'=>0];
    }

    // Call only after checking the calendar roster or assignment and acquiring the write lock.
    public function annotate(int $prep, string $key, array $values, int $revision): void
    {
        $old = $this->note($prep,$key);
        if ((int)$old['revision'] !== $revision) throw new DomainException('Запись изменена. Скопируйте текст и обновите страницу.');
        $data = ['topic'=>LearningStore::text($values['topic'] ?? $old['topic'],150),
            'private_note'=>LearningStore::text($values['private_note'] ?? $old['private_note'],500),
            'unit_cents'=>$values['unit_cents'] ?? $old['unit_cents']];
        if ($revision && $data == array_diff_key($old,array_flip(['revision','reference_key','preparation_id']))) return;
        $this->save('teaching_notes',['preparation_id'=>$prep,'reference_key'=>$key],$data,$revision);
    }

    public function settings(int $id): array
    {
        (new Ownership($this->db))->requirePreparation($id,$this->teacher);
        $prep = $this->db->table('preparations')->where('id',$id)->get()->getRowArray();
        $target = 'preparation:'.$id;
        if ($prep['format'] === 'group') {
            $members = $this->db->table('group_memberships')->where(['preparation_id'=>$id,'status'=>'active'])->get()->getResultArray();
            $target = '';
            if (count($members) === 1) {
                $gid = (int)$members[0]['group_id'];
                (new Ownership($this->db))->requireGroup($gid,$this->teacher);
                $target = 'group:'.$gid;
            }
        }
        $terms = $this->db->table('teaching_conditions')->where('preparation_id',$id)->get()->getRowArray() ?? [];
        return ['terms'=>$terms] + $this->weekSettings($target);
    }

    private function weekSettings(string $target): array
    {
        $week = $this->db->table('teaching_weeks')->where(['teacher_id'=>$this->teacher,'target'=>$target])->get()->getRowArray();
        $settings = json_decode($week['settings'] ?? '{}',true,512,JSON_THROW_ON_ERROR);
        return compact('target','settings') + ['weekRevision'=>(int)($week['revision'] ?? 0),
            'timezone'=>$settings['zone'] ?? $this->zone->getName()];
    }

    /** Save only the calendar schedule. Group participants' financial terms are not changed. */
    public function configureCalendarWeek(array $input): string
    {
        return $this->calendar->withScheduleWrite(function () use ($input): string {
            $target = $input['target'] ?? '';
            if (!preg_match('/^(preparation|group):([1-9][0-9]{0,17})$/D',$target,$match)) {
                throw new DomainException('Выберите подготовку или группу.');
            }
            $owner = new Ownership($this->db);
            $owner->teacher($this->teacher);
            $id = (int)$match[2];
            if ($match[1] === 'group') {
                $owner->requireGroup($id,$this->teacher);
                $available = $this->db->table('student_groups')->where('id',$id)
                    ->whereIn('status',['forming','active'])->countAllResults();
            } else {
                $owner->requirePreparation($id,$this->teacher);
                $available = $this->db->table('preparations p')->join('students s','s.id=p.student_id')
                    ->where(['p.id'=>$id,'p.format'=>'individual','p.status'=>'active','s.status'=>'active'])->countAllResults();
            }
            if (!$available) throw new DomainException('Подготовка или группа недоступна для планирования.');
            ['settings'=>$previous,'weekRevision'=>$revision] = $this->weekSettings($target);
            if (LearningStore::number($input['week_revision'] ?? 0,0) !== $revision) {
                throw new DomainException('Расписание уже изменено. Обновите страницу перед повтором.');
            }
            $minutes = LearningStore::number($input['minutes'] ?? 90,1,1440);
            $title = LearningStore::text($input['title'] ?? '',150) ?: 'Занятие';
            $comment = LearningStore::text($input['private_note'] ?? '',500);
            $cost = $match[1] === 'group' ? null : self::cents($input['lesson_price'] ?? '');
            return $this->saveWeek($target,$input,$previous,$revision,$minutes,$title,$comment,$cost);
        });
    }

    public function configure(int $id, array $input): void
    {
        $this->calendar->withScheduleWrite(function () use ($id,$input) {
            ['target'=>$target,'terms'=>$old,'settings'=>$previous,'weekRevision'=>$revision] = $this->settings($id);
            if ((int)($input['terms_revision'] ?? 0) !== (int)($old['revision'] ?? 0)
                || (int)($input['week_revision'] ?? 0) !== $revision
                || (isset($input['schedule_target']) && $target !== $input['schedule_target'])) {
                throw new DomainException('Условия или группа изменились. Обновите страницу.');
            }
            $minutes = LearningStore::number($input['minutes'] ?? 90,1,1440);
            $unit = self::cents($input['unit_price'] ?? '');
            $count = ($input['pack_count'] ?? '') === '' ? null : LearningStore::number($input['pack_count'],1,10000);
            $amount = self::cents($input['pack_price'] ?? '') ?? ($unit !== null && $count ? $unit*$count : null);
            if ($amount !== null && !$count) throw new DomainException('Укажите количество занятий в пакете.');
            if ($amount > 9999999999) throw new DomainException('Проверьте стоимость пакета.');
            $this->save('teaching_conditions',['preparation_id'=>$id],['unit_cents'=>$unit,'package_count'=>$count,
                'package_cents'=>$amount,'minutes'=>$minutes],(int)($old['revision'] ?? 0));
            if (empty($input['apply_week'])) return;
            $this->saveWeek($target,$input,$previous,$revision,$minutes);
        });
    }

    private function saveWeek(string $target, array $input, array $previous, int $revision, int $minutes,
        string $title = 'Занятие', string $comment = '', ?int $cost = null): string
    {
        if ($target === '') throw new DomainException('Сначала включите ученика в группу.');
        if (($input['confirm_week'] ?? '') !== '1') throw new DomainException('Подтвердите расписание после просмотра.');
        $zone = new DateTimeZone($previous['zone'] ?? $this->zone->getName());
        $calendar = new CalendarService($this->db,$zone,$this->now,$this->teacher);
        $from = Schedule::date(LearningStore::text($input['week_from'] ?? '',10,true),$zone);
        $until = Schedule::date(LearningStore::text($input['week_until'] ?? '',10,true),$zone);
        if ($from > $until || $from->diff($until)->days > 730) throw new DomainException('Проверьте период расписания (до двух лет).');
        $days = [];
        for ($n=1;$n<=7;$n++) {
            if (($input["day$n"] ?? '') === '1') $days[$n] = LearningStore::text($input["time$n"] ?? '',5,true);
        }
        $slots = [];
        for ($day=$from;$day<=$until;$day=$day->modify('+1 day')) {
            $time = $days[$day->format('N')] ?? null;
            if (!$time) continue;
            $start = Schedule::localDateTime($day->format('Y-m-d').'T'.$time,$zone);
            if ($start <= $this->now) continue;
            $end = $start->setTimestamp($start->getTimestamp()+60*$minutes);
            $slots[Schedule::utc($start)] = ['starts_at'=>$start->format('Y-m-d\TH:i'),'ends_at'=>$end->format('Y-m-d\TH:i')];
        }
        if (!$slots || count($slots)>200) throw new DomainException('Выберите от 1 до 200 будущих занятий.');
        $managed = $exceptions = [];
        foreach ($previous['entries'] ?? [] as $timestamp=>$item) {
            if ($timestamp <= Schedule::utc($this->now)) continue;
            $e = $calendar->entry((int)$item['id'],$this->teacher);
            if ($e['status'] !== 'scheduled' || $e['starts_at'] !== $timestamp || $e['ends_at'] !== $item['end']) {
                if (isset($slots[$timestamp])) {
                    unset($slots[$timestamp]);
                    $exceptions[$timestamp] = $item;
                }
                continue;
            }
            $managed[$timestamp] = $item;
        }
        // The schedule lock covers the entire replacement. Verify the proposed slots
        // against each other; the calendar checks them against everything outside this batch.
        $lastEnd = '';
        foreach ($slots as $timestamp=>$slot) {
            if ($timestamp < $lastEnd) throw new DomainException('Занятия нового расписания пересекаются.');
            $lastEnd = Schedule::utc(Schedule::localDateTime($slot['ends_at'],$zone));
        }
        $replacing = array_map('intval',array_column($managed,'id'));
        $unused = array_values(array_diff_key($managed,$slots));
        $entries = $created = [];
        $reason = 'Подтверждено новое расписание подготовки';
        foreach ($slots as $timestamp=>$slot) {
            $item = $managed[$timestamp] ?? array_shift($unused);
            $args = $slot + ['type'=>'lesson','target'=>$target,'title'=>$title,'frequency'=>'once',
                'accept_outside_hours'=>$input['outside'] ?? '','reason'=>$reason];
            $end = Schedule::utc(Schedule::localDateTime($slot['ends_at'],$zone));
            if ($item) {
                $entryId = (int)$item['id'];
                if (!isset($managed[$timestamp]) || $item['end'] !== $end) {
                    unset($args['title']);
                    $calendar->reschedule($entryId,$args,$this->teacher,$replacing);
                }
            } else {
                $entryId = $calendar->create($args,$this->teacher,$replacing);
                $created[] = $entryId;
            }
            $entries[$timestamp] = ['id'=>$entryId,'end'=>$end];
        }
        foreach ($unused as $item) $calendar->cancel((int)$item['id'],['reason'=>$reason],$this->teacher);
        $data = ['from'=>$from->format('Y-m-d'),'until'=>$until->format('Y-m-d'),'zone'=>$zone->getName(),
            'days'=>$days,'entries'=>$entries + $exceptions,'minutes'=>$minutes];
        if ($data !== $previous) {
            $this->save('teaching_weeks',['teacher_id'=>$this->teacher,'target'=>$target],
                ['settings'=>json_encode($data,JSON_THROW_ON_ERROR)],$revision);
        }
        $this->link($target,$entries);
        if ($comment !== '' || $cost !== null) {
            foreach ($created as $id) {
                $entry = $calendar->entry($id,$this->teacher);
                foreach ($calendar->roster($entry,$entry['starts_at']) as $person) {
                    $prep = (int)$person['preparation_id'];
                    $key = 'lesson:'.$id;
                    $note = $this->note($prep,$key);
                    $this->annotate($prep,$key,[
                        'private_note'=>$note['private_note'] !== '' ? $note['private_note'] : $comment,
                        'unit_cents'=>$cost],(int)$note['revision']);
                }
            }
        }
        // Open the calendar on the first affected week, not necessarily today's.
        return isset($entries[array_key_first($entries)])
            ? Schedule::fromUtc(array_key_first($entries),$this->zone)->format('Y-m-d') : $from->format('Y-m-d');
    }

    public function link(string $target, array $entries, bool $singleGroupLesson = false): void
    {
        if (!$entries) return;
        [$type,$id] = explode(':',$target);
        $store = new LearningStore($this->db);
        $plans = new LearningAssignments($store);
        $lessons = new LearningPlanLessons($store);
        $assignments = $plans->list($this->teacher,true,[$type=>(int)$id],1000,0);
        if ($singleGroupLesson) {
            $active = array_filter($assignments,static fn($a)=>$a['archived_at'] === null);
            if (count($assignments) === 1000 || count(array_unique(array_column($active,'group_assignment_id'))) !== 1) return;
        }
        foreach ($assignments as $assignment) {
            if ($assignment['archived_at'] !== null) continue;
            $aid = (int)$assignment['id'];
            $plan = $plans->find($this->teacher,true,$aid,true);
            $rows = $lessons->rows($plan,true);
            $pending = array_values(array_filter($rows,fn($r)=>$r['starts_at']===null));
            $existing = array_column($rows,null,'id');
            foreach ($entries as $item) {
                $eid = (int)$item['id'];
                if (isset($existing[$eid])) continue;
                $e = $this->calendar->entry($eid,$this->teacher);
                if ($e['status'] !== 'scheduled' || $e['starts_at'] <= Schedule::utc($this->now)) continue;
                if (!in_array($plan['preparation_id'],array_column($this->calendar->roster($e,$e['starts_at']),'preparation_id'))) continue;
                $row = $singleGroupLesson ? null : array_shift($pending);
                $lessons->change($this->teacher,$aid,$row ? 'edit' : 'add',[
                    'assignment_revision'=>$plan['revision']++,'entry_id'=>$row['id'] ?? $eid,'calendar_id'=>$eid,
                    'position'=>$row['position'] ?? 1,'node_key'=>$row['node_key'] ?? '','teacher_comment'=>$row['teacher_comment'] ?? '',
                    'note_revision'=>$row['note_revision'] ?? 0]);
            }
        }
    }
}

<?php

namespace App\Libraries\Calendar;

use App\Libraries\Finance\FinanceService;
use App\Libraries\Finance\FinanceStore;
use App\Libraries\UserTimeZone;
use App\Libraries\Ownership;
use App\Libraries\ListPage;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use RuntimeException;
use Throwable;

final class CalendarService
{
    public const BLOCKS = ['vacation' => 'Отпуск', 'holiday' => 'Праздник', 'personal' => 'Личное событие'];
    public const STATUSES = [
        'scheduled' => 'Запланировано', 'conflict' => 'Конфликт', 'cancelled' => 'Отменено',
        'confirmed' => 'Проведение подтверждено', 'superseded' => 'Заменено при редактировании серии',
    ];
    public const ATTENDANCE = [
        'pending' => 'Не отмечено', 'present' => 'Присутствовал', 'absent' => 'Отсутствовал',
        'excused' => 'Уважительная причина',
    ];
    public const CHARGE = ['pending' => 'Решение не принято', 'charge'=>'Списать 100%', 'half'=>'Списать 50%', 'unpaid'=>'Не оплачено', 'no_charge'=>'Не списывать оплату'];

    public function __construct(
        private BaseConnection $db,
        private DateTimeZone $zone,
        private DateTimeImmutable $now,
        private ?int $viewer = null,
    ) {
    }

    public function create(array $input, int $actor, array $replacing = []): ?int
    {
        $type = $input['type'] ?? '';
        if ($type !== 'lesson' && ! isset(self::BLOCKS[$type])) {
            throw new DomainException('Выберите тип события.');
        }
        $title = $this->text($input, 'title', 150, 'Введите название до 150 символов.');
        $allDay = $type !== 'lesson' && ($input['all_day'] ?? '') === '1';
        $inputZone = $allDay && $type !== 'personal' ? UserTimeZone::legacy() : $this->zone;
        [$start, $end] = $this->interval($input, $allDay, $inputZone);
        $frequency = $input['frequency'] ?? 'once';
        if ($type !== 'personal' && (! in_array($frequency, ['once', 'daily', 'weekly'], true) || ($type !== 'lesson' && $frequency !== 'once'))) {
            throw new DomainException('Выберите допустимый тип повторения.');
        }
        if ($type === 'lesson' && $start < $this->now) {
            throw new DomainException('Начало нового занятия должно быть в будущем.');
        }

        return $this->write(function () use ($input, $actor, $type, $title, $allDay, $start, $end, $frequency, $inputZone, $replacing) {
            (new Ownership($this->db))->teacher($actor);
            $entry = [
                'teacher_id' => $actor, 'type' => $type, 'title' => $title, 'all_day' => (int) $allDay,
                'event_timezone' => $type === 'lesson' ? null : $inputZone->getName(),
                'preparation_id' => null, 'group_id' => null,
                'starts_at' => Schedule::utc($start), 'ends_at' => Schedule::utc($end),
                'status' => 'scheduled',
                'informational' => (int) ($type === 'personal' && ($input['personal_mode'] ?? '') === 'informational'),
            ];
            if ($type === 'lesson') {
                $entry = $this->lessonTarget($entry, $input['target'] ?? '');
            }

            if ($type === 'personal') {
                // Serialize replays of the same drawer submission under calendar_write_lock.
                if (isset($input['personal_request'])) {
                    $token=$input['personal_request'];
                    if (!preg_match('/^[a-f0-9]{32}$/D',$token)) throw new DomainException('Откройте форму заново.');
                    foreach (['calendar_entries','calendar_series'] as $table) {
                        $existing=$this->db->query("SELECT id FROM $table WHERE teacher_id=?
                            AND personal_options->>'$.request'=? LIMIT 1 FOR UPDATE",[$actor,$token])->getRowArray();
                        if ($existing) throw new DomainException('Это дело уже сохранено. Обновите календарь.');
                    }
                }
                $entry['personal_options'] = PersonalRule::options($input,$start,$end);
                if ($frequency !== 'once' && $start < $this->now && (!$allDay || $end <= $this->now)) {
                    throw new DomainException('Начните серию с текущего или будущего события.');
                }
            }
            if ($type === 'vacation') {
                return $this->createVacation($entry, $input['vacation_token'] ?? '', $actor);
            }
            if ($frequency === 'once') {
                $outside = $this->assertAvailable($entry, $input, replacing: $replacing);
                $id = $this->insertEntry($entry, $actor);
                if ($outside) {
                    $this->audit('entry', $id, 'outside_hours', $actor, null, $this->entry($id),
                        'Преподаватель подтвердил создание вне рабочих часов.');
                }
                return $id;
            }

            $series = $this->seriesRule($entry, $start, $end, $input, $this->zone);
            $series['allow_anchor_outside_hours'] = (int) $this->confirmOutsideHours($entry, $input);
            $series = $this->insertSeries($series, $actor);
            $this->extendSeries($series, $actor);
            return null;
        });
    }

    /**
     * Check a single proposed lesson without writing to the calendar.
     */
    public function previewLesson(string $target, string $start, string $end, int $actor): void
    {
        [$from, $to] = $this->interval(['starts_at'=>$start, 'ends_at'=>$end], false);
        if ($from < $this->now) {
            throw new DomainException('Начало нового занятия должно быть в будущем.');
        }
        $entry = $this->lessonTarget([
            'type'=>'lesson', 'teacher_id'=>$actor, 'group_id'=>null, 'preparation_id'=>null,
            'starts_at'=>Schedule::utc($from), 'ends_at'=>Schedule::utc($to), 'informational'=>0,
        ], $target);
        $this->assertAvailable($entry, []);
    }

    public function withScheduleWrite(callable $change): mixed
    {
        return $this->write($change);
    }

    private function lessonTarget(array $entry, string $target): array
    {
        if (! preg_match('/^(preparation|group):([1-9][0-9]{0,18})$/D', $target, $matches)) {
            throw new DomainException('Выберите подготовку или группу.');
        }
        $entry[$matches[1] . '_id'] = $matches[2];
        if (! $this->targetAvailable($entry)) {
            throw new DomainException('Подготовка или группа недоступна для планирования.');
        }

        return $entry;
    }

    private function seriesRule(array $entry, DateTimeImmutable $start, DateTimeImmutable $end, array $input, DateTimeZone $zone): array
    {
        if (isset($entry['personal_options'])) {
            return PersonalRule::series($entry,$input,$start,$end);
        }
        $localStart = $start->setTimezone($zone);
        $frequency = $input['frequency'] ?? '';
        $step = filter_var($input['repeat_every'] ?? '', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 12],
        ]);
        $until = $input['until_date'] ?? '';
        $lastDate = $until === '' ? null : Schedule::date($until, $zone);
        if (! in_array($frequency, ['daily', 'weekly'], true) || $step === false
            || ($lastDate !== null && ($until < $localStart->format('Y-m-d') || (int) $lastDate->format('Y') > 9998))) {
            throw new DomainException('Проверьте интервал повторения и дату окончания.');
        }
        $duration = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
        if ($duration > 1440) {
            throw new DomainException('Длительность занятия в серии не должна превышать 24 часа.');
        }

        return [
            'teacher_id' => $entry['teacher_id'], 'title' => $entry['title'], 'preparation_id' => $entry['preparation_id'], 'group_id' => $entry['group_id'],
            'anchor_local' => $localStart->format('Y-m-d H:i:s'), 'timezone' => $zone->getName(),
            'duration_minutes' => $duration, 'frequency' => $frequency, 'repeat_every' => $step,
            'until_date' => $lastDate === null ? null : $until,
        ];
    }

    private function insertSeries(array $series, int $actor, ?string $reason = null): array
    {
        $this->db->table('calendar_series')->insert($series);
        $series['id'] = (int) $this->db->insertID();
        $series = $this->series($series['id']);
        $this->audit('series', (int) $series['id'], 'created', $actor, null, $series, $reason);

        return $series;
    }

    public function series(int $id, ?int $actor = null): array
    {
        $query = $this->db->table('calendar_series r')->where('r.id', $id);
        if (($actor ??= $this->viewer) !== null) {
            $query->where(Ownership::series('r',$actor),null,false);
        }
        $series = $query->get()->getRowArray();
        if ($series === null) {
            throw new DomainException('Серия не найдена.');
        }
        return $series;
    }

    public function seriesVersions(array $series): array
    {
        $root = $series['root_series_id'] ?? $series['id'];
        return $this->db->table('calendar_series r')->groupStart()->where('r.id', $root)
            ->orWhere('r.root_series_id', $root)->groupEnd()
            ->where(Ownership::series('r',(int) $series['teacher_id']),null,false)->orderBy('r.id')->get()->getResultArray();
    }

    public function reviseSeries(int $id, array $input, int $actor, bool $fromSeries = false): int
    {
        $scope = $input['scope'] ?? '';
        if (! in_array($scope, ['following', 'unfinished'], true) || ($fromSeries && $scope !== 'unfinished')) {
            throw new DomainException('Выберите область изменения серии.');
        }
        $reason = $this->text($input, 'reason', 255, 'Укажите причину редактирования серии.');
        $title = $this->text($input, 'title', 150, 'Введите название до 150 символов.');
        return $this->write(function () use ($id, $input, $actor, $scope, $reason, $title, $fromSeries) {
            $entry = $fromSeries ? null : $this->entry($id, $actor);
            if ($entry !== null) {
                $this->assertOpen($entry);
                if ($entry['series_id'] === null) {
                    throw new DomainException('Занятие не входит в серию.');
                }
            }
            $original = $this->series($entry === null ? $id : (int) $entry['series_id'], $actor);
            $personal = isset($original['personal_options']);
            if ($personal && ($fromSeries || empty($input['personal_editor']))) {
                throw new DomainException('Откройте личное дело в календаре.');
            }
            $allDay = $personal && ($input['all_day'] ?? '')==='1';
            $zone = new DateTimeZone($original['timezone']);
            [$start,$end] = $this->interval($input,$allDay,$personal ? $zone : $this->zone);
            if (!$personal && ($start < $this->now || ! $this->targetAvailable($original))) {
                throw new DomainException('Выберите время в будущем для активной серии.');
            }
            $versions = $this->seriesVersions($original);
            $latest = end($versions);
            if ($latest['stopped_at'] !== null) {
                throw new DomainException('Серия завершена.');
            }
            if ((string) $latest['id'] !== ($input['expected_series'] ?? '')) {
                throw new DomainException('Серия изменилась. Откройте форму редактирования заново.');
            }
            $zone = new DateTimeZone($original['timezone']);
            $cutoff = $scope === 'following' ? substr($entry['occurrence_local'], 0, 10) : null;
            if ($cutoff !== null && $start->setTimezone($zone)->format('Y-m-d') < $cutoff) {
                throw new DomainException('Новое правило должно начинаться в дату выбранного слота или позже.');
            }

            if ($personal) {
                if ($scope === 'unfinished') {
                    // Apply the selected occurrence's date delta to the first future slot.
                    $first = $this->db->table('calendar_entries')->whereIn('series_id',array_column($versions,'id'))
                        ->whereIn('status',['scheduled','conflict'])->where('starts_at >=',Schedule::utc($this->now))
                        ->orderBy('occurrence_local')->get(1)->getRowArray();
                    if (!$first) throw new DomainException('В серии нет будущих событий.');
                    $delta = Schedule::date(substr($entry['occurrence_local'],0,10),$zone)
                        ->diff(Schedule::date(substr($first['occurrence_local'],0,10),$zone))->format('%r%a');
                    $start=$start->modify("$delta days");
                    $end=$end->modify("$delta days");
                }
                if ($start<$this->now && !($allDay && $end>$this->now)) throw new DomainException('Выберите будущее время.');
                $original['personal_options']=PersonalRule::options($input,$start,$end);
            }
            $rule = $this->seriesRule(array_replace($original, ['title' => $title]), $start, $end, $input, $zone);
            $rule['allow_anchor_outside_hours'] = $personal ? 0 : (int) $this->confirmOutsideHours([
                'teacher_id' => $actor, 'type' => 'lesson', 'starts_at' => Schedule::utc($start), 'ends_at' => Schedule::utc($end),
            ], $input);
            $rule['root_series_id'] = $original['root_series_id'] ?? $original['id'];
            $replacement = $this->insertSeries($rule, $actor, $reason);
            $replacementId = (int) $replacement['id'];

            foreach ($versions as $version) {
                if ($version['stopped_at'] !== null
                    || ($cutoff !== null && $version['generate_before_date'] !== null && $version['generate_before_date'] <= $cutoff)) {
                    continue;
                }
                $update = $cutoff === null || substr($version['anchor_local'], 0, 10) >= $cutoff
                    ? ['stopped_at' => $this->timestamp()]
                    : ['generate_before_date' => $cutoff];
                $this->changeSeries($version, $update, 'series_revised', $actor, $reason, $replacementId);
            }

            $query = $this->db->table('calendar_entries')->whereIn('series_id', array_column($versions, 'id'))->where('teacher_id', $actor)
                ->whereIn('status', ['scheduled', 'conflict']);
            if ($personal && $scope==='unfinished') $query->where('starts_at >=',Schedule::utc($this->now));
            if ($cutoff !== null) {
                $query->where('occurrence_local >=', $cutoff . ' 00:00:00');
            }
            foreach ($query->get()->getResultArray() as $old) {
                $this->updateEntry($old, [
                    'status' => 'superseded', 'conflict_note' => null, 'replacement_series_id' => $replacementId,
                ], 'series_superseded', $actor, $reason);
            }
            $this->extendSeries($replacement, $actor);

            return $replacementId;
        });
    }

    private function changeSeries(array $series, array $update, string $action, int $actor, string $reason, ?int $replacement = null): void
    {
        $id = (int) $series['id'];
        $this->db->table('calendar_series')->where('id', $id)->update($update);
        $after = array_replace($series, $update);
        if ($replacement !== null) {
            $after['replacement_series_id'] = $replacement;
        }
        $this->audit('series', $id, $action, $actor, $series, $after, $reason);
    }

    public function extend(): int
    {
        if (! is_cli() || $this->viewer !== null) {
            throw new DomainException('Продление серий доступно системной команде.');
        }
        return $this->write(function () {
            $total = 0;
            $series = $this->db->table('calendar_series')->where('stopped_at', null)
                ->groupStart()->where('until_date', null)
                ->orWhere('until_date >=', $this->now->setTimezone(new DateTimeZone('UTC'))->modify('-1 day')->format('Y-m-d'))
                ->groupEnd()->orderBy('id')->get()->getResultArray();
            foreach ($series as $rule) {
                $total += $this->extendSeries($rule, null);
            }

            return $total;
        });
    }

    private function extendSeries(array $series, ?int $actor): int
    {
        $owner = (int) ($series['teacher_id'] ?? 0);
        $scope = Ownership::series('r', $owner);
        if ($owner < 1 || $this->db->query("SELECT 1 FROM calendar_series r WHERE r.id=? AND ($scope)", [$series['id']])->getRowArray() === null) {
            if ($actor !== null) {
                throw new DomainException('Серия недоступна.');
            }
            log_message('error', 'Calendar generation skipped for series {id}: unresolved owner, target or version family.', ['id'=>$series['id']]);
            return 0;
        }
        $known = $this->db->table('calendar_entries')->select('occurrence_local')
            ->where('series_id', $series['id'])
            ->where('occurrence_local >=', $this->now->setTimezone(new DateTimeZone($series['timezone']))->format('Y-m-d 00:00:00'))
            ->get()->getResultArray();
        $existing = array_column($known, 'occurrence_local', 'occurrence_local');
        $count = 0;
        $options = json_decode($series['personal_options'] ?? 'null',true);
        $targetAvailable = $options !== null || $this->targetAvailable($series);
        $previousDates = [];
        if ($series['root_series_id'] !== null) {
            $previous = $this->db->table('calendar_entries')->select('occurrence_local')
                ->whereIn('series_id', array_column($this->seriesVersions($series), 'id'))
                ->where('series_id !=', $series['id'])->whereIn('status', ['scheduled', 'conflict', 'cancelled', 'confirmed'])
                ->where('occurrence_local >=', $this->now->setTimezone(new DateTimeZone($series['timezone']))->format('Y-m-d 00:00:00'))
                ->get()->getResultArray();
            foreach ($previous as $item) {
                $previousDates[substr($item['occurrence_local'], 0, 10)] = true;
            }
        }
        foreach (Schedule::occurrences($series, $this->now) as $slot => [$start, $end, $clockConflict]) {
            if (isset($existing[$slot]) || isset($previousDates[substr($slot, 0, 10)])) {
                continue;
            }

            $entry = [
                'teacher_id' => $series['teacher_id'], 'series_id' => $series['id'], 'occurrence_local' => $slot, 'type' => 'lesson',
                'title' => $series['title'], 'preparation_id' => $series['preparation_id'], 'group_id' => $series['group_id'],
                'starts_at' => $start, 'ends_at' => $end, 'status' => 'scheduled',
            ];
            if ($options !== null) {
                $entry['type']='personal';
                $entry['event_timezone']=$series['timezone'];
                $entry['all_day']=(int)$options['all_day'];
                $entry['informational']=(int)$options['informational'];
                $entry['personal_options']=$series['personal_options'];
            }
            $allowedAnchor = $series['allow_anchor_outside_hours'] && $slot === $series['anchor_local'];
            $conflict = $clockConflict ?? ($targetAvailable
                ? ($this->overlapMessage($entry) ?? ($allowedAnchor ? null : $this->workingHoursWarning($entry)))
                : 'Подготовка или группа недоступна для планирования.');
            if ($conflict !== null) {
                if ($options !== null && $actor !== null && !$clockConflict) {
                    throw new DomainException(substr($slot,0,16).' · '.$conflict);
                }
                $entry['status'] = 'conflict';
                $entry['conflict_note'] = $conflict;
            }
            $this->insertEntry($entry, $actor);
            $count++;
        }

        return $count;
    }

    public function reschedule(int $id, array $input, int $actor, array $replacing = []): void
    {
        $reason = $this->text($input, 'reason', 255, 'Укажите причину переноса.');
        $this->write(function () use ($id, $input, $actor, $reason, $replacing) {
            $entry = $this->entry($id, $actor);
            $this->assertOpen($entry);
            $inputZone = self::editZone($entry, $this->zone);
            $personal = $entry['type']==='personal' && !empty($input['personal_editor']);
            $allDay = $personal ? ($input['all_day'] ?? '')==='1' : (bool)$entry['all_day'];
            if ($entry['type'] === 'lesson' && isset($input['plan_start'])) {
                if ($entry['starts_at'] !== ($input['original_start'] ?? '')) {
                    throw new DomainException('Занятие уже перенесено. Обновите план.');
                }
                $start = Schedule::localDateTime($input['plan_start'], $this->zone);
                $duration = Schedule::fromUtc($entry['ends_at'], $this->zone)->getTimestamp()
                    - Schedule::fromUtc($entry['starts_at'], $this->zone)->getTimestamp();
                $end = $start->setTimestamp($start->getTimestamp() + $duration);
            } else {
                [$start, $end] = $this->interval($input, $allDay, $inputZone);
            }
            if ($entry['type'] === 'lesson' && ($start < $this->now || ! $this->targetAvailable($entry))) {
                throw new DomainException('Выберите время в будущем для активной подготовки или группы.');
            }
            $update = [
                'starts_at' => Schedule::utc($start), 'ends_at' => Schedule::utc($end),
                'status' => 'scheduled', 'conflict_note' => null,
            ];
            if (array_key_exists('title', $input)) {
                $update['title'] = $this->text($input, 'title', 150, 'Введите название до 150 символов.');
            }
            if ($entry['type'] === 'personal' && isset($input['personal_mode'])) {
                $update['informational'] = (int) ($input['personal_mode'] === 'informational');
            }
            if ($personal) {
                $input['personal_request']=json_decode($entry['personal_options'] ?? '{}',true)['request'] ?? null;
                $update['personal_options']=PersonalRule::options($input,$start,$end);
                $update['all_day']=(int)$allDay;
                if ($entry['series_id']===null && ($input['frequency'] ?? 'once')!=='once') {
                    $rule=$this->seriesRule(array_replace($entry,$update),$start,$end,$input,$inputZone);
                    if ($start<$this->now || ($rule['frequency']==='weekdays' &&
                        !in_array((int)$start->format('N'),json_decode($update['personal_options'],true)['days'],true))) {
                        throw new DomainException('Выберите будущую дату первого повторения из отмеченных дней.');
                    }
                    $series=$this->insertSeries($rule,$actor);
                    $update['series_id']=$series['id'];
                    $update['occurrence_local']=$rule['anchor_local'];
                }
            }
            $outside = $this->assertAvailable(array_replace($entry, $update), $input, $id, $replacing);
            $this->updateEntry($entry, $update, 'rescheduled', $actor, $reason);
            if (isset($series)) $this->extendSeries($series,$actor);
            if ($outside) {
                $this->audit('entry', $id, 'outside_hours', $actor, $entry, $this->entry($id), $reason);
            }
        });
    }

    public function cancel(int $id, array $input, int $actor): void
    {
        $reason = $this->text($input, 'reason', 255, 'Укажите причину отмены.');
        $this->write(function () use ($id, $actor, $reason) {
            $entry = $this->entry($id, $actor);
            $this->assertOpen($entry);
            $this->cancelEntry($entry, $actor, $reason);
        });
    }

    public function editPersonal(int $id,array $input,int $actor): void
    {
        $this->write(function () use ($id,$input,$actor) {
            $entry=$this->entry($id,$actor);
            $this->assertOpen($entry);
            if ($entry['type']!=='personal') throw new DomainException('Личное дело не найдено.');
            $scope=$input['scope'] ?? 'one';
            $delete=($input['operation'] ?? '')==='delete';
            $input['reason']=$delete?'Удаление личного дела':'Редактирование личного дела';
            if ($scope==='one') {
                if ($delete) $this->cancelEntry($entry,$actor,$input['reason']);
                else $this->reschedule($id,$input,$actor);
                return;
            }
            if (!$entry['series_id'] || !in_array($scope,['following','unfinished'],true)) {
                throw new DomainException('Выберите область изменения.');
            }
            if (!$delete) {
                $this->reviseSeries($id,$input,$actor);
                return;
            }
            if ($scope==='unfinished') {
                $this->stopSeries((int)$entry['series_id'],$input,$actor);
                return;
            }
            $versions=$this->seriesVersions($this->series((int)$entry['series_id'],$actor));
            $date=substr($entry['occurrence_local'],0,10);
            foreach ($versions as $rule) {
                if ($rule['stopped_at'] || ($rule['generate_before_date'] && $rule['generate_before_date']<=$date)) continue;
                $patch=substr($rule['anchor_local'],0,10)>=$date ? ['stopped_at'=>$this->timestamp()] : ['generate_before_date'=>$date];
                $this->changeSeries($rule,$patch,'stopped',$actor,$input['reason']);
            }
            $future=$this->db->table('calendar_entries')->whereIn('series_id',array_column($versions,'id'))
                ->where('occurrence_local >=',$entry['occurrence_local'])->where('teacher_id',$actor)
                ->whereIn('status',['scheduled','conflict'])->get()->getResultArray();
            foreach ($future as $old) $this->cancelEntry($old,$actor,$input['reason']);
        });
    }

    public function stopSeries(int $id, array $input, int $actor): void
    {
        $reason = $this->text($input, 'reason', 255, 'Укажите причину завершения серии.');
        $this->write(function () use ($id, $actor, $reason) {
            $versions = $this->seriesVersions($this->series($id, $actor));
            $latest = end($versions);
            if ($latest['stopped_at'] !== null) {
                throw new DomainException('Серия уже завершена.');
            }
            foreach ($versions as $series) {
                if ($series['stopped_at'] === null) {
                    $this->changeSeries($series, ['stopped_at' => $this->timestamp()], 'stopped', $actor, $reason);
                }
            }

            $future = $this->db->table('calendar_entries')->whereIn('series_id', array_column($versions, 'id'))->where('teacher_id', $actor)
                ->where('starts_at >=', $this->timestamp())->whereIn('status', ['scheduled', 'conflict'])
                ->get()->getResultArray();
            foreach ($future as $entry) {
                $this->cancelEntry($entry, $actor, $reason);
            }
        });
    }

    public function confirm(int $id, int $actor): void
    {
        $this->write(function () use ($id, $actor) {
            $entry = $this->entry($id, $actor);
            if ($entry['type'] !== 'lesson' || $entry['status'] !== 'scheduled'
                || $entry['ends_at'] > Schedule::utc($this->now)) {
                throw new DomainException('Подтвердить можно только завершившееся запланированное занятие.');
            }
            $roster = $this->freezeRoster($entry, $entry['starts_at']);
            if ($roster === []) {
                throw new DomainException('В составе занятия нет участников.');
            }
            $this->updateEntry($entry, [
                'status' => 'confirmed', 'confirmed_at' => $this->timestamp(), 'confirmed_by' => $actor,
            ], 'confirmed', $actor, null, $roster);
        });
    }

    public function record(int $entryId, int $participantId, string $field, array $input, int $actor): void
    {
        $allowed = match ($field) {
            'attendance' => self::ATTENDANCE,
            'charge_decision' => self::CHARGE,
            default => [],
        };
        $value = $input['value'] ?? '';
        if (! isset($allowed[$value])) {
            throw new DomainException('Выберите допустимое значение.');
        }
        $this->write(function () use ($entryId, $participantId, $field, $value, $input, $actor) {
            $entry = $this->entry($entryId, $actor);
            if ($entry['status'] !== 'confirmed' && ($entry['status'] !== 'cancelled' || $field !== 'charge_decision')) {
                throw new DomainException('Эта отметка недоступна для текущего статуса занятия.');
            }
            $row = $this->db->table('calendar_participants')->where('entry_id', $entryId)
                ->where('id', $participantId)->get()->getRowArray();
            if ($row === null || $row[$field] !== ($input['previous'] ?? null)
                || ($field === 'charge_decision' && isset($input['previous_source']) && $row['charge_source'] !== $input['previous_source'])) {
                throw new DomainException('Данные изменились. Обновите страницу и повторите действие.');
            }
            if ($field === 'charge_decision') {
                if ($row['charge_decision'] === $value && $row['charge_source'] === 'manual') {
                    return;
                }
                $reason = $this->text($input, 'reason', 255, 'Укажите причину решения или исправления.');
                $this->updateParticipant($row, ['charge_decision' => $value, 'charge_source' => 'manual'],
                    'charge_decision', $actor, $reason);
                $this->syncFinance($participantId, $actor);
                return;
            }
            if ($row['attendance'] === $value) {
                return;
            }
            $reason = $row['attendance'] !== 'pending'
                ? $this->text($input, 'reason', 255, 'Укажите причину решения или исправления.')
                : null;
            $updated = $this->updateParticipant($row, ['attendance' => $value], 'attendance', $actor, $reason);
            if ($value === 'absent' && $row['charge_source'] === 'unset' && $row['charge_decision'] === 'pending') {
                $this->updateParticipant($updated, ['charge_decision' => 'charge', 'charge_source' => 'default_absence'],
                    'charge_default', $actor, 'Решение по умолчанию при неявке.');
                $this->syncFinance($participantId, $actor);
            } elseif ($value !== 'absent' && $row['charge_source'] === 'default_absence') {
                $this->updateParticipant($updated, ['charge_decision' => 'pending', 'charge_source' => 'unset'],
                    'charge_default', $actor, 'Автоматическое решение снято после исправления неявки.');
                $this->syncFinance($participantId, $actor);
            }
        });
    }

    private function syncFinance(int $participantId, int $actor): void
    {
        (new FinanceService(FinanceStore::connect($this->db, $this->now)))->syncLocked($participantId, $actor);
    }

    private function updateParticipant(array $row, array $update, string $action, int $actor, ?string $reason): array
    {
        $this->db->table('calendar_participants')->where('id', $row['id'])->update($update);
        $after = array_replace($row, $update);
        $this->audit('entry', (int) $row['entry_id'], $action, $actor, $row, $after, $reason);

        return $after;
    }

    public function addWorkHours(array $input, int $actor): void
    {
        $weekday = filter_var($input['weekday'] ?? '', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 7],
        ]);
        $from = $input['from'] ?? '';
        $to = $input['to'] ?? '';
        if ($weekday === false || ! preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $from)
            || ! preg_match('/^(?:(?:[01][0-9]|2[0-3]):[0-5][0-9]|24:00)$/D', $to) || $from >= $to) {
            throw new DomainException('Укажите день недели и корректный интервал рабочих часов.');
        }
        $this->write(function () use ($weekday, $from, $to, $actor) {
            (new Ownership($this->db))->teacher($actor);
            $overlap = $this->db->table('calendar_work_hours')->where('teacher_id', $actor)->where('active', 1)->where('weekday', $weekday)
                ->where('timezone', $this->zone->getName())->where('starts_at <', $to . ':00')->where('ends_at >', $from . ':00')->countAllResults();
            if ($overlap > 0) {
                throw new DomainException('Рабочие интервалы пересекаются.');
            }
            $rule = [
                'teacher_id' => $actor, 'weekday' => $weekday, 'starts_at' => $from . ':00', 'ends_at' => $to . ':00',
                'active' => 1, 'timezone' => $this->zone->getName(),
            ];
            $this->db->table('calendar_work_hours')->insert($rule);
            $id = (int) $this->db->insertID();
            $this->audit('work_hours', $id, 'created', $actor, null, ['id' => $id] + $rule);
        });
    }

    public function endWorkHours(int $id, int $actor): void
    {
        $this->write(function () use ($id, $actor) {
            $rule = $this->db->table('calendar_work_hours')->where('id', $id)->where('teacher_id', $actor)->where('active', 1)->get()->getRowArray();
            if ($rule === null) {
                throw new DomainException('Рабочий интервал уже отключён или не найден.');
            }
            $this->db->table('calendar_work_hours')->where('id', $id)->update(['active' => 0]);
            $this->audit('work_hours', $id, 'disabled', $actor, $rule, array_replace($rule, ['active' => 0]));
        });
    }

    public function entry(int $id, ?int $actor = null): array
    {
        if (($actor ??= $this->viewer) !== null) {
            (new Ownership($this->db))->requireLesson($id, $actor);
        }
        $entry = $this->db->table('calendar_entries')->where('id', $id)->get()->getRowArray();
        if ($entry === null) {
            throw new DomainException('Событие не найдено.');
        }

        return $entry;
    }

    public function roster(array $entry, string $at, ?ListPage $pager = null): array
    {
        if ($entry['preparation_id'] !== null) {
            return $this->db->table('preparations p')
                ->select('p.id AS preparation_id, p.student_id, s.full_name, NULL AS membership_id', false)
                ->join('students s', 's.id = p.student_id')->where('p.id', $entry['preparation_id'])
                ->get($pager?->limit(), $pager?->offset() ?? 0)->getResultArray();
        }
        if ($entry['group_id'] === null) {
            return [];
        }

        return $this->db->table('group_memberships gm')
            ->select('gm.preparation_id, gm.student_id, s.full_name, gm.id AS membership_id')
            ->join('students s', 's.id = gm.student_id')
            ->where('gm.group_id', $entry['group_id'])->where('gm.joined_at <=', $at)
            ->groupStart()->where('gm.left_at', null)->orWhere('gm.left_at >', $at)->groupEnd()
            ->orderBy('s.full_name')->orderBy('gm.joined_at', 'DESC')->orderBy('gm.id', 'DESC')->get($pager?->limit(), $pager?->offset() ?? 0)->getResultArray();
    }

    private function freezeRoster(array $entry, string $at): array
    {
        $seen = [];
        foreach ($this->roster($entry, $at) as $member) {
            unset($member['full_name']);
            if (isset($seen[$member['student_id']])) {
                continue;
            }
            $participant = ['entry_id' => $entry['id']] + $member;
            $this->db->table('calendar_participants')->insert($participant);
            $seen[$member['student_id']] = [
                'id' => (int) $this->db->insertID(), 'attendance' => 'pending', 'charge_decision' => 'pending',
                'charge_source' => 'unset',
            ] + $participant;
        }

        return array_values($seen);
    }

    private function cancelEntry(array $entry, int $actor, string $reason): void
    {
        $roster = $entry['type'] === 'lesson'
            ? $this->freezeRoster($entry, min($entry['starts_at'], $this->timestamp()))
            : [];
        $this->updateEntry($entry, ['status' => 'cancelled', 'conflict_note' => null], 'cancelled', $actor, $reason, $roster);
    }

    private function assertOpen(array $entry): void
    {
        if (! in_array($entry['status'], ['scheduled', 'conflict'], true)) {
            throw new DomainException('Подтверждённое или отменённое событие закрыто для переноса и отмены.');
        }
    }

    private function assertAvailable(array $entry, array $input, ?int $except = null, array $replacing = []): bool
    {
        $overlap = $this->overlapMessage($entry, $except, $replacing);
        if ($overlap !== null) {
            throw new DomainException($overlap);
        }
        return $this->confirmOutsideHours($entry, $input);
    }

    private function confirmOutsideHours(array $entry, array $input): bool
    {
        $warning = $this->workingHoursWarning($entry);
        if ($warning !== null && ($input['accept_outside_hours'] ?? '') !== '1') {
            throw new CalendarConfirmation($warning);
        }
        return $warning !== null;
    }

    private function overlapQuery(array $entry): \CodeIgniter\Database\BaseBuilder
    {
        return $this->db->table('calendar_entries')->where('teacher_id', $entry['teacher_id'])->where('informational', 0)
            ->where('starts_at <', $entry['ends_at'])->where('ends_at >', $entry['starts_at']);
    }

    private function overlapMessage(array $entry, ?int $except = null, array $replacing = []): ?string
    {
        if (! empty($entry['informational'])) {
            return null;
        }
        $query = $this->overlapQuery($entry)->select('id')->whereIn('status', ['scheduled', 'confirmed']);
        if ($except !== null) {
            $query->where('id !=', $except);
        }
        if ($replacing !== []) $query->whereNotIn('id', $replacing);
        $overlap = $query->orderBy('starts_at')->get(1)->getRowArray();
        return $overlap === null ? null : 'Пересечение с событием №' . $overlap['id'] . '.';
    }

    private function createVacation(array $entry, string $providedToken, int $actor): int
    {
        $lessons = $this->overlapQuery($entry)->where('type', 'lesson')
            ->whereIn('status', ['scheduled', 'conflict', 'confirmed'])
            ->orderBy('starts_at')->orderBy('id')->get()->getResultArray();
        $block = $this->overlapQuery($entry)->where('type !=', 'lesson')
            ->where('status', 'scheduled')->orderBy('id')->get(1)->getRowArray();
        $protected = array_filter($lessons, fn (array $lesson): bool =>
            $lesson['status'] === 'confirmed' || $lesson['starts_at'] <= $this->timestamp());
        $token = hash('sha256', json_encode([$entry, $lessons], JSON_THROW_ON_ERROR));
        if ($block !== null || $protected !== []) {
            throw new CalendarConfirmation($block !== null
                ? 'Отпуск пересекается с блокирующим событием №' . $block['id'] . '.'
                : 'Отпуск пересекается с начавшимся или подтверждённым занятием.', $token, $lessons, false);
        }
        if (! hash_equals($token, $providedToken)) {
            throw new CalendarConfirmation($providedToken === ''
                ? 'Проверьте список занятий перед добавлением отпуска.'
                : 'Расписание изменилось. Проверьте обновлённый список занятий.', $token, $lessons);
        }

        $vacationId = $this->insertEntry($entry, $actor);
        foreach ($lessons as $lesson) {
            if ($lesson['status'] === 'scheduled') {
                $this->updateEntry($lesson, [
                    'status' => 'conflict', 'conflict_note' => 'Пересечение с отпуском №' . $vacationId . '.',
                ], 'vacation_conflict', $actor, 'Подтверждён отпуск №' . $vacationId . '.');
            }
        }
        return $vacationId;
    }

    private function workingHoursWarning(array $entry): ?string
    {
        if ($entry['type'] !== 'lesson') {
            return null;
        }
        $hours = $this->db->table('calendar_work_hours')->where('teacher_id', $entry['teacher_id'])->where('active', 1)->get()->getResultArray();
        if ($hours === []) {
            return null;
        }
        $start = Schedule::fromUtc($entry['starts_at'], $this->zone)->getTimestamp();
        $end = Schedule::fromUtc($entry['ends_at'], $this->zone)->getTimestamp();
        if (! Schedule::coveredByWorkingHours($start, $end, $hours)) {
            return 'Занятие выходит за рабочие часы.';
        }

        return null;
    }

    private function targetOwned(array $entry): bool
    {
        $owner = (int) ($entry['teacher_id'] ?? 0);
        if ($owner < 1) {
            return false;
        }
        try {
            $access = new Ownership($this->db);
            if ($entry['preparation_id'] !== null) {
                $access->requirePreparation((int) $entry['preparation_id'], $owner);
            } else {
                $access->requireGroup((int) $entry['group_id'], $owner);
            }
            return true;
        } catch (DomainException) {
            return false;
        }
    }

    private function targetAvailable(array $entry): bool
    {
        if (! $this->targetOwned($entry)) {
            return false;
        }
        if ($entry['preparation_id'] !== null) {
            return $this->db->table('preparations p')->join('students s', 's.id = p.student_id')
                ->where('p.id', $entry['preparation_id'])->where('p.status', 'active')
                ->where('p.format', 'individual')->where('s.status', 'active')->countAllResults() > 0;
        }

        return $this->db->table('student_groups')->where('id', $entry['group_id'])
            ->whereIn('status', ['forming', 'active'])->countAllResults() > 0;
    }

    public static function editZone(array $entry, DateTimeZone $viewer): DateTimeZone
    {
        if ($entry['all_day'] || $entry['type'] === 'personal') {
            return UserTimeZone::valid($entry['event_timezone'])
                ? new DateTimeZone($entry['event_timezone']) : UserTimeZone::legacy();
        }
        return $viewer;
    }

    private function interval(array $input, bool $allDay, ?DateTimeZone $zone = null): array
    {
        $zone ??= $this->zone;
        $from = $input['starts_at'] ?? '';
        $to = $input['ends_at'] ?? '';
        $start = $allDay ? Schedule::date(substr($from, 0, 10), $zone) : Schedule::localDateTime($from, $zone);
        $end = $allDay ? Schedule::date(substr($to, 0, 10), $zone)->modify('+1 day')->setTime(0, 0) : Schedule::localDateTime($to, $zone);
        if ($start >= $end || (int) $end->format('Y') > 9998) {
            throw new DomainException('Дата и время окончания должны быть позже начала.');
        }

        return [$start, $end];
    }

    private function text(array $input, string $key, int $maxLength, string $error): string
    {
        $value = trim($input[$key] ?? '');
        if ($value === '' || ! mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $maxLength) {
            throw new DomainException($error);
        }

        return $value;
    }

    private function insertEntry(array $entry, ?int $actor): int
    {
        $this->db->table('calendar_entries')->insert($entry);
        $id = (int) $this->db->insertID();
        $this->audit('entry', $id, $actor === null ? 'generated' : 'created', $actor, null, $this->entry($id));

        return $id;
    }

    private function updateEntry(array $entry, array $update, string $action, int $actor, ?string $reason, ?array $roster = null): void
    {
        $id = (int) $entry['id'];
        (new Ownership($this->db))->requireLesson($id, $actor);
        $this->db->table('calendar_entries')->where('id', $id)->update($update);
        $after = array_replace($entry, $update);
        if ($roster !== null) {
            $after['participants'] = $roster;
        }
        $this->audit('entry', $id, $action, $actor, $entry, $after, $reason);
    }

    private function audit(string $entity, int $id, string $action, ?int $actor, ?array $before, array $after, ?string $reason = null): void
    {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;
        $this->db->table('calendar_history')->insert([
            'entity_type' => $entity, 'entity_id' => $id, 'action' => $action, 'actor_id' => $actor,
            'occurred_at' => $this->timestamp(), 'reason' => $reason,
            'before_state' => $before === null ? null : json_encode($before, $flags),
            'after_state' => json_encode($after, $flags),
        ]);
        if ($entity === 'entry') {
            $history = (int) $this->db->insertID();
            (new \App\Libraries\Notifications\NotificationEvents(new \App\Libraries\Notifications\NotificationStore($this->db)))
                ->calendar($this, $history, $action, $after, $before);
        }
    }

    private function timestamp(): string
    {
        return $this->now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    private function write(callable $change): mixed
    {
        if (! $this->db->transBegin()) {
            throw new RuntimeException('Calendar transaction could not start.');
        }
        try {
            // Every calendar writer takes this lock before checking availability.
            $lock = $this->db->query('SELECT id FROM calendar_write_lock WHERE id = 1 FOR UPDATE');
            if ($lock === false || $lock->getRowArray() === null) {
                throw new RuntimeException('Calendar write lock is unavailable.');
            }
            $result = $change();
            if (! $this->db->transStatus() || ! $this->db->transCommit()) {
                throw new RuntimeException('Calendar transaction failed.');
            }

            return $result;
        } catch (Throwable $e) {
            $this->db->transRollback();
            $this->db->resetTransStatus();
            throw $e;
        }
    }
}

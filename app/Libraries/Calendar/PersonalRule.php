<?php

namespace App\Libraries\Calendar;

use DateTimeImmutable;
use DomainException;

final class PersonalRule
{
    public const TYPES = [
        'once'=>'Не повторять', 'daily'=>'Каждый день', 'weekly'=>'Каждую неделю',
        'biweekly'=>'Каждые две недели', 'monthly'=>'Каждый месяц', 'weekdays'=>'По выбранным дням недели',
    ];
    public const ALERTS = [86400=>'24 часа',10800=>'3 часа',3600=>'1 час',900=>'15 минут'];

    public static function options(array $input, DateTimeImmutable $start, DateTimeImmutable $end): string
    {
        $color = $input['color'] ?? '#976141';
        $comment = trim($input['comment'] ?? '');
        if (!preg_match('/^#[a-f0-9]{6}$/iD',$color) || mb_strlen($comment)>4000) {
            throw new DomainException('Проверьте цвет и длину комментария (до 4000 символов).');
        }
        $alerts = $days = [];
        foreach (self::ALERTS as $offset=>$label) {
            if (($input['alert_'.$offset] ?? '')==='1') $alerts[]=$offset;
        }
        for ($i=1; $i<=7; ++$i) {
            if (($input['day_'.$i] ?? '')==='1') $days[]=$i;
        }
        $all_day = ($input['all_day'] ?? '')==='1';
        $span = $start->diff($end)->days;
        $informational = ($input['personal_mode'] ?? '')==='informational';
        $request=$input['personal_request'] ?? null;
        return json_encode(compact('request','color','comment','alerts','days','all_day','span','informational'),JSON_THROW_ON_ERROR);
    }

    /** Count the start date only when its weekday is selected. */
    public static function weekdayEnd(DateTimeImmutable $start, array $days, int $count): DateTimeImmutable
    {
        $offsets = [];
        $weekday = (int) $start->format('N');
        for ($offset = 0; $offset < 7; ++$offset) {
            if (in_array(($weekday - 1 + $offset) % 7 + 1, $days, true)) {
                $offsets[] = $offset;
            }
        }
        if (!$offsets || $count < 1) {
            throw new DomainException('Укажите дни недели и количество событий.');
        }
        $index = $count - 1;
        $distance = intdiv($index, count($offsets)) * 7 + $offsets[$index % count($offsets)];
        return $start->modify("+{$distance} days");
    }

    public static function series(array $entry, array $input, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $frequency = $input['frequency'] ?? '';
        $step = $frequency==='biweekly' ? 2 : 1;
        if ($step===2) $frequency='weekly';
        $options = json_decode($entry['personal_options'],true);
        $days = $options['days'];
        if (!isset(self::TYPES[$frequency]) || $frequency==='once' || ($frequency==='weekdays' && !$days)) {
            throw new DomainException('Проверьте повторение и выберите дни недели.');
        }
        $until = null;
        switch ($input['finish'] ?? 'date') {
            case 'count':
                $count = filter_var($input['times'] ?? '', FILTER_VALIDATE_INT);
                if (!$count || $count<1 || $count>100000) throw new DomainException('Укажите от 1 до 100000 событий.');
                $n = $count-1;
                if ($frequency==='monthly') {
                    $month = $start->modify('first day of this month')->modify("+$n months");
                    $last = $month->modify('+'.(min((int)$start->format('j'),(int)$month->format('t'))-1).' days');
                } elseif ($frequency==='weekdays') {
                    $last = self::weekdayEnd($start, $days, $count);
                    // Preserve the distinction from a manually chosen end date.
                    $options['weekday_count'] = $count;
                    $entry['personal_options'] = json_encode($options, JSON_THROW_ON_ERROR);
                } else {
                    $last=$start->modify('+'.($n*$step).($frequency==='weekly'?' weeks':' days'));
                }
                $until=$last->format('Y-m-d');
                break;
            case 'date':
                $until=$input['until_date'] ?? '';
                if ($until==='') throw new DomainException('Выберите дату окончания повторений.');
                $last=Schedule::date($until,$start->getTimezone());
                break;
            case 'forever': break;
            default: throw new DomainException('Выберите окончание повторений.');
        }
        if ($until!==null && ($until<$start->format('Y-m-d') || (int)$last->format('Y')>9998)) {
            throw new DomainException('Проверьте дату окончания повторений.');
        }
        if ($frequency==='weekdays' && $until!==null) {
            $first=$start;
            while (!in_array((int)$first->format('N'),$days,true)) $first=$first->modify('+1 day');
            if ($first->format('Y-m-d')>$until) throw new DomainException('В этом периоде нет выбранных дней недели.');
        }
        return [
            'teacher_id'=>$entry['teacher_id'], 'title'=>$entry['title'], 'personal_options'=>$entry['personal_options'],
            'anchor_local'=>$start->format('Y-m-d H:i:s'), 'timezone'=>$start->getTimezone()->getName(),
            'duration_minutes'=>intdiv($end->getTimestamp()-$start->getTimestamp(),60),
            'frequency'=>$frequency, 'repeat_every'=>$step, 'until_date'=>$until,
        ];
    }
}

<?php

namespace App\Libraries\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

final class Schedule
{
    public const HORIZON_DAYS = 90;

    public static function localDateTime(string $value, DateTimeZone $zone): DateTimeImmutable
    {
        $value = str_replace('T', ' ', $value);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, $zone);
        if (! $date || $date->format('Y-m-d H:i') !== $value || (int) $date->format('Y') < 1000) {
            throw new DomainException('Укажите корректные дату и время.');
        }
        // A repeated wall time during a fall-back transition has two UTC instants.
        $transitions = $zone->getTransitions($date->getTimestamp() - 86400, $date->getTimestamp() + 86400);
        for ($i = 1; $i < count($transitions ?: []); $i++) {
            $earlierOffset = $transitions[$i - 1]['offset'];
            $transition = $transitions[$i];
            $clock = $date->getTimestamp() + $date->getOffset();
            if ($clock >= $transition['ts'] + $transition['offset'] && $clock < $transition['ts'] + $earlierOffset) {
                throw new DomainException('Время повторяется при переводе часов. Выберите другое время.');
            }
        }

        return $date;
    }

    public static function date(string $value, DateTimeZone $zone): DateTimeImmutable
    {
        return self::localDateTime($value . ' 12:00', $zone)->setTime(0, 0);
    }

    public static function week(mixed $day, DateTimeImmutable $now): array
    {
        try {
            $selected = is_string($day) ? self::date($day, $now->getTimezone()) : $now;
            if ((int) $selected->format('Y') > 9998) {
                $selected = $now;
            }
        } catch (DomainException) {
            $selected = $now;
        }
        $from = $selected->modify('monday this week')->setTime(0, 0);
        return [$from, $from->modify('+7 days')];
    }

    public static function utc(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function fromUtc(string $value, DateTimeZone $zone): DateTimeImmutable
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->setTimezone($zone);
    }

    public static function coveredByWorkingHours(int $start, int $end, array $hours): bool
    {
        $groups = [];
        foreach ($hours as $hour) {
            $groups[$hour['timezone']][(int) $hour['weekday']][] = [
                self::secondsOfDay($hour['starts_at']), self::secondsOfDay($hour['ends_at']),
            ];
        }
        // Check at most one elapsed day at a time, stopping at the first gap.
        for ($from = $start; $from < $end; $from = $to) {
            $to = min($end, $from + 86400);
            $pieces = [];
            foreach ($groups as $zoneName => $week) {
                $zone = new DateTimeZone($zoneName);
                $segments = $zone->getTransitions($from, $to)
                    ?: [['ts' => $from, 'offset' => $zone->getOffset(new DateTimeImmutable('@' . $from))]];
                foreach ($segments as $index => $segment) {
                    $offset = $segment['offset'];
                    $wallFrom = $segment['ts'] + $offset;
                    $wallTo = ($segments[$index + 1]['ts'] ?? $to) + $offset;
                    // Work in a fictitious UTC civil day and map each portion back with this segment's offset.
                    $midnight = $wallFrom - (($wallFrom % 86400 + 86400) % 86400);
                    for ($day = $midnight; $day < $wallTo; $day += 86400) {
                        foreach ($week[(int) gmdate('N', $day)] ?? [] as [$opens, $closes]) {
                            $pieceFrom = max($day + $opens, $wallFrom);
                            $pieceTo = min($day + $closes, $wallTo);
                            if ($pieceFrom < $pieceTo) {
                                $pieces[] = [$pieceFrom - $offset, $pieceTo - $offset];
                            }
                        }
                    }
                }
            }
            sort($pieces, SORT_REGULAR);
            $covered = $from;
            foreach ($pieces as [$opens, $closes]) {
                if ($opens > $covered) {
                    break;
                }
                $covered = max($covered, $closes);
            }
            if ($covered < $to) {
                return false;
            }
        }

        return true;
    }

    private static function secondsOfDay(string $time): int
    {
        [$hour, $minute, $second] = array_map('intval', explode(':', $time));
        return $hour * 3600 + $minute * 60 + $second;
    }

    public static function occurrences(array $series, DateTimeImmutable $now): iterable
    {
        $zone = new DateTimeZone($series['timezone']);
        $today = $now->setTimezone($zone)->setTime(0, 0);
        $first = self::date(substr($series['anchor_local'], 0, 10), $zone);
        // A series explicitly scheduled beyond today's horizon must be visible at its anchor.
        $origin = isset($series['personal_options']) ? max($today,$first) : $today;
        $lastDate = $origin->modify('+' . self::HORIZON_DAYS . ' days');
        $personal = json_decode($series['personal_options'] ?? 'null', true);
        if ($series['frequency'] === 'weekdays' && isset($personal['weekday_count'])) {
            // Bound work by the same number of slots as a daily series (today + 90),
            // not by elapsed days. Sparse counted series can span many more weeks.
            $lastDate = PersonalRule::weekdayEnd($origin, $personal['days'], self::HORIZON_DAYS + 1);
        }
        if ($series['until_date'] !== null) {
            $lastDate = min($lastDate, self::date($series['until_date'], $zone));
        }
        if (($series['generate_before_date'] ?? null) !== null) {
            $lastDate = min($lastDate, self::date($series['generate_before_date'], $zone)->modify('-1 day'));
        }
        $step = (int) $series['repeat_every'] * ($series['frequency'] === 'weekly' ? 7 : 1);
        $startDay = max($first, $today);
        $offset = (int) $first->diff($startDay)->days;
        $firstOffset = intdiv($offset + $step - 1, $step) * $step;

        for ($day = $first->modify("+{$firstOffset} days"); $day <= $lastDate; $day = $day->modify("+{$step} days")) {
            if ($series['frequency'] === 'weekdays' && !in_array((int)$day->format('N'), $personal['days'], true)) continue;
            if ($series['frequency'] === 'monthly' && (int)$day->format('j') !== min((int)$first->format('j'), (int)$day->format('t'))) continue;
            $slot = $day->format('Y-m-d') . substr($series['anchor_local'], 10);
            $conflict = null;
            try {
                $start = self::localDateTime(substr($slot, 0, 16), $zone);
            } catch (DomainException $e) {
                $start = new DateTimeImmutable($slot, $zone);
                $conflict = $e->getMessage();
            }
            if ($start < $now && empty($personal['all_day'])) {
                continue;
            }

            // Preserve elapsed minutes even when UTC offsets change during a lesson.
            $end = $start->setTimestamp($start->getTimestamp() + 60 * (int) $series['duration_minutes']);
            if (!empty($personal['all_day'])) {
                $end = $day->modify('+'.$personal['span'].' days')->setTime(0,0);
            }
            yield $slot => [self::utc($start), self::utc($end), $conflict];
        }
    }
}

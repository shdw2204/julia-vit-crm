<?php

declare(strict_types=1);

namespace App\Libraries\Analytics;

use App\Libraries\Calendar\Schedule;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

final class Scope
{
    public const FILTERS = ['student'=>'Ученик','preparation'=>'Подготовка','group'=>'Группа','subject'=>'Предмет','direction'=>'Направление'];
    public readonly array $filters;
    public readonly DateTimeImmutable $start;
    public readonly DateTimeImmutable $end;
    public readonly DateTimeImmutable $previous;
    public readonly string $period;

    public function __construct(public readonly BaseConnection $db, public readonly int $teacher,
        public readonly DateTimeZone $zone, array $input, array $forced = [], ?DateTimeImmutable $now = null)
    {
        $filters = [];
        foreach (self::FILTERS as $field=>$label) {
            $value = $forced[$field] ?? $input[$field] ?? '';
            if ((! is_string($value) && ! is_int($value)) || ! preg_match('/^[0-9]{0,18}$/D',(string) $value)) {
                throw new DomainException("Некорректный фильтр «{$label}».");
            }
            $filters[$field] = (int) $value;
        }
        $this->filters = $filters;
        $today = ($now ?? new DateTimeImmutable('now',$zone))->setTimezone($zone)->setTime(0,0);
        $period = $input['period'] ?? 'month';
        $this->period = is_string($period) ? $period : '';
        [$start,$end] = match ($period) {
            'today'=>[$today,$today->modify('+1 day')],
            'week'=>[$today->modify('monday this week'),$today->modify('monday this week')->modify('+1 week')],
            'month'=>[$today->modify('first day of this month'),$today->modify('first day of next month')],
            'quarter'=>[$first = $today->setDate((int) $today->format('Y'),1 + 3 * intdiv((int) $today->format('n') - 1,3),1),$first->modify('+3 months')],
            'year'=>[$today->setDate((int) $today->format('Y'),1,1),$today->setDate((int) $today->format('Y') + 1,1,1)],
            'custom'=>[$this->date($input['from'] ?? null),$this->date($input['through'] ?? null)->modify('+1 day')],
            default=>throw new DomainException('Выберите допустимый период.'),
        };
        $days = (int) $start->diff($end)->days;
        if ($start >= $end || $days > 366) {
            throw new DomainException('Период включает от 1 до 366 календарных дней.');
        }
        $this->start = $start;
        $this->end = $end;
        $this->previous = $start->modify("-$days days");
        $this->authorize();
    }

    private function date(mixed $value): DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D',$value)) {
            throw new DomainException('Укажите обе границы периода.');
        }
        return Schedule::date($value,$this->zone);
    }

    public function authorize(): void
    {
        foreach (['student','preparation','group'] as $name) {
            $id = $this->filters[$name];
            if (!$id) {
                continue;
            }
            $row = match ($name) {
                'student'=>$this->db->query('SELECT s.id FROM students s WHERE s.id=? AND (s.created_by=? OR EXISTS
                    (SELECT 1 FROM preparations p WHERE p.student_id=s.id AND p.created_by=?))',[$id,$this->teacher,$this->teacher]),
                'preparation'=>$this->db->query('SELECT id FROM preparations WHERE id=? AND created_by=?',[$id,$this->teacher]),
                'group'=>$this->db->query('SELECT 1 FROM group_memberships m JOIN preparations p ON p.id=m.preparation_id
                    WHERE m.group_id=? AND p.created_by=? LIMIT 1',[$id,$this->teacher]),
            };
            if ($row->getRowArray() === null) {
                throw PageNotFoundException::forPageNotFound();
            }
        }
    }

    public function owned(): array
    {
        $conditions = ['p.created_by=?'];
        $bind = [$this->teacher];
        foreach (['student'=>'student_id','preparation'=>'id','subject'=>'subject_id','direction'=>'direction_id'] as $name=>$column) {
            if ($this->filters[$name]) {
                $conditions[] = "p.$column=?";
                $bind[] = $this->filters[$name];
            }
        }
        return ['SELECT p.* FROM preparations p WHERE ' . implode(' AND ',$conditions),$bind];
    }

    public function groupAt(string $preparation, string $instant): string
    {
        $id = $this->filters['group'];
        return !$id ? '1=1' : "EXISTS (SELECT 1 FROM group_memberships gm WHERE gm.group_id=$id
            AND gm.preparation_id=$preparation AND gm.joined_at<=$instant AND (gm.left_at IS NULL OR gm.left_at>$instant))";
    }

    public function windows(bool $dates = false): array
    {
        $format = $dates ? static fn (DateTimeImmutable $value): string => $value->format('Y-m-d') : Schedule::utc(...);
        return [$format($this->start),$format($this->end),$format($this->previous)];
    }

    public function buckets(bool $dates = false): array
    {
        $format = $dates ? static fn (DateTimeImmutable $value): string => $value->format('Y-m-d') : Schedule::utc(...);
        $daily = !$dates && $this->start->diff($this->end)->days <= 14;
        $parts = [];
        $bind = [];
        for ($at = $this->start; $at < $this->end; $at = $next) {
            $next = min($this->end,$daily ? $at->modify('+1 day') : $at->modify('first day of next month'));
            $parts[] = 'SELECT ? AS label, ? AS lo, ? AS hi';
            array_push($bind,$at->format($daily ? 'd.m' : 'm.Y'),$format($at),$format($next));
        }
        return [implode(' UNION ALL ',$parts),$bind];
    }

    public function params(): array
    {
        return array_filter($this->filters) + ['period'=>$this->period,'from'=>$this->start->format('Y-m-d'),
            'through'=>$this->end->modify('-1 day')->format('Y-m-d')];
    }
}

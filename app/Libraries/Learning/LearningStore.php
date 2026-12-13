<?php

declare(strict_types=1);

namespace App\Libraries\Learning;

use App\Libraries\Notifications\NotificationEvents;
use App\Libraries\Notifications\NotificationStore;
use CodeIgniter\Database\BaseConnection;
use DomainException;
use RuntimeException;

final class LearningStore
{
    public function __construct(public readonly BaseConnection $db)
    {
    }

    public function transaction(callable $work): mixed
    {
        return (new NotificationStore($this->db))->transaction($work);
    }

    public function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    public function insert(string $table, array $values): int
    {
        if (! $this->db->table($table)->insert($values)) {
            throw new RuntimeException('Learning plan write failed.');
        }
        return (int) $this->db->insertID();
    }

    public function update(string $table, array $where, array $values): void
    {
        if (! $this->db->table($table)->where($where)->update($values)) {
            throw new RuntimeException('Learning plan update failed.');
        }
    }

    public function record(int $program, int $actor, string $action, ?array $before, array $after, ?int $assignment = null, ?string $node = null): int
    {
        return $this->insert('learning_history', [
            'program_id'=>$program,'assignment_id'=>$assignment,'node_key'=>$node,'actor_id'=>$actor,'action'=>$action,
            'before_state'=>$before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_state'=>json_encode($after, JSON_THROW_ON_ERROR),'occurred_at'=>$this->now(),
        ]);
    }

    public function notify(array $assignment, int $history, string $event): void
    {
        if (empty($assignment['student_user'])) return;
        (new NotificationEvents(new NotificationStore($this->db)))->learningPlan(
            (int) $assignment['student_user'], (int) $assignment['id'], $history, $event,
        );
    }

    public static function text(mixed $value, int $limit, bool $required = false): string
    {
        $text = is_string($value) ? trim($value) : '';
        if (($value !== null && ! is_string($value)) || ! mb_check_encoding($text, 'UTF-8')
            || mb_strlen($text) > $limit || ($required && $text === '')) {
            throw new DomainException("Проверьте текстовое поле. Допустимо до $limit символов.");
        }
        return $text;
    }

    public static function number(mixed $value, int $min = 1, int $max = PHP_INT_MAX): int
    {
        if ((! is_string($value) && ! is_int($value)) || ! preg_match('/^[0-9]{1,18}$/D',(string) $value)
            || (int) $value < $min || (int) $value > $max) {
            throw new DomainException('Укажите допустимое число.');
        }
        return (int) $value;
    }

    public static function key(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/^[a-f0-9]{32}$/D',$value)) {
            throw new DomainException('Форма устарела. Откройте её заново.');
        }
        return $value;
    }

    public static function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || ! preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D',$value,$parts)
            || ! checkdate((int) $parts[2],(int) $parts[3],(int) $parts[1])) {
            throw new DomainException('Укажите допустимую дату.');
        }
        return $value;
    }

    public static function dates(array $input): array
    {
        $start = self::date($input['start_date'] ?? null);
        $target = self::date($input['target_date'] ?? null);
        if ($start !== null && $target !== null && $start > $target) {
            throw new DomainException('Целевая дата должна быть после начала программы.');
        }
        return ['start_date'=>$start, 'target_date'=>$target];
    }
}

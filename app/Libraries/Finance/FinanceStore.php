<?php

namespace App\Libraries\Finance;

use App\Libraries\Calendar\Schedule;
use App\Libraries\UserTimeZone;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use RuntimeException;
use Throwable;

final class FinanceStore
{
    public private(set) string $today;
    private bool $useCrmZone = false;
    public readonly string $timestamp;

    public function __construct(public readonly BaseConnection $db, public private(set) DateTimeZone $zone, private readonly DateTimeImmutable $now)
    {
        $this->today = $now->setTimezone($zone)->format('Y-m-d');
        $this->timestamp = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    public static function connect(?BaseConnection $db = null, ?DateTimeImmutable $now = null): self
    {
        $db ??= db_connect();
        $zone = UserTimeZone::finance($db);
        $store = new self($db, $zone, $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $store->useCrmZone = true;
        return $store;
    }

    public function transaction(callable $change): mixed
    {
        if (! $this->db->transBegin()) {
            throw new RuntimeException('Cannot start finance transaction.');
        }
        try {
            // Calendar holds the same lock while writing participant decisions.
            $lock = $this->db->query('SELECT id FROM calendar_write_lock WHERE id = 1 FOR UPDATE');
            if ($lock === false || $lock->getRowArray() === null) {
                throw new RuntimeException('Calendar and finance write lock missing.');
            }
            if ($this->useCrmZone) {
                $this->zone = UserTimeZone::finance($this->db);
                $this->today = $this->now->setTimezone($this->zone)->format('Y-m-d');
            }
            $result = $change();
            if (! $this->db->transStatus() || ! $this->db->transCommit()) {
                throw new RuntimeException('Cannot commit finance transaction.');
            }
            return $result;
        } catch (Throwable $e) {
            $this->db->transRollback();
            $this->db->resetTransStatus();
            throw $e;
        }
    }

    public function request(int $actor, string $key, string $action, array $input, callable $change): int
    {
        if (! preg_match('/^[a-f0-9]{32}$/D', $key)) {
            throw new DomainException('Откройте свежую форму операции.');
        }
        ksort($input);
        $fingerprint = hash('sha256', json_encode([$action, $input], JSON_THROW_ON_ERROR));
        return $this->transaction(function () use ($actor, $key, $fingerprint, $change): int {
            if ($this->db->table('users')->where(['id' => $actor, 'role' => 'teacher', 'status' => 'active'])->countAllResults() !== 1) {
                throw new DomainException('Финансовая операция доступна преподавателю.');
            }
            $request = ['actor_id' => $actor, 'request_key' => $key];
            $previous = $this->db->table('finance_requests')->where($request)->get()->getRowArray();
            if ($previous !== null) {
                if (! hash_equals($previous['fingerprint'], $fingerprint)) {
                    throw new DomainException('Эта форма уже использована. Откройте новую форму операции.');
                }
                return (int) $previous['result_id'];
            }
            $result = $change();
            $this->insert('finance_requests', $request + ['fingerprint' => $fingerprint, 'result_id' => $result]);
            return $result;
        });
    }

    public function insert(string $table, array $row): int
    {
        if (! $this->db->table($table)->insert($row)) {
            throw new RuntimeException('Finance insert failed.');
        }
        return (int) $this->db->insertID();
    }

    public function update(string $table, array $where, array $update): void
    {
        if (! $this->db->table($table)->where($where)->update($update)) {
            throw new RuntimeException('Finance update failed.');
        }
    }

    public function row(string $table, int $id): array
    {
        $row = $this->db->table($table)->where('id', $id)->get()->getRowArray();
        if ($row === null) {
            throw new DomainException('Запись не найдена.');
        }
        return $row;
    }

    public function event(string $kind, ?int $actor, string $reason, array $values = []): int
    {
        if (isset($values['details'])) {
            $values['details'] = $this->json($values['details']);
        }
        $ledger = $this->insert('finance_ledger', $values + [
            'kind' => $kind, 'actor_id' => $actor, 'reason' => $reason,
            'occurred_at' => $this->timestamp, 'effective_on' => $this->today,
        ]);
        (new \App\Libraries\Notifications\NotificationEvents(new \App\Libraries\Notifications\NotificationStore($this->db)))
            ->finance($ledger, $kind, $values);
        return $ledger;
    }

    public function notice(int $preparation, int $event, string $kind, ?int $remaining = null): void
    {
        $this->insert('finance_notifications', [
            'preparation_id' => $preparation, 'ledger_id' => $event, 'kind' => $kind, 'remaining' => $remaining,
        ]);
        if ($kind === 'remaining' && $remaining !== null) {
            (new \App\Libraries\Notifications\NotificationEvents(new \App\Libraries\Notifications\NotificationStore($this->db)))
                ->remaining($preparation, $event, $remaining);
        }
    }

    public function text(array $input, string $field, int $limit = 255): string
    {
        $text = trim($input[$field] ?? '');
        if ($text === '' || ! mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > $limit) {
            throw new DomainException(match ($field) {
                'reason' => 'Укажите основание операции.',
                'name' => 'Укажите название тарифа или пакета.',
                default => 'Проверьте текстовое поле операции.',
            });
        }
        return $text;
    }

    public function integer(array $input, string $key, int $max = PHP_INT_MAX): int
    {
        $value = filter_var($input[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
        if ($value === false) {
            throw new DomainException('Выберите запись и укажите целое положительное количество.');
        }
        return $value;
    }

    public function date(string $date): string
    {
        $parsed = Schedule::date($date, $this->zone);
        if ((int) $parsed->format('Y') > 9899) {
            throw new DomainException('Укажите допустимую дату.');
        }
        return $parsed->format('Y-m-d');
    }

    public function addDays(string $date, int $days): string
    {
        return (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify("+{$days} days")->format('Y-m-d');
    }

    public function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}

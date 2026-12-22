<?php

namespace App\Libraries\Finance;

use App\Libraries\Ownership;
use DomainException;
use RuntimeException;

final class Payments
{
    public function __construct(private FinanceStore $store)
    {
    }

    public static function receiptPrice(array $terms, int $count): int
    {
        return $count === (int)$terms['package_count'] && $terms['package_cents'] !== null
                ? (int)$terms['package_cents'] : $count*(int)$terms['unit_cents'];
    }

    public function draft(array $input, int $actor, bool $robokassaTest = false): int
    {
        $access = new Ownership($this->store->db);
        $access->teacher($actor);
        if (!$robokassaTest && isset($input['preparation_id'])) {
            $pid = $this->store->integer($input,'preparation_id');
            $count = $this->store->integer($input,'quantity',10000);
            $comment = trim($input['comment'] ?? '');
            if (mb_strlen($comment)>500) throw new DomainException('Комментарий длиннее 500 символов.');
            $access->requirePreparation($pid,$actor);
            $terms = $this->store->db->query('SELECT p.student_id,c.* FROM preparations p JOIN teaching_conditions c
                ON c.preparation_id=p.id WHERE p.id=? AND p.created_by=? FOR UPDATE',[$pid,$actor])->getRowArray();
            if (!$terms) throw new DomainException('Заполните стоимость в подготовке.');
            $sum = self::receiptPrice($terms, $count);
            if ($sum<=0) throw new DomainException('Для этого количества занятий нет цены. Проверьте подготовку.');
            $credit = array_sum(array_column((new PackageBalance($this->store))->transferable($pid,$actor),'cents'));
            $sum -= min($sum,$credit);
            if ($sum <= 0) throw new DomainException('Пакет полностью покрыт сохранёнными средствами. Создайте пакет без нового платежа.');
            $input = ['student_id'=>(string)$terms['student_id'],'amount'=>\App\Libraries\Teaching::rubles($sum),
                'received_on'=>$this->store->today];
        }
        $student = null;
        if (($input['student_id'] ?? '') !== '') {
            $student = $this->store->integer($input, 'student_id');
            $access->require('students', $student, "owned.created_by=$actor");
        }
        $date = $this->store->date($input['received_on'] ?? '');
        $amount = Money::cents($input['amount'] ?? '');
        if ($date > $this->store->today || $amount <= 0) {
            throw new DomainException('Укажите положительную сумму и дату уже поступившей оплаты.');
        }
        $reference = null;
        if (trim($input['reference'] ?? '') !== '') {
            $reference = $this->store->text($input, 'reference', 120);
            if (! $robokassaTest && str_starts_with(strtoupper($reference), 'RK-TEST:')) {
                throw new DomainException('Этот префикс зарезервирован для тестовых оплат Robokassa.');
            }
            if ($this->store->db->table('finance_payments')->where('reference', $reference)->countAllResults()) {
                throw new DomainException('Оплата с этим номером Robokassa уже зарегистрирована.');
            }
        }
        $payment = $this->store->insert('finance_payments', [
            'student_id' => $student, 'received_on' => $date, 'amount_cents' => $amount, 'reference' => $reference,
            'created_by' => $actor, 'created_at' => $this->store->timestamp,
        ]);
        if (isset($pid)) {
            if (!$this->store->db->table('teacher_receipts')->insert(['payment_id'=>$payment,'preparation_id'=>$pid,
                'quantity'=>$count,'comment'=>$comment])) throw new RuntimeException('Receipt write failed.');
        }
        return $payment;
    }

    public function confirm(int $id, int $actor, string $reason = 'Ручное подтверждение поступления Robokassa.'): int
    {
        (new Ownership($this->store->db))->require('finance_payments', $id, FinanceOwnership::payment('owned', $actor));
        $payment = $this->store->row('finance_payments', $id);
        if ($payment['confirmed_at'] !== null) {
            return $id;
        }
        $this->store->update('finance_payments', ['id' => $id], [
            'confirmed_at' => $this->store->timestamp, 'confirmed_by' => $actor,
        ]);
        $this->store->event('received', $actor, $reason, [
            'payment_id' => $id, 'amount_cents' => (int) $payment['amount_cents'], 'effective_on' => $payment['received_on'],
        ]);
        return $id;
    }

    public function deleteDraft(int $id, int $actor, string $reason): int
    {
        (new Ownership($this->store->db))->require('finance_payments', $id, FinanceOwnership::payment('owned', $actor));
        $payment = $this->store->row('finance_payments', $id);
        $db = $this->store->db;
        if ($payment['confirmed_at'] !== null || $db->table('finance_allocations')->where('payment_id', $id)->countAllResults()) {
            throw new DomainException('Удалить можно только неиспользованный черновик оплаты.');
        }
        $event = $this->store->event('draft_deleted', $actor, $reason, ['details' => $payment]);
        if (! $db->table('finance_payments')->where('id', $id)->delete()) {
            throw new RuntimeException('Payment draft could not be deleted.');
        }
        return $event;
    }

    public function allocate(int $id, int $preparation, int $amount, int $actor, string $reason): int
    {
        (new Ownership($this->store->db))->require('finance_payments', $id, FinanceOwnership::payment('owned', $actor));
        $this->confirmed($id);
        (new Ownership($this->store->db))->requirePreparation($preparation, $actor);
        $balance = $this->paymentBalance($id, $actor);
        if ($amount <= 0 || $amount > $balance['received'] - $balance['allocated']) {
            throw new DomainException('Сумма превышает нераспределённый остаток оплаты или равна нулю.');
        }
        $data = ['payment_id' => $id, 'preparation_id' => $preparation, 'amount_cents' => $amount];
        $allocation = $this->store->insert('finance_allocations', $data);
        $this->store->event('allocated', $actor, $reason, $data + ['allocation_id' => $allocation]);
        return $allocation;
    }

    public function correct(int $id, int $netAmount, int $actor, string $reason): int
    {
        (new Ownership($this->store->db))->require('finance_payments', $id, FinanceOwnership::payment('owned', $actor));
        $this->confirmed($id);
        $balance = $this->paymentBalance($id, $actor);
        $delta = $netAmount - $balance['received'];
        if ($netAmount < $balance['allocated'] || $delta === 0) {
            throw new DomainException('Укажите отличающуюся итоговую сумму не ниже уже распределённой.');
        }
        return $this->store->event('receipt_correction', $actor, $reason, [
            'payment_id' => $id, 'amount_cents' => $delta,
            'details' => ['before_cents' => $balance['received'], 'after_cents' => $netAmount],
        ]);
    }

    public function reverseAllocation(int $id, int $actor, string $reason): int
    {
        (new Ownership($this->store->db))->require('finance_allocations', $id, FinanceOwnership::allocation('owned', $actor));
        $allocation = $this->store->row('finance_allocations', $id);
        $ledger = $this->store->db->table('finance_ledger');
        $event = $ledger->where(['kind' => 'allocated', 'allocation_id' => $id])->get()->getRowArray();
        if ($event === null) {
            throw new RuntimeException('Allocation has no ledger event.');
        }
        $previous = $ledger->where('reverses_id', $event['id'])->get()->getRowArray();
        if ($previous !== null) {
            return (int) $previous['id'];
        }
        if ($this->used($id) !== 0) {
            throw new DomainException('Перед отменой распределения освободите средства в связанных пакетах.');
        }
        return $this->store->event('allocation_reversed', $actor, $reason, [
            'payment_id' => $allocation['payment_id'], 'allocation_id' => $id, 'preparation_id' => $allocation['preparation_id'],
            'amount_cents' => -(int) $allocation['amount_cents'], 'reverses_id' => $event['id'],
        ]);
    }

    public function paymentBalance(int $id, ?int $teacher = null): array
    {
        if ($teacher !== null || ! is_cli()) {
            (new Ownership($this->store->db))->require('finance_payments', $id, FinanceOwnership::payment('owned', $teacher ?? 0));
        }
        $row = $this->store->db->query(<<<'SQL'
SELECT COALESCE(SUM(IF(kind IN ('received','receipt_correction'), amount_cents, 0)),0) AS received,
       COALESCE(SUM(IF(kind IN ('allocated','allocation_reversed'), amount_cents, 0)),0) AS allocated
FROM finance_ledger WHERE payment_id = ?
SQL, [$id])->getRowArray();
        return ['received' => (int) $row['received'], 'allocated' => (int) $row['allocated']];
    }

    public function availableAllocations(int $preparation, ?int $teacher = null): array
    {
        $scope = $teacher === null ? '1=1' : FinanceOwnership::payment('p', $teacher);
        return $this->store->db->query(<<<SQL
SELECT a.id, a.amount_cents - COALESCE((
    SELECT SUM(f.amount_cents) FROM finance_funding f JOIN finance_packages k ON k.id=f.package_id
    WHERE f.allocation_id=a.id AND k.voided_at IS NULL
),0) AS available
FROM finance_allocations a
JOIN finance_payments p ON p.id=a.payment_id
WHERE a.preparation_id=? AND ($scope)
AND NOT EXISTS (SELECT 1 FROM finance_ledger l WHERE l.allocation_id=a.id AND l.kind='allocation_reversed')
ORDER BY p.received_on, a.id
SQL, [$preparation])->getResultArray();
    }

    private function used(int $allocation): int
    {
        $sum = $this->store->db->table('finance_funding f')->selectSum('f.amount_cents', 'amount')
            ->join('finance_packages p', 'p.id=f.package_id')
            ->where('p.voided_at', null)->where('f.allocation_id', $allocation)->get()->getRowArray();
        return (int) $sum['amount'];
    }

    private function confirmed(int $id): void
    {
        if ($this->store->row('finance_payments', $id)['confirmed_at'] === null) {
            throw new DomainException('Сначала подтвердите оплату.');
        }
    }
}


<?php

namespace App\Libraries\Finance;

use App\Libraries\Ownership;
use App\Libraries\ListPage;
use DateTimeImmutable;

final class FinanceRead
{
    public function __construct(private FinanceStore $store, private ?int $teacher = null)
    {
    }

    public function totals(): array
    {
        $states = self::packageStatesSql($this->teacher);
        $ledger = $this->teacher === null ? '1=1' : FinanceOwnership::ledger('l', $this->teacher);
        $cash = self::netSql('receipt');
        $earned = self::netSql('lesson');
        $count = PackageBalance::count('k.id');
        $money = PackageBalance::money('k.id');
        $retained = PackageBalance::residual('k.id');
        return $this->store->db->query(<<<SQL
WITH package_states AS ($states), stock AS (
    SELECT $count AS unused, $money AS cents, $retained AS retained,
        k.frozen, (NOT k.frozen AND COALESCE(k.expires_before <= ?,0)) AS expired
    FROM package_states k
), cash AS (
    SELECT $cash AS received, $earned AS earned
    FROM finance_ledger l WHERE $ledger
)
SELECT cash.*,
    (SELECT COALESCE(SUM(unused),0) FROM stock WHERE NOT expired) AS remaining_lessons,
    (SELECT COALESCE(SUM(unused),0) FROM stock WHERE frozen) AS frozen_lessons,
    (SELECT COALESCE(SUM(IF(expired,retained,cents)),0) FROM stock) AS remaining_cents,
    (SELECT COALESCE(SUM(retained),0) FROM stock) AS retained_cents,
    (SELECT COALESCE(SUM(cents-retained),0) FROM stock WHERE expired) AS expired_cents
FROM cash
SQL, array_fill(0, 3, $this->store->today))->getRowArray();
    }

    /** System diagnostics may be truncated. Show only samples associated with this teacher's records. */
    public function latestCheck(): ?array
    {
        if ($this->teacher === null) {
            return null;
        }
        $db = $this->store->db;
        $check = $db->table('finance_checks')->select('checked_at,issues')->orderBy('id','DESC')->get(1)->getRowArray();
        if ($check === null) {
            return null;
        }
        $teacher = $this->teacher;
        $sources = [
            'receipts' => ['finance_payments', 'id', FinanceOwnership::payment('x',$teacher)],
            'allocations' => ['finance_allocations', 'id', FinanceOwnership::allocation('x',$teacher)],
            'packages' => ['finance_packages', 'id', FinanceOwnership::package('x',$teacher)],
            'slot_costs' => ['finance_packages', 'package_id', FinanceOwnership::package('x',$teacher)],
            'debits' => ['finance_ledger', 'id', FinanceOwnership::ledger('x',$teacher)],
            'residuals' => ['finance_packages','id',FinanceOwnership::package('x',$teacher)],
            'slot_links' => ['finance_packages', 'package_id', FinanceOwnership::package('x',$teacher)],
            'reversals' => ['finance_ledger', 'id', FinanceOwnership::ledger('x',$teacher)],
        ];
        $issues = [];
        foreach (json_decode($check['issues'], true, flags: JSON_THROW_ON_ERROR) as $kind => $issue) {
            if (! isset($sources[$kind])) {
                continue;
            }
            [$table,$field,$scope] = $sources[$kind];
            $ids = array_unique(array_map('intval', array_column($issue['rows'], $field)));
            if ($ids === []) {
                continue;
            }
            $rows = $db->table("$table x")->select('x.id')->whereIn('x.id',$ids)
                ->where($scope,null,false)->get()->getResultArray();
            $visible = array_flip(array_map('intval', array_column($rows,'id')));
            foreach ($issue['rows'] as $row) {
                if (isset($visible[(int) $row[$field]])) {
                    $issues[$kind][] = $row;
                }
            }
        }
        return ['checked_at'=>$check['checked_at'],'issues'=>$issues];
    }

    public static function netSql(string $category): string
    {
        $kinds = match ($category) {
            'receipt'=>"'received','receipt_correction'",
            'allocation'=>"'allocated','allocation_reversed'",
            'lesson'=>"'debit','return'",
        };
        return "COALESCE(SUM(CASE WHEN l.kind IN ($kinds) THEN l.amount_cents END),0)";
    }

    public static function packageStatesSql(?int $teacher = null): string
    {
        $scope = $teacher === null ? '1=1' : FinanceOwnership::package('k', $teacher);
        return <<<SQL
    SELECT k.id, k.preparation_id,
      f.starts_on IS NOT NULL AND (f.scheduled_end_before IS NULL OR f.scheduled_end_before > ?) AS frozen,
      CASE WHEN f.starts_on IS NOT NULL AND f.scheduled_end_before <= ?
           THEN DATE_ADD(k.expires_before, INTERVAL DATEDIFF(f.scheduled_end_before,f.starts_on) DAY)
           ELSE k.expires_before END AS expires_before
    FROM finance_packages k LEFT JOIN finance_freezes f ON f.open_package_id=k.id
    WHERE k.voided_at IS NULL AND ($scope)
SQL;
    }

    public static function availableCreditSql(): string
    {
        return <<<'SQL'
a.amount_cents - COALESCE((
    SELECT SUM(f.amount_cents) FROM finance_funding f JOIN finance_packages k ON k.id=f.package_id
    WHERE f.allocation_id=a.id AND k.voided_at IS NULL
),0)
SQL;
    }

    public function packages(?int $student = null, ?ListPage $page = null, bool $expired = false): array
    {
        $money = PackageBalance::money('k.id');
        $count = PackageBalance::count('k.id');
        $residual = PackageBalance::residual('k.id');
        $query = $this->store->db->table('finance_packages k')->select(
            "k.*, p.student_id, s.full_name, sub.name AS subject, f.starts_on AS frozen_since, f.scheduled_end_before,
            $count AS unused_lessons, $money AS unused_cents, $residual AS retained_cents",
            false
        )->join('preparations p', 'p.id=k.preparation_id')->join('students s', 's.id=p.student_id')
            ->join('subjects sub', 'sub.id=p.subject_id')->join('finance_freezes f', 'f.open_package_id=k.id', 'left');
        if ($this->teacher !== null) {
            $query->where(FinanceOwnership::package('k', $this->teacher), null, false);
        }
        if ($student !== null) {
            $query->where('s.id', $student)->where(FinanceOwnership::package('k','s.created_by'),null,false);
        }
        if ($expired) {
            $today = $this->store->db->escape($this->store->today);
            $query->where("k.voided_at IS NULL AND (f.starts_on IS NULL OR f.scheduled_end_before <= $today)
                AND CASE WHEN f.starts_on IS NOT NULL THEN
                    DATE_ADD(k.expires_before, INTERVAL DATEDIFF(f.scheduled_end_before,f.starts_on) DAY)
                    ELSE k.expires_before END <= $today", null, false);
        }
        $rows = $query->orderBy('k.purchased_at', 'DESC')->orderBy('k.id', 'DESC')
            ->get($page?->limit(), $page?->offset() ?? 0)->getResultArray();
        if ($page !== null) {
            $rows = $page->take($rows);
        }
        foreach ($rows as &$row) {
            $due = $row['scheduled_end_before'];
            $frozen = $row['frozen_since'] !== null && ($due === null || $due > $this->store->today);
            $expiry = $row['expires_before'];
            if ($row['frozen_since'] !== null && ! $frozen && $expiry !== null) {
                $days = (int) (new DateTimeImmutable($row['frozen_since']))->diff(new DateTimeImmutable($due))->days;
                $expiry = $this->store->addDays($expiry, $days);
            }
            $row['display_expiry'] = $expiry === null ? null : (new DateTimeImmutable($expiry))->modify('-1 day')->format('Y-m-d');
            $row['state'] = match (true) {
                $row['voided_at'] !== null => 'voided',
                $frozen => 'frozen',
                $expiry !== null && $expiry <= $this->store->today => 'expired',
                (int) $row['unused_lessons'] === 0 => 'used',
                $row['activated_on'] === null => 'ready',
                default => 'active',
            };
        }
        unset($row);
        return $rows;
    }

    public function studentBalances(int $student): array
    {
        $scope = FinanceOwnership::package('original', 'card.created_by');
        $states = self::packageStatesSql();
        $today = $this->store->today;
        $rows = $this->store->db->query(<<<SQL
WITH package_states AS ($states)
SELECT k.preparation_id, COUNT(*) AS remaining
FROM preparations p JOIN students card ON card.id=p.student_id JOIN package_states k ON k.preparation_id=p.id
JOIN finance_packages original ON original.id=k.id
JOIN finance_slots s ON s.package_id=k.id
WHERE p.student_id=? AND ($scope) AND s.active_debit_id IS NULL AND NOT k.frozen
AND (k.expires_before IS NULL OR k.expires_before>?)
GROUP BY k.preparation_id
SQL, [$today, $today, $student, $today])->getResultArray();
        return array_column($rows, 'remaining', 'preparation_id');
    }

    /** Monetary balance includes conserved money from consumed slots, including exhausted packages. */
    public function studentMoneyBalances(int $student): array
    {
        $scope = FinanceOwnership::package('original', 'card.created_by');
        if ($this->teacher !== null) {
            $scope .= ' AND (' . FinanceOwnership::package('original', $this->teacher) . ')';
        }
        $states = self::packageStatesSql();
        $today = $this->store->today;
        $amount = PackageBalance::available('k.id','NOT k.frozen AND COALESCE(k.expires_before<=?,0)');
        $rows = $this->store->db->query(<<<SQL
WITH package_states AS ($states)
SELECT k.preparation_id, SUM($amount) AS cents
FROM preparations p JOIN students card ON card.id=p.student_id JOIN package_states k ON k.preparation_id=p.id
JOIN finance_packages original ON original.id=k.id
WHERE p.student_id=? AND ($scope)
GROUP BY k.preparation_id
SQL, [$today,$today,$today,$student])->getResultArray();
        return array_column($rows,'cents','preparation_id');
    }

    /** Only the teacher's own preparations, using the same definitions as the finance summary. */
    public function preparationBalances(array $ids): array
    {
        if ($this->teacher === null || $ids === []) return [];
        $ids = array_unique(array_map('intval',$ids));
        $ids = implode(',', $ids);
        $states = self::packageStatesSql($this->teacher);
        $today = $this->store->today;
        $count = PackageBalance::count('k.id');
        $retained = PackageBalance::residual('k.id');
        $amount = PackageBalance::available('k.id','NOT k.frozen AND COALESCE(k.expires_before<=?,0)');
        $rows = $this->store->db->query(<<<SQL
WITH package_states AS ($states)
SELECT k.preparation_id,
    SUM(IF(NOT k.frozen AND (k.expires_before IS NULL OR k.expires_before>?),$count,0)) AS lessons,
    SUM($amount) AS cents, SUM($retained) AS retained_cents
FROM package_states k WHERE k.preparation_id IN ($ids)
GROUP BY k.preparation_id
SQL, [$today,$today,$today,$today])->getResultArray();
        return array_column($rows,null,'preparation_id');
    }

    /** Read-only net lesson income for a preparation, group or the entire teacher account. */
    public function cardIncome(?int $preparation = null, ?int $group = null): array
    {
        if ($this->teacher === null) return ['total'=>0,'month_sum'=>0];
        $db = $this->store->db;
        $query = $db->table('finance_ledger l')->select(self::netSql('lesson').' AS total',false)
            ->select("COALESCE(SUM(CASE WHEN l.kind IN ('debit','return') AND l.effective_on BETWEEN "
                .$db->escape(substr($this->store->today,0,7).'-01').' AND '.$db->escape($this->store->today)
                ." THEN l.amount_cents END),0) AS month_sum",false)
            ->where(FinanceOwnership::ledger('l',$this->teacher),null,false);
        if ($preparation !== null) $query->where('l.preparation_id',$preparation);
        if ($group !== null) {
            $query->join('calendar_entries e','e.id=l.entry_id')
                ->where('e.group_id',$group)->where(Ownership::lesson('e',$this->teacher),null,false);
        }
        return $query->get()->getRowArray();
    }

    /** Existing receipt options, shared by every entry point to the unchanged payment form. */
    public function receiptOptions(array $preparations = []): array
    {
        if ($this->teacher === null) return [];
        $scope = Ownership::preparation('p',$this->teacher);
        $packageScope = FinanceOwnership::package('k',$this->teacher);
        $retained = PackageBalance::residual('k.id');
        $query = $this->store->db->table('preparations p')
            ->select("p.id,p.student_id,p.format,p.exam_year,s.full_name,sub.name AS subject,d.name AS direction,
                c.unit_cents,c.package_count,c.package_cents,
                (SELECT COALESCE(SUM($retained),0) FROM finance_packages k WHERE k.preparation_id=p.id
                    AND k.voided_at IS NULL AND ($packageScope)) AS retained_cents",false)
            ->join('students s','s.id=p.student_id')->join('subjects sub','sub.id=p.subject_id')
            ->join('directions d','d.id=p.direction_id')->join('teaching_conditions c','c.preparation_id=p.id')
            ->where($scope,null,false)->groupStart()->where('c.unit_cents >',0)->orWhere('c.package_cents >',0)->groupEnd();
        if ($preparations) $query->whereIn('p.id',array_unique(array_map('intval',$preparations)));
        $options = $query->orderBy('s.full_name')->orderBy('p.exam_year')->get()->getResultArray();
        if ($options) {
            $options[0]['rates'] = array_map(static fn($t) => [(int)$t['id'], (int)$t['lesson_count'],
                (int)$t['price_cents'], (int)$t['validity_days']], $this->tariffs(currentOnly:true));
        }
        return $options;
    }

    public function preparations(?int $student = null, ?ListPage $pager = null): array
    {
        $query = $this->store->db->table('preparations p')
            ->select('p.id, p.status, p.format, p.exam_year, s.full_name, sub.name AS subject, d.name AS direction')
            ->join('students s', 's.id=p.student_id')->join('subjects sub', 'sub.id=p.subject_id')
            ->join('directions d', 'd.id=p.direction_id');
        if ($this->teacher !== null) {
            $query->where(Ownership::preparation('p', $this->teacher), null, false);
        }
        if ($student !== null) {
            $query->where('p.student_id', $student);
        }
        return $query->orderBy('s.full_name')->orderBy('sub.name')->orderBy('p.id')
            ->get($pager?->limit(), $pager?->offset() ?? 0)->getResultArray();
    }

    public function payments(bool $unallocated, int $before): array
    {
        $scope = $this->teacher === null ? '1=1' : FinanceOwnership::payment('p', $this->teacher);
        $sql = <<<SQL
SELECT p.*, s.full_name, CASE WHEN p.confirmed_at IS NULL THEN NULL ELSE
COALESCE((SELECT SUM(l.amount_cents) FROM finance_ledger l WHERE l.payment_id=p.id
  AND l.kind IN ('received','receipt_correction')),0) END AS net_received,
COALESCE((SELECT SUM(l.amount_cents) FROM finance_ledger l WHERE l.payment_id=p.id
  AND l.kind IN ('allocated','allocation_reversed')),0) AS allocated
FROM finance_payments p LEFT JOIN students s ON s.id=p.student_id
WHERE p.id < ? AND ($scope)
SQL;
        if ($unallocated) {
            $sql .= ' HAVING net_received > allocated';
        }
        return $this->store->db->query($sql . ' ORDER BY p.id DESC LIMIT 51', [$before])->getResultArray();
    }

    public function paymentAllocations(int $payment, ListPage $page): array
    {
        if ($this->teacher !== null) {
            (new Ownership($this->store->db))->require('finance_payments', $payment, FinanceOwnership::payment('owned', $this->teacher));
        }
        return $this->store->db->query(<<<'SQL'
SELECT a.*, s.full_name, sub.name AS subject,
EXISTS (SELECT 1 FROM finance_ledger l WHERE l.allocation_id=a.id AND l.kind='allocation_reversed') AS reversed,
COALESCE((SELECT SUM(f.amount_cents) FROM finance_funding f JOIN finance_packages k ON k.id=f.package_id
    WHERE f.allocation_id=a.id AND k.voided_at IS NULL),0) AS used
FROM finance_allocations a JOIN preparations p ON p.id=a.preparation_id
JOIN students s ON s.id=p.student_id JOIN subjects sub ON sub.id=p.subject_id
WHERE a.payment_id=? ORDER BY a.id LIMIT ? OFFSET ?
SQL, [$payment,$page->limit(),$page->offset()])->getResultArray();
    }

    public function credits(): array
    {
        $available = self::availableCreditSql();
        $scope = $this->teacher === null ? '1=1' : FinanceOwnership::allocation('a', $this->teacher);
        $rows = $this->store->db->query(<<<SQL
SELECT a.preparation_id,SUM($available) AS available
FROM finance_allocations a
WHERE ($scope) AND NOT EXISTS (SELECT 1 FROM finance_ledger l WHERE l.allocation_id=a.id AND l.kind='allocation_reversed')
GROUP BY a.preparation_id
SQL)->getResultArray();
        return array_column($rows, 'available', 'preparation_id');
    }

    public function tariffs(?ListPage $page = null, bool $currentOnly = false): array
    {
        $scope = $this->teacher === null ? '1=1' : 'm.teacher_id=' . $this->teacher;
        $superseded = 'EXISTS (SELECT 1 FROM finance_tariffs newer WHERE newer.previous_id=t.id)';
        $query = $this->store->db->table('finance_tariffs t')->select("t.*, $superseded AS superseded", false)
            ->join('finance_tariff_owners m', 'm.tariff_id=t.id')->where($scope, null, false);
        if ($currentOnly) {
            $query->where("NOT $superseded", null, false);
        }
        return $query->orderBy('t.id', 'DESC')->get($page?->limit(), $page?->offset() ?? 0)->getResultArray();
    }

    public function journal(int $before, ?int $student = null): array
    {
        $query = $this->store->db->table('finance_ledger l')
            ->select("l.*, u.email AS actor_email,
                l.kind='debit' AND EXISTS (SELECT 1 FROM finance_slots x WHERE x.active_debit_id=l.id) AS refundable", false)
            ->join('users u', 'u.id=l.actor_id', 'left')->where('l.id <', $before);
        if ($this->teacher !== null) {
            $query->where(FinanceOwnership::ledger('l', $this->teacher), null, false);
        }
        if ($student !== null) {
            $query->join('preparations p', 'p.id=l.preparation_id')->where('p.student_id', $student)
                ->where(FinanceOwnership::ledger('l','p.created_by'),null,false)
                ->whereIn('l.kind', ['debit', 'return', 'freeze', 'thaw', 'extension', 'expiry']);
        }
        return $query->orderBy('l.id', 'DESC')->get(51)->getResultArray();
    }

    public function waiting(int $after = 0): array
    {
        $query = $this->store->db->table('calendar_participants cp')
            ->select('cp.id, cp.entry_id, cp.preparation_id, cp.attendance, ce.title, ce.starts_at, s.full_name')
            ->join('calendar_entries ce', 'ce.id=cp.entry_id')->join('students s', 's.id=cp.student_id')
            ->join('finance_slots x', 'x.active_participant_id=cp.id', 'left')->where('x.package_id', null)
            ->whereIn('cp.charge_decision', ['charge','half'])->whereIn('ce.status', ['confirmed', 'cancelled'])
            ->where('cp.id >', $after)->orderBy('cp.id');
        if ($this->teacher !== null) {
            $query->where(Ownership::lesson('ce', $this->teacher), null, false);
        }
        return $query->get(51)->getResultArray();
    }

    public function notifications(int $student): array
    {
        return $this->store->db->table('finance_notifications n')
            ->select('n.*, l.package_id, l.effective_on, l.details')
            ->join('finance_ledger l', 'l.id=n.ledger_id')->join('preparations p', 'p.id=n.preparation_id')
            ->where('p.student_id', $student)->where(self::studentNoticeScope(),null,false)->orderBy('n.read_at')->orderBy('n.id', 'DESC')->get(50)->getResultArray();
    }
    public static function studentNoticeScope(): string
    {
        return 'l.preparation_id=p.id AND (' . FinanceOwnership::ledger('l','p.created_by') . ')';
    }
}



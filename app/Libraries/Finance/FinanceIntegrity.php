<?php

namespace App\Libraries\Finance;

use RuntimeException;

final class FinanceIntegrity
{
    public function __construct(private FinanceStore $store)
    {
    }

    public function daily(): array
    {
        if (!is_cli()) {
            throw new RuntimeException('Общая сверка доступна системной команде.');
        }
        return $this->store->transaction(function (): array {
            $issues = $this->inspect();
            if ($issues === []) {
                (new Packages($this->store))->maintain();
                $issues = $this->inspect();
            }
            $this->store->insert('finance_checks', [
                'checked_at' => $this->store->timestamp, 'issues' => $this->store->json($issues),
            ]);
            return $issues;
        });
    }

    private function inspect(): array
    {
        $queries = [
            'receipts' => <<<'SQL'
SELECT p.id FROM finance_payments p
LEFT JOIN finance_ledger l ON l.payment_id=p.id
GROUP BY p.id, p.confirmed_at, p.amount_cents
HAVING COUNT(IF(l.kind='received',1,NULL)) <> (p.confirmed_at IS NOT NULL)
   OR (p.confirmed_at IS NOT NULL AND COALESCE(SUM(IF(l.kind='received',l.amount_cents,0)),0) <> p.amount_cents)
   OR (p.confirmed_at IS NULL AND COUNT(l.id)>0)
   OR SUM(IF(l.kind IN ('allocated','allocation_reversed'), l.amount_cents, 0)) < 0
   OR SUM(IF(l.kind IN ('received','receipt_correction','allocated','allocation_reversed'),
        IF(l.kind IN ('allocated','allocation_reversed'),-l.amount_cents,l.amount_cents),0)) < 0
SQL,
            'allocations' => <<<'SQL'
SELECT a.id FROM finance_allocations a
WHERE (SELECT COUNT(*) FROM finance_ledger l WHERE l.allocation_id=a.id AND l.kind='allocated'
    AND l.payment_id=a.payment_id AND l.preparation_id=a.preparation_id AND l.amount_cents=a.amount_cents) <> 1
OR COALESCE((SELECT SUM(f.amount_cents) FROM finance_funding f JOIN finance_packages k ON k.id=f.package_id
    WHERE f.allocation_id=a.id AND k.voided_at IS NULL),0) >
    IF(EXISTS(SELECT 1 FROM finance_ledger l WHERE l.allocation_id=a.id AND l.kind='allocation_reversed'),0,a.amount_cents)
SQL,
            'packages' => <<<'SQL'
SELECT k.id FROM finance_packages k
WHERE (SELECT COUNT(*) FROM finance_slots s WHERE s.package_id=k.id) <> k.lesson_count
 OR (SELECT COALESCE(SUM(s.amount_cents),0) FROM finance_slots s WHERE s.package_id=k.id) <> k.price_cents
 OR (SELECT COALESCE(SUM(f.amount_cents),0) FROM finance_funding f WHERE f.package_id=k.id)
    + (SELECT COALESCE(SUM(t.amount_cents),0) FROM finance_residual_funding t WHERE t.package_id=k.id) <> k.price_cents
 OR (SELECT COUNT(*) FROM finance_ledger l WHERE l.package_id=k.id AND l.kind='package_created'
     AND l.amount_cents=k.price_cents AND l.lesson_count=k.lesson_count) <> 1
 OR (SELECT COUNT(*) FROM finance_ledger l WHERE l.package_id=k.id AND l.kind='package_voided') <> (k.voided_at IS NOT NULL)
 OR (k.activated_on IS NULL) <> (NOT EXISTS (SELECT 1 FROM finance_ledger l WHERE l.package_id=k.id AND l.kind='debit'))
 OR (k.activated_on IS NOT NULL AND k.activated_on <> (SELECT MIN(l.effective_on) FROM finance_ledger l
       WHERE l.package_id=k.id AND l.kind='debit'))
SQL,
            'slot_costs' => <<<'SQL'
SELECT s.package_id, s.slot_no FROM finance_slots s JOIN finance_packages k ON k.id=s.package_id
WHERE s.slot_no > k.lesson_count OR s.amount_cents <> (k.price_cents DIV k.lesson_count)
     + (s.slot_no <= MOD(k.price_cents,k.lesson_count))
SQL,
            'debits' => <<<'SQL'
SELECT l.id FROM finance_ledger l
LEFT JOIN finance_slots s ON s.package_id=l.package_id AND s.slot_no=l.slot_no
LEFT JOIN finance_ledger r ON r.reverses_id=l.id
JOIN calendar_participants cp ON cp.id=l.participant_id
JOIN finance_packages k ON k.id=l.package_id JOIN calendar_entries ce ON ce.id=l.entry_id
WHERE l.kind='debit' AND (s.package_id IS NULL OR l.amount_cents<>IF(l.details->>'$.rate'='50',IF(l.details->>'$.retained_cents' IS NULL,(s.amount_cents+1) DIV 2,s.amount_cents DIV 2),s.amount_cents)
 OR COALESCE(l.details->>'$.rate','100') NOT IN ('50','100')
 OR COALESCE(l.details->>'$.slot_cents',s.amount_cents)<>s.amount_cents
 OR COALESCE(l.details->>'$.retained_cents',l.details->>'$.waived_cents',0)<>s.amount_cents-l.amount_cents
 OR (l.details->>'$.retained_cents' IS NOT NULL AND l.details->>'$.waived_cents' IS NOT NULL)
 OR cp.preparation_id<>l.preparation_id OR cp.entry_id<>l.entry_id OR ce.type<>'lesson'
 OR ce.status NOT IN ('confirmed','cancelled') OR (r.id IS NULL AND
    (NOT (s.active_debit_id <=> l.id) OR NOT (s.active_participant_id <=> l.participant_id)
     OR cp.charge_decision<>IF(l.details->>'$.rate'='50','half','charge') OR k.voided_at IS NOT NULL))
 OR (r.id IS NOT NULL AND s.active_debit_id <=> l.id))
SQL,
            'slot_links' => <<<'SQL'
SELECT s.package_id, s.slot_no FROM finance_slots s JOIN finance_ledger l ON l.id=s.active_debit_id
WHERE l.kind<>'debit' OR NOT (l.package_id <=> s.package_id) OR NOT (l.slot_no <=> s.slot_no)
   OR NOT (l.participant_id <=> s.active_participant_id)
SQL,
            'reversals' => <<<'SQL'
SELECT r.id FROM finance_ledger r LEFT JOIN finance_ledger l ON l.id=r.reverses_id
WHERE r.kind IN ('return','allocation_reversed','package_voided') AND (l.id IS NULL
 OR (r.kind='return' AND COALESCE(r.details->>'$.waived_cents',0) <> -COALESCE(l.details->>'$.waived_cents',0))
 OR (r.kind='return' AND COALESCE(r.details->>'$.retained_cents',0) <> -COALESCE(l.details->>'$.retained_cents',0))
 OR r.amount_cents <> -l.amount_cents OR r.lesson_count <> -l.lesson_count
 OR NOT (r.package_id <=> l.package_id) OR NOT (r.payment_id <=> l.payment_id)
 OR NOT (r.allocation_id <=> l.allocation_id) OR NOT (r.preparation_id <=> l.preparation_id)
 OR NOT (r.slot_no <=> l.slot_no) OR NOT (r.entry_id <=> l.entry_id) OR NOT (r.participant_id <=> l.participant_id)
 OR l.kind <> CASE r.kind WHEN 'return' THEN 'debit' WHEN 'allocation_reversed' THEN 'allocated' ELSE 'package_created' END)
SQL,
        ];
        $money = PackageBalance::money('k.id');
        $queries['residuals'] = "SELECT k.id FROM finance_packages k WHERE
            (k.voided_at IS NULL AND ($money)<0) OR (k.voided_at IS NOT NULL AND "
            . PackageBalance::transferred('k.id') . ">0)";
        $issues = [];
        foreach ($queries as $name => $sql) {
            $result = $this->store->db->query($sql . ' LIMIT 101');
            if ($result === false) {
                throw new RuntimeException('Finance integrity query failed: ' . $name);
            }
            $rows = $result->getResultArray();
            if ($rows !== []) {
                $issues[$name] = ['rows' => array_slice($rows, 0, 100), 'more' => count($rows) > 100];
            }
        }
        return $issues;
    }
}


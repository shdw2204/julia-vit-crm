<?php

declare(strict_types=1);

namespace App\Libraries\Analytics;

use App\Libraries\Finance\FinanceRead;
use App\Libraries\Finance\FinanceOwnership;
use App\Libraries\Finance\FinanceStore;

final class FinanceReport
{
    public function __construct(private readonly Scope $scope)
    {
    }

    public function build(): array
    {
        $scope = $this->scope;
        $db = $scope->db;
        $store = FinanceStore::connect($db);
        [$owned,$args] = $scope->owned();
        [$start,$end,$previous] = $scope->windows(true);
        [$buckets,$bucketArgs] = $scope->buckets(true);
        $group = $scope->filters['group'];
        $cash = !$group && !$scope->filters['preparation'] && !$scope->filters['subject'] && !$scope->filters['direction'];
        $cashWhere = $cash ? "pay.confirmed_by={$scope->teacher} AND (pay.student_id IS NULL OR EXISTS
           (SELECT 1 FROM students ss WHERE ss.id=pay.student_id AND (ss.created_by={$scope->teacher}
             OR EXISTS (SELECT 1 FROM owned z WHERE z.student_id=ss.id))))" : '1=0';
        if ($scope->filters['student']) {
            $cashWhere .= ' AND pay.student_id=' . $scope->filters['student'];
        }
        $groupHistory = $group
            ? "((l.entry_id IS NOT NULL AND e.group_id=$group) OR (l.entry_id IS NULL AND "
                . $scope->groupAt('p.id','l.occurred_at') . '))'
            : '1=1';
        $ledgerScope = FinanceOwnership::ledger('l', $scope->teacher);
        $allocationScope = FinanceOwnership::allocation('a', $scope->teacher);
        $events = <<<SQL
SELECT l.id,l.kind,l.effective_on,l.amount_cents,l.lesson_count,p.id AS prep,p.student_id,l.payment_id
FROM finance_ledger l JOIN owned p ON p.id=l.preparation_id
LEFT JOIN calendar_entries e ON e.id=l.entry_id
WHERE l.effective_on>=? AND l.effective_on<? AND $groupHistory AND ($ledgerScope)
AND l.kind IN ('allocated','allocation_reversed','debit','return','package_voided')
UNION ALL
SELECT l.id,l.kind,l.effective_on,l.amount_cents,l.lesson_count,NULL,pay.student_id,pay.id
FROM finance_ledger l JOIN finance_payments pay ON pay.id=l.payment_id
WHERE l.effective_on>=? AND l.effective_on<? AND l.kind IN ('received','receipt_correction') AND $cashWhere AND ($ledgerScope)
SQL;
        $eventArgs = [...$args,$previous,$end,$previous,$end];
        $receipt = FinanceRead::netSql('receipt');
        $allocation = FinanceRead::netSql('allocation');
        $earned = FinanceRead::netSql('lesson');
        $cols = <<<SQL
COALESCE(SUM(CASE WHEN l.kind='received' THEN l.amount_cents END),0) AS gross,
COALESCE(SUM(CASE WHEN l.kind='receipt_correction' THEN l.amount_cents END),0) AS corrections,
$receipt AS received,
$allocation AS allocated,
COALESCE(SUM(CASE WHEN l.kind='allocation_reversed' THEN l.amount_cents END),0) AS reversed,
$earned AS earned,
COALESCE(SUM(CASE WHEN l.kind='return' THEN l.amount_cents END),0) AS returned,
COALESCE(SUM(CASE WHEN l.kind IN ('debit','return') THEN l.lesson_count END),0) AS used,
COUNT(CASE WHEN l.kind='package_voided' THEN 1 END) AS voided
SQL;
        $flow = $db->query("WITH owned AS ($owned), events AS ($events),
            periods AS (SELECT 'current' AS frame, ? AS lo, ? AS hi UNION ALL SELECT 'previous', ?, ?)
            SELECT d.frame,$cols FROM periods d LEFT JOIN events l ON l.effective_on>=d.lo AND l.effective_on<d.hi
            GROUP BY d.frame",[...$eventArgs,$start,$end,$previous,$start])->getResultArray();
        $series = $db->query("WITH owned AS ($owned), events AS ($events), buckets AS ($buckets)
            SELECT b.label,$receipt AS cash,$allocation AS allocated
            FROM buckets b LEFT JOIN events l ON l.effective_on>=b.lo AND l.effective_on<b.hi
            GROUP BY b.label,b.lo ORDER BY b.lo",[...$eventArgs,...$bucketArgs])->getResultArray();
        $byPrep = $db->query("WITH owned AS ($owned), events AS ($events)
            SELECT p.id,s.full_name,sub.name AS subject,$cols FROM events l JOIN owned p ON p.id=l.prep
            JOIN students s ON s.id=p.student_id JOIN subjects sub ON sub.id=p.subject_id
            WHERE l.effective_on>=? GROUP BY p.id,s.full_name,sub.name ORDER BY s.full_name,p.id LIMIT 100",
            [...$eventArgs,$start])->getResultArray();
        $byStudent = $cash ? $db->query("WITH owned AS ($owned), events AS ($events)
            SELECT l.student_id,COALESCE(s.full_name,'Без ученика') AS full_name,$cols
            FROM events l LEFT JOIN students s ON s.id=l.student_id WHERE l.prep IS NULL AND l.effective_on>=?
            GROUP BY l.student_id,s.full_name ORDER BY s.full_name,l.student_id LIMIT 100",[...$eventArgs,$start])->getResultArray() : [];
        $packageSql = FinanceRead::packageStatesSql($scope->teacher);
        $creditSql = FinanceRead::availableCreditSql();
        $todayGroup = $scope->groupAt('p.id','UTC_TIMESTAMP(6)');
        $stockSql = <<<SQL
WITH owned AS ($owned), current_scope AS (SELECT p.id FROM owned p WHERE $todayGroup),
states AS ($packageSql), packages AS (
    SELECT k.id,k.preparation_id,k.frozen,(NOT k.frozen AND COALESCE(k.expires_before<=?,0)) AS expired
    FROM states k JOIN current_scope p ON p.id=k.preparation_id
), inventory AS (
    SELECT k.preparation_id,
        COUNT(CASE WHEN NOT k.expired AND slot.active_debit_id IS NULL AND slot.slot_no IS NOT NULL THEN 1 END) AS available_lessons,
        SUM(IF(NOT k.expired AND slot.active_debit_id IS NULL,COALESCE(slot.amount_cents,0),0)
            + COALESCE(CAST(debit.details->>'$.retained_cents' AS SIGNED),0)) AS available_cents,
        SUM(CASE WHEN k.expired AND slot.active_debit_id IS NULL THEN COALESCE(slot.amount_cents,0) ELSE 0 END) AS expired_cents,
        COUNT(DISTINCT CASE WHEN k.expired THEN k.id END) AS expired_packages
    FROM packages k LEFT JOIN finance_slots slot ON slot.package_id=k.id
    LEFT JOIN finance_ledger debit ON debit.id=slot.active_debit_id
    GROUP BY k.preparation_id
), credit AS (
    SELECT a.preparation_id,SUM($creditSql) AS unspent
    FROM finance_allocations a JOIN current_scope p ON p.id=a.preparation_id
    WHERE ($allocationScope) AND NOT EXISTS (SELECT 1 FROM finance_ledger l WHERE l.allocation_id=a.id AND l.kind='allocation_reversed')
    GROUP BY a.preparation_id
), balances AS (
    SELECT p.id,COALESCE(i.available_lessons,0) AS available_lessons,
       COALESCE(i.available_cents,0) AS available_cents,COALESCE(i.expired_cents,0) AS expired_cents,
       COALESCE(i.expired_packages,0) AS expired_packages,COALESCE(c.unspent,0) AS unspent
    FROM current_scope p LEFT JOIN inventory i ON i.preparation_id=p.id LEFT JOIN credit c ON c.preparation_id=p.id
)
SQL;
        $stockArgs = [...$args,$store->today,$store->today,$store->today];
        $stock = $db->query("$stockSql SELECT COALESCE(SUM(available_lessons),0) AS available_lessons,
            COALESCE(SUM(available_cents),0) AS available_cents,COALESCE(SUM(expired_cents),0) AS expired_cents,
            COALESCE(SUM(expired_packages),0) AS expired_packages,COALESCE(SUM(unspent),0) AS unspent FROM balances",$stockArgs)->getRowArray();
        $balances = $db->query("$stockSql SELECT b.*,s.full_name,sub.name AS subject FROM balances b
            JOIN owned p ON p.id=b.id JOIN students s ON s.id=p.student_id JOIN subjects sub ON sub.id=p.subject_id
            WHERE b.unspent<>0 OR b.available_lessons<>0 OR b.available_cents<>0 OR b.expired_packages<>0 ORDER BY s.full_name,b.id LIMIT 100",$stockArgs)->getResultArray();
        $payments = $cash && $scope->filters['student'] ? $db->query("WITH owned AS ($owned), events AS ($events)
            SELECT pay.id,pay.received_on,pay.reference,$cols FROM events l JOIN finance_payments pay ON pay.id=l.payment_id
            WHERE l.prep IS NULL AND l.effective_on>=? GROUP BY pay.id,pay.received_on,pay.reference
            ORDER BY pay.received_on DESC,pay.id DESC LIMIT 50",[...$eventArgs,$start])->getResultArray() : [];
        return compact('cash','series','byPrep','byStudent','stock','balances','payments') + array_column($flow,null,'frame');
    }
}


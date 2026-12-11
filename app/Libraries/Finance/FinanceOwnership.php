<?php

declare(strict_types=1);

namespace App\Libraries\Finance;

use App\Libraries\Ownership;

final class FinanceOwnership
{
    public static function payment(string $alias, int|string $teacher): string
    {
        $prep = Ownership::preparation('fap', $teacher);
        $historyPrep = Ownership::preparation('fphp', $teacher);
        return "$alias.created_by=$teacher
            AND ($alias.confirmed_by IS NULL OR $alias.confirmed_by=$teacher)
            AND ($alias.student_id IS NULL OR EXISTS (SELECT 1 FROM students fps WHERE fps.id=$alias.student_id AND fps.created_by=$teacher))
            AND NOT EXISTS (SELECT 1 FROM finance_allocations faa JOIN preparations fap ON fap.id=faa.preparation_id
                WHERE faa.payment_id=$alias.id AND NOT ($prep))
            AND NOT EXISTS (SELECT 1 FROM finance_ledger fph WHERE fph.payment_id=$alias.id AND
                (fph.actor_id<>$teacher
                    OR (fph.preparation_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM preparations fphp WHERE fphp.id=fph.preparation_id AND $historyPrep))
                    OR (fph.allocation_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM finance_allocations fha WHERE fha.id=fph.allocation_id AND fha.payment_id=$alias.id
                           AND fha.preparation_id=fph.preparation_id))))";
    }

    public static function package(string $alias, int|string $teacher): string
    {
        $prep = Ownership::preparation('fkp', $teacher);
        $payment = self::payment('fkpym', $teacher);
        return "EXISTS (SELECT 1 FROM preparations fkp WHERE fkp.id=$alias.preparation_id AND $prep)
            AND ($alias.tariff_id IS NULL OR EXISTS (SELECT 1 FROM finance_tariff_owners fkt WHERE fkt.tariff_id=$alias.tariff_id AND fkt.teacher_id=$teacher))
            AND NOT EXISTS (SELECT 1 FROM finance_funding fkf JOIN finance_allocations fka ON fka.id=fkf.allocation_id
                JOIN finance_payments fkpym ON fkpym.id=fka.payment_id WHERE fkf.package_id=$alias.id AND NOT ($payment))
            AND NOT EXISTS (SELECT 1 FROM finance_ledger fkh WHERE fkh.package_id=$alias.id AND fkh.actor_id<>$teacher)";
    }

    public static function allocation(string $alias, int|string $teacher): string
    {
        $prep = Ownership::preparation('farp', $teacher);
        $payment = self::payment('farpy', $teacher);
        return "EXISTS (SELECT 1 FROM preparations farp WHERE farp.id=$alias.preparation_id AND $prep)
            AND EXISTS (SELECT 1 FROM finance_payments farpy WHERE farpy.id=$alias.payment_id AND $payment)";
    }

    public static function ledger(string $alias, int|string $teacher): string
    {
        $prep = Ownership::preparation('flp', $teacher);
        $lesson = Ownership::lesson('fle', $teacher);
        $payment = self::payment('flpay', $teacher);
        $package = self::package('flpkg', $teacher);
        $allocation = self::allocation('fla', $teacher);
        return "($alias.actor_id IS NULL OR $alias.actor_id=$teacher)
          AND ($alias.preparation_id IS NULL OR EXISTS (SELECT 1 FROM preparations flp WHERE flp.id=$alias.preparation_id AND $prep))
          AND ($alias.payment_id IS NULL OR EXISTS (SELECT 1 FROM finance_payments flpay WHERE flpay.id=$alias.payment_id AND $payment))
          AND ($alias.package_id IS NULL OR EXISTS (SELECT 1 FROM finance_packages flpkg WHERE flpkg.id=$alias.package_id AND $package))
          AND ($alias.allocation_id IS NULL OR EXISTS (SELECT 1 FROM finance_allocations fla WHERE fla.id=$alias.allocation_id AND $allocation))
          AND ($alias.entry_id IS NULL OR EXISTS (SELECT 1 FROM calendar_entries fle WHERE fle.id=$alias.entry_id AND $lesson))
          AND ($alias.participant_id IS NULL OR EXISTS (SELECT 1 FROM calendar_participants flc WHERE flc.id=$alias.participant_id
              AND flc.entry_id=$alias.entry_id AND flc.preparation_id=$alias.preparation_id))
          AND ($alias.preparation_id IS NOT NULL OR $alias.payment_id IS NOT NULL OR
             ($alias.kind IN ('tariff_created','tariff_revised') AND EXISTS (
                SELECT 1 FROM finance_tariff_owners flt WHERE flt.tariff_id=CAST($alias.details->>'$.after.id' AS UNSIGNED)
                    AND flt.teacher_id=$teacher))
             OR ($alias.kind='draft_deleted' AND CAST($alias.details->>'$.created_by' AS UNSIGNED)=$teacher))";
    }
}

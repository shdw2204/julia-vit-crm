<?php

namespace App\Libraries\Finance;

/** Package money is independent of the number of unconsumed lesson slots.
 *  Older waived amounts remain historical; only explicit retained amounts are cash credit.
 */
final class PackageBalance
{
    public static function unused(string $package): string
    {
        return "COALESCE((SELECT SUM(x.amount_cents) FROM finance_slots x
            WHERE x.package_id=$package AND x.active_debit_id IS NULL),0)";
    }

    public static function retained(string $package): string
    {
        return "COALESCE((SELECT SUM(CAST(d.details->>'$.retained_cents' AS SIGNED))
            FROM finance_slots x JOIN finance_ledger d ON d.id=x.active_debit_id WHERE x.package_id=$package),0)";
    }

    public static function transferred(string $package): string
    {
        return "COALESCE((SELECT SUM(CAST(t.amount_cents AS SIGNED)) FROM finance_residual_funding t
            JOIN finance_packages next_package ON next_package.id=t.package_id
            WHERE t.source_package_id=$package AND next_package.voided_at IS NULL),0)";
    }

    public static function money(string $package): string
    {
        return 'CAST('.self::unused($package).' AS SIGNED)+'.self::retained($package).'-'.self::transferred($package);
    }

    public static function residual(string $package): string
    {
        return 'GREATEST(0,'.self::retained($package).'-'.self::transferred($package).')';
    }

    /** Includes frozen package money, but excludes expired lesson credit. Retained money never expires. */
    public static function available(string $package,string $expired): string
    {
        return 'IF('.$expired.','.self::residual($package).','.self::money($package).')';
    }

    public static function count(string $package): string
    {
        return "(SELECT COUNT(*) FROM finance_slots x WHERE x.package_id=$package AND x.active_debit_id IS NULL)";
    }

    public function __construct(private FinanceStore $store) {}

    /** Caller holds the common calendar/finance write lock when applying quoted credit. */
    public function transferable(int $preparation,int $teacher): array
    {
        $states = FinanceRead::packageStatesSql($teacher);
        $residual = self::residual('k.id');
        $today = $this->store->today;
        return $this->store->db->query(<<<SQL
WITH states AS ($states)
SELECT k.id,$residual AS cents
FROM states k JOIN finance_packages p ON p.id=k.id
WHERE k.preparation_id=? AND $residual>0
ORDER BY p.purchased_at,p.id
SQL,[$today,$today,$preparation])->getResultArray();
    }

    public function amount(int $package): int
    {
        $money = self::money('k.id');
        $row = $this->store->db->query("SELECT $money AS cents FROM finance_packages k WHERE k.id=?",[$package])->getRowArray();
        return (int)$row['cents'];
    }
}

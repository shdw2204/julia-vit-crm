<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class LessonDecisions extends Migration
{
    public function up(): void
    {
        $this->db->query("ALTER TABLE calendar_participants MODIFY charge_decision
            ENUM('pending','charge','no_charge','half','unpaid') NOT NULL DEFAULT 'pending'");
    }

    public function down(): void
    {
        if ($this->db->table('calendar_participants')->whereIn('charge_decision',['half','unpaid'])->countAllResults()
            || $this->db->query("SELECT id FROM finance_ledger WHERE kind='debit' AND details->>'$.rate'=50 LIMIT 1")->getRowArray()) {
            throw new \RuntimeException('Cannot discard recorded lesson decisions.');
        }
        $this->db->query("ALTER TABLE calendar_participants MODIFY charge_decision
            ENUM('pending','charge','no_charge') NOT NULL DEFAULT 'pending'");
    }
}

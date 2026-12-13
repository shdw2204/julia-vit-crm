<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class AllowUnscheduledPlanLessons extends Migration
{
    public function up(): void
    {
        // MySQL permits several NULL entries but only one link to each calendar event.
        $this->db->query('ALTER TABLE learning_plan_lessons
            DROP PRIMARY KEY, ADD row_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            MODIFY entry_id BIGINT UNSIGNED NULL,
            ADD UNIQUE KEY plan_calendar_entry (assignment_id, entry_id)');
    }

    public function down(): void
    {
        if ($this->db->table('learning_plan_lessons')->where('entry_id', null)->countAllResults()) {
            throw new RuntimeException('Cannot remove unscheduled lessons.');
        }
        $this->db->query('ALTER TABLE learning_plan_lessons DROP PRIMARY KEY, DROP COLUMN row_id,
            MODIFY entry_id BIGINT UNSIGNED NOT NULL, ADD PRIMARY KEY (assignment_id, entry_id),
            DROP INDEX plan_calendar_entry');
    }
}

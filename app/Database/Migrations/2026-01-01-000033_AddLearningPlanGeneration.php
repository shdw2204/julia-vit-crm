<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class AddLearningPlanGeneration extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE learning_plan_lessons
            ADD automatically_planned BOOLEAN NOT NULL DEFAULT FALSE,
            ADD topic_minutes JSON NULL');
    }

    public function down(): void
    {
        if ($this->db->table('learning_plan_lessons')->where('topic_minutes IS NOT NULL', null, false)->get(1)->getRowArray()) {
            throw new RuntimeException('Cannot remove stored generated plan topics.');
        }
        $this->db->query('ALTER TABLE learning_plan_lessons DROP topic_minutes, DROP automatically_planned');
    }
}

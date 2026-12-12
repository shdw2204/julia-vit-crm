<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class CreateLearningPlanLessons extends Migration
{
    public function up(): void
    {
        $this->db->query(<<<'SQL'
CREATE TABLE learning_plan_lessons (
    assignment_id BIGINT UNSIGNED NOT NULL,
    entry_id BIGINT UNSIGNED NOT NULL,
    position SMALLINT UNSIGNED NOT NULL,
    node_key CHAR(32) CHARACTER SET ascii NULL,
    teacher_comment VARCHAR(500) NOT NULL DEFAULT '',
    PRIMARY KEY (assignment_id, entry_id),
    KEY learning_plan_lessons_order (assignment_id, position, entry_id),
    FOREIGN KEY (assignment_id) REFERENCES learning_assignments(id),
    FOREIGN KEY (entry_id) REFERENCES calendar_entries(id),
    CHECK (position > 0)
)
SQL);
    }

    public function down(): void
    {
        if ($this->db->table('learning_plan_lessons')->get(1)->getRowArray()) {
            throw new RuntimeException('Cannot remove stored learning plan lessons.');
        }
        $this->db->query('DROP TABLE learning_plan_lessons');
    }
}

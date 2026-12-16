<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class CreateProgressGoals extends Migration
{
    public function up(): void
    {
        $this->db->query(<<<'SQL'
CREATE TABLE progress_goal_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    preparation_id BIGINT UNSIGNED NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    kind ENUM('proposal','approval') NOT NULL,
    scale VARCHAR(16) NOT NULL,
    max_score DECIMAL(9,2) NOT NULL,
    minimum_score DECIMAL(9,2) NULL,
    desired_score DECIMAL(9,2) NULL,
    occurred_at DATETIME NOT NULL,
    INDEX goal_history (preparation_id,scale,max_score,kind,id),
    FOREIGN KEY (preparation_id) REFERENCES preparations(id),
    FOREIGN KEY (actor_id) REFERENCES users(id),
    CHECK (max_score>0),
    CHECK (minimum_score IS NULL OR (minimum_score>=0 AND minimum_score<=max_score)),
    CHECK (desired_score IS NULL OR (desired_score>=0 AND desired_score<=max_score)),
    CHECK (minimum_score IS NULL OR desired_score IS NULL OR minimum_score<=desired_score),
    CHECK (kind='approval' OR minimum_score IS NOT NULL OR desired_score IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL);
    }

    public function down(): void
    {
        if ($this->db->table('progress_goal_history')->countAllResults()) {
            throw new RuntimeException('Goal history exists; restore a verified backup to roll back.');
        }
        $this->forge->dropTable('progress_goal_history', true);
    }
}

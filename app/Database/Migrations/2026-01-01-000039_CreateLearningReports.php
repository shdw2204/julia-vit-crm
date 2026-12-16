<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class CreateLearningReports extends Migration
{
    public function up(): void
    {
        $this->db->query(<<<'SQL'
CREATE TABLE learning_reports (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    teacher_id BIGINT UNSIGNED NOT NULL,
    preparation_id BIGINT UNSIGNED NOT NULL,
    request_key CHAR(32) CHARACTER SET ascii NOT NULL,
    title VARCHAR(180) NOT NULL,
    period_from DATE NOT NULL,
    period_through DATE NOT NULL,
    settings JSON NOT NULL,
    snapshot JSON NOT NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    deleted_at DATETIME NULL,
    UNIQUE KEY learning_report_request (teacher_id,request_key),
    INDEX learning_report_list (teacher_id,deleted_at,created_at,id),
    FOREIGN KEY (teacher_id) REFERENCES users(id),
    FOREIGN KEY (preparation_id) REFERENCES preparations(id),
    CHECK (period_from<=period_through)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL);
    }

    public function down(): void
    {
        if ($this->db->table('learning_reports')->countAllResults()) {
            throw new RuntimeException('Learning reports exist; restore a verified backup to roll back.');
        }
        $this->forge->dropTable('learning_reports',true);
    }
}

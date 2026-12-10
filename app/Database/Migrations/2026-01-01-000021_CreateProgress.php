<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class CreateProgress extends Migration
{
    public function up(): void
    {
        $ddl = [
            <<<'SQL'
CREATE TABLE progress_results (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    teacher_id BIGINT UNSIGNED NOT NULL,
    preparation_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    group_id BIGINT UNSIGNED NULL,
    lesson_id BIGINT UNSIGNED NULL,
    title VARCHAR(180) NOT NULL,
    scale VARCHAR(16) NOT NULL,
    score DECIMAL(9,2) NOT NULL,
    max_score DECIMAL(9,2) NOT NULL,
    comment TEXT NOT NULL,
    strengths TEXT NOT NULL,
    focus TEXT NOT NULL,
    assessed_at DATETIME NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    INDEX progress_by_teacher (teacher_id,assessed_at,id),
    INDEX progress_by_student (student_id,assessed_at,id),
    INDEX progress_by_preparation (preparation_id,assessed_at,id),
    FOREIGN KEY (teacher_id) REFERENCES users(id),
    FOREIGN KEY (preparation_id,student_id) REFERENCES preparations(id,student_id),
    FOREIGN KEY (group_id) REFERENCES student_groups(id),
    FOREIGN KEY (lesson_id) REFERENCES calendar_entries(id),
    CHECK (max_score>0 AND score>=0 AND score<=max_score)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL,
            <<<'SQL'
CREATE TABLE progress_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    result_id BIGINT UNSIGNED NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL,
    before_state JSON NULL,
    after_state JSON NOT NULL,
    reason VARCHAR(500) NULL,
    occurred_at DATETIME NOT NULL,
    UNIQUE KEY progress_version (result_id,version),
    FOREIGN KEY (result_id) REFERENCES progress_results(id),
    FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL,
            <<<'SQL'
CREATE TABLE progress_requests (
    actor_id BIGINT UNSIGNED NOT NULL,
    request_key CHAR(32) CHARACTER SET ascii NOT NULL,
    fingerprint CHAR(64) CHARACTER SET ascii NOT NULL,
    result_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (actor_id,request_key),
    FOREIGN KEY (actor_id) REFERENCES users(id),
    FOREIGN KEY (result_id) REFERENCES progress_results(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL,
            <<<'SQL'
ALTER TABLE homework_attempts ADD COLUMN grade_scale VARCHAR(16) NULL,
    ADD COLUMN grade_max DECIMAL(9,2) NULL,
    ADD CONSTRAINT homework_grade_scale CHECK (
        (grade_scale IS NULL AND grade_max IS NULL) OR
        (grade_scale IS NOT NULL AND grade_max IS NOT NULL AND grade_max>0 AND grade IS NOT NULL)
    )
SQL,
        ];
        foreach ($ddl as $sql) {
            if (! $this->db->query($sql)) {
                throw new RuntimeException('Could not create progress schema.');
            }
        }
    }

    public function down(): void
    {
        if ($this->db->table('progress_results')->countAllResults()
            || $this->db->table('homework_attempts')->where('grade_scale IS NOT NULL', null, false)->countAllResults()) {
            throw new RuntimeException('Progress history exists. Use a verified database backup to roll back.');
        }
        if (! $this->db->query('ALTER TABLE homework_attempts DROP CHECK homework_grade_scale, DROP COLUMN grade_scale, DROP COLUMN grade_max')) {
            throw new RuntimeException('Could not roll back homework scale columns.');
        }
        foreach (['progress_requests', 'progress_history', 'progress_results'] as $table) {
            $this->forge->dropTable($table, true);
        }
    }
}

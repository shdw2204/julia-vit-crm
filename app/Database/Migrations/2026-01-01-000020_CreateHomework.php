<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class CreateHomework extends Migration
{
    public function up(): void
    {
        $tables = [
            <<<'SQL'
CREATE TABLE homework_assignments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    teacher_id BIGINT UNSIGNED NOT NULL,
    lesson_id BIGINT UNSIGNED NULL,
    title VARCHAR(180) NOT NULL,
    description TEXT NOT NULL,
    instructions TEXT NOT NULL,
    preparation_ids JSON NOT NULL,
    group_ids JSON NOT NULL,
    status ENUM('draft','published','cancelled','archived') NOT NULL,
    due_at DATETIME NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    published_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    INDEX homework_teacher (teacher_id,status,id),
    INDEX homework_due (status,due_at,id),
    FOREIGN KEY (teacher_id) REFERENCES users(id),
    FOREIGN KEY (lesson_id) REFERENCES calendar_entries(id)
)
SQL,
            <<<'SQL'
CREATE TABLE homework_recipients (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    assignment_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    sources JSON NOT NULL,
    status ENUM('assigned','in_progress','submitted','returned','accepted') NOT NULL DEFAULT 'assigned',
    version INT UNSIGNED NOT NULL DEFAULT 1,
    reminded_due_at DATETIME NULL,
    UNIQUE KEY homework_one_work (assignment_id,student_id),
    INDEX homework_student (student_id,id),
    FOREIGN KEY (assignment_id) REFERENCES homework_assignments(id),
    FOREIGN KEY (student_id) REFERENCES students(id)
)
SQL,
            <<<'SQL'
CREATE TABLE homework_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    recipient_id BIGINT UNSIGNED NOT NULL,
    attempt_no INT UNSIGNED NOT NULL,
    answer TEXT NOT NULL,
    submitted_at DATETIME NULL,
    submitted_due_at DATETIME NULL,
    feedback TEXT NULL,
    grade VARCHAR(40) NULL,
    reviewed_at DATETIME NULL,
    decision ENUM('returned','accepted') NULL,
    UNIQUE KEY homework_attempt_version (recipient_id,attempt_no),
    FOREIGN KEY (recipient_id) REFERENCES homework_recipients(id)
)
SQL,
            <<<'SQL'
CREATE TABLE homework_files (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    assignment_id BIGINT UNSIGNED NOT NULL,
    attempt_id BIGINT UNSIGNED NULL,
    stored_name CHAR(64) CHARACTER SET ascii NOT NULL,
    display_name VARCHAR(180) NOT NULL,
    mime_type VARCHAR(64) NOT NULL,
    byte_count INT UNSIGNED NOT NULL,
    removed_at DATETIME NULL,
    UNIQUE KEY homework_blob (stored_name),
    INDEX homework_materials (assignment_id,attempt_id,removed_at),
    FOREIGN KEY (assignment_id) REFERENCES homework_assignments(id),
    FOREIGN KEY (attempt_id) REFERENCES homework_attempts(id)
)
SQL,
            <<<'SQL'
CREATE TABLE homework_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    assignment_id BIGINT UNSIGNED NOT NULL,
    recipient_id BIGINT UNSIGNED NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    action VARCHAR(24) NOT NULL,
    details JSON NOT NULL,
    occurred_at DATETIME NOT NULL,
    INDEX homework_audit (assignment_id,id),
    FOREIGN KEY (assignment_id) REFERENCES homework_assignments(id),
    FOREIGN KEY (recipient_id) REFERENCES homework_recipients(id),
    FOREIGN KEY (actor_id) REFERENCES users(id)
)
SQL,
        ];
        foreach ($tables as $sql) {
            if (! $this->db->query($sql . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci')) {
                throw new RuntimeException('Could not create homework tables.');
            }
        }
    }

    public function down(): void
    {
        if ($this->db->table('homework_assignments')->countAllResults() > 0) {
            throw new RuntimeException('Homework history exists. Use a verified database and file backup to roll back.');
        }
        foreach (['homework_history', 'homework_files', 'homework_attempts', 'homework_recipients', 'homework_assignments'] as $table) {
            $this->forge->dropTable($table, true);
        }
    }
}

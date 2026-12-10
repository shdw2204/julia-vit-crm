<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class CreateFeedback extends Migration
{
    public function up(): void
    {
        $engine = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci';
        $tables = [
            <<<'SQL'
CREATE TABLE feedback_threads (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    teacher_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    preparation_id BIGINT UNSIGNED NOT NULL,
    group_id BIGINT UNSIGNED NULL,
    participant_id BIGINT UNSIGNED NULL,
    category ENUM('lesson','recommendation','progress','practice') NOT NULL,
    origin ENUM('teacher','student') NOT NULL,
    waiting_for ENUM('teacher','student') NULL,
    processed_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY feedback_lesson_author (participant_id,origin),
    KEY feedback_teacher (teacher_id,updated_at,id),
    KEY feedback_student (student_id,updated_at,id),
    FOREIGN KEY (teacher_id) REFERENCES users(id),
    FOREIGN KEY (preparation_id,student_id) REFERENCES preparations(id,student_id),
    FOREIGN KEY (group_id) REFERENCES student_groups(id),
    FOREIGN KEY (participant_id) REFERENCES calendar_participants(id),
    CHECK ((category='lesson')=(participant_id IS NOT NULL)),
    CHECK ((processed_at IS NULL)=(waiting_for IS NOT NULL))
)
SQL,
            <<<'SQL'
CREATE TABLE feedback_messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    thread_id BIGINT UNSIGNED NOT NULL,
    author_id BIGINT UNSIGNED NOT NULL,
    author_role ENUM('teacher','student') NOT NULL,
    body TEXT NOT NULL,
    details JSON NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    edited_at DATETIME NULL,
    KEY feedback_thread_messages (thread_id,id),
    FOREIGN KEY (thread_id) REFERENCES feedback_threads(id),
    FOREIGN KEY (author_id) REFERENCES users(id)
)
SQL,
            <<<'SQL'
CREATE TABLE feedback_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    thread_id BIGINT UNSIGNED NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    message_id BIGINT UNSIGNED NULL,
    action ENUM('created','replied','edited','processed') NOT NULL,
    before_state JSON NULL,
    after_state JSON NOT NULL,
    occurred_at DATETIME NOT NULL,
    KEY feedback_thread_log (thread_id,id),
    FOREIGN KEY (thread_id) REFERENCES feedback_threads(id),
    FOREIGN KEY (actor_id) REFERENCES users(id),
    FOREIGN KEY (message_id) REFERENCES feedback_messages(id)
)
SQL,
            <<<'SQL'
CREATE TABLE feedback_requests (
    actor_id BIGINT UNSIGNED NOT NULL,
    request_key CHAR(32) CHARACTER SET ascii NOT NULL,
    fingerprint CHAR(64) CHARACTER SET ascii NOT NULL,
    thread_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (actor_id,request_key),
    FOREIGN KEY (actor_id) REFERENCES users(id),
    FOREIGN KEY (thread_id) REFERENCES feedback_threads(id)
)
SQL,
        ];
        foreach ($tables as $definition) {
            if (! $this->db->query($definition . $engine)) {
                throw new RuntimeException('Could not create feedback schema.');
            }
        }
    }

    public function down(): void
    {
        if ($this->db->table('feedback_threads')->countAllResults() > 0) {
            throw new RuntimeException('Feedback history exists. Use a verified database backup to roll back.');
        }
        foreach (['feedback_requests','feedback_history','feedback_messages','feedback_threads'] as $table) {
            $this->forge->dropTable($table, true);
        }
    }
}

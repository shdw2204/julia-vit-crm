<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class CreateLearningPlans extends Migration
{
    private const TABLES = ['learning_programs','learning_versions','learning_nodes','learning_files','learning_node_files',
        'learning_groups','learning_assignments','learning_states','learning_links','learning_history'];

    public function up(): void
    {
        $engine = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci';
        $definitions = [
            <<<'SQL'
CREATE TABLE learning_programs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    teacher_id BIGINT UNSIGNED NOT NULL,
    request_key CHAR(32) CHARACTER SET ascii NOT NULL,
    archived_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY learning_program_request (teacher_id,request_key),
    FOREIGN KEY (teacher_id) REFERENCES users(id)
)
SQL,
            <<<'SQL'
CREATE TABLE learning_versions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    program_id BIGINT UNSIGNED NOT NULL,
    number INT UNSIGNED NOT NULL,
    title VARCHAR(180) NOT NULL,
    description TEXT NOT NULL,
    subject_id BIGINT UNSIGNED NOT NULL,
    direction_id BIGINT UNSIGNED NOT NULL,
    exam_year SMALLINT UNSIGNED NOT NULL,
    duration_hours SMALLINT UNSIGNED NOT NULL,
    difficulty ENUM('basic','intermediate','advanced') NOT NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    published_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY learning_version_number (program_id,number),
    UNIQUE KEY learning_version_program (id,program_id),
    FOREIGN KEY (program_id) REFERENCES learning_programs(id),
    FOREIGN KEY (subject_id) REFERENCES subjects(id),
    FOREIGN KEY (direction_id) REFERENCES directions(id)
)
SQL,
            <<<'SQL'
CREATE TABLE learning_nodes (
    version_id BIGINT UNSIGNED NOT NULL,
    node_key CHAR(32) CHARACTER SET ascii NOT NULL,
    parent_key CHAR(32) CHARACTER SET ascii NULL,
    depth TINYINT UNSIGNED NOT NULL,
    position SMALLINT UNSIGNED NOT NULL,
    title VARCHAR(180) NOT NULL,
    description TEXT NOT NULL,
    goal TEXT NOT NULL,
    expected TEXT NOT NULL,
    duration_minutes SMALLINT UNSIGNED NOT NULL,
    material_url VARCHAR(1000) NULL,
    active BOOLEAN NOT NULL DEFAULT TRUE,
    PRIMARY KEY (version_id,node_key),
    FOREIGN KEY (version_id) REFERENCES learning_versions(id),
    FOREIGN KEY (version_id,parent_key) REFERENCES learning_nodes(version_id,node_key),
    CHECK (depth BETWEEN 1 AND 3 AND ((depth=1)=(parent_key IS NULL)))
)
SQL,
            <<<'SQL'
CREATE TABLE learning_files (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    teacher_id BIGINT UNSIGNED NOT NULL,
    stored_name CHAR(64) CHARACTER SET ascii NOT NULL UNIQUE,
    display_name VARCHAR(170) NOT NULL,
    mime_type VARCHAR(80) NOT NULL,
    byte_count INT UNSIGNED NOT NULL,
    FOREIGN KEY (teacher_id) REFERENCES users(id)
)
SQL,
            <<<'SQL'
CREATE TABLE learning_node_files (
    version_id BIGINT UNSIGNED NOT NULL,
    node_key CHAR(32) CHARACTER SET ascii NOT NULL,
    file_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (version_id,node_key,file_id),
    FOREIGN KEY (version_id,node_key) REFERENCES learning_nodes(version_id,node_key),
    FOREIGN KEY (file_id) REFERENCES learning_files(id)
)
SQL,
            <<<'SQL'
CREATE TABLE learning_groups (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    program_id BIGINT UNSIGNED NOT NULL,
    group_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY learning_frozen_group (program_id,group_id),
    FOREIGN KEY (program_id) REFERENCES learning_programs(id),
    FOREIGN KEY (group_id) REFERENCES student_groups(id)
)
SQL,
            <<<'SQL'
CREATE TABLE learning_assignments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    program_id BIGINT UNSIGNED NOT NULL,
    version_id BIGINT UNSIGNED NOT NULL,
    preparation_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    group_assignment_id BIGINT UNSIGNED NULL,
    membership_id BIGINT UNSIGNED NULL,
    start_date DATE NULL,
    target_date DATE NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    UNIQUE KEY learning_preparation_plan (program_id,preparation_id),
    KEY learning_student_plans (student_id,id),
    FOREIGN KEY (version_id,program_id) REFERENCES learning_versions(id,program_id),
    FOREIGN KEY (preparation_id,student_id) REFERENCES preparations(id,student_id),
    FOREIGN KEY (group_assignment_id) REFERENCES learning_groups(id),
    FOREIGN KEY (membership_id) REFERENCES group_memberships(id),
    CHECK ((group_assignment_id IS NULL)=(membership_id IS NULL)),
    CHECK (target_date IS NULL OR start_date IS NULL OR target_date>=start_date)
)
SQL,
            <<<'SQL'
CREATE TABLE learning_states (
    assignment_id BIGINT UNSIGNED NOT NULL,
    node_key CHAR(32) CHARACTER SET ascii NOT NULL,
    status ENUM('pending','in_progress','done','skipped') NOT NULL,
    due_date DATE NULL,
    priority ENUM('normal','high') NOT NULL,
    started_at DATETIME NULL,
    completed_at DATETIME NULL,
    teacher_comment TEXT NOT NULL,
    skip_reason VARCHAR(500) NOT NULL,
    author_id BIGINT UNSIGNED NOT NULL,
    updated_at DATETIME NOT NULL,
    revision INT UNSIGNED NOT NULL,
    PRIMARY KEY (assignment_id,node_key),
    FOREIGN KEY (assignment_id) REFERENCES learning_assignments(id),
    FOREIGN KEY (author_id) REFERENCES users(id)
)
SQL,
            <<<'SQL'
CREATE TABLE learning_links (
    assignment_id BIGINT UNSIGNED NOT NULL,
    node_key CHAR(32) CHARACTER SET ascii NOT NULL,
    object_type ENUM('lesson','homework','progress','feedback') NOT NULL,
    object_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (assignment_id,node_key,object_type,object_id),
    FOREIGN KEY (assignment_id) REFERENCES learning_assignments(id)
)
SQL,
            <<<'SQL'
CREATE TABLE learning_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    program_id BIGINT UNSIGNED NOT NULL,
    assignment_id BIGINT UNSIGNED NULL,
    node_key CHAR(32) CHARACTER SET ascii NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    action VARCHAR(24) NOT NULL,
    before_state JSON NULL,
    after_state JSON NOT NULL,
    occurred_at DATETIME NOT NULL,
    KEY learning_audit_program (program_id,id),
    KEY learning_audit_assignment (assignment_id,id),
    FOREIGN KEY (program_id) REFERENCES learning_programs(id),
    FOREIGN KEY (assignment_id) REFERENCES learning_assignments(id),
    FOREIGN KEY (actor_id) REFERENCES users(id)
)
SQL,
        ];
        foreach ($definitions as $sql) {
            if (! $this->db->query($sql . $engine)) {
                throw new RuntimeException('Could not create learning plan schema.');
            }
        }
    }

    public function down(): void
    {
        if ($this->db->table('learning_programs')->countAllResults() > 0) {
            throw new RuntimeException('Learning history exists. Use a verified database backup to roll back.');
        }
        foreach (array_reverse(self::TABLES) as $table) {
            $this->forge->dropTable($table);
        }
    }
}

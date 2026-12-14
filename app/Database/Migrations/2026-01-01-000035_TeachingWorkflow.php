<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class TeachingWorkflow extends Migration
{
    public function up(): void
    {
        $this->db->query('CREATE TABLE teaching_conditions (
            preparation_id BIGINT UNSIGNED PRIMARY KEY, unit_cents BIGINT UNSIGNED NULL,
            package_count INT UNSIGNED NULL, package_cents BIGINT UNSIGNED NULL,
            minutes SMALLINT UNSIGNED NOT NULL, revision INT UNSIGNED NOT NULL,
            FOREIGN KEY (preparation_id) REFERENCES preparations(id))');
        $this->db->query('CREATE TABLE teaching_weeks (
            teacher_id BIGINT UNSIGNED NOT NULL, target VARCHAR(48) NOT NULL, settings JSON NOT NULL,
            revision INT UNSIGNED NOT NULL, PRIMARY KEY (teacher_id,target))');
        $this->db->query('CREATE TABLE teaching_notes (
            preparation_id BIGINT UNSIGNED NOT NULL, reference_key VARCHAR(48) NOT NULL,
            topic VARCHAR(150) NOT NULL, private_note VARCHAR(500) NOT NULL,
            unit_cents BIGINT UNSIGNED NULL, revision INT UNSIGNED NOT NULL,
            PRIMARY KEY (preparation_id,reference_key))');
        $this->db->query('CREATE TABLE teaching_changes (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, teacher_id BIGINT UNSIGNED NOT NULL,
            scope_key VARCHAR(96) NOT NULL, recorded_at DATETIME(6) NOT NULL, payload JSON NOT NULL)');
    }

    public function down(): void
    {
        foreach (['teaching_changes','teaching_notes','teaching_weeks','teaching_conditions'] as $name) {
            if ($this->db->table($name)->countAllResults()) throw new \RuntimeException('Teaching data must be retained.');
        }
        $this->db->query('DROP TABLE teaching_changes,teaching_notes,teaching_weeks,teaching_conditions');
    }
}

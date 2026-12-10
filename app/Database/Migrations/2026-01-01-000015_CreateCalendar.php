<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class CreateCalendar extends Migration
{
    private const ENGINE = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci';

    public function up()
    {
        $this->db->query('CREATE TABLE calendar_write_lock (id TINYINT UNSIGNED PRIMARY KEY)' . self::ENGINE);
        $this->db->query('INSERT INTO calendar_write_lock (id) VALUES (1)');

        $this->db->query(<<<'SQL'
CREATE TABLE calendar_work_hours (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    weekday TINYINT UNSIGNED NOT NULL,
    starts_at TIME NOT NULL,
    ends_at TIME NOT NULL,
    active BOOLEAN NOT NULL DEFAULT TRUE,
    KEY idx_calendar_hours (active, weekday, starts_at),
    CHECK (weekday BETWEEN 1 AND 7),
    CHECK (starts_at >= '00:00:00' AND ends_at <= '24:00:00' AND starts_at < ends_at)
)
SQL . self::ENGINE);

        $this->db->query(<<<'SQL'
CREATE TABLE calendar_series (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    preparation_id BIGINT UNSIGNED NULL,
    group_id BIGINT UNSIGNED NULL,
    anchor_local DATETIME NOT NULL,
    timezone VARCHAR(64) NOT NULL,
    duration_minutes SMALLINT UNSIGNED NOT NULL,
    frequency ENUM('daily','weekly') NOT NULL,
    repeat_every TINYINT UNSIGNED NOT NULL,
    until_date DATE NULL,
    stopped_at DATETIME(6) NULL,
    KEY idx_calendar_series (stopped_at, until_date),
    FOREIGN KEY (preparation_id) REFERENCES preparations(id),
    FOREIGN KEY (group_id) REFERENCES student_groups(id),
    CHECK ((preparation_id IS NULL) <> (group_id IS NULL)),
    CHECK (duration_minutes BETWEEN 1 AND 1440),
    CHECK (repeat_every BETWEEN 1 AND 12),
    CHECK (until_date IS NULL OR until_date >= DATE(anchor_local))
)
SQL . self::ENGINE);

        $this->db->query(<<<'SQL'
CREATE TABLE calendar_entries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    type ENUM('lesson','vacation','holiday','personal') NOT NULL,
    title VARCHAR(150) NOT NULL,
    preparation_id BIGINT UNSIGNED NULL,
    group_id BIGINT UNSIGNED NULL,
    series_id BIGINT UNSIGNED NULL,
    occurrence_local DATETIME NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    all_day BOOLEAN NOT NULL DEFAULT FALSE,
    status ENUM('scheduled','conflict','cancelled','confirmed') NOT NULL,
    conflict_note VARCHAR(255) NULL,
    confirmed_by BIGINT UNSIGNED NULL,
    confirmed_at DATETIME(6) NULL,
    UNIQUE KEY uq_calendar_occurrence (series_id, occurrence_local),
    KEY idx_calendar_entries_start (starts_at, ends_at, status),
    FOREIGN KEY (preparation_id) REFERENCES preparations(id),
    FOREIGN KEY (group_id) REFERENCES student_groups(id),
    FOREIGN KEY (series_id) REFERENCES calendar_series(id),
    FOREIGN KEY (confirmed_by) REFERENCES users(id),
    CHECK (starts_at < ends_at),
    CHECK ((series_id IS NULL) = (occurrence_local IS NULL)),
    CHECK (
        (type = 'lesson' AND ((preparation_id IS NULL) <> (group_id IS NULL)) AND all_day = FALSE)
        OR (type <> 'lesson' AND preparation_id IS NULL AND group_id IS NULL AND series_id IS NULL
            AND status IN ('scheduled','cancelled'))
    ),
    CHECK ((status = 'conflict' AND conflict_note IS NOT NULL) OR
           (status <> 'conflict' AND conflict_note IS NULL)),
    CHECK ((status = 'confirmed' AND confirmed_by IS NOT NULL AND confirmed_at IS NOT NULL) OR
           (status <> 'confirmed' AND confirmed_by IS NULL AND confirmed_at IS NULL))
)
SQL . self::ENGINE);

        $this->db->query(<<<'SQL'
CREATE TABLE calendar_participants (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    entry_id BIGINT UNSIGNED NOT NULL,
    preparation_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    membership_id BIGINT UNSIGNED NULL,
    attendance ENUM('pending','present','absent','excused') NOT NULL DEFAULT 'pending',
    charge_decision ENUM('pending','charge','no_charge') NOT NULL DEFAULT 'pending',
    UNIQUE KEY uq_calendar_participant (entry_id, student_id),
    KEY idx_calendar_participant_preparation (preparation_id, entry_id),
    FOREIGN KEY (entry_id) REFERENCES calendar_entries(id),
    FOREIGN KEY (preparation_id, student_id) REFERENCES preparations(id, student_id),
    FOREIGN KEY (membership_id) REFERENCES group_memberships(id)
)
SQL . self::ENGINE);

        $this->db->query(<<<'SQL'
CREATE TABLE calendar_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    entity_type ENUM('entry','series','work_hours') NOT NULL,
    entity_id BIGINT UNSIGNED NOT NULL,
    action VARCHAR(32) NOT NULL,
    actor_id BIGINT UNSIGNED NULL,
    occurred_at DATETIME(6) NOT NULL,
    reason VARCHAR(255) NULL,
    before_state JSON NULL,
    after_state JSON NOT NULL,
    KEY idx_calendar_history (entity_type, entity_id, id),
    FOREIGN KEY (actor_id) REFERENCES users(id)
)
SQL . self::ENGINE);
    }

    public function down()
    {
        if ($this->db->table('calendar_history')->countAllResults() > 0) {
            throw new RuntimeException('Calendar history exists. Restore from a verified backup to roll back.');
        }

        foreach (['calendar_history', 'calendar_participants', 'calendar_entries', 'calendar_series',
            'calendar_work_hours', 'calendar_write_lock'] as $table) {
            $this->forge->dropTable($table);
        }
    }
}

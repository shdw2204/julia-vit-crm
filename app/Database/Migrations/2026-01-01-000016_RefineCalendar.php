<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class RefineCalendar extends Migration
{
    public function up()
    {
        $this->db->query(<<<'SQL'
ALTER TABLE calendar_series
    ADD root_series_id BIGINT UNSIGNED NULL,
    ADD generate_before_date DATE NULL,
    ADD allow_anchor_outside_hours BOOLEAN NOT NULL DEFAULT FALSE,
    ADD CONSTRAINT fk_calendar_series_root FOREIGN KEY (root_series_id) REFERENCES calendar_series(id)
SQL);
        $this->db->query(<<<'SQL'
ALTER TABLE calendar_entries
    ADD informational BOOLEAN NOT NULL DEFAULT FALSE,
    ADD replacement_series_id BIGINT UNSIGNED NULL,
    MODIFY status ENUM('scheduled','conflict','cancelled','confirmed','superseded') NOT NULL,
    ADD CONSTRAINT fk_calendar_entry_replacement FOREIGN KEY (replacement_series_id) REFERENCES calendar_series(id),
    ADD CONSTRAINT chk_calendar_entry_information CHECK (informational = FALSE OR type = 'personal'),
    ADD CONSTRAINT chk_calendar_entry_replacement CHECK (
        (status = 'superseded' AND series_id IS NOT NULL AND replacement_series_id IS NOT NULL)
        OR (status <> 'superseded' AND replacement_series_id IS NULL))
SQL);
        $this->db->query(<<<'SQL'
ALTER TABLE calendar_participants
    ADD charge_source ENUM('unset','default_absence','manual') NOT NULL DEFAULT 'unset'
SQL);
        // Keep explicit v0.7 decisions, including an explicit reset to pending.
        $this->db->query(<<<'SQL'
UPDATE calendar_participants cp
SET cp.charge_source = 'manual'
WHERE cp.charge_decision <> 'pending'
   OR EXISTS (
       SELECT 1 FROM calendar_history h WHERE h.entity_type = 'entry'
         AND h.entity_id = cp.entry_id AND h.action = 'charge_decision'
         AND CAST(h.after_state->>'$.id' AS UNSIGNED) = cp.id
   )
SQL);
    }

    public function down()
    {
        if ($this->db->table('calendar_history')->whereIn('action', [
            'series_revised', 'series_superseded', 'vacation_conflict', 'outside_hours', 'charge_default',
        ])->countAllResults() > 0
            || $this->db->table('calendar_entries')->where('informational', 1)->countAllResults() > 0
            || $this->db->table('calendar_series')->where('allow_anchor_outside_hours', 1)->countAllResults() > 0) {
            throw new RuntimeException('Calendar v0.8 data exists. Restore from a verified backup to roll back.');
        }

        $this->db->query('ALTER TABLE calendar_participants DROP COLUMN charge_source');
        $this->db->query(<<<'SQL'
ALTER TABLE calendar_entries
    DROP FOREIGN KEY fk_calendar_entry_replacement,
    DROP CHECK chk_calendar_entry_information,
    DROP CHECK chk_calendar_entry_replacement,
    DROP COLUMN informational,
    DROP COLUMN replacement_series_id,
    MODIFY status ENUM('scheduled','conflict','cancelled','confirmed') NOT NULL
SQL);
        $this->db->query(<<<'SQL'
ALTER TABLE calendar_series
    DROP FOREIGN KEY fk_calendar_series_root,
    DROP COLUMN root_series_id,
    DROP COLUMN generate_before_date,
    DROP COLUMN allow_anchor_outside_hours
SQL);
    }
}

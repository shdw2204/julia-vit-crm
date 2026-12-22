<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class PersonalCalendar extends Migration
{
    public function up()
    {
        // The original, unnamed MySQL checks are numbered in declaration order (015).
        if (!$this->db->fieldExists('personal_options','calendar_series')) {
            $this->db->query(<<<'SQL'
ALTER TABLE calendar_series
 DROP CHECK calendar_series_chk_1,
 DROP CHECK calendar_series_chk_2,
 ADD personal_options JSON NULL,
 MODIFY duration_minutes BIGINT UNSIGNED NOT NULL,
 MODIFY frequency ENUM('daily','weekly','monthly','weekdays') NOT NULL,
 ADD CONSTRAINT chk_series_kind CHECK (
    (personal_options IS NULL AND ((preparation_id IS NULL) <> (group_id IS NULL))
      AND duration_minutes BETWEEN 1 AND 1440 AND frequency IN ('daily','weekly'))
    OR (personal_options IS NOT NULL AND preparation_id IS NULL AND group_id IS NULL
      AND duration_minutes > 0 AND teacher_id IS NOT NULL))
SQL);
        }
        $this->db->query(<<<'SQL'
ALTER TABLE calendar_entries
 DROP CHECK calendar_entries_chk_3,
 ADD personal_options JSON NULL,
 ADD CONSTRAINT chk_entry_kind CHECK (
   (type='lesson' AND ((preparation_id IS NULL) <> (group_id IS NULL)) AND all_day=FALSE AND personal_options IS NULL)
   OR (type='personal' AND preparation_id IS NULL AND group_id IS NULL
       AND status IN ('scheduled','cancelled','conflict','superseded'))
   OR (type IN ('vacation','holiday') AND preparation_id IS NULL AND group_id IS NULL
       AND series_id IS NULL AND status IN ('scheduled','cancelled') AND personal_options IS NULL))
SQL);
    }

    public function down()
    {
        throw new RuntimeException('Restore the pre-migration backup to avoid losing personal calendar data.');
    }
}

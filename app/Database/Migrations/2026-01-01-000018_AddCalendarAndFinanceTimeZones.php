<?php

namespace App\Database\Migrations;

use App\Libraries\UserTimeZone;
use CodeIgniter\Database\Migration;
use RuntimeException;

class AddCalendarAndFinanceTimeZones extends Migration
{
    public function up()
    {
        $legacy = UserTimeZone::legacy()->getName();
        $default = $this->db->escape($legacy);
        $this->execute("ALTER TABLE calendar_work_hours ADD timezone VARCHAR(64) NOT NULL DEFAULT {$default}");
        $this->execute('ALTER TABLE calendar_entries ADD event_timezone VARCHAR(64) NULL');
        $this->execute("UPDATE calendar_entries SET event_timezone={$default} WHERE type<>'lesson'");
        $this->execute(<<<'SQL'
CREATE TABLE crm_time_settings (
    id TINYINT PRIMARY KEY,
    finance_timezone VARCHAR(64) NOT NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at DATETIME(6) NULL,
    CONSTRAINT chk_crm_time_settings_single_row CHECK (id = 1),
    CONSTRAINT fk_crm_time_settings_actor FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);
        $this->execute("INSERT INTO crm_time_settings (id, finance_timezone) VALUES (1, {$default})");
    }

    public function down()
    {
        // Removing the columns would lose the original civil-time zone of new rules/events.
        $legacy = $this->db->escape(UserTimeZone::legacy()->getName());
        $changed = $this->db->query("SELECT
            EXISTS(SELECT 1 FROM calendar_work_hours WHERE timezone <> {$legacy})
            OR EXISTS(SELECT 1 FROM calendar_entries WHERE event_timezone <> {$legacy})
            OR EXISTS(SELECT 1 FROM crm_time_settings WHERE updated_by IS NOT NULL OR finance_timezone <> {$legacy}) AS changed")->getRowArray();
        if ((int) $changed['changed'] !== 0) {
            throw new RuntimeException('Calendar or finance timezone settings would be lost. Restore from a verified backup.');
        }
        $this->execute('DROP TABLE crm_time_settings');
        $this->execute('ALTER TABLE calendar_entries DROP COLUMN event_timezone');
        $this->execute('ALTER TABLE calendar_work_hours DROP COLUMN timezone');
    }

    private function execute(string $sql): void
    {
        if ($this->db->query($sql) === false) {
            throw new RuntimeException('Calendar and finance timezone migration failed.');
        }
    }
}

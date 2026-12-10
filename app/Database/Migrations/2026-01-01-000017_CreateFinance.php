<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class CreateFinance extends Migration
{
    private const ENGINE = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci';

    public function up()
    {
        $this->checkTriggerPrivileges();
        $tables = [
            <<<'SQL'
CREATE TABLE finance_payments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id BIGINT UNSIGNED NULL,
    amount_cents BIGINT UNSIGNED NOT NULL,
    received_on DATE NOT NULL,
    method ENUM('robokassa') NOT NULL DEFAULT 'robokassa',
    reference VARCHAR(120) NULL UNIQUE,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL,
    confirmed_by BIGINT UNSIGNED NULL,
    confirmed_at DATETIME(6) NULL,
    CHECK (amount_cents > 0),
    CHECK ((confirmed_by IS NULL) = (confirmed_at IS NULL)),
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    FOREIGN KEY (confirmed_by) REFERENCES users(id)
)
SQL,
            <<<'SQL'
CREATE TABLE finance_allocations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payment_id BIGINT UNSIGNED NOT NULL,
    preparation_id BIGINT UNSIGNED NOT NULL,
    amount_cents BIGINT UNSIGNED NOT NULL,
    CHECK (amount_cents > 0),
    UNIQUE KEY uq_fin_allocation_preparation (id, preparation_id),
    KEY idx_fin_allocation_prep_fifo (preparation_id, id),
    FOREIGN KEY (payment_id) REFERENCES finance_payments(id),
    FOREIGN KEY (preparation_id) REFERENCES preparations(id)
)
SQL,
            <<<'SQL'
CREATE TABLE finance_tariffs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    previous_id BIGINT UNSIGNED NULL UNIQUE,
    name VARCHAR(150) NOT NULL,
    lesson_count SMALLINT UNSIGNED NOT NULL,
    price_cents BIGINT UNSIGNED NOT NULL,
    validity_days SMALLINT UNSIGNED NOT NULL,
    FOREIGN KEY (previous_id) REFERENCES finance_tariffs(id),
    CHECK (lesson_count BETWEEN 1 AND 10000 AND validity_days > 0 AND price_cents > 0)
)
SQL,
            <<<'SQL'
CREATE TABLE finance_packages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    preparation_id BIGINT UNSIGNED NOT NULL,
    tariff_id BIGINT UNSIGNED NULL,
    name VARCHAR(150) NOT NULL,
    lesson_count SMALLINT UNSIGNED NOT NULL,
    price_cents BIGINT UNSIGNED NOT NULL,
    validity_days SMALLINT UNSIGNED NOT NULL,
    purchased_at DATETIME(6) NOT NULL,
    added_validity_days INT UNSIGNED NOT NULL DEFAULT 0,
    activated_on DATE NULL,
    expires_before DATE NULL,
    expired_recorded_on DATE NULL,
    voided_at DATETIME(6) NULL,
    UNIQUE KEY uq_fin_package_preparation (id, preparation_id),
    KEY idx_fin_package_fifo (preparation_id, purchased_at, id),
    FOREIGN KEY (preparation_id) REFERENCES preparations(id),
    FOREIGN KEY (tariff_id) REFERENCES finance_tariffs(id),
    CHECK (lesson_count BETWEEN 1 AND 10000 AND validity_days > 0 AND price_cents > 0),
    CHECK ((activated_on IS NULL) = (expires_before IS NULL)),
    CHECK (expires_before IS NULL OR expires_before > activated_on)
)
SQL,
            <<<'SQL'
CREATE TABLE finance_funding (
    package_id BIGINT UNSIGNED NOT NULL,
    allocation_id BIGINT UNSIGNED NOT NULL,
    preparation_id BIGINT UNSIGNED NOT NULL,
    amount_cents BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (package_id, allocation_id),
    FOREIGN KEY (package_id, preparation_id) REFERENCES finance_packages(id, preparation_id),
    FOREIGN KEY (allocation_id, preparation_id) REFERENCES finance_allocations(id, preparation_id),
    CHECK (amount_cents > 0)
)
SQL,
            <<<'SQL'
CREATE TABLE finance_freezes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    package_id BIGINT UNSIGNED NOT NULL,
    starts_on DATE NOT NULL,
    scheduled_end_before DATE NULL,
    ended_before DATE NULL,
    open_package_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(ended_before IS NULL, package_id, NULL)) STORED UNIQUE,
    FOREIGN KEY (package_id) REFERENCES finance_packages(id),
    CHECK (scheduled_end_before IS NULL OR scheduled_end_before > starts_on),
    CHECK (ended_before IS NULL OR ended_before >= starts_on)
)
SQL,
            <<<'SQL'
CREATE TABLE finance_ledger (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kind ENUM('received','receipt_correction','allocated','allocation_reversed','package_created','package_voided',
        'debit','return','freeze','thaw','extension','expiry','draft_deleted','tariff_created','tariff_revised') NOT NULL,
    actor_id BIGINT UNSIGNED NULL,
    occurred_at DATETIME(6) NOT NULL,
    effective_on DATE NOT NULL,
    amount_cents BIGINT NOT NULL DEFAULT 0,
    lesson_count INT NOT NULL DEFAULT 0,
    payment_id BIGINT UNSIGNED NULL,
    allocation_id BIGINT UNSIGNED NULL,
    package_id BIGINT UNSIGNED NULL,
    preparation_id BIGINT UNSIGNED NULL,
    participant_id BIGINT UNSIGNED NULL,
    entry_id BIGINT UNSIGNED NULL,
    slot_no SMALLINT UNSIGNED NULL,
    reverses_id BIGINT UNSIGNED NULL UNIQUE,
    reason VARCHAR(255) NOT NULL,
    details JSON NULL,
    KEY idx_fin_ledger_kind (kind, id),
    KEY idx_fin_ledger_preparation (preparation_id, id),
    FOREIGN KEY (actor_id) REFERENCES users(id),
    FOREIGN KEY (payment_id) REFERENCES finance_payments(id),
    FOREIGN KEY (allocation_id) REFERENCES finance_allocations(id),
    FOREIGN KEY (package_id, preparation_id) REFERENCES finance_packages(id, preparation_id),
    FOREIGN KEY (preparation_id) REFERENCES preparations(id),
    FOREIGN KEY (participant_id) REFERENCES calendar_participants(id),
    FOREIGN KEY (entry_id) REFERENCES calendar_entries(id),
    FOREIGN KEY (reverses_id) REFERENCES finance_ledger(id),
    CHECK (package_id IS NULL OR preparation_id IS NOT NULL),
    CHECK (kind NOT IN ('debit','return') OR (package_id IS NOT NULL AND participant_id IS NOT NULL
           AND entry_id IS NOT NULL AND slot_no IS NOT NULL AND amount_cents * lesson_count >= 0
           AND ((kind='debit' AND lesson_count=1 AND reverses_id IS NULL)
             OR (kind='return' AND lesson_count=-1 AND reverses_id IS NOT NULL))))
)
SQL,
            <<<'SQL'
CREATE TABLE finance_slots (
    package_id BIGINT UNSIGNED NOT NULL,
    slot_no SMALLINT UNSIGNED NOT NULL,
    amount_cents BIGINT UNSIGNED NOT NULL,
    active_participant_id BIGINT UNSIGNED NULL UNIQUE,
    active_debit_id BIGINT UNSIGNED NULL UNIQUE,
    PRIMARY KEY (package_id, slot_no),
    FOREIGN KEY (package_id) REFERENCES finance_packages(id),
    FOREIGN KEY (active_participant_id) REFERENCES calendar_participants(id),
    FOREIGN KEY (active_debit_id) REFERENCES finance_ledger(id),
    CHECK (slot_no > 0 AND (active_participant_id IS NULL) = (active_debit_id IS NULL))
)
SQL,
            <<<'SQL'
CREATE TABLE finance_requests (
    actor_id BIGINT UNSIGNED NOT NULL,
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    result_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (actor_id, request_key),
    FOREIGN KEY (actor_id) REFERENCES users(id)
)
SQL,
            <<<'SQL'
CREATE TABLE finance_notifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    preparation_id BIGINT UNSIGNED NOT NULL,
    ledger_id BIGINT UNSIGNED NOT NULL,
    kind ENUM('remaining','expiry','freeze','thaw','extension') NOT NULL,
    remaining SMALLINT UNSIGNED NULL,
    read_at DATETIME(6) NULL,
    UNIQUE KEY uq_fin_notice_event (ledger_id, kind),
    FOREIGN KEY (preparation_id) REFERENCES preparations(id),
    FOREIGN KEY (ledger_id) REFERENCES finance_ledger(id)
)
SQL,
            <<<'SQL'
CREATE TABLE finance_checks (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    checked_at DATETIME(6) NOT NULL,
    issues JSON NOT NULL
)
SQL,
        ];
        foreach ($tables as $sql) {
            $this->ddl($sql . self::ENGINE);
        }
        foreach (['ledger', 'allocations', 'funding', 'tariffs'] as $fact) {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                $this->ddl("CREATE TRIGGER finance_{$fact}_no_" . strtolower($operation)
                    . " BEFORE {$operation} ON finance_{$fact} FOR EACH ROW SIGNAL SQLSTATE '45000'"
                    . " SET MESSAGE_TEXT = 'Financial facts are immutable'");
            }
        }
        foreach (['packages', 'slots', 'freezes'] as $fact) {
            $this->ddl("CREATE TRIGGER finance_{$fact}_no_delete BEFORE DELETE ON finance_{$fact}"
                . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Financial facts cannot be deleted'");
        }
        $this->ddl(<<<'SQL'
CREATE TRIGGER finance_packages_snapshot BEFORE UPDATE ON finance_packages
FOR EACH ROW BEGIN
    IF NEW.id<>OLD.id OR NEW.preparation_id<>OLD.preparation_id OR NOT (NEW.tariff_id <=> OLD.tariff_id)
       OR BINARY NEW.name<>BINARY OLD.name OR NEW.lesson_count<>OLD.lesson_count OR NEW.price_cents<>OLD.price_cents
       OR NEW.validity_days<>OLD.validity_days OR NEW.purchased_at<>OLD.purchased_at
       OR (OLD.activated_on IS NOT NULL AND NOT (NEW.activated_on <=> OLD.activated_on))
       OR (OLD.voided_at IS NOT NULL AND NOT (NEW.voided_at <=> OLD.voided_at)) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Package purchase terms are immutable';
    END IF;
END
SQL);
        $this->ddl(<<<'SQL'
CREATE TRIGGER finance_slots_snapshot BEFORE UPDATE ON finance_slots
FOR EACH ROW BEGIN
    IF NEW.package_id<>OLD.package_id OR NEW.slot_no<>OLD.slot_no OR NEW.amount_cents<>OLD.amount_cents THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Package slot cost is immutable';
    END IF;
END
SQL);
        $this->ddl(<<<'SQL'
CREATE TRIGGER finance_freezes_history BEFORE UPDATE ON finance_freezes
FOR EACH ROW BEGIN
    IF NEW.id<>OLD.id OR NEW.package_id<>OLD.package_id OR NEW.starts_on<>OLD.starts_on
       OR NOT (NEW.scheduled_end_before <=> OLD.scheduled_end_before) OR OLD.ended_before IS NOT NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Freeze dates are immutable after closure';
    END IF;
END
SQL);
        $this->ddl(<<<'SQL'
CREATE TRIGGER finance_payments_confirmed_no_delete BEFORE DELETE ON finance_payments
FOR EACH ROW BEGIN
    IF OLD.confirmed_at IS NOT NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Confirmed payment cannot be deleted';
    END IF;
END
SQL);
        $this->ddl(<<<'SQL'
CREATE TRIGGER finance_payments_confirmed_immutable BEFORE UPDATE ON finance_payments
FOR EACH ROW BEGIN
    IF OLD.confirmed_at IS NOT NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Confirmed payment is immutable';
    END IF;
END
SQL);
    }

    private function checkTriggerPrivileges(): void
    {
        $this->ddl('CREATE TABLE finance_017_probe (id TINYINT PRIMARY KEY)' . self::ENGINE);
        try {
            $this->ddl("CREATE TRIGGER finance_017_probe_trigger BEFORE DELETE ON finance_017_probe"
                . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Finance migration preflight'");
        } finally {
            $this->ddl('DROP TABLE finance_017_probe');
        }
    }

    private function ddl(string $sql): void
    {
        if ($this->db->query($sql) === false) {
            throw new RuntimeException('Finance migration DDL failed. Check MySQL DDL and TRIGGER privileges.');
        }
    }

    public function down()
    {
        if ($this->db->table('finance_payments')->countAllResults() || $this->db->table('finance_ledger')->countAllResults()) {
            throw new RuntimeException('Finance data exists. Restore from a verified backup to roll back.');
        }
        foreach (['checks', 'notifications', 'requests', 'slots', 'ledger', 'freezes', 'funding', 'packages',
            'tariffs', 'allocations', 'payments'] as $table) {
            $this->forge->dropTable('finance_' . $table);
        }
    }
}

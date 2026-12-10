<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class CreateNotifications extends Migration
{
    public function up(): void
    {
        $tables = [
            <<<'SQL'
CREATE TABLE notification_preferences (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    channels JSON NOT NULL,
    quiet_start CHAR(5) NULL,
    quiet_end CHAR(5) NULL,
    CONSTRAINT notification_preferences_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
)
SQL,
            <<<'SQL'
CREATE TABLE notification_inbox (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    event_key CHAR(64) CHARACTER SET ascii NOT NULL,
    category VARCHAR(24) NOT NULL,
    title VARCHAR(180) NOT NULL,
    message VARCHAR(1000) NOT NULL,
    object_type VARCHAR(24) NULL,
    object_id BIGINT UNSIGNED NULL,
    critical TINYINT(1) NOT NULL DEFAULT 0,
    in_app TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    read_at DATETIME NULL,
    hidden_at DATETIME NULL,
    reminder_start DATETIME(6) NULL,
    reminder_expires DATETIME NULL,
    UNIQUE KEY notification_user_event (user_id, event_key),
    KEY notification_user_inbox (user_id, in_app, hidden_at, id),
    KEY notification_unread (user_id, in_app, hidden_at, read_at),
    CONSTRAINT notification_inbox_user FOREIGN KEY (user_id) REFERENCES users(id)
)
SQL,
            <<<'SQL'
CREATE TABLE notification_deliveries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    notification_id BIGINT UNSIGNED NOT NULL,
    channel VARCHAR(12) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'pending',
    available_at DATETIME NOT NULL,
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    batch_key CHAR(64) CHARACTER SET ascii NULL,
    UNIQUE KEY notification_channel (notification_id, channel),
    KEY notification_available (status, available_at, id),
    CONSTRAINT notification_delivery_inbox FOREIGN KEY (notification_id) REFERENCES notification_inbox(id)
)
SQL,
            <<<'SQL'
CREATE TABLE notification_delivery_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    delivery_id BIGINT UNSIGNED NOT NULL,
    occurred_at DATETIME NOT NULL,
    outcome VARCHAR(16) NOT NULL,
    attempt SMALLINT UNSIGNED NOT NULL,
    KEY notification_delivery_history (delivery_id, id),
    CONSTRAINT notification_log_delivery FOREIGN KEY (delivery_id) REFERENCES notification_deliveries(id)
)
SQL,
        ];
        foreach ($tables as $sql) {
            if (! $this->db->query($sql . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci')) {
                throw new RuntimeException('Cannot create notification tables.');
            }
        }
    }

    public function down(): void
    {
        foreach (['notification_delivery_log', 'notification_deliveries', 'notification_inbox', 'notification_preferences'] as $table) {
            $this->forge->dropTable($table, true);
        }
    }
}

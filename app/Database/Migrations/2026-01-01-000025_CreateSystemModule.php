<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class CreateSystemModule extends Migration
{
    public function up(): void
    {
        $tables = [
            'system_preferences' => 'scope_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, version INT UNSIGNED NOT NULL DEFAULT 0, values_json JSON NOT NULL',
            'system_events' => 'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, owner_id BIGINT UNSIGNED NOT NULL,
                actor_id BIGINT UNSIGNED NULL, category VARCHAR(32) NOT NULL, action VARCHAR(48) NOT NULL,
                object_id BIGINT UNSIGNED NULL, occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                before_state JSON NULL, after_state JSON NULL, INDEX owner_cursor (owner_id,id),
                INDEX owner_categories (owner_id,category,id), INDEX owner_time (owner_id,occurred_at,id)',
            'auth_recovery_limits' => 'bucket BINARY(32) NOT NULL, window_start BIGINT UNSIGNED NOT NULL,
                hits INT UNSIGNED NOT NULL, PRIMARY KEY (bucket,window_start), INDEX expiry (window_start)',
            'private_file_facts' => 'source ENUM("homework","learning") NOT NULL, file_id BIGINT UNSIGNED NOT NULL,
                sha256 CHAR(64) CHARACTER SET ascii NOT NULL, uploaded_by BIGINT UNSIGNED NULL, uploaded_at DATETIME(6) NULL,
                PRIMARY KEY (source,file_id)',
            'system_backups' => 'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, requested_by BIGINT UNSIGNED NOT NULL,
                status ENUM("queued","running","created","verified","restored","restore_failed","failed") NOT NULL,
                requested_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), finished_at DATETIME(6) NULL,
                artifact CHAR(64) CHARACTER SET ascii UNIQUE, bytes BIGINT UNSIGNED NULL,
                sha256 CHAR(64) CHARACTER SET ascii NULL, schema_version VARCHAR(40) NULL, app_version VARCHAR(64) NULL,
                INDEX status_id (status,id)',
        ];
        foreach ($tables as $table => $definition) {
            if ($this->db->query("CREATE TABLE $table ($definition) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") === false) {
                throw new RuntimeException('System module migration failed.');
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the verified pre-025 backup to roll back.');
    }
}

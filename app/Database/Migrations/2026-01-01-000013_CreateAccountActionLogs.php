<?php
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;

class CreateAccountActionLogs extends Migration
{
    public function up()
    {
        $this->db->query(<<<'SQL'
CREATE TABLE `account_action_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_user_id` BIGINT UNSIGNED NOT NULL,
  `target_user_id` BIGINT UNSIGNED NOT NULL,
  `action` ENUM('approve','reject','block','unblock','revoke_session') NOT NULL,
  `old_status` VARCHAR(24) NULL,
  `new_status` VARCHAR(24) NULL,
  `reason` VARCHAR(1000) NULL,
  `metadata` JSON NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  KEY `idx_account_logs_target_time` (`target_user_id`, `created_at`),
  KEY `idx_account_logs_actor_time` (`actor_user_id`, `created_at`),
  CONSTRAINT `fk_account_logs_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_account_logs_target` FOREIGN KEY (`target_user_id`) REFERENCES `users` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL);
    }

    public function down()
    {
        $this->db->query('DROP TABLE IF EXISTS `account_action_logs`');
    }
}

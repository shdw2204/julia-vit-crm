<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateUsers extends Migration
{
    public function up()
    {
        $this->db->query(<<<'SQL'
CREATE TABLE `users` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(254) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('teacher','student') NOT NULL,
  `status` ENUM('pending','active','rejected','blocked','archived') NOT NULL DEFAULT 'pending',
  `email_verified_at` DATETIME(6) NULL,
  `last_login_at` DATETIME(6) NULL,
  `timezone` VARCHAR(64) NOT NULL DEFAULT 'UTC',
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  `blocked_at` DATETIME(6) NULL,
  `archived_at` DATETIME(6) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_role_status` (`role`, `status`),
  CONSTRAINT `chk_users_email_nonempty` CHECK (CHAR_LENGTH(TRIM(`email`)) > 0),
  CONSTRAINT `chk_users_password_hash_nonempty` CHECK (CHAR_LENGTH(`password_hash`) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL);
    }

    public function down()
    {
        $this->db->query('DROP TABLE IF EXISTS `users`');
    }
}

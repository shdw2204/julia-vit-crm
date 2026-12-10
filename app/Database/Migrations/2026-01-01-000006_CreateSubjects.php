<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateSubjects extends Migration
{
    public function up()
    {
        $this->db->query(<<<'SQL'
CREATE TABLE `subjects` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(150) NOT NULL,
  `slug` VARCHAR(160) NOT NULL,
  `color` CHAR(7) NULL,
  `icon` VARCHAR(100) NULL,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` ENUM('active','archived') NOT NULL DEFAULT 'active',
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_subjects_slug` (`slug`),
  KEY `idx_subjects_status_sort` (`status`, `sort_order`),
  CONSTRAINT `chk_subjects_name_nonempty` CHECK (CHAR_LENGTH(TRIM(`name`)) > 0),
  CONSTRAINT `chk_subjects_color_hex` CHECK (`color` IS NULL OR `color` REGEXP '^#[0-9A-Fa-f]{6}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL);

        $this->db->query(<<<'SQL'
INSERT INTO `subjects` (`name`, `slug`, `sort_order`, `status`)
VALUES ('Химия', 'chemistry', 10, 'active')
SQL);
    }

    public function down()
    {
        $this->db->query('DROP TABLE IF EXISTS `subjects`');
    }
}

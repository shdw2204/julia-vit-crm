<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateDirections extends Migration
{
    public function up()
    {
        $this->db->query(<<<'SQL'
CREATE TABLE `directions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL,
  `slug` VARCHAR(100) NOT NULL,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` ENUM('active','archived') NOT NULL DEFAULT 'active',
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_directions_slug` (`slug`),
  KEY `idx_directions_status_sort` (`status`, `sort_order`),
  CONSTRAINT `chk_directions_name_nonempty` CHECK (CHAR_LENGTH(TRIM(`name`)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL);

        $this->db->query(<<<'SQL'
INSERT INTO `directions` (`name`, `slug`, `sort_order`, `status`)
VALUES
  ('ЕГЭ', 'ege', 10, 'active'),
  ('ОГЭ', 'oge', 20, 'active')
SQL);
    }

    public function down()
    {
        $this->db->query('DROP TABLE IF EXISTS `directions`');
    }
}

<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateStudentGroups extends Migration
{
    public function up()
    {
        $this->db->query(<<<'SQL'
CREATE TABLE `student_groups` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `preparation_id` BIGINT UNSIGNED NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `color` CHAR(7) NULL,
  `max_members` SMALLINT UNSIGNED NULL,
  `status` ENUM('forming','active','paused','completed','archived') NOT NULL DEFAULT 'forming',
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  `archived_at` DATETIME(6) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_student_groups_id_preparation` (`id`, `preparation_id`),
  KEY `idx_student_groups_preparation_status` (`preparation_id`, `status`),
  CONSTRAINT `fk_student_groups_preparation` FOREIGN KEY (`preparation_id`) REFERENCES `preparations` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `chk_student_groups_name_nonempty` CHECK (CHAR_LENGTH(TRIM(`name`)) > 0),
  CONSTRAINT `chk_student_groups_color_hex` CHECK (`color` IS NULL OR `color` REGEXP '^#[0-9A-Fa-f]{6}$'),
  CONSTRAINT `chk_student_groups_max_members` CHECK (`max_members` IS NULL OR `max_members` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL);
    }

    public function down()
    {
        $this->db->query('DROP TABLE IF EXISTS `student_groups`');
    }
}

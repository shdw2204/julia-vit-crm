<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateGroupMemberships extends Migration
{
    public function up()
    {
        $this->db->query(<<<'SQL'
CREATE TABLE `group_memberships` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `group_id` BIGINT UNSIGNED NOT NULL,
  `preparation_id` BIGINT UNSIGNED NOT NULL,
  `student_id` BIGINT UNSIGNED NOT NULL,
  `status` ENUM('active','ended') NOT NULL DEFAULT 'active',
  `active_student_id` BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN `status` = 'active' THEN `student_id` ELSE NULL END) STORED,
  `joined_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `left_at` DATETIME(6) NULL,
  `created_by` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_group_memberships_active_student_preparation` (`preparation_id`, `active_student_id`),
  KEY `idx_group_memberships_student_joined` (`student_id`, `joined_at`),
  KEY `idx_group_memberships_group_status` (`group_id`, `status`),
  CONSTRAINT `fk_group_memberships_group_preparation` FOREIGN KEY (`group_id`, `preparation_id`) REFERENCES `student_groups` (`id`, `preparation_id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_group_memberships_preparation_student` FOREIGN KEY (`preparation_id`, `student_id`) REFERENCES `preparations` (`id`, `student_id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_group_memberships_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `chk_group_memberships_dates` CHECK (`left_at` IS NULL OR `left_at` >= `joined_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL);
    }

    public function down()
    {
        $this->db->query('DROP TABLE IF EXISTS `group_memberships`');
    }
}

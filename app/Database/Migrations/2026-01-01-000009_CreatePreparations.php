<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreatePreparations extends Migration
{
    public function up()
    {
        $this->db->query(<<<'SQL'
CREATE TABLE `preparations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `student_id` BIGINT UNSIGNED NOT NULL,
  `subject_id` BIGINT UNSIGNED NOT NULL,
  `direction_id` BIGINT UNSIGNED NOT NULL,
  `exam_year` SMALLINT UNSIGNED NOT NULL,
  `format` ENUM('individual','group') NOT NULL,
  `status` ENUM('active','paused','completed','archived') NOT NULL DEFAULT 'active',
  `active_student_id` BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN `status` = 'active' THEN `student_id` ELSE NULL END) STORED,
  `active_subject_id` BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN `status` = 'active' THEN `subject_id` ELSE NULL END) STORED,
  `active_direction_id` BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN `status` = 'active' THEN `direction_id` ELSE NULL END) STORED,
  `active_exam_year` SMALLINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN `status` = 'active' THEN `exam_year` ELSE NULL END) STORED,
  `started_at` DATE NULL,
  `ended_at` DATE NULL,
  `created_by` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  `archived_at` DATETIME(6) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_preparations_id_student` (`id`, `student_id`),
  UNIQUE KEY `uq_preparations_active_identity` (`active_student_id`, `active_subject_id`, `active_direction_id`, `active_exam_year`),
  KEY `idx_preparations_student_status` (`student_id`, `status`),
  KEY `idx_preparations_subject_direction_year` (`subject_id`, `direction_id`, `exam_year`),
  CONSTRAINT `fk_preparations_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_preparations_subject` FOREIGN KEY (`subject_id`) REFERENCES `subjects` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_preparations_direction` FOREIGN KEY (`direction_id`) REFERENCES `directions` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_preparations_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `chk_preparations_exam_year` CHECK (`exam_year` BETWEEN 2000 AND 2200),
  CONSTRAINT `chk_preparations_dates` CHECK (`ended_at` IS NULL OR `started_at` IS NULL OR `ended_at` >= `started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL);
    }

    public function down()
    {
        $this->db->query('DROP TABLE IF EXISTS `preparations`');
    }
}

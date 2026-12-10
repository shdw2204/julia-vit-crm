<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateStudentProfileHistory extends Migration
{
    public function up()
    {
        $this->db->query(<<<'SQL'
CREATE TABLE `student_profile_history` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `student_id` BIGINT UNSIGNED NOT NULL,
  `changed_by` BIGINT UNSIGNED NOT NULL,
  `old_values` JSON NOT NULL,
  `new_values` JSON NOT NULL,
  `change_reason` VARCHAR(500) NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  KEY `idx_student_profile_history_student_created` (`student_id`, `created_at`),
  CONSTRAINT `fk_student_profile_history_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_student_profile_history_changed_by` FOREIGN KEY (`changed_by`) REFERENCES `users` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL);
    }

    public function down()
    {
        $this->db->query('DROP TABLE IF EXISTS `student_profile_history`');
    }
}

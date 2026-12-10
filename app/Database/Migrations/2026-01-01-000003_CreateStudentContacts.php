<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateStudentContacts extends Migration
{
    public function up()
    {
        $this->db->query(<<<'SQL'
CREATE TABLE `student_contacts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `student_id` BIGINT UNSIGNED NOT NULL,
  `full_name` VARCHAR(255) NOT NULL,
  `relationship` VARCHAR(100) NULL,
  `phone` VARCHAR(32) NULL,
  `email` VARCHAR(254) NULL,
  `comment` VARCHAR(500) NULL,
  `is_primary` TINYINT(1) NOT NULL DEFAULT 0,
  `primary_student_id` BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN `is_primary` = 1 THEN `student_id` ELSE NULL END) STORED,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_student_contacts_primary_student` (`primary_student_id`),
  KEY `idx_student_contacts_student` (`student_id`),
  CONSTRAINT `fk_student_contacts_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `chk_student_contacts_full_name_nonempty` CHECK (CHAR_LENGTH(TRIM(`full_name`)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL);
    }

    public function down()
    {
        $this->db->query('DROP TABLE IF EXISTS `student_contacts`');
    }
}

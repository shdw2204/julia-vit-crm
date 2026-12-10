<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateSubjectDirectionRules extends Migration
{
    public function up()
    {
        $this->db->query(<<<'SQL'
CREATE TABLE `subject_direction_rules` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `subject_id` BIGINT UNSIGNED NOT NULL,
  `direction_id` BIGINT UNSIGNED NOT NULL,
  `is_allowed` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_subject_direction_rule` (`subject_id`, `direction_id`),
  KEY `idx_subject_direction_rules_direction` (`direction_id`),
  CONSTRAINT `fk_subject_direction_rules_subject` FOREIGN KEY (`subject_id`) REFERENCES `subjects` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_subject_direction_rules_direction` FOREIGN KEY (`direction_id`) REFERENCES `directions` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL);
    }

    public function down()
    {
        $this->db->query('DROP TABLE IF EXISTS `subject_direction_rules`');
    }
}

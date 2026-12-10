<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class NormalizeGroupCohorts extends Migration
{
    public function up()
    {
        // Preserve the subject, direction and exam year from the preparation
        // that originally owned each group before detaching the group from one student.
        $this->db->query("ALTER TABLE `student_groups`
            ADD COLUMN `subject_id` BIGINT UNSIGNED NULL AFTER `id`,
            ADD COLUMN `direction_id` BIGINT UNSIGNED NULL AFTER `subject_id`,
            ADD COLUMN `exam_year` SMALLINT UNSIGNED NULL AFTER `direction_id`");

        $this->db->query("UPDATE `student_groups` g
            INNER JOIN `preparations` p ON p.`id` = g.`preparation_id`
            SET g.`subject_id` = p.`subject_id`,
                g.`direction_id` = p.`direction_id`,
                g.`exam_year` = p.`exam_year`");

        $this->db->query("ALTER TABLE `group_memberships`
            DROP FOREIGN KEY `fk_group_memberships_group_preparation`");

        $this->db->query("ALTER TABLE `student_groups`
            MODIFY COLUMN `subject_id` BIGINT UNSIGNED NOT NULL,
            MODIFY COLUMN `direction_id` BIGINT UNSIGNED NOT NULL,
            MODIFY COLUMN `exam_year` SMALLINT UNSIGNED NOT NULL,
            DROP FOREIGN KEY `fk_student_groups_preparation`,
            DROP INDEX `uq_student_groups_id_preparation`,
            DROP INDEX `idx_student_groups_preparation_status`,
            DROP COLUMN `preparation_id`,
            ADD KEY `idx_student_groups_cohort_status` (`subject_id`, `direction_id`, `exam_year`, `status`),
            ADD CONSTRAINT `fk_student_groups_subject` FOREIGN KEY (`subject_id`) REFERENCES `subjects` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
            ADD CONSTRAINT `fk_student_groups_direction` FOREIGN KEY (`direction_id`) REFERENCES `directions` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
            ADD CONSTRAINT `chk_student_groups_exam_year` CHECK (`exam_year` BETWEEN 2000 AND 2200)");

        // A group is now a cohort shared by many student-specific preparations.
        $this->db->query("ALTER TABLE `group_memberships`
            ADD CONSTRAINT `fk_group_memberships_group` FOREIGN KEY (`group_id`) REFERENCES `student_groups` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT");
    }

    public function down()
    {
        // A group may now contain multiple student preparations. Refuse a lossy rollback.
        $multiple = $this->db->query("SELECT COUNT(*) AS `cnt` FROM (
            SELECT `group_id` FROM `group_memberships`
            GROUP BY `group_id` HAVING COUNT(DISTINCT `preparation_id`) > 1
        ) x")->getRowArray();
        $empty = $this->db->query("SELECT COUNT(*) AS `cnt` FROM `student_groups` g
            LEFT JOIN `group_memberships` gm ON gm.`group_id`=g.`id`
            WHERE gm.`id` IS NULL")->getRowArray();

        if ((int) ($multiple['cnt'] ?? 0) > 0 || (int) ($empty['cnt'] ?? 0) > 0) {
            throw new RuntimeException('Cannot roll back cohort groups safely: a group has multiple or no student preparations. Reconcile group ownership before rollback.');
        }

        $this->db->query("ALTER TABLE `student_groups`
            ADD COLUMN `preparation_id` BIGINT UNSIGNED NULL AFTER `id`");
        $this->db->query("UPDATE `student_groups` g
            INNER JOIN (
                SELECT `group_id`, MIN(`preparation_id`) AS `preparation_id`
                FROM `group_memberships` GROUP BY `group_id`
            ) gm ON gm.`group_id`=g.`id`
            SET g.`preparation_id`=gm.`preparation_id`");
        $legacyIndex = $this->db->query("SHOW INDEX FROM `student_groups`
            WHERE Key_name = 'idx_student_groups_preparation_status'")->getResultArray();
        if ($legacyIndex !== []) {
            $this->db->query("ALTER TABLE `student_groups` DROP INDEX `idx_student_groups_preparation_status`");
        }
        $this->db->query("ALTER TABLE `student_groups`
            MODIFY COLUMN `preparation_id` BIGINT UNSIGNED NOT NULL,
            DROP FOREIGN KEY `fk_student_groups_subject`,
            DROP FOREIGN KEY `fk_student_groups_direction`,
            DROP CHECK `chk_student_groups_exam_year`,
            DROP INDEX `idx_student_groups_cohort_status`,
            DROP COLUMN `subject_id`,
            DROP COLUMN `direction_id`,
            DROP COLUMN `exam_year`,
            ADD UNIQUE KEY `uq_student_groups_id_preparation` (`id`, `preparation_id`),
            ADD KEY `idx_student_groups_preparation_status` (`preparation_id`, `status`),
            ADD CONSTRAINT `fk_student_groups_preparation` FOREIGN KEY (`preparation_id`) REFERENCES `preparations` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT");

        $this->db->query("ALTER TABLE `group_memberships`
            DROP FOREIGN KEY `fk_group_memberships_group`,
            ADD CONSTRAINT `fk_group_memberships_group_preparation` FOREIGN KEY (`group_id`, `preparation_id`) REFERENCES `student_groups` (`id`, `preparation_id`) ON UPDATE RESTRICT ON DELETE RESTRICT");
    }
}

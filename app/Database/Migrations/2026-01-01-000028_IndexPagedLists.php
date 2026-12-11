<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class IndexPagedLists extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE students ADD INDEX crm_students_owner_name (created_by,full_name,id),
            ADD INDEX crm_students_owner_status_name (created_by,status,full_name,id)');
        $this->db->query('ALTER TABLE preparations ADD INDEX crm_preparations_owner_created (created_by,created_at,id)');
        $this->db->query('ALTER TABLE student_notes ADD INDEX crm_notes_card_pinned (student_id,created_by,status,is_pinned,updated_at,id)');
        $this->db->query('ALTER TABLE group_memberships ADD INDEX crm_members_group_joined (group_id,joined_at,id)');
        $this->db->query('ALTER TABLE learning_programs ADD INDEX crm_programs_owner_updated (teacher_id,updated_at,id)');
        $this->db->query('ALTER TABLE finance_packages ADD INDEX crm_packages_purchased (purchased_at,id),
            ADD INDEX crm_packages_preparation_purchased (preparation_id,purchased_at,id)');
        $this->db->query('ALTER TABLE calendar_entries ADD INDEX crm_calendar_type_start (type,starts_at,id)');
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the verified pre-028 backup to roll back.');
    }
}

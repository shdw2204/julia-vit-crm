<?php
namespace App\Database\Migrations;

final class TeacherLinks extends \CodeIgniter\Database\Migration
{
    public function up(): void
    {
        $this->db->query("CREATE TABLE teacher_receipts (
            payment_id BIGINT UNSIGNED PRIMARY KEY, preparation_id BIGINT UNSIGNED NOT NULL,
            quantity INT UNSIGNED NOT NULL, comment VARCHAR(500) NOT NULL,
            FOREIGN KEY (payment_id) REFERENCES finance_payments(id) ON DELETE CASCADE,
            FOREIGN KEY (preparation_id) REFERENCES preparations(id))");
        $this->db->query("ALTER TABLE homework_assignments ADD plan_topic JSON NULL");
    }

    public function down(): void
    {
        if ($this->db->table('teacher_receipts')->countAllResults()
            || $this->db->table('homework_assignments')->where('plan_topic IS NOT NULL',null,false)->countAllResults()) {
            throw new \RuntimeException('Preserve payment and homework links.');
        }
        $this->db->query('ALTER TABLE homework_assignments DROP COLUMN plan_topic');
        $this->db->query('DROP TABLE teacher_receipts');
    }
}

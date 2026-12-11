<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class LinkStudentFinanceNotices extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE notification_inbox ADD INDEX notification_event_lookup (event_key)');
        foreach (['finance', 'remaining'] as $prefix) {
            $this->db->query("UPDATE finance_ledger l JOIN notification_inbox n
                ON n.event_key=SHA2(CONCAT(?, ':', l.id),256)
                JOIN users u ON u.id=n.user_id AND u.role='student'
                SET n.object_id=l.id
                WHERE n.object_type='finance' AND n.object_id IS NULL AND n.category IN ('payment','package')", [$prefix]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the verified pre-030 backup to roll back.');
    }
}

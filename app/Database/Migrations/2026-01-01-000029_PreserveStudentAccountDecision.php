<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class PreserveStudentAccountDecision extends Migration
{
    public function up(): void
    {
        $this->db->query("ALTER TABLE users ADD COLUMN resume_status ENUM('pending','active','rejected') NULL");
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the verified pre-029 backup to roll back.');
    }
}

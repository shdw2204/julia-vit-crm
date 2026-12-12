<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class AddHomeworkMaterialUrl extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE homework_assignments ADD COLUMN material_url TEXT NULL');
    }

    public function down(): void
    {
        if ($this->db->table('homework_assignments')->where('material_url IS NOT NULL', null, false)->get(1)->getRowArray()) {
            throw new RuntimeException('Cannot remove stored homework links.');
        }
        $this->db->query('ALTER TABLE homework_assignments DROP COLUMN material_url');
    }
}

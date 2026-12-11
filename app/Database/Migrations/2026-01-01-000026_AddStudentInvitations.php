<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class AddStudentInvitations extends Migration
{
    public function up(): void
    {
        $this->db->query(<<<'SQL'
CREATE TABLE student_invitations (
    student_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    email VARCHAR(254) NOT NULL,
    token_hash BINARY(32) NOT NULL UNIQUE,
    issued_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    closed_at DATETIME NULL,
    status ENUM('pending','revoked','used') NOT NULL,
    delivery ENUM('pending','sent','failed') NOT NULL,
    CONSTRAINT student_invitation_card FOREIGN KEY (student_id) REFERENCES students(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL);
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE student_invitations');
    }
}

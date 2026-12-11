<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class AddRobokassaTestOrders extends Migration
{
    public function up(): void
    {
        $this->db->query(<<<'SQL'
CREATE TABLE robokassa_test_orders (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    nonce CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    merchant VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    teacher_id BIGINT UNSIGNED NOT NULL,
    preparation_id BIGINT UNSIGNED NOT NULL,
    tariff_id BIGINT UNSIGNED NOT NULL,
    amount_cents BIGINT UNSIGNED NOT NULL,
    terms JSON NOT NULL,
    payment_id BIGINT UNSIGNED NULL UNIQUE,
    package_id BIGINT UNSIGNED NULL UNIQUE,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    paid_at DATETIME(6) NULL,
    UNIQUE KEY robokassa_request (student_id, request_key),
    INDEX robokassa_student_history (student_id, id),
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (teacher_id) REFERENCES users(id),
    FOREIGN KEY (preparation_id) REFERENCES preparations(id),
    FOREIGN KEY (tariff_id) REFERENCES finance_tariffs(id),
    FOREIGN KEY (payment_id) REFERENCES finance_payments(id),
    FOREIGN KEY (package_id) REFERENCES finance_packages(id),
    CHECK (amount_cents > 0),
    CHECK ((paid_at IS NULL AND payment_id IS NULL AND package_id IS NULL)
        OR (paid_at IS NOT NULL AND payment_id IS NOT NULL AND package_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the verified pre-027 backup to roll back.');
    }
}

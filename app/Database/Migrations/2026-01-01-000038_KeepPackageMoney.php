<?php
declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class KeepPackageMoney extends Migration
{
    public function up(): void
    {
        $this->db->query(<<<'SQL'
CREATE TABLE finance_residual_funding (
    source_package_id BIGINT UNSIGNED NOT NULL,
    package_id BIGINT UNSIGNED NOT NULL,
    preparation_id BIGINT UNSIGNED NOT NULL,
    amount_cents BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (package_id,source_package_id),
    KEY residual_source (source_package_id),
    FOREIGN KEY (source_package_id,preparation_id) REFERENCES finance_packages(id,preparation_id),
    FOREIGN KEY (package_id,preparation_id) REFERENCES finance_packages(id,preparation_id),
    CHECK (amount_cents>0 AND source_package_id<>package_id)
) ENGINE=InnoDB
SQL);
        foreach (['UPDATE','DELETE'] as $action) {
            $name = 'finance_residual_no_'.strtolower($action);
            $this->db->query("CREATE TRIGGER $name BEFORE $action ON finance_residual_funding FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Residual funding is immutable'");
        }
    }

    public function down(): void
    {
        if ($this->db->table('finance_residual_funding')->countAllResults()) {
            throw new RuntimeException('Cannot delete retained-money transfers.');
        }
        $this->db->query('DROP TABLE finance_residual_funding');
    }
}

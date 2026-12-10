<?php

declare(strict_types=1);

namespace App\Database\MySQLi;

use CodeIgniter\Database\Exceptions\DatabaseException;

class Connection extends \CodeIgniter\Database\MySQLi\Connection
{
    public function connect(bool $persistent = false)
    {
        $connection = parent::connect($persistent);

        if ($connection === false) {
            return false;
        }

        try {
            if (!$connection->query("SET SESSION time_zone = '+00:00'")) {
                throw new \RuntimeException('MySQL rejected UTC session timezone.');
            }
        } catch (\Throwable $e) {
            $connection->close();

            throw new DatabaseException(
                'Unable to set MySQL session timezone to UTC.',
                (int) $e->getCode(),
                $e
            );
        }

        return $connection;
    }
}

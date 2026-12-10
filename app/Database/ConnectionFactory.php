<?php

declare(strict_types=1);

namespace App\Database;

use App\Database\MySQLi\Connection;
use CodeIgniter\Database\Database;

final class ConnectionFactory extends Database
{
    protected function initDriver(string $driver, string $class, $argument): object
    {
        if ($driver === 'MySQLi' && $class === 'Connection') {
            return new Connection($argument);
        }

        return parent::initDriver($driver, $class, $argument);
    }
}

<?php

namespace Config;

use App\Database\ConnectionFactory;
use CodeIgniter\Database\Config;

/**
 * Database configuration. Credentials are read from .env.
 * The connection factory initializes each MySQLi session in UTC.
 */
class Database extends Config
{
    public string $filesPath = APPPATH . 'Database' . DIRECTORY_SEPARATOR;

    public string $defaultGroup = 'default';

    public array $default = [
        'DSN'          => '',
        'hostname'     => '',
        'username'     => '',
        'password'     => '',
        'database'     => '',
        'DBDriver'     => 'MySQLi',
        'DBPrefix'     => '',
        'pConnect'     => false,
        'DBDebug'      => true,
        'charset'      => 'utf8mb4',
        'DBCollat'     => 'utf8mb4_0900_ai_ci',
        'swapPre'      => '',
        'encrypt'      => false,
        'compress'     => false,
        'strictOn'     => true,
        'failover'     => [],
        'port'         => 3306,
        'numberNative' => false,
        'foundRows'    => false,
        'dateFormat'   => [
            'date'     => 'Y-m-d',
            'datetime' => 'Y-m-d H:i:s',
            'time'     => 'H:i:s',
        ],
    ];

    protected static function ensureFactory(): void
    {
        if (! static::$factory instanceof ConnectionFactory) {
            static::$factory = new ConnectionFactory();
        }
    }

    public function __construct()
    {
        parent::__construct();

        // Avoid leaking database errors in production.
        if (ENVIRONMENT === 'production') {
            $this->default['DBDebug'] = false;
        }
    }
}

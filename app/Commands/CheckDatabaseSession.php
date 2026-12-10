<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\MySQLi\Connection;
use Config\Database;

final class CheckDatabaseSession extends BaseCommand
{
    protected $group = 'CRM';
    protected $name = 'crm:db-session-check';
    protected $description = 'Verify the configured MySQLi driver and UTC session without changing data.';

    public function run(array $params): int
    {
        /** @var Database $config */
        $config = config(Database::class);
        $driver = $config->default['DBDriver'];

        try {
            $db = Database::connect();
            $session = $db->query(<<<'SQL'
SELECT VERSION() AS server_version, @@session.time_zone AS session_timezone,
       @@global.time_zone AS server_timezone, TIMESTAMPDIFF(MICROSECOND, UTC_TIMESTAMP(6), NOW(6)) AS utc_difference
SQL)->getRowArray();
        } catch (\Throwable) {
            CLI::error('The database session could not be inspected.');
            return EXIT_ERROR;
        }

        CLI::write("Configured driver: {$driver}; actual driver: {$db->DBDriver}; " . get_class($db));
        CLI::write("Server: {$session['server_version']}; global timezone: {$session['server_timezone']}; "
            . "session timezone: {$session['session_timezone']}; difference from UTC (µs): {$session['utc_difference']}");

        if (! in_array($driver, ['MySQLi', 'App\\Database\\MySQLi'], true) || ! $db instanceof Connection
            || $session['session_timezone'] !== '+00:00' || (int) $session['utc_difference'] !== 0) {
            CLI::error('Expected a MySQLi connection with an explicit UTC session.');
            return EXIT_ERROR;
        }

        return EXIT_SUCCESS;
    }
}

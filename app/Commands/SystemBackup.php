<?php

declare(strict_types=1);

namespace App\Commands;

use App\Libraries\System\BackupWorker;
use App\Libraries\System\WriteGate;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

final class SystemBackup extends BaseCommand
{
    protected $group = 'CRM';
    protected $name = 'crm:backup';
    protected $description = 'Process one queued backup or verify an encrypted archive checksum.';
    protected $usage = 'crm:backup [verify|restore <id>]';

    public function run(array $params)
    {
        try {
            if ($params !== [] && ! WriteGate::enter()) {
                CLI::error('CRM backup in progress. Retry this command.');
                return 75;
            }
            $worker = new BackupWorker(db_connect());
            if ($params === []) {
                $id = $worker->run();
                CLI::write($id === null ? 'No queued backup.' : "Encrypted backup $id created.");
            } elseif (count($params) === 2 && $params[0] === 'verify' && ctype_digit($params[1])) {
                $worker->verify((int) $params[1]);
                CLI::write('Encrypted archive checksum verified.');
            } elseif (count($params) === 2 && $params[0] === 'restore' && ctype_digit($params[1])) {
                $worker->restore((int) $params[1]);
                CLI::write('Trial restore verified.');
            } else {
                return EXIT_ERROR;
            }
            return EXIT_SUCCESS;
        } catch (Throwable) {
            CLI::error('Backup operation failed. Check the protected configuration and application log.');
            return EXIT_ERROR;
        }
    }
}

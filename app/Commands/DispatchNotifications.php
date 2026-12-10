<?php

declare(strict_types=1);

namespace App\Commands;

use App\Libraries\Notifications\NotificationStore;
use App\Libraries\Notifications\NotificationTransport;
use App\Libraries\Notifications\NotificationWorker;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

final class DispatchNotifications extends BaseCommand
{
    protected $group = 'CRM';
    protected $name = 'crm:notifications';
    protected $description = 'Schedule lesson reminders and process pending notification deliveries.';

    public function run(array $params): int
    {
        helper('url');
        try {
            $worker = new NotificationWorker(new NotificationStore(db_connect()), (new NotificationTransport())(...));
            CLI::write('Notification deliveries attempted: ' . $worker->run(time()));
            return EXIT_SUCCESS;
        } catch (\Throwable) {
            // Do not write transport exception bodies or credentials to a shared log.
            log_message('error', 'Notification worker failed.');
            CLI::error('Notification worker failed. Inspect its database state.');
            return EXIT_ERROR;
        }
    }
}

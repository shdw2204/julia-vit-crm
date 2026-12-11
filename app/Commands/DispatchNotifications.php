<?php

declare(strict_types=1);

namespace App\Commands;

use App\Libraries\Finance\FinanceStore;
use App\Libraries\Finance\Robokassa;
use App\Libraries\Finance\RobokassaInbox;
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
            $db = db_connect();
            $settled = $this->settleTestPayments($db);
            $worker = new NotificationWorker(new NotificationStore($db), (new NotificationTransport())(...));
            CLI::write('Notification deliveries attempted: ' . $worker->run(time()));
            return $settled ? EXIT_SUCCESS : EXIT_ERROR;
        } catch (\Throwable) {
            // Do not write transport exception bodies or credentials to a shared log.
            log_message('error', 'Notification worker failed.');
            CLI::error('Notification worker failed. Inspect its database state.');
            return EXIT_ERROR;
        }
    }
    private function settleTestPayments(\CodeIgniter\Database\BaseConnection $db): bool
    {
        if (env('payments.robokassaTestDatabase', '') !== $db->getDatabase()) {
            return true;
        }
        try {
            $store = FinanceStore::connect($db);
            $service = new Robokassa($store);
            return ! $service->isolated() || (new RobokassaInbox($store))->drain($service);
        } catch (\Throwable) {
            log_message('error', 'Test payment inbox remains pending.');
            return false;
        }
    }
}

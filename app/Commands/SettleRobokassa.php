<?php

declare(strict_types=1);

namespace App\Commands;

use App\Libraries\Finance\FinanceStore;
use App\Libraries\Finance\Robokassa;
use App\Libraries\Finance\RobokassaInbox;
use App\Libraries\System\WriteGate;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

final class SettleRobokassa extends BaseCommand
{
    protected $group = 'CRM';
    protected $name = 'crm:robokassa-settle';
    protected $description = 'Settle signed test callback records retained in the private inbox.';

    public function run(array $params)
    {
        try {
            if ($params !== [] || ! WriteGate::enter()) {
                return EXIT_ERROR;
            }
            $store = FinanceStore::connect();
            $service = new Robokassa($store);
            return $service->isolated() && (new RobokassaInbox($store))->drain($service) ? EXIT_SUCCESS : EXIT_ERROR;
        } catch (Throwable) {
            CLI::error('Test payment inbox could not be processed.');
            return EXIT_ERROR;
        }
    }
}

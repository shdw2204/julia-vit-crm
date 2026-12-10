<?php

namespace App\Commands;

use App\Libraries\Finance\FinanceIntegrity;
use App\Libraries\Finance\FinanceStore;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

class CheckFinance extends BaseCommand
{
    protected $group = 'CRM';
    protected $name = 'crm:finance-check';
    protected $description = 'Verify finance integrity and apply due package lifecycle transitions.';

    public function run(array $params)
    {
        try {
            $issues = (new FinanceIntegrity(FinanceStore::connect()))->daily();
            if ($issues !== []) {
                CLI::error('Finance integrity check found inconsistencies: ' . implode(', ', array_keys($issues)));
                return EXIT_ERROR;
            }
            CLI::write('Finance integrity check passed.', 'green');
            return EXIT_SUCCESS;
        } catch (Throwable $e) {
            log_message('error', 'Finance integrity check failed: {exception}', ['exception' => $e]);
            CLI::error('Finance integrity check could not complete. See application log.');
            return EXIT_ERROR;
        }
    }
}

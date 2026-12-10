<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class TestSmtp extends BaseCommand
{
    protected $group = 'CRM';
    protected $name = 'crm:test-email';
    protected $description = 'Test CRM SMTP email delivery';
    protected $usage = 'php spark crm:test-email recipient@example.com';

    public function run(array $params)
    {
        $to = trim((string) ($params[0] ?? ''));

        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            CLI::error('Specify a valid recipient email.');
            return EXIT_ERROR;
        }

        $mailer = \Config\Services::email();

        $mailer->setTo($to);
        $mailer->setFrom(
            (string) env('email.fromEmail'),
            (string) env('email.fromName', 'Julia Vit CRM')
        );
        $mailer->setSubject('Julia Vit CRM — SMTP test');
        $mailer->setMessage(
            '<h2>SMTP работает!</h2>' .
            '<p>Тестовое письмо успешно отправлено из Julia Vit CRM.</p>' .
            '<p>Дата: ' . gmdate('Y-m-d H:i:s') . ' UTC</p>'
        );

        if ($mailer->send(false)) {
            CLI::write('SMTP: SUCCESS', 'green');
            CLI::write('Test email sent to: ' . $to);
            return EXIT_SUCCESS;
        }

        CLI::error('SMTP: FAILED');
        CLI::write($mailer->printDebugger(['headers']));

        return EXIT_ERROR;
    }
}

<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class CreateTeacher extends BaseCommand
{
    protected $group = 'CRM';
    protected $name = 'crm:create-teacher';
    protected $description = 'Create the initial teacher account from environment variables.';
    protected $usage = 'CRM_TEACHER_EMAIL=teacher@example.com CRM_TEACHER_PASSWORD="..." php spark crm:create-teacher';

    public function run(array $params)
    {
        $email = mb_strtolower(trim((string) getenv('CRM_TEACHER_EMAIL')));
        $password = (string) getenv('CRM_TEACHER_PASSWORD');

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            CLI::error('Set a valid CRM_TEACHER_EMAIL environment variable.');
            return EXIT_ERROR;
        }

        if (mb_strlen($password) < 10 || strlen($password) > 72 || str_contains($password, "\0")) {
            CLI::error('CRM_TEACHER_PASSWORD must contain at least 10 characters and at most 72 bytes.');
            return EXIT_ERROR;
        }

        $db = db_connect();
        $lock = 'crm-create-teacher-' . substr(hash('sha256',$db->getDatabase()),0,40);
        $acquired = false;
        $started = false;
        try {
            $acquired = (int) $db->query('SELECT GET_LOCK(?,0) AS acquired', [$lock])->getRowArray()['acquired'] === 1;
            if (! $acquired) {
                CLI::error('Initial provisioning is already in progress.');
                return EXIT_ERROR;
            }
            if ($db->table('users')->where('role','teacher')->countAllResults() > 0) {
                CLI::error('A teacher account already exists. This command is for initial provisioning only.');
                return EXIT_ERROR;
            }
            if ($db->table('users')->where('email',$email)->countAllResults() > 0) {
                CLI::error('This email is already registered.');
                return EXIT_ERROR;
            }
            $started = $db->transBegin();
            if (! $started) {
                throw new \RuntimeException('Could not start provisioning transaction.');
            }
            $db->table('users')->insert([
                'email' => $email,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'role' => 'teacher',
                'status' => 'active',
                'email_verified_at' => gmdate('Y-m-d H:i:s'),
                'timezone' => 'UTC',
            ]);

            if (! $db->transStatus()) {
                throw new \RuntimeException('Database transaction failed.');
            }

            if (! $db->transCommit()) {
                throw new \RuntimeException('Could not commit provisioning transaction.');
            }
            $started = false;
            CLI::write('Initial teacher account created.', 'green');
            CLI::write('Next login will require the email one-time code. Verify SMTP settings first.');
            return EXIT_SUCCESS;
        } catch (\Throwable) {
            if ($started) {
                $db->transRollback();
            }
            log_message('error', 'Initial teacher provisioning failed.');
            CLI::error('Could not create teacher account. Check application logs.');
            return EXIT_ERROR;
        } finally {
            putenv('CRM_TEACHER_PASSWORD');
            unset($password);
            if ($acquired) {
                $db->query('SELECT RELEASE_LOCK(?)', [$lock]);
            }
        }
    }
}

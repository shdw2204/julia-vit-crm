<?php

declare(strict_types=1);

namespace App\Libraries\System;

use Config\Services;
use Throwable;

final class Mail
{
    public function send(string $address, string $subject, string $text, bool $essential = false): string
    {
        $config = (new Settings(db_connect()))->global();
        if (! $config['mail_enabled'] && ! $essential) {
            return 'failed';
        }
        $from = (string) env('email.fromEmail',$config['mail_from']);
        if ($from === '') {
            return 'retry';
        }
        try {
            $mailer = Services::email(null,false);
            $managedHost = (string) env('email.SMTPHost','');
            $host = $managedHost ?: $config['mail_host'];
            $allowedHosts = explode(',',(string) env('system.allowedSmtpHosts',''));
            if ($managedHost === '' && $host !== '' && ! in_array($host,array_map('trim',$allowedHosts),true)) {
                return 'failed';
            }
            if ($host !== '' && env('email.protocol','smtp') === 'smtp') {
                $mailer->initialize([
                    'protocol'=>'smtp','SMTPHost'=>$host,'SMTPPort'=>(int) env('email.SMTPPort',$config['mail_port']),
                    'SMTPCrypto'=>(string) env('email.SMTPCrypto',$config['mail_crypto']),
                    'SMTPUser'=>(string) env('email.SMTPUser',$config['mail_user']),
                    'SMTPPass'=>(string) env('email.SMTPPass',''),'SMTPTimeout'=>5,
                ]);
            }
            $mailer->setFrom($from,(string) env('email.fromName',$config['mail_name'] ?: 'Julia Vit CRM'));
            $mailer->setTo($address)->setSubject($subject)->setMailType('text')->setMessage($text);
            return $mailer->send(false) ? 'sent' : 'uncertain';
        } catch (Throwable) {
            return 'uncertain';
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Libraries\Notifications;

use Config\Services;

final class NotificationTransport
{
    public function __invoke(string $channel, array $recipient, array $messages, string $key): string
    {
        if ($channel === 'email') {
            $mailer = Services::email(null, false);
            $from = (string) env('email.fromEmail');
            if ($from === '') {
                return 'retry';
            }
            // Linked CRM objects still require an authenticated account.
            $title = count($messages) === 1 ? $recipient['title'] : 'Уведомления Julia Vit CRM';
            $text = [];
            foreach ($messages as $row) {
                $path = NotificationStore::link($row, $row['user_role'] === 'teacher') ?? 'notifications';
                $text[] = $row['title'] . "\n" . $row['message'] . "\n" . site_url($path);
            }
            $mailer->setFrom($from, (string) env('email.fromName', 'Julia Vit CRM'));
            $mailer->setTo($recipient['email']);
            $mailer->setSubject($title);
            $mailer->setMailType('text');
            $mailer->setMessage(implode("\n\n", $text));
            // SMTP can report a failure after acceptance. Avoid an automatic duplicate in this case.
            return $mailer->send() ? 'sent' : 'uncertain';
        }

        $url = (string) env('notifications.webhookUrl');
        $token = (string) env('notifications.webhookToken');
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || $token === '') {
            return 'retry';
        }
        try {
            $response = Services::curlrequest(null, null, null, false)->post($url, [
                'headers' => ['Authorization' => 'Bearer ' . $token, 'Idempotency-Key' => $key],
                'json' => ['recipient_id' => (int) $recipient['user_id'], 'category' => $recipient['category'],
                    'url' => site_url('notifications')],
                'allow_redirects' => false, 'http_errors' => false, 'connect_timeout' => 3, 'timeout' => 8,
            ]);
        } catch (\Throwable) {
            // The HTTPS consumer must enforce Idempotency-Key even on lost responses.
            return 'retry';
        }
        $status = $response->getStatusCode();
        return match (true) {
            $status >= 200 && $status < 300 => 'sent',
            $status === 429 || $status >= 500 => 'retry',
            default => 'failed',
        };
    }
}

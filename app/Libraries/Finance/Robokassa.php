<?php

declare(strict_types=1);

namespace App\Libraries\Finance;

use App\Libraries\Ownership;
use App\Libraries\System\Events;
use App\Libraries\System\Settings;
use DomainException;

final class Robokassa
{
    public const URL = 'https://auth.robokassa.ru/Merchant/Index.aspx';

    public function __construct(private readonly FinanceStore $store)
    {
    }

    public function merchant(): ?string
    {
        if (! $this->isolated()) {
            return null;
        }
        $settings = (new Settings($this->store->db))->global();
        $merchant = $settings['payment_merchant'];
        return $settings['payment_available'] && $settings['payment_test']
            && preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $merchant)
            && env('payments.robokassaPassword1', '') !== '' && env('payments.robokassaPassword2', '') !== ''
            ? $merchant : null;
    }

    public function isolated(): bool
    {
        $name = $this->store->db->getDatabase();
        if ($name === 'kozer1234_julia_crm' || env('payments.robokassaTestDatabase', '') !== $name) {
            return false;
        }
        if ($name !== 'kozer1234_julia_crm_test' && preg_match('/^crm_(test|ci)_[a-z0-9_]{1,53}$/D', $name) !== 1) {
            return false;
        }

        // The driver's name can differ from the schema selected by the current MySQL session.
        $session = $this->store->db->query('SELECT DATABASE() AS db');
        return $session !== false && ($session->getRowArray()['db'] ?? null) === $name;
    }

    public function options(int $user, int $offset, int $limit): array
    {
        $owner = Ownership::preparation('p', 'p.created_by');
        return $this->store->db->query("SELECT p.id AS preparation_id,t.id AS tariff_id,s.name AS subject,
            d.name AS direction,p.exam_year,t.name,t.price_cents,t.lesson_count
            FROM students c JOIN preparations p ON p.student_id=c.id
            JOIN users u ON u.id=p.created_by AND u.role='teacher' AND u.status='active'
            JOIN finance_tariff_owners o ON o.teacher_id=p.created_by
            JOIN finance_tariffs t ON t.id=o.tariff_id
            JOIN subjects s ON s.id=p.subject_id JOIN directions d ON d.id=p.direction_id
            WHERE c.user_id=? AND c.status='active' AND p.status='active' AND ($owner)
                AND NOT EXISTS (SELECT 1 FROM finance_tariffs successor WHERE successor.previous_id=t.id)
            ORDER BY p.id,t.id LIMIT ? OFFSET ?", [$user, $limit, $offset])->getResultArray();
    }

    public function history(int $user, int $limit, int $offset): array
    {
        return $this->store->db->query('SELECT o.id,o.amount_cents,o.paid_at,o.terms FROM robokassa_test_orders o
            JOIN students s ON s.id=o.student_id WHERE s.user_id=? ORDER BY o.id DESC LIMIT ? OFFSET ?',
            [$user, $limit, $offset])->getResultArray();
    }

    public function order(int $user, int $id): ?array
    {
        return $this->store->db->query('SELECT o.* FROM robokassa_test_orders o
            JOIN students s ON s.id=o.student_id WHERE o.id=? AND s.user_id=?', [$id, $user])->getRowArray();
    }

    public function create(int $user, int $preparation, int $tariff, string $key): int
    {
        if (! preg_match('/^[a-f0-9]{32}$/D', $key)) {
            throw new DomainException('Откройте свежую форму оплаты.');
        }
        return $this->store->transaction(function () use ($user, $preparation, $tariff, $key): int {
            $merchant = $this->merchant() ?? throw new DomainException('Тестовая оплата недоступна.');
            $db = $this->store->db;
            $card = $db->table('students')->where(['user_id' => $user, 'status' => 'active'])->get()->getRowArray()
                ?? throw new DomainException('Активная карточка ученика не найдена.');
            $teacher = (int) $card['created_by'];
            (new Ownership($db))->teacher($teacher);
            $previous = $db->table('robokassa_test_orders')->where([
                'student_id' => $card['id'], 'request_key' => $key,
            ])->get()->getRowArray();
            if ($previous !== null) {
                if ((int) $previous['preparation_id'] !== $preparation || (int) $previous['tariff_id'] !== $tariff) {
                    throw new DomainException('Эта форма уже использована. Откройте новую форму оплаты.');
                }
                return (int) $previous['id'];
            }
            $own = Ownership::preparation('p', $teacher);
            if ($db->query("SELECT id FROM preparations p WHERE id=? AND student_id=? AND status='active' AND ($own)",
                [$preparation, $card['id']])->getRowArray() === null) {
                throw new DomainException('Подготовка недоступна.');
            }
            $terms = $db->query('SELECT t.name,t.price_cents,t.lesson_count,t.validity_days FROM finance_tariffs t
                JOIN finance_tariff_owners o ON o.tariff_id=t.id
                WHERE t.id=? AND o.teacher_id=? AND NOT EXISTS (SELECT 1 FROM finance_tariffs successor WHERE successor.previous_id=t.id)',
                [$tariff, $teacher])->getRowArray() ?? throw new DomainException('Тариф недоступен.');
            $id = $this->store->insert('robokassa_test_orders', [
                'nonce' => bin2hex(random_bytes(16)), 'request_key' => $key, 'merchant' => $merchant,
                'student_id' => $card['id'], 'teacher_id' => $teacher, 'preparation_id' => $preparation, 'tariff_id' => $tariff,
                'amount_cents' => $terms['price_cents'], 'terms' => json_encode($terms, JSON_THROW_ON_ERROR),
            ]);
            (new Events($db))->record($teacher, $user, 'finance', 'robokassa_test_order_created', $id);
            return $id;
        });
    }

    public function checkout(array $order): ?array
    {
        $merchant = $this->merchant();
        if ($merchant === null || $order['merchant'] !== $merchant || $order['paid_at'] !== null) {
            return null;
        }
        $amount = self::decimal((int) $order['amount_cents']);
        $id = (string) $order['id'];
        $nonce = $order['nonce'];
        $password = (string) env('payments.robokassaPassword1');
        return ['MerchantLogin' => $merchant, 'OutSum' => $amount, 'InvId' => $id,
            'Description' => 'Julia Vit CRM — test', 'IsTest' => '1', 'Shp_crm' => $nonce,
            'SignatureValue' => hash('sha256', "$merchant:$amount:$id:$password:Shp_crm=$nonce")];
    }

    public function verify(array $fields): ?array
    {
        $password = (string) env('payments.robokassaPassword2', '');
        if (! $this->isolated() || $password === '') {
            return null;
        }
        foreach (array_keys($fields) as $key) {
            if (is_string($key) && str_starts_with(strtolower($key), 'shp_') && $key !== 'Shp_crm') {
                return null;
            }
        }
        $sum = $fields['OutSum'] ?? null;
        $id = $fields['InvId'] ?? null;
        $nonce = $fields['Shp_crm'] ?? null;
        $signature = $fields['SignatureValue'] ?? null;
        if (! is_string($sum) || ! preg_match('/^(0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2}0{0,4})?$/D', $sum)
            || ! is_string($id) || ! preg_match('/^[1-9][0-9]{0,9}$/D', $id) || (int) $id > 4294967295
            || ! is_string($nonce) || ! preg_match('/^[a-f0-9]{32}$/D', $nonce)
            || ! is_string($signature) || ! preg_match('/^[a-fA-F0-9]{64}$/D', $signature)) {
            return null;
        }
        if (! hash_equals(hash('sha256', "$sum:$id:$password:Shp_crm=$nonce"), strtolower($signature))) {
            return null;
        }
        $parts = explode('.', $sum, 2);
        $amount = Money::cents($parts[0] . '.' . substr(str_pad($parts[1] ?? '', 2, '0'), 0, 2));
        $proof = ['id' => (int) $id, 'nonce' => $nonce, 'amount' => $amount];
        return $this->matches($proof) ? $proof : null;
    }

    private function matches(array $proof): bool
    {
        return $this->store->db->table('robokassa_test_orders')->where([
            'id' => $proof['id'], 'nonce' => $proof['nonce'], 'amount_cents' => $proof['amount'],
        ])->countAllResults() === 1;
    }

    public function settle(array $proof): void
    {
        if (! $this->isolated()) {
            throw new DomainException('Тестовый контур недоступен.');
        }
        $this->store->transaction(function () use ($proof): void {
            $db = $this->store->db;
            $order = $db->query('SELECT * FROM robokassa_test_orders
                WHERE id=? AND nonce=? AND amount_cents=? FOR UPDATE',
                [$proof['id'], $proof['nonce'], $proof['amount']])->getRowArray()
                ?? throw new DomainException('Заказ не найден.');
            if ($order['paid_at'] !== null) {
                return;
            }
            $teacher = (int) $order['teacher_id'];
            $preparation = (int) $order['preparation_id'];
            $own = Ownership::preparation('p', $teacher);
            if ($db->query("SELECT id FROM preparations p WHERE id=? AND student_id=? AND ($own)",
                [$preparation, $order['student_id']])->getRowArray() === null) {
                throw new DomainException('Подготовка больше не связана с заказом.');
            }
            $payments = new Payments($this->store);
            $payment = $payments->draft([
                'student_id' => (string) $order['student_id'], 'received_on' => $this->store->today,
                'amount' => self::decimal($proof['amount']), 'reference' => 'RK-TEST:' . $order['id'],
            ], $teacher, robokassaTest: true);
            $reason = 'Подтверждённый callback тестовой оплаты Robokassa.';
            $payments->confirm($payment, $teacher, $reason);
            $allocation = $payments->allocate($payment, $preparation, $proof['amount'], $teacher, $reason);
            $terms = json_decode($order['terms'], true, flags: JSON_THROW_ON_ERROR);
            $package = (new Packages($this->store))->buy($preparation, [
                'name' => $terms['name'], 'amount' => self::decimal($proof['amount']),
                'lesson_count' => (string) $terms['lesson_count'], 'validity_days' => (string) $terms['validity_days'],
                'funding_ids' => (string) $allocation, 'reason' => $reason,
            ], $teacher);
            $this->store->update('robokassa_test_orders', ['id' => $order['id']], [
                'payment_id' => $payment, 'package_id' => $package, 'paid_at' => $this->store->timestamp,
            ]);
            (new Events($db))->record($teacher, null, 'finance', 'robokassa_test_order_paid', (int) $order['id']);
        });
    }

    private static function decimal(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}

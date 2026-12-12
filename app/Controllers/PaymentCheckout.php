<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Finance\FinanceStore;
use App\Libraries\Finance\Robokassa;
use App\Libraries\Finance\RobokassaInbox;
use App\Libraries\ListPage;
use App\Libraries\System\WriteGate;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;
use Throwable;

final class PaymentCheckout extends BaseController
{
    private const PATH = 'student/finance/checkout';

    public function index(): string
    {
        $user = $this->student();
        $service = new Robokassa(FinanceStore::connect());
        $enabled = $service->merchant() !== null;
        $optionsPage = new ListPage($this->request->getGet('offers'));
        $historyPage = new ListPage($this->request->getGet('orders'));
        $options = $optionsPage->take($enabled ? $service->options($user, $optionsPage->offset(), $optionsPage->limit()) : []);
        $orders = $historyPage->take($service->history($user, $historyPage->limit(), $historyPage->offset()));
        return view('finance/checkout', compact('enabled', 'options', 'orders', 'optionsPage', 'historyPage'));
    }

    public function create()
    {
        $user = $this->student();
        try {
            $prep = filter_var($this->request->getPost('preparation'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $tariff = filter_var($this->request->getPost('tariff'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $key = $this->request->getPost('request_key');
            if ($prep === false || $tariff === false || ! is_string($key)) {
                throw new DomainException('Выберите подготовку и тариф.');
            }
            $id = (new Robokassa(FinanceStore::connect()))->create($user, $prep, $tariff, $key);
            return redirect()->to(site_url(self::PATH . '/' . $id), 303)->with('success', 'Тестовый заказ создан.');
        } catch (DomainException $error) {
            return redirect()->to(site_url(self::PATH), 303)->with('error', $error->getMessage());
        }
    }

    public function show(int $id): string
    {
        $user = $this->student();
        $service = new Robokassa(FinanceStore::connect());
        $order = $service->order($user, $id) ?? throw PageNotFoundException::forPageNotFound();
        $form = $service->checkout($order);
        return view('finance/checkout_order', compact('order', 'form'));
    }

    public function returned(string $outcome)
    {
        $message = $outcome === 'fail'
            ? 'Платёж не завершён на странице Robokassa. Проверьте состояние заказа.'
            : 'Обновите состояние заказа после подтверждения от Robokassa.';
        return redirect()->to(site_url(self::PATH), 303)->with($outcome === 'fail' ? 'error' : 'success', $message);
    }

    public function result()
    {
        $response = $this->response->setContentType('text/plain', 'UTF-8')->setHeader('Cache-Control', 'no-store');
        try {
            $store = FinanceStore::connect();
            $service = new Robokassa($store);
            $proof = $service->verify($this->request->getPost());
            if ($proof === null) {
                return $response->setStatusCode(400)->setBody('Invalid payment notification');
            }
            $inbox = new RobokassaInbox($store);
            $name = $inbox->publish($proof);
            if (WriteGate::enter()) {
                $service->settle($proof);
                $inbox->acknowledge($name);
                return $response->setBody('OK' . $proof['id']);
            }
        } catch (Throwable) {
            log_message('error', 'Robokassa callback could not be settled.');
        }
        return $response->setStatusCode(503)->setHeader('Retry-After', '60')->setBody('Retry payment notification');
    }

    private function student(): int
    {
        if (session('user_role') !== 'student') {
            throw PageNotFoundException::forPageNotFound();
        }
        return (int) session('user_id');
    }
}

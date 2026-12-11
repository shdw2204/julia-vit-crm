<?php

namespace App\Controllers;

use App\Libraries\Finance\FinanceStore;
use App\Libraries\UserTimeZone;
use Throwable;

class Profile extends BaseController
{
    public function index(): string
    {
        $db = db_connect();
        $teacher = $this->canManageAccountingZone();

        return view('profile/timezone', [
            'pageTitle' => 'Настройки времени',
            'personal' => UserTimeZone::forUser($db, (int) session('user_id'))->getName(),
            'finance' => $teacher ? UserTimeZone::finance($db)->getName() : null,
            'zones' => UserTimeZone::names(),
        ]);
    }

    public function save()
    {
        $name = $this->request->getPost('timezone');
        if (! UserTimeZone::valid($name) || $this->request->getPost('user_id') !== null) {
            return redirect()->to(site_url('profile/timezone'))->with('error', 'Укажите допустимую зону для своего профиля.');
        }
        $saved = db_connect()->table('users')->where('id', (int) session('user_id'))->update(['timezone' => $name]);
        return redirect()->to(site_url('profile/timezone'))->with(
            $saved ? 'success' : 'error', $saved ? 'Личный часовой пояс сохранён.' : 'Настройку сохранить не удалось.',
        );
    }

    private function canManageAccountingZone(): bool
    {
        $manager = filter_var(env('finance.settingsOwner', ''), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        return $manager !== false && session('user_role') === 'teacher' && $manager === (int) session('user_id');
    }

    public function saveFinance()
    {
        if (!$this->canManageAccountingZone()) {
            return $this->response->setStatusCode(403);
        }
        $name = $this->request->getPost('timezone');
        if (! UserTimeZone::valid($name)) {
            return redirect()->to(site_url('profile/timezone'))->with('error', 'Укажите допустимую зону финансового учёта.');
        }
        try {
            $store = FinanceStore::connect();
            $store->transaction(function () use ($store, $name): void {
                $store->update('crm_time_settings', ['id' => 1], [
                    'finance_timezone' => $name, 'updated_by' => (int) session('user_id'), 'updated_at' => $store->timestamp,
                ]);
            });
        } catch (Throwable $e) {
            log_message('error', 'Cannot save CRM accounting timezone: {exception}', ['exception' => $e]);
            return redirect()->to(site_url('profile/timezone'))->with('error', 'Настройку CRM сохранить не удалось.');
        }
        return redirect()->to(site_url('profile/timezone'))->with('success', 'Часовой пояс финансового учёта сохранён.');
    }
}

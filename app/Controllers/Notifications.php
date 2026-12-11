<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Calendar\CalendarService;
use App\Libraries\Notifications\NotificationEvents;
use App\Libraries\Notifications\NotificationStore;
use App\Libraries\UserTimeZone;
use CodeIgniter\Exceptions\PageNotFoundException;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

final class Notifications extends BaseController
{
    public function index(): string
    {
        $store = new NotificationStore(db_connect());
        $user = (int) session('user_id');
        $category = $this->request->getGet('category');
        $filter = $this->request->getGet('filter');
        $before = $this->request->getGet('before');
        $category = is_string($category) && isset(NotificationStore::CATEGORIES[$category]) ? $category : '';
        $filter = in_array($filter, ['unread', 'hidden'], true) ? $filter : '';
        $rows = $store->history($user, $category, $filter, is_string($before) && ctype_digit($before) ? (int) $before : 0);
        $page = array_slice($rows, 0, 30);
        return view('notifications/index', [
            'notifications' => $page, 'deliveryStates' => $store->deliveryStates($user, array_column($page, 'id')),
            'hasNext' => count($rows) > 30, 'category' => $category, 'filter' => $filter,
            'zone' => UserTimeZone::forUser($store->db, $user),
        ]);
    }

    public function state(int $id, string $action)
    {
        if (! in_array($action, ['read', 'hide', 'restore'], true)) {
            throw PageNotFoundException::forPageNotFound();
        }
        (new NotificationStore(db_connect()))->change((int) session('user_id'), $id, $action);
        return redirect()->to(site_url('notifications'), 303);
    }

    public function readAll()
    {
        (new NotificationStore(db_connect()))->change((int) session('user_id'), null, 'read');
        return redirect()->to(site_url('notifications'), 303);
    }

    public function settings(): string
    {
        $store = new NotificationStore(db_connect());
        return view('notifications/settings', ['prefs' => $store->preferences((int) session('user_id')),
            'zone' => UserTimeZone::forUser($store->db, (int) session('user_id'))]);
    }

    public function save()
    {
        $options = $this->request->getPost('channels');
        $start = $this->request->getPost('quiet_start');
        $end = $this->request->getPost('quiet_end');
        try {
            (new NotificationStore(db_connect()))->savePreferences(
                (int) session('user_id'), is_array($options) ? $options : [],
                is_string($start) ? $start : '', is_string($end) ? $end : '',
            );
            return redirect()->to(site_url('notifications/settings'), 303)->with('success', 'Настройки сохранены.');
        } catch (DomainException $error) {
            return redirect()->to(site_url('notifications/settings'), 303)->with('error', $error->getMessage());
        }
    }

    public function lesson(int $id): string
    {
        if (session('user_role') !== 'student') {
            throw PageNotFoundException::forPageNotFound();
        }
        $db = db_connect();
        $row = $db->table('calendar_entries')->where(['id' => $id, 'type' => 'lesson'])->get()->getRowArray();
        $user = (int) session('user_id');
        $calendar = new CalendarService($db, new DateTimeZone('UTC'), new DateTimeImmutable('now', new DateTimeZone('UTC')));
        if ($row === null || ! in_array($user,
            array_map('intval', (new NotificationEvents(new NotificationStore($db)))->studentHistoryUsers($calendar, $row)), true)) {
            throw PageNotFoundException::forPageNotFound();
        }
        return view('notifications/lesson', [
            'entry' => $row, 'zone' => UserTimeZone::forUser($db, $user),
        ]);
    }
}

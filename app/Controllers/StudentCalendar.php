<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Calendar\Schedule;
use App\Libraries\Calendar\StudentSchedule;
use App\Libraries\UserTimeZone;
use CodeIgniter\Exceptions\PageNotFoundException;
use DateTimeImmutable;

final class StudentCalendar extends BaseController
{
    private const STATUSES = [
        'scheduled' => 'Запланировано', 'confirmed' => 'Проведено', 'cancelled' => 'Отменено',
        'conflict' => 'Требует уточнения', 'superseded' => 'Заменено',
    ];
    public function index(): string
    {
        $user = (int) session('user_id');
        $zone = UserTimeZone::forUser(db_connect(), $user);
        $now = new DateTimeImmutable('now', $zone);
        [$from, $to] = Schedule::week($this->request->getGet('week'), $now);
        $statuses = array_diff_key(self::STATUSES, ['superseded' => true]);
        $status = $this->request->getGet('status');
        $status = is_string($status) && isset($statuses[$status]) ? $status : '';

        $query = StudentSchedule::lessons()->where('e.starts_at <', Schedule::utc($to))->where('e.ends_at >', Schedule::utc($from));
        if ($status !== '') {
            $query->where('e.status', $status);
        } else {
            $query->where('e.status !=', 'superseded');
        }
        $entries = $query->orderBy('e.starts_at')->orderBy('e.id')->get()->getResultArray();
        return view('calendar/index', compact('entries', 'from', 'to', 'zone', 'now', 'status', 'statuses')
            + ['studentCalendar' => true, 'pageTitle' => 'Мой календарь']);
    }

    public function show(int $id): string
    {
        $entry = StudentSchedule::lessons()->where('e.id', $id)->get()->getRowArray()
            ?? throw PageNotFoundException::forPageNotFound();
        $user = (int) session('user_id');
        $db = db_connect();
        return view('notifications/lesson', [
            'entry' => $entry, 'statusLabel' => self::STATUSES[$entry['status']],
            'zone' => UserTimeZone::forUser($db, $user),
            'displayFormat' => (new \App\Libraries\System\Settings($db))->display($user),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Calendar\Schedule;
use App\Libraries\Ownership;
use App\Libraries\UserTimeZone;
use CodeIgniter\Database\BaseBuilder;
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

        $query = $this->lessons()->where('e.starts_at <', Schedule::utc($to))->where('e.ends_at >', Schedule::utc($from));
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
        $entry = $this->lessons()->where('e.id', $id)->get()->getRowArray()
            ?? throw PageNotFoundException::forPageNotFound();
        $user = (int) session('user_id');
        $db = db_connect();
        return view('notifications/lesson', [
            'entry' => $entry, 'statusLabel' => self::STATUSES[$entry['status']],
            'zone' => UserTimeZone::forUser($db, $user),
            'displayFormat' => (new \App\Libraries\System\Settings($db))->display($user),
        ]);
    }

    private function lessons(): BaseBuilder
    {
        if (session('user_role') !== 'student') {
            throw PageNotFoundException::forPageNotFound();
        }
        $user = (int) session('user_id');
        $ownership = Ownership::lesson('e', 'e.teacher_id');
        return db_connect()->table('calendar_entries e')
            ->select("e.id,e.starts_at,e.ends_at,e.status,e.series_id,
                EXISTS (SELECT 1 FROM calendar_history h WHERE h.entity_type='entry' AND h.entity_id=e.id
                    AND h.action='rescheduled') AS moved", false)
            ->join('students card', "card.user_id=$user", 'inner', false)
            ->where('e.type', 'lesson')
            ->where("(
                (e.status IN ('confirmed','cancelled') AND EXISTS (
                    SELECT 1 FROM calendar_participants cp WHERE cp.entry_id=e.id AND cp.student_id=card.id))
                OR (e.status NOT IN ('confirmed','cancelled') AND ($ownership) AND (
                    EXISTS (SELECT 1 FROM preparations p WHERE p.id=e.preparation_id AND p.student_id=card.id)
                    OR EXISTS (SELECT 1 FROM group_memberships m WHERE m.group_id=e.group_id AND m.student_id=card.id
                        AND m.joined_at<=e.starts_at AND (m.left_at IS NULL OR m.left_at>e.starts_at))
                ))
            )", null, false);
    }
}

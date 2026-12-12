<?php

declare(strict_types=1);

namespace App\Libraries\Calendar;

use App\Libraries\Ownership;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Exceptions\PageNotFoundException;

final class StudentSchedule
{
    public static function lessons(): BaseBuilder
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

<?php

namespace App\Controllers;

use App\Libraries\Calendar\Schedule;
use App\Libraries\Calendar\StudentSchedule;
use App\Libraries\Ownership;
use App\Libraries\UserTimeZone;
use DateTimeImmutable;

class Home extends BaseController
{
    public function index()
    {
        $db = db_connect();
        $user = (int) session('user_id');
        $teacher = session('user_role') === 'teacher';
        $zone = UserTimeZone::forUser($db, $user);
        $today = new DateTimeImmutable('today', $zone);
        $days = [];
        for ($offset = 0; $offset < 7; $offset++) {
            $day = $today->modify("+$offset days");
            $days[$day->format('Y-m-d')] = ['day'=>$day, 'count'=>0];
        }
        $query = $teacher
            ? $db->table('calendar_entries e')->select('e.id,e.title,e.starts_at,e.ends_at,e.status')
                ->where(Ownership::lesson('e', $user), null, false)
            : StudentSchedule::lessons();
        $query->where('e.starts_at >=',Schedule::utc($today))
            ->where('e.starts_at <',Schedule::utc($today->modify('+7 days')))
            ->whereNotIn('e.status',['superseded','cancelled']);
        $entries = $query->orderBy('e.starts_at')->orderBy('e.id')->get(101)->getResultArray();
        $more = count($entries) > 100;
        $entries = array_slice($entries,0,100);
        foreach ($entries as $entry) {
            $key = Schedule::fromUtc($entry['starts_at'],$zone)->format('Y-m-d');
            $days[$key]['count']++;
        }
        $studentCount = $teacher ? $db->table('students')->where(['created_by'=>$user,'status'=>'active'])->countAllResults() : 0;
        $groupCount = $teacher ? $db->table('student_groups g')->where(Ownership::group('g',$user),null,false)
            ->whereIn('g.status',['forming','active'])->countAllResults() : 0;
        return view('dashboard/home', compact('entries','today','days','more','zone','teacher','studentCount','groupCount')
            + ['pageTitle'=>$teacher ? 'CRM преподавателя' : 'Кабинет ученика']);
    }
}

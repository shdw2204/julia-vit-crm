<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Ownership;

use App\Libraries\Calendar\Schedule;
use App\Libraries\Progress\ProgressRead;
use App\Libraries\Progress\ProgressGoals;
use App\Libraries\Progress\ProgressService;
use App\Libraries\UserTimeZone;
use CodeIgniter\Exceptions\PageNotFoundException;
use DateTimeImmutable;
use DomainException;

final class Progress extends BaseController
{
    private function user(): int
    {
        return (int) session('user_id');
    }

    private function string(string $name): string
    {
        $value = $this->request->getGet($name);
        return is_string($value) && mb_check_encoding($value, 'UTF-8') ? trim($value) : '';
    }

    private function id(string $name): int
    {
        $value = $this->string($name);
        return preg_match('/^[0-9]{1,18}$/D', $value) ? (int) $value : 0;
    }

    public function teacher(?int $student = null): string
    {
        return $this->journal(true, $student);
    }

    public function student(): string
    {
        $this->studentOnly();
        return $this->journal(false);
    }

    private function studentOnly(): void
    {
        if (session('user_role') !== 'student') {
            throw PageNotFoundException::forPageNotFound();
        }
    }

    private function journal(bool $teacher, ?int $student = null): string
    {
        $db = db_connect();
        $reader = new ProgressRead($db);
        $name = $student === null ? null : (new ProgressService($db))->studentName($this->user(), $student);
        $zone = UserTimeZone::forUser($db, $this->user());
        $today = new DateTimeImmutable('today', $zone);
        $defaults = [$today->modify('-29 days'), $today];
        $error = null;
        try {
            [$from, $through] = [
                $this->string('from') === '' ? $defaults[0] : Schedule::date($this->string('from'), $zone),
                $this->string('through') === '' ? $defaults[1] : Schedule::date($this->string('through'), $zone),
            ];
            if ($from > $through || (int) $from->diff($through)->days >= 366) {
                throw new DomainException('Укажите период до 366 календарных дней.');
            }
        } catch (DomainException $exception) {
            [$from, $through] = $defaults;
            $error = $exception->getMessage();
        }

        $end = $through->modify('+1 day');
        $days = (int) $from->diff($end)->days;
        $previous = $from->modify("-$days days");
        $filters = [
            'student' => $student ?? ($teacher ? $this->id('student') : 0),
            'preparation' => $this->id('preparation'), 'group' => $this->id('group'), 'lesson' => $this->id('lesson'),
            'search' => mb_substr($this->string('search'), 0, 100),
            'sort' => in_array($this->string('sort'), ['newest', 'oldest', 'student'], true) ? $this->string('sort') : 'newest',
            'page' => max(1, min(1000, $this->id('page'))),
            'from' => $from->format('Y-m-d'), 'through' => $through->format('Y-m-d'),
        ];
        $period = ['start' => Schedule::utc($from), 'end' => Schedule::utc($end), 'previous' => Schedule::utc($previous)];
        $options=$reader->options($this->user(),$teacher);
        $goalPrep=null;
        foreach ($options['preparations'] as $candidate) {
            if ((int)$candidate['id']===$filters['preparation'] && (!$student || (int)$candidate['student_id']===$student)) $goalPrep=$candidate;
        }
        $goalHistory=$goalPrep?(new ProgressGoals($db))->history((int)$goalPrep['id'],$this->user(),$teacher):[];
        $goalChart=$goalPrep?(new \App\Libraries\Progress\CardProgress($db,(int)$goalPrep['created_by'],$zone))->series((int)$goalPrep['id'],null,$period['start'],$period['end']):null;
        return view('progress/journal', $reader->journal($this->user(), $teacher, $filters, $period) + [
            'options' => $options, 'goalPrep'=>$goalPrep,'goalHistory'=>$goalHistory,'goalChart'=>$goalChart, 'teacher' => $teacher, 'student' => $student, 'name' => $name,
            'zone' => $zone, 'filters' => $filters, 'error' => $error,
            'previousLabel' => $previous->format('d.m.Y') . ' — ' . $from->modify('-1 day')->format('d.m.Y'),
        ]);
    }

    public function teacherGoal(int $preparation)
    {
        return $this->goal($preparation,true);
    }

    public function studentGoal(int $preparation)
    {
        $this->studentOnly();
        return $this->goal($preparation,false);
    }

    private function goal(int $preparation,bool $teacher)
    {
        $url=$teacher ? "teacher/preparations/$preparation#progress-goals" : "student/progress?preparation=$preparation#progress-goals";
        try {
            (new ProgressGoals(db_connect()))->save($preparation,$this->user(),$teacher,$this->request->getPost());
            return redirect()->to(site_url($url),303)->with('success',$teacher?'Цели утверждены.':'Предложение отправлено преподавателю.');
        } catch (DomainException $error) {
            return redirect()->to(site_url($url),303)->withInput()->with('error',$error->getMessage());
        }
    }

    public function form(?int $id = null): string
    {
        $db = db_connect();
        $service = new ProgressService($db);
        $zone = UserTimeZone::forUser($db, $this->user());
        $result = $id === null ? null : $service->result($this->user(), $id);
        $lesson = $this->id('lesson');
        $prep = $this->id('preparation');
        $at = new DateTimeImmutable('now', $zone);
        if ($result === null && $lesson > 0) {
            $scope = Ownership::lesson('e',$this->user());
            $entry = $db->query(<<<SQL
SELECT e.starts_at FROM calendar_entries e JOIN calendar_participants c ON c.entry_id=e.id
JOIN preparations p ON p.id=c.preparation_id
WHERE e.id=? AND e.type='lesson' AND e.status='confirmed' AND p.created_by=? AND (?=0 OR p.id=?) AND ($scope)
LIMIT 1
SQL, [$lesson, $this->user(), $prep, $prep])->getRowArray();
            if ($entry === null) {
                throw PageNotFoundException::forPageNotFound();
            }
            $at = Schedule::fromUtc($entry['starts_at'], $zone);
            if ($at->format('s') !== '00') {
                $at = $at->modify('+1 minute');
            }
        }
        return view('progress/form', [
            'result' => $result, 'preparations' => $service->preparations($this->user()), 'prep' => $prep,
            'lesson' => $lesson, 'zone' => $zone, 'at' => $at,
        ]);
    }

    public function save(?int $id = null)
    {
        try {
            $saved = (new ProgressService(db_connect()))->save($this->user(), $id, $this->request->getPost());
            return redirect()->to(site_url("teacher/progress/result/$saved"), 303)->with('success', 'Результат сохранён.');
        } catch (DomainException $exception) {
            return redirect()->to(site_url($id === null ? 'teacher/progress/create' : "teacher/progress/result/$id/edit"), 303)
                ->withInput()->with('error', $exception->getMessage());
        }
    }

    public function detail(int $id): string
    {
        $db = db_connect();
        $service = new ProgressService($db);
        return view('progress/detail', [
            'result' => $service->result($this->user(), $id), 'history' => $service->history($this->user(), $id),
            'teacher' => true, 'zone' => UserTimeZone::forUser($db, $this->user()),
        ]);
    }

    public function studentDetail(int $id): string
    {
        $this->studentOnly();
        $db = db_connect();
        $result = $db->table('progress_results r')->select('r.*,s.full_name')->join('students s', 's.id=r.student_id')
            ->where(['r.id' => $id, 's.user_id' => $this->user()])->get()->getRowArray();
        if ($result === null) {
            throw PageNotFoundException::forPageNotFound();
        }
        return view('progress/detail', [
            'result' => $result, 'history' => [], 'teacher' => false, 'zone' => UserTimeZone::forUser($db, $this->user()),
        ]);
    }
}

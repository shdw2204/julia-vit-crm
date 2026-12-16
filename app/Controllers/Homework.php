<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Ownership;
use App\Libraries\ListPage;

use App\Libraries\Calendar\Schedule;
use App\Libraries\Homework\HomeworkService;
use App\Libraries\UserTimeZone;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;

final class Homework extends BaseController
{
    private function service(): HomeworkService
    {
        return new HomeworkService(db_connect());
    }

    private function user(): int
    {
        return (int) session('user_id');
    }

    private function zone()
    {
        return UserTimeZone::forUser(db_connect(), $this->user());
    }

    private function studentOnly(): void
    {
        if (session('user_role') !== 'student') {
            throw PageNotFoundException::forPageNotFound();
        }
    }

    private function param(string $key): string
    {
        $value = $this->request->getGet($key);
        return is_string($value) ? $value : '';
    }

    private function redirectWith(string $url, callable $work)
    {
        try {
            $work();
            return redirect()->to(site_url($url), 303)->with('success', 'Изменения сохранены.');
        } catch (DomainException $error) {
            return redirect()->to(site_url($url), 303)->with('error', $error->getMessage());
        }
    }

    public function teacher(): string
    {
        $service = $this->service();
        $db = $service->db;
        $teacher = $this->user();
        $group = ctype_digit($this->param('group')) ? (int) $this->param('group') : 0;
        $student = ctype_digit($this->param('student')) ? (int) $this->param('student') : 0;
        $before = ctype_digit($this->param('before')) ? (int) $this->param('before') : 0;
        $status = $this->param('status');
        $from = $this->param('from');
        $through = $this->param('through');
        $zone = $this->zone();
        $query = $db->table('homework_assignments a')->select('a.*')->where(Ownership::homework('a',$teacher),null,false);
        if ($before > 0) {
            $query->where('a.id <', $before);
        }
        if ($group > 0) {
            $query->where('JSON_CONTAINS(a.group_ids, ' . $db->escape((string) $group) . ')', null, false);
        }
        if (in_array($status, ['draft', 'published', 'cancelled', 'archived'], true)) {
            $query->where('a.status', $status);
        }
        if ($student > 0 || in_array($status, ['assigned', 'in_progress', 'submitted', 'returned', 'accepted', 'overdue'], true)) {
            $recipient = $db->table('homework_recipients r')->select('1', false)->where('r.assignment_id=a.id', null, false);
            if ($student > 0) {
                $recipient->where('r.student_id', $student);
            }
            if ($status === 'overdue') {
                $query->where('a.status', 'published')->where('a.due_at <', gmdate('Y-m-d H:i:s'));
                $recipient->whereIn('r.status', ['assigned', 'in_progress', 'returned']);
            } elseif (in_array($status, ['assigned', 'in_progress', 'submitted', 'returned', 'accepted'], true)) {
                $query->where('a.status', 'published');
                $recipient->where('r.status', $status);
            }
            $query->where('EXISTS (' . $recipient->getCompiledSelect() . ')', null, false);
        }
        $error = null;
        try {
            if ($from !== '') {
                $query->where('a.due_at >=', Schedule::utc(Schedule::date($from, $zone)));
            }
            if ($through !== '') {
                $query->where('a.due_at <', Schedule::utc(Schedule::date($through, $zone)->modify('+1 day')));
            }
        } catch (DomainException $e) {
            $error = $e->getMessage();
            $query->where('a.id', 0);
        }
        $rows = $query->orderBy('a.id', 'DESC')->get(51)->getResultArray();
        $options = $service->rosterOptions($teacher);
        // Keep former students and groups in the filter when they have homework history.
        $options['students'] = $db->query(<<<'SQL'
SELECT DISTINCT s.id AS student_id,s.full_name FROM students s
JOIN homework_recipients r ON r.student_id=s.id
JOIN homework_assignments a ON a.id=r.assignment_id
WHERE a.teacher_id=? AND s.created_by=a.teacher_id ORDER BY s.full_name
SQL, [$teacher])->getResultArray();
        $groupScope = Ownership::group('g',$teacher);
        $options['groups'] = $db->query(<<<SQL
SELECT g.id,g.name FROM student_groups g
WHERE ($groupScope) AND EXISTS (SELECT 1 FROM homework_assignments a WHERE a.teacher_id=? AND JSON_CONTAINS(a.group_ids,CAST(g.id AS JSON)))
ORDER BY g.name
SQL, [$teacher])->getResultArray();
        return view('homework/list', [
            'teacher' => true, 'rows' => array_slice($rows, 0, 50), 'hasNext' => count($rows) > 50,
            'options' => $options, 'filters' => compact('group', 'student', 'status', 'from', 'through'),
            'zone' => $zone, 'filterError' => $error,
        ]);
    }

    public function student(): string
    {
        $this->studentOnly();
        $service = $this->service();
        $history = $this->param('history') === '1';
        $before = ctype_digit($this->param('before')) ? (int) $this->param('before') : 0;
        $query = $service->db->table('homework_recipients r')->select('r.id,r.status AS work_status,a.status,a.title,a.due_at')
            ->join('homework_assignments a', 'a.id=r.assignment_id')->join('students s', 's.id=r.student_id')
            ->where('s.user_id', $this->user())->where('a.status <>', 'draft');
        if ($before > 0) {
            $query->where('r.id <', $before);
        }
        if ($history) {
            $query->groupStart()->where('a.status <>', 'published')->orWhere('r.status', 'accepted')->groupEnd();
        } else {
            $query->where('a.status', 'published')->where('r.status <>', 'accepted');
        }
        $rows = $query->orderBy('r.id', 'DESC')->get(51)->getResultArray();
        return view('homework/list', [
            'teacher' => false, 'rows' => array_slice($rows, 0, 50), 'hasNext' => count($rows) > 50,
            'filters' => ['history' => (int) $history], 'zone' => $this->zone(),
        ]);
    }

    public function edit(?int $id = null): string
    {
        $service = $this->service();
        $zone = $this->zone();
        $task = $id === null ? null : $service->teacherTask($this->user(), $id);
        if ($task !== null && ! in_array($task['status'], ['draft', 'published'], true)) {
            throw PageNotFoundException::forPageNotFound();
        }
        return view('homework/edit', ['task' => $task, 'options' => $service->rosterOptions($this->user()), 'zone' => $zone]);
    }

    public function save(?int $id = null)
    {
        $input = $this->request->getPost();
        $upload = $this->request->getFileMultiple('files') ?? [];
        try {
            if ($id && ($input['action'] ?? '') === 'publish_saved') {
                $saved = $this->service()->teacherTask($this->user(),$id);
                if ($saved['status'] !== 'draft' || (string)$saved['version'] !== ($input['version'] ?? '')) {
                    throw new DomainException('Задание изменилось. Обновите страницу.');
                }
                $input = array_intersect_key($saved,array_flip(['version','title','description','instructions','material_url','lesson_id']));
                $input = array_map(static fn($v)=>(string)$v,$input);
                $input['action'] = 'publish';
                $input['due'] = \App\Libraries\Calendar\Schedule::fromUtc($saved['due_at'],$this->zone())->format('Y-m-d\TH:i');
                foreach (['groups'=>'group_ids','preparations'=>'preparation_ids'] as $name=>$key) {
                    $input[$name] = array_map('strval',json_decode($saved[$key] ?? '[]',true,512,JSON_THROW_ON_ERROR));
                }
                $upload = [];
            }
            $id = $this->service()->save($this->user(), $id, $input, $upload, ($input['action'] ?? '') === 'publish');
            return redirect()->to(site_url('teacher/homework/' . $id), 303)->with('success', 'Задание сохранено.');
        } catch (DomainException $error) {
            return redirect()->to(site_url($id === null ? 'teacher/homework/create' : "teacher/homework/$id/edit"), 303)
                ->withInput()->with('error', $error->getMessage());
        }
    }

    public function task(int $id): string
    {
        $service = $this->service();
        $task = $service->teacherTask($this->user(), $id);
        $pager = new ListPage($this->request->getGet('page'));
        return view('homework/task', [
            'task' => $task, 'materials' => $service->materials($id),
            'assigned' => $pager->take($service->assigned($id, $pager)), 'pager' => $pager, 'zone' => $this->zone(),
            'history' => $service->db->table('homework_history')->where('assignment_id', $id)->orderBy('id', 'DESC')->get(100)->getResultArray(),
        ]);
    }

    public function close(int $id, string $action)
    {
        return $this->redirectWith("teacher/homework/$id",
            fn () => $this->service()->close($this->user(), $id, $this->request->getPost('version'), $action));
    }

    public function removeMaterial(int $id, int $file)
    {
        return $this->redirectWith("teacher/homework/$id",
            fn () => $this->service()->removeMaterial($this->user(), $id, $file, $this->request->getPost('version')));
    }

    public function work(int $id): string
    {
        $this->studentOnly();
        $service = $this->service();
        $work = $service->studentWork($this->user(), $id);
        return view('homework/work', [
            'teacher' => false, 'work' => $work, 'task' => ['status' => $work['task_status'], 'id' => $work['assignment_id']] + $work,
            'materials' => $service->materials((int) $work['assignment_id']), 'attempts' => $service->attempts($id, false), 'zone' => $this->zone(),
        ]);
    }

    public function answer(int $id, string $action)
    {
        $this->studentOnly();
        return $this->redirectWith("student/homework/$id",
            fn () => $this->service()->answer($this->user(), $id, $this->request->getPost(),
                $this->request->getFileMultiple('files') ?? [], $action === 'submit'));
    }

    public function reviewPage(int $assignment, int $id): string
    {
        $service = $this->service();
        [$task, $work] = $service->reviewWork($this->user(), $assignment, $id);
        return view('homework/work', [
            'teacher' => true, 'task' => $task, 'work' => $work, 'materials' => [],
            'attempts' => $service->attempts($id, true), 'zone' => $this->zone(),
        ]);
    }

    public function review(int $assignment, int $id, string $decision)
    {
        return $this->redirectWith("teacher/homework/$assignment/work/$id",
            fn () => $this->service()->review($this->user(), $assignment, $id, $this->request->getPost(), $decision));
    }

    public function download(int $id)
    {
        $file = $this->service()->download($this->user(), session('user_role') === 'teacher', $id);
        return $this->response->download($file['path'], null)->setFileName($file['display_name'])
            ->setHeader('X-Content-Type-Options', 'nosniff')->setHeader('Cache-Control', 'private, no-store');
    }
}

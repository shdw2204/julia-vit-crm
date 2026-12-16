<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Calendar\Schedule;
use App\Libraries\Feedback\FeedbackRead;
use App\Libraries\Feedback\FeedbackService;
use App\Libraries\UserTimeZone;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;

final class Feedback extends BaseController
{
    private function identity(string $role): array
    {
        if (session('user_role') !== $role) {
            throw PageNotFoundException::forPageNotFound();
        }
        return [(int) session('user_id'), $role === 'teacher'];
    }

    private function param(string $name): string
    {
        $raw = $this->request->getGet($name);
        return is_string($raw) && mb_check_encoding($raw, 'UTF-8') ? trim($raw) : '';
    }

    private function id(string $name): int
    {
        $value = $this->param($name);
        return preg_match('/^[0-9]{1,18}$/D',$value) ? (int) $value : 0;
    }

    public function index(string $role): string
    {
        [$user,$teacher] = $this->identity($role);
        $db = db_connect();
        $reader = new FeedbackRead($db);
        $zone = UserTimeZone::forUser($db,$user);
        $student = $teacher ? $this->id('student') : 0;
        $preparation = $this->id('preparation');
        $lesson = $this->id('lesson');
        $preparations = $reader->preparations($user,$teacher);
        $students = array_column($preparations,'full_name','student_id');
        $groups = $reader->groups($user,$teacher);
        $group = $this->id('group');
        if (($student > 0 && ! isset($students[$student]))
            || ($preparation > 0 && ! in_array($preparation,array_map('intval',array_column($preparations,'id')),true))
            || ($group > 0 && ! in_array($group,array_map('intval',array_column($groups,'id')),true))) {
            throw PageNotFoundException::forPageNotFound();
        }
        $lessons = $lesson > 0 || ! $teacher ? $reader->lessons($user,$teacher,$lesson) : [];
        if ($lesson > 0 && $lessons === []) {
            throw PageNotFoundException::forPageNotFound();
        }
        $filters = [
            'student'=>$student,'preparation'=>$preparation,'group'=>$group,'lesson'=>$lesson,
            'category'=>isset(FeedbackRead::CATEGORIES[$this->param('category')]) ? $this->param('category') : '',
            'origin'=>in_array($this->param('origin'),['teacher','student'],true) ? $this->param('origin') : '',
            'status'=>in_array($this->param('status'),['waiting','processed'],true) ? $this->param('status') : '',
            'search'=>mb_substr($this->param('search'),0,100),'before'=>$this->id('before'),
            'from'=>$this->param('from'),'through'=>$this->param('through'),
        ];
        $error = null;
        $start = $end = '';
        try {
            if ($filters['from'] !== '') {
                $start = Schedule::utc(Schedule::date($filters['from'],$zone));
            }
            if ($filters['through'] !== '') {
                $end = Schedule::utc(Schedule::date($filters['through'],$zone)->modify('+1 day'));
            }
            if ($start !== '' && $end !== '' && $start >= $end) {
                throw new DomainException('Укажите корректный период.');
            }
        } catch (DomainException $exception) {
            $start = $end = '';
            $error = $exception->getMessage();
        }
        $rows = $reader->threads($user,$teacher,$filters + compact('start','end'));
        $related = $lesson === 0 && (! $teacher || $student > 0 || $preparation > 0)
            ? $reader->related($user,$teacher,$student,$preparation) : [];
        $reportData = [];
        if ($teacher && $db->tableExists('learning_reports')) {
            $reports = new \App\Libraries\Feedback\LearningReports($db,$user,$zone);
            $reportSort = in_array($this->param('report_sort'),['recent','oldest','name'],true)?$this->param('report_sort'):'recent';
            $reportPage = max(1,min(1000,$this->id('report_page')));
            $reportRows = $reports->listing($student,$preparation,$reportSort,$reportPage);
            $reportId = $this->id('report');
            $report = $reportId ? $reports->get($reportId) : null;
            $reportData = compact('reportRows','reportSort','reportPage','report');
        }
        return view('feedback/index', compact('role','teacher','zone','students','preparations','groups','lessons','filters','error','rows','related')+$reportData);
    }

    public function form(string $role, int $participant = 0): string
    {
        [$user,$teacher] = $this->identity($role);
        $reader = new FeedbackRead(db_connect());
        $target = $participant > 0 ? ($reader->lessons($user,$teacher,$participant,true)[0]
            ?? throw PageNotFoundException::forPageNotFound()) : null;
        $preparations = $target === null && $teacher ? $reader->preparations($user,true) : [];
        if ($target === null && ! $teacher) {
            throw PageNotFoundException::forPageNotFound();
        }
        $selected = $this->id('preparation');
        $student = $teacher ? $this->id('student') : 0;
        if ($student > 0) {
            $preparations = array_filter($preparations,static fn (array $p): bool => (int) $p['student_id'] === $student);
        }
        return view('feedback/form',compact('role','teacher','target','preparations','selected'));
    }

    public function create(string $role, int $participant = 0)
    {
        [$user,$teacher] = $this->identity($role);
        $base = "$role/feedback";
        try {
            $id = (new FeedbackService(db_connect()))->create($user,$teacher,$participant,$this->request->getPost());
            return redirect()->to(site_url("$base/$id"),303)->with('success','Обратная связь сохранена.');
        } catch (DomainException $exception) {
            return redirect()->to(site_url($participant > 0 ? "$base/review/$participant" : "$base/create"),303)
                ->withInput()->with('error',$exception->getMessage());
        }
    }

    public function show(string $role, int $id): string
    {
        [$user,$teacher] = $this->identity($role);
        $db = db_connect();
        $reader = new FeedbackRead($db);
        $thread = $reader->thread($user,$teacher,$id);
        $messages = $reader->conversation($id,$this->id('after'));
        $revisions = [];
        foreach ($reader->history($id,array_slice($messages,0,50)) as $row) {
            $revisions[$row['message_id']][] = $row;
        }
        $zone = UserTimeZone::forUser($db,$user);
        return view('feedback/show',compact('role','teacher','user','thread','messages','revisions','zone'));
    }

    public function change(string $role, int $thread, string $action, int $message = 0)
    {
        [$user,$teacher] = $this->identity($role);
        try {
            (new FeedbackService(db_connect()))->change($user,$teacher,$thread,$action,$message,$this->request->getPost());
            return redirect()->to(site_url("$role/feedback/$thread"),303)->with('success','Обсуждение обновлено.');
        } catch (DomainException $exception) {
            return redirect()->to(site_url("$role/feedback/$thread"),303)->with('error',$exception->getMessage());
        }
    }
}


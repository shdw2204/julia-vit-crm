<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Analytics\Presentation;
use App\Libraries\Calendar\CalendarService;
use App\Libraries\Calendar\Schedule;
use App\Libraries\ListPage;
use App\Libraries\Learning\LearningAssignments;
use App\Libraries\Learning\LearningPrograms;
use App\Libraries\Learning\LearningPlanLessons;
use App\Libraries\Learning\LearningResources;
use App\Libraries\Learning\PlanGeneration;
use App\Libraries\Learning\LearningStore;
use App\Libraries\UserTimeZone;
use CodeIgniter\Exceptions\PageNotFoundException;
use DateTimeImmutable;
use DomainException;

final class Learning extends BaseController
{
    private function identity(string $role): int
    {
        if (session('user_role') !== $role) {
            throw PageNotFoundException::forPageNotFound();
        }
        return (int) session('user_id');
    }

    private function param(string $key): int
    {
        $raw = $this->request->getGet($key);
        return is_string($raw) && preg_match('/^[0-9]{1,18}$/D',$raw) ? (int) $raw : 0;
    }

    private function run(string $fallback, callable $work)
    {
        try {
            return redirect()->to(site_url($work()),303)->with('success','Изменения сохранены.');
        } catch (DomainException $error) {
            return redirect()->to(site_url($fallback),303)->withInput()->with('error',$error->getMessage());
        }
    }

    public function library(): string
    {
        $teacher = $this->identity('teacher');
        $programs = new LearningPrograms(new LearningStore(db_connect()));
        $pager = new ListPage($this->request->getGet('page'));
        $rows = $pager->take($programs->library($teacher, $pager->limit(), $pager->offset()));
        return view('learning/library', ['rows'=>$rows,'choices'=>$programs->choices(),'pager'=>$pager]);
    }

    public function create()
    {
        $teacher = $this->identity('teacher');
        return $this->run('teacher/learning',fn () => 'teacher/learning/program/' . (new LearningPrograms(new LearningStore(db_connect())))
            ->create($teacher,$this->request->getPost()));
    }

    public function program(int $id): string
    {
        $teacher = $this->identity('teacher');
        $store = new LearningStore(db_connect());
        $programs = new LearningPrograms($store);
        $program = $programs->program($teacher,$id);
        $version = $programs->version($id);
        $published = $programs->version($id,true);
        $choices = $programs->choices();
        $assignments = new LearningAssignments($store);
        $targets = $published === null ? [] : $assignments->roster($teacher,$published);
        $nodes = $programs->nodes((int) $version['id']);
        $files = array_reduce($programs->files((int) $version['id']),static function (array $map, array $file): array {
            $map[$file['node_key']][] = $file;
            return $map;
        },[]);
        $history = $store->db->table('learning_history')->where(['program_id'=>$id,'assignment_id'=>null])->orderBy('id','DESC')->get(50)->getResultArray();
        $zone = UserTimeZone::forUser($store->db,$teacher);
        return view('learning/program',compact('program','version','published','choices','targets','nodes','files','history','zone'));
    }

    public function assignmentForm(int $id): string
    {
        $teacher = $this->identity('teacher');
        $store = new LearningStore(db_connect());
        $programs = new LearningPrograms($store);
        $program = $programs->program($teacher, $id);
        $published = $programs->version($id, true);
        if ($program['archived_at'] !== null || $published === null) {
            throw PageNotFoundException::forPageNotFound();
        }
        $targets = (new LearningAssignments($store))->roster($teacher, $published);
        return view('learning/assignment', compact('id', 'published', 'targets'));
    }

    public function changeProgram(int $id, string $action)
    {
        $teacher = $this->identity('teacher');
        $store = new LearningStore(db_connect());
        $programs = new LearningPrograms($store);
        $path = "teacher/learning/program/$id";
        $form = $this->request->getPost();
        return $this->run($path,function () use ($teacher,$id,$action,$store,$programs,$path,$form): string {
            if ($action === 'copy') {
                return 'teacher/learning/program/' . $programs->create($teacher,$form,$id);
            }
            if ($action === 'assign') {
                $saved = (new LearningAssignments($store))->assign($teacher,$id,$form);
                return isset($saved['id']) ? 'teacher/learning/plan/' . $saved['id'] : 'teacher/learning/plans?batch=' . $saved['batch'];
            }
            if ($action === 'node') {
                $programs->editNode($teacher,$id,$form,$this->request->getFileMultiple('files') ?? []);
            } else {
                $programs->change($teacher,$id,$action,$form);
            }
            return $path;
        });
    }

    public function plans(string $role): string
    {
        $user = $this->identity($role);
        $teacher = $role === 'teacher';
        $db = db_connect();
        $svc = new LearningAssignments(new LearningStore($db));
        $filters = [];
        foreach (['student','preparation','group','batch','program'] as $name) {
            $filters[$name] = $this->param($name);
        }
        $today = new DateTimeImmutable('today',UserTimeZone::forUser($db,$user));
        $zone = $today->getTimezone();
        $pager = new ListPage($this->request->getGet('page'));
        $options = $teacher ? $svc->filterChoices($user) : [];
        $rows = $pager->take($svc->list($user, $teacher, $filters, $pager->limit(), $pager->offset()));
        if ($filters['batch'] > 0 && $rows === [] && $svc->list($user, $teacher, $filters, 1, 0) === []) {
            throw PageNotFoundException::forPageNotFound();
        }
        $summary = ['total'=>0,'done'=>0,'overdue'=>0,'late_done'=>0];
        foreach ($rows as &$row) {
            $row['stats'] = $svc->analytics($svc->tree((int) $row['version_id'],(int) $row['id']),$today->format('Y-m-d'),'', $zone);
            foreach (array_keys($summary) as $key) {
                $summary[$key] += $row['stats'][$key];
            }
        }
        unset($row);
        return view('learning/plans',compact('role','teacher','options','rows','filters','summary','pager'));
    }

    public function plan(string $role, int $id): string
    {
        $user = $this->identity($role);
        $teacher = $role === 'teacher';
        $store = new LearningStore(db_connect());
        $svc = new LearningAssignments($store);
        $plan = $svc->find($user,$teacher,$id);
        $tree = $svc->tree((int) $plan['version_id'],$id);
        $zone = UserTimeZone::forUser($store->db,$user);
        $now = new DateTimeImmutable('today',$zone);
        $today = $now->format('Y-m-d');
        $stats = $svc->analytics($tree,$today,'',$zone);
        $period = ['from'=>$now->modify('-29 days')->format('Y-m-d'),'through'=>$today];
        $rangeError = null;
        try {
            $from = LearningStore::date($this->request->getGet('from')) ?? $period['from'];
            $through = LearningStore::date($this->request->getGet('through')) ?? $period['through'];
            $first = Schedule::date($from,$zone);
            $last = Schedule::date($through,$zone);
            if ($first > $last || $first->diff($last)->days > 365) {
                throw new DomainException('Укажите период до 366 календарных дней.');
            }
            $period = compact('from','through');
        } catch (DomainException $e) {
            $rangeError = $e->getMessage();
            $first = Schedule::date($period['from'],$zone);
            $last = Schedule::date($period['through'],$zone);
        }
        $transitions = $store->db->table('learning_history')->select('occurred_at,before_state,after_state')->where(['assignment_id'=>$id,'action'=>'progress'])
            ->where('occurred_at >=',Schedule::utc($first))->where('occurred_at <',Schedule::utc($last->modify('+1 day')))
            ->orderBy('occurred_at')->get()->getResultArray();
        $dynamic = [];
        foreach ($transitions as $row) {
            $new = json_decode($row['after_state'],true);
            $old = json_decode($row['before_state'] ?? 'null',true);
            if (! empty($new['topic']) && ($old['status'] ?? '') !== 'done' && $new['status'] === 'done') {
                $day = Schedule::fromUtc($row['occurred_at'],$zone)->format('d.m.Y');
                $dynamic[$day] = ($dynamic[$day] ?? 0) + 1;
            }
        }
        $next = (new LearningPrograms($store))->version((int) $plan['program_id'],true);
        $events = [];
        $older = 0;
        if ($teacher) {
            $query = $store->db->table('learning_history')->where('assignment_id',$id);
            if ($this->param('before') > 0) {
                $query->where('id <',$this->param('before'));
            }
            $events = $query->orderBy('id','DESC')->get(51)->getResultArray();
            if (count($events) > 50) {
                array_pop($events);
                $older = (int) $events[49]['id'];
            }
        }
        $otherPlans = $svc->list($user, $teacher, $teacher ? ['student'=>(int) $plan['student_id']] : [], 50, 0);
        if (! in_array($id, array_map('intval', array_column($otherPlans, 'id')), true)) {
            array_unshift($otherPlans, $plan);
        }
        $lessons = new LearningPlanLessons($store);
        $lessonRows = $lessons->rows($plan, $teacher);
        $referenceShell = $teacher;
        return view('learning/plan',compact('role','teacher','plan','tree','zone','today','stats','period','rangeError','dynamic','next','events','older','otherPlans','lessonRows','referenceShell'));
    }

    public function exportPlan(int $id)
    {
        $teacher = $this->identity('teacher');
        $store = new LearningStore(db_connect());
        $assignments = new LearningAssignments($store);
        $plan = $assignments->find($teacher,true,$id);
        $zone = UserTimeZone::forUser($store->db,$teacher);
        $topics = (new PlanGeneration($store,$zone))->topics($plan);
        $sections = array_column($assignments->tree((int) $plan['version_id'])[''] ?? [],'title','node_key');
        $rows = [['№ занятия','Дата','Время','Тип','Раздел','Тема','Комментарий','Статус']];
        foreach ((new LearningPlanLessons($store))->rows($plan,true) as $entry) {
            $start = Schedule::fromUtc($entry['starts_at'],$zone);
            $end = Schedule::fromUtc($entry['ends_at'],$zone);
            $node = $topics[$entry['node_key'] ?? ''] ?? null;
            $allocation = json_decode($entry['topic_minutes'] ?? 'null',true) ?? [];
            $titles = array_map(static fn ($part) => $topics[$part['node']]['title'] ?? '',$allocation);
            $rows[] = [$entry['position'],$start->format('d.m.Y'),$start->format('H:i') . '–' . $end->format('H:i'),
                $entry['group_id'] === null ? 'Индивидуальное' : 'Групповое',$sections[$node['section'] ?? ''] ?? '',
                $allocation === [] ? ($node['title'] ?? $entry['title']) : implode(' / ',array_filter($titles)),
                $entry['teacher_comment'],CalendarService::STATUSES[$entry['status']]];
        }
        return $this->response->setContentType('text/csv','UTF-8')
            ->setHeader('Content-Disposition',"attachment; filename=learning-plan-$id.csv")
            ->setHeader('X-Content-Type-Options','nosniff')->setHeader('Cache-Control','private, no-store')
            ->setBody(Presentation::writeCsv($rows));
    }

    public function generationForm(int $id): string
    {
        $teacher = $this->identity('teacher');
        $store = new LearningStore(db_connect());
        $plan = (new LearningAssignments($store))->find($teacher,true,$id);
        if ($plan['archived_at'] !== null) {
            throw PageNotFoundException::forPageNotFound();
        }
        $zone = UserTimeZone::forUser($store->db,$teacher);
        $topics = (new PlanGeneration($store,$zone))->topics($plan);
        $today = new DateTimeImmutable('today',$zone);

        return view('learning/generate',compact('plan','zone','topics','today') + ['proposal'=>null]);
    }

    public function generationPreview(int $id)
    {
        $teacher = $this->identity('teacher');
        $store = new LearningStore(db_connect());
        $plan = (new LearningAssignments($store))->find($teacher,true,$id);
        $zone = UserTimeZone::forUser($store->db,$teacher);
        $input = $this->request->getPost();
        try {
            $proposal = (new PlanGeneration($store,$zone))->preview($plan,$input);
        } catch (DomainException $error) {
            return redirect()->to(site_url("teacher/learning/plan/$id/generate"),303)->withInput()->with('error',$error->getMessage());
        }
        $ticket = bin2hex(random_bytes(24));
        session()->set('plan_generation_preview', ['ticket'=>$ticket, 'until'=>time() + 900,
            'teacher'=>$teacher,'plan'=>$id,'input'=>$input,'proposal'=>$proposal]);

        return view('learning/generate',compact('plan','zone','proposal','ticket'));
    }

    public function generate(int $id)
    {
        $teacher = $this->identity('teacher');
        $path = "teacher/learning/plan/$id";
        return $this->run($path, function () use ($id,$teacher,$path): string {
            $preview = session('plan_generation_preview');
            $ticket = $this->request->getPost('preview_ticket');
            if (! is_string($ticket) || ! is_array($preview) || $preview['plan'] !== $id || $preview['teacher'] !== $teacher
                || $preview['until'] < time() || ! hash_equals($preview['ticket'],$ticket)) {
                throw new DomainException('Откройте предварительный просмотр ещё раз.');
            }
            $store = new LearningStore(db_connect());
            $zone = UserTimeZone::forUser($store->db,$teacher);
            (new PlanGeneration($store,$zone))->apply($teacher,$id,$preview['input'],$preview['proposal']);
            session()->remove('plan_generation_preview');
            return $path;
        });
    }

    public function lessonForm(int $id, ?int $entryId = null): string
    {
        $teacher = $this->identity('teacher');
        $store = new LearningStore(db_connect());
        $plans = new LearningAssignments($store);
        $plan = $plans->find($teacher, true, $id);
        if ($plan['archived_at'] !== null) {
            throw PageNotFoundException::forPageNotFound();
        }
        $lessons = new LearningPlanLessons($store);
        $existing = array_column($lessons->rows($plan, true), null, 'id');
        $row = $entryId === null ? null : ($existing[$entryId] ?? throw PageNotFoundException::forPageNotFound());
        $available = $row === null ? $lessons->available($plan) : [];
        $topics = array_filter(array_merge([], ...array_values($plans->tree((int) $plan['version_id']))),
            static fn (array $node): bool => $node['effective'] && (int) $node['depth'] > 1);
        $zone = UserTimeZone::forUser($store->db, $teacher);
        return view('learning/lesson_form', compact('plan', 'row', 'available', 'topics', 'zone'));
    }

    public function saveLessons(int $id, string $action)
    {
        $teacher = $this->identity('teacher');
        $path = "teacher/learning/plan/$id";
        return $this->run($path, function () use ($teacher, $id, $action, $path): string {
            (new LearningPlanLessons(new LearningStore(db_connect())))->change($teacher, $id, $action, $this->request->getPost());
            return $path;
        });
    }

    public function topic(string $role, int $id, string $key): string
    {
        $user = $this->identity($role);
        $teacher = $role === 'teacher';
        $store = new LearningStore(db_connect());
        $svc = new LearningAssignments($store);
        $plan = $svc->find($user,$teacher,$id);
        $node = $svc->activeNode($plan,$key);
        $resources = new LearningResources($store);
        $links = $resources->links($plan,$key,$teacher);
        $choices = [];
        if ($teacher) {
            foreach (LearningResources::LABELS as $type=>$label) {
                $choices[$type] = $resources->sources($plan,$type);
            }
        }
        $files = array_filter((new LearningPrograms($store))->files((int) $plan['version_id']),
            static fn (array $file): bool => $file['node_key'] === $key);
        $history = $store->db->table('learning_history')->where(['assignment_id'=>$id,'node_key'=>$key])
            ->orderBy('id','DESC')->get(50)->getResultArray();
        $zone = UserTimeZone::forUser($store->db,$user);
        return view('learning/topic',compact('role','teacher','plan','node','links','choices','files','history','zone'));
    }

    public function changePlan(int $id, string $action, ?string $key = null)
    {
        $teacher = $this->identity('teacher');
        $store = new LearningStore(db_connect());
        $plans = new LearningAssignments($store);
        $url = "teacher/learning/plan/$id" . ($key === null ? '' : "/topic/$key");
        $input = $this->request->getPost();
        return $this->run($url,function () use ($teacher,$id,$action,$key,$store,$plans,$url,$input): string {
            if ($action === 'link') {
                (new LearningResources($store))->attach($teacher,$id,$key,$input);
            } elseif ($action === 'mark') {
                $plans->mark($teacher,$id,$key,$input);
            } else {
                $plans->change($teacher,$id,$action,$input);
            }
            return $url;
        });
    }

    public function download(string $role, int $id, string $key, int $file)
    {
        $user = $this->identity($role);
        $store = new LearningStore(db_connect());
        $plans = new LearningAssignments($store);
        $plan = $plans->find($user,$role === 'teacher',$id);
        $plans->activeNode($plan,$key);
        return $this->downloadResponse((new LearningResources($store))->file((int) $plan['version_id'],$file,$user,$key));
    }

    public function previewFile(int $program, int $file)
    {
        $teacher = $this->identity('teacher');
        $store = new LearningStore(db_connect());
        $source = new LearningPrograms($store);
        $source->program($teacher,$program);
        return $this->downloadResponse((new LearningResources($store))->file((int) $source->version($program)['id'],$file,$teacher));
    }

    private function downloadResponse(array $file)
    {
        return $this->response->download($file['path'],null)->setFileName($file['display_name'])
            ->setHeader('X-Content-Type-Options','nosniff')->setHeader('Cache-Control','private, no-store');
    }
}

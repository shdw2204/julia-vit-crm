<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Analytics\Presentation;
use App\Libraries\Calendar\CalendarService;
use App\Libraries\Calendar\Schedule;
use App\Libraries\ListPage;
use App\Libraries\Learning\LearningAssignments;
use App\Libraries\Learning\DirectPlans;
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

    public function planEditor(?int $id = null): string
    {
        $teacher = $this->identity('teacher');
        $store = new LearningStore(db_connect());
        $plans = new LearningAssignments($store);
        $plan = $id === null ? null : $plans->find($teacher,true,$id);
        $choices = $plan ? [] : (new DirectPlans($store))->choices($teacher);
        $source = null;
        $prefill = $this->request->getGet('target');
        $prefill = is_string($prefill) && isset($choices[$prefill]) ? $prefill : '';
        $sourceId=$this->param('copy') ?: filter_var(old('source_assignment',null,false),FILTER_VALIDATE_INT);
        if (!$plan && $sourceId>0) {
            $source=$plans->find($teacher,true,$sourceId);
            $target=$source['group_id']?'group:'.(int)$source['group_id']:'preparation:'.(int)$source['preparation_id'];
            if (!$prefill && isset($choices[$target])) $prefill=$target;
        }
        $parents = [];
        if ($plan) {
            $tree = $plans->tree((int) $plan['version_id']);
            foreach ($tree[''] ?? [] as $section) {
                if (!$section['effective']) continue;
                $parents[$section['node_key']] = 'Тема в разделе «'.$section['title'].'»';
                foreach ($tree[$section['node_key']] ?? [] as $node) {
                    if ($node['effective']) $parents[$node['node_key']] = 'Подтема · '.$section['title'].' / '.$node['title'];
                }
            }
        }
        return view('learning/direct',compact('plan','choices','parents','source','prefill'));
    }

    public function savePlan(?int $id = null)
    {
        $teacher = $this->identity('teacher');
        $service = new DirectPlans(new LearningStore(db_connect()));
        $fallback = $id ? "teacher/learning/plan/$id/structure" : 'teacher/learning/plans/new';
        return $this->run($fallback,function () use ($id,$teacher,$service): string {
            if ($id === null) {
                $id = $service->create($teacher,$this->request->getPost());
            } else {
                $service->append($teacher,$id,$this->request->getPost(),$this->request->getFileMultiple('files') ?? []);
            }
            return "teacher/learning/plan/$id";
        });
    }

    public function index()
    {
        $teacher = $this->identity('teacher');
        $assignments = new LearningAssignments(new LearningStore(db_connect()));
        $latest = $assignments->list($teacher, true, [], 1, 0);
        $path = $latest ? 'teacher/learning/plan/' . (int) $latest[0]['id'] : 'teacher/learning/plans';
        return redirect()->to(site_url($path), 302);
    }

    public function activity(int $id)
    {
        $teacher=$this->identity('teacher');
        $fallback='teacher/learning/plan/'.$id;
        return $this->run($fallback,function () use ($teacher,$id,$fallback): string {
            $value=$this->request->getPost('active');
            if (!in_array($value,['0','1'],true)) throw new DomainException('Некорректное действие.');
            (new DirectPlans(new LearningStore(db_connect())))->activity($teacher,$id,$value==='1');
            return $fallback;
        });
    }

    public function plans(string $role): string
    {
        $user = $this->identity($role);
        $teacher = $role === 'teacher';
        $db = db_connect();
        $svc = new LearningAssignments(new LearningStore($db));
        $filters = [];
        foreach (['student','preparation','group','batch'] as $name) {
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
        $planSelectors=$teacher?$svc->filterChoices($user):[];
        return view('learning/plan',compact('role','teacher','plan','tree','zone','today','stats','period','rangeError','dynamic','events','older','otherPlans','lessonRows','referenceShell','planSelectors'));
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
            $start = $entry['starts_at'] ? Schedule::fromUtc($entry['starts_at'],$zone) : null;
            $end = $entry['ends_at'] ? Schedule::fromUtc($entry['ends_at'],$zone) : null;
            $node = $topics[$entry['node_key'] ?? ''] ?? null;
            $allocation = json_decode($entry['topic_minutes'] ?? 'null',true) ?? [];
            $titles = array_map(static fn ($part) => $topics[$part['node']]['title'] ?? '',$allocation);
            $rows[] = [$entry['position'],$start?->format('d.m.Y') ?? '',$start ? $start->format('H:i') . '–' . $end->format('H:i') : '',
                $entry['group_id'] === null ? 'Индивидуальное' : 'Групповое',$sections[$node['section'] ?? ''] ?? '',
                $entry['free_topic'] ?: ($allocation === [] ? ($node['title'] ?? $entry['title']) : implode(' / ',array_filter($titles))),
                $entry['teacher_comment'],CalendarService::STATUSES[$entry['status']] ?? 'Без даты'];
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
        $available = ($row['starts_at'] ?? null) === null ? $lessons->available($plan) : [];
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

    private function downloadResponse(array $file)
    {
        return $this->response->download($file['path'],null)->setFileName($file['display_name'])
            ->setHeader('X-Content-Type-Options','nosniff')->setHeader('Cache-Control','private, no-store');
    }
}


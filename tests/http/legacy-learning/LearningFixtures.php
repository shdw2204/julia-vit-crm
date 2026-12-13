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

final class LearningFixtures extends BaseController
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
        return $this->run('teacher/fixtures',fn () => 'teacher/fixtures/program/' . (new LearningPrograms(new LearningStore(db_connect())))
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
        $path = "teacher/fixtures/program/$id";
        $form = $this->request->getPost();
        return $this->run($path,function () use ($teacher,$id,$action,$store,$programs,$path,$form): string {
            if ($action === 'copy') {
                return 'teacher/fixtures/program/' . $programs->create($teacher,$form,$id);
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
}

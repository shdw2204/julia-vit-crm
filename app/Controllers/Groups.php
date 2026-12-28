<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Finance\FinanceStore;
use App\Libraries\ListPage;
use App\Libraries\Ownership;
use App\Libraries\System\Events;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;

final class Groups extends BaseController
{
    private const STATES = [
        'forming' => 'Набор', 'active' => 'Занимаются', 'paused' => 'Пауза',
        'completed' => 'Завершена', 'archived' => 'В архиве',
    ];

    private function groups()
    {
        return db_connect()->table('student_groups g')
            ->join('subjects sub', 'sub.id=g.subject_id')->join('directions d', 'd.id=g.direction_id')
            ->join('users u', 'u.id=g.teacher_id')
            ->where(Ownership::group('g', (int) session('user_id')), null, false)
            ->select("g.*,sub.name AS subject,d.name AS direction,u.email AS teacher,
                (SELECT COUNT(*) FROM group_memberships m WHERE m.group_id=g.id AND m.status='active') AS enrolled,
                (SELECT GROUP_CONCAT(DISTINCT s.school_grade ORDER BY s.school_grade SEPARATOR ', ') FROM group_memberships m JOIN students s ON s.id=m.student_id WHERE m.group_id=g.id AND m.status='active' AND s.created_by=g.teacher_id) AS school_grades", false);
    }

    private function group(int $id): array
    {
        return $this->groups()->where('g.id', $id)->get()->getRowArray()
            ?? throw PageNotFoundException::forPageNotFound();
    }

    private function search(string $key): string
    {
        $query = $this->request->getGet($key);
        return is_string($query) ? trim($query) : '';
    }

    public function index(): string
    {
        $pager = new ListPage($this->request->getGet('page'));
        $query = $this->groups();
        $q = $this->search('q');
        $status = $this->search('status');
        if (!$this->request->getGet()) $status='current';
        $sort=$this->search('sort')==='desc'?'desc':'asc';
        $counts=$this->directoryCounts();
        $subject=filter_var($this->request->getGet('subject'),FILTER_VALIDATE_INT) ?: 0;
        $direction=filter_var($this->request->getGet('direction'),FILTER_VALIDATE_INT) ?: 0;
        $pairs=db_connect()->table('student_groups g')->select('g.subject_id,g.direction_id,sub.name AS subject,d.name AS direction')
            ->join('subjects sub','sub.id=g.subject_id')->join('directions d','d.id=g.direction_id')
            ->where(Ownership::group('g',(int)session('user_id')),null,false)->distinct()->get()->getResultArray();
        if (isset(self::STATES[$status])) $query->where('g.status',$status);
        elseif ($status==='current') $query->where('g.status !=','archived');
        if ($subject) $query->where('g.subject_id',$subject);
        if ($direction) $query->where('g.direction_id',$direction);
        if ($q !== '') {
            $query->groupStart()->like('g.name', $q)->orLike('sub.name', $q)->orLike('d.name', $q)->groupEnd();
        }
        $groups = $pager->take($query->orderBy('g.name',$sort)->orderBy('g.id')
            ->get($pager->limit(), $pager->offset())->getResultArray());
        if ($groups && ! $this->request->getGet()) {
            return $this->show((int) $groups[0]['id']);
        }
        return view('groups/index', compact('groups', 'pager', 'q', 'status','sort','subject','direction','counts','pairs')
            + ['pageTitle' => 'Группы', 'states' => self::STATES]);
    }

    private function directoryCounts(): array
    {
        $scope=Ownership::group('g',(int)session('user_id'));
        $rows=db_connect()->table('student_groups g')->select("IF(g.status='archived','archived','current') AS category,COUNT(*) AS total",false)
            ->where($scope,null,false)->groupBy('category')->get()->getResultArray();
        return array_column($rows,'total','category');
    }

    public function show(int $id): string
    {
        $db = db_connect();
        $group = $this->group($id);
        $pager = new ListPage($this->request->getGet('page'));
        $members = $pager->take($db->table('group_memberships m')->select('m.*,s.full_name,s.status AS card_status,p.status AS prep_status')
            ->join('students s', 's.id=m.student_id')->join('preparations p', 'p.id=m.preparation_id')
            ->join('student_groups g', 'g.id=m.group_id')
            ->where(Ownership::group('g', (int) session('user_id')), null, false)
            ->where('m.group_id', $id)->orderBy('m.status')->orderBy('m.joined_at', 'DESC')->orderBy('m.id', 'DESC')
            ->get($pager->limit(), $pager->offset())->getResultArray());
        $pick = new ListPage($this->request->getGet('pick'), 12);
        $q = $this->search('q');
        $eligible = $db->table('students s')->select('s.id,s.full_name')
            ->where(['s.created_by'=>(int) session('user_id'), 's.status'=>'active'])
            ->where("NOT EXISTS (SELECT 1 FROM group_memberships m WHERE m.student_id=s.id AND m.group_id=$id AND m.status='active')", null, false);
        if ($q !== '') {
            $eligible->like('s.full_name', $q);
        }
        $targets = $this->groups()->where('g.id !=', $id)->whereIn('g.status', ['forming','active']);
        foreach (['subject_id', 'direction_id', 'exam_year'] as $field) {
            $targets->where('g.' . $field, $group[$field]);
        }
        $candidates = $pick->take($eligible->orderBy('s.full_name')->orderBy('s.id')
            ->get($pick->limit(), $pick->offset())->getResultArray());
        $targetPage = new ListPage($this->request->getGet('dest'), 20);
        $destinations = $targetPage->take($targets->orderBy('g.name')->orderBy('g.id')
            ->get($targetPage->limit(), $targetPage->offset())->getResultArray());
        $directory = $this->groups()->where('g.id !=',$id)->where($group['status']==='archived'?'g.status':'g.status !=','archived')
            ->orderBy('g.name')->orderBy('g.id')->get(18)->getResultArray();
        array_unshift($directory, $group);
        $directoryCounts=$this->directoryCounts();
        $teacher = (int)session('user_id');
        $reader = new \App\Libraries\Finance\FinanceRead(\App\Libraries\Finance\FinanceStore::connect($db),$teacher);
        $balances = $reader->preparationBalances(array_column($members,'preparation_id'));
        $currentIds = array_column($db->table('group_memberships m')->select('m.preparation_id')
            ->join('preparations p','p.id=m.preparation_id')->where(Ownership::preparation('p',$teacher),null,false)
            ->where('m.group_id',$id)->where('m.status','active')->distinct()->get()->getResultArray(),'preparation_id');
        $finance = ['lessons'=>0,'cents'=>0,'retained_cents'=>0];
        foreach ($reader->preparationBalances($currentIds) as $row) {
            foreach (array_keys($finance) as $key) $finance[$key] += (int)$row[$key];
        }
        $income = $reader->cardIncome(group:$id);
        $receiptOptions = $currentIds ? $reader->receiptOptions($currentIds) : [];
        $chart = (new \App\Libraries\Progress\CardProgress($db,$teacher,
            \App\Libraries\UserTimeZone::forUser($db,$teacher)))->series(null,$id);
        return view('groups/show', compact('balances','group','members','pager','pick','q','candidates','destinations','targetPage','directory','finance','income','receiptOptions','chart','directoryCounts')
            + ['states'=>self::STATES, 'pageTitle'=>'Группы']);
    }

    public function form(?int $id = null)
    {
        $db = db_connect();
        $group = $id === null ? null : $this->group($id);
        if ($this->request->getMethod() !== 'POST') {
            $token = bin2hex(random_bytes(16));
            $forms = session('group_forms') ?? [];
            $forms[$token] = $id ?? 0;
            session()->set('group_forms', array_slice($forms, -24, null, true));
            return view('groups/form', compact('group','token') + [
                'pageTitle'=>$group ? 'Редактирование группы' : 'Новая группа', 'states'=>self::STATES,
                'roster'=>$group ? [] : $db->table('students')->select('id,full_name')
                    ->where(['created_by'=>(int) session('user_id'),'status'=>'active'])
                    ->orderBy('full_name')->orderBy('id')->get()->getResultArray(),
                'subjects'=>$db->table('subjects')->where('status','active')->orderBy('sort_order')->get()->getResultArray(),
                'directions'=>$db->table('directions')->where('status','active')->orderBy('sort_order')->get()->getResultArray(),
            ]);
        }
        $token = $this->request->getPost('form_id');
        $forms = session('group_forms') ?? [];
        if (! is_string($token) || ($forms[$token] ?? null) !== ($id ?? 0)) {
            return redirect()->to(site_url('teacher/groups'))->with('error','Форма уже отправлена или устарела.');
        }
        $rules = [
            'name'=>'required|max_length[150]', 'color'=>'permit_empty|regex_match[/^#[0-9a-fA-F]{6}$/D]',
            'max_members'=>'permit_empty|is_natural_no_zero|less_than_equal_to[65535]',
            'status'=>'required|in_list[' . implode(',',array_keys(self::STATES)) . ']',
        ];
        if ($id === null) {
            $rules += ['subject_id'=>'required|is_natural_no_zero', 'direction_id'=>'required|is_natural_no_zero',
                'exam_year'=>'required|is_natural|greater_than_equal_to[2000]|less_than_equal_to[2200]'];
        }
        $input = $this->request->getPost();
        $back = site_url('teacher/groups/' . ($id === null ? 'create' : $id . '/edit'));
        if (array_filter(array_intersect_key($input, $rules), 'is_array')) {
            return redirect()->to($back)->with('error','Некорректный формат параметров.');
        }
        if (! $this->validateData($input, $rules)
            || trim($input['name']) === '') {
            return redirect()->to($back)->withInput()->with('error','Проверьте название, параметры потока и целый лимит мест.');
        }
        $teacher = (int) session('user_id');
        try {
            $saved = FinanceStore::connect($db)->transaction(function () use ($db,$input,$teacher,$id): int {
                $before = $id === null ? null : $this->group($id);
                $data = ['name'=>trim($input['name']), 'color'=>($input['color'] ?? '') ?: null,
                    'max_members'=>($input['max_members'] ?? '') === '' ? null : (int) $input['max_members'],
                    'status'=>$input['status']];
                if ($before === null) {
                    $subject = (int) $input['subject_id'];
                    $direction = (int) $input['direction_id'];
                    $available = $db->query("SELECT s.id FROM subjects s JOIN directions d ON d.id=?
                        LEFT JOIN subject_direction_rules r ON r.subject_id=s.id AND r.direction_id=d.id
                        WHERE s.id=? AND s.status='active' AND d.status='active' AND COALESCE(r.is_allowed,1)=1",
                        [$direction,$subject])->getRowArray();
                    if (! $available || ! in_array($data['status'], ['forming','active'], true)) {
                        throw new DomainException('Выберите доступный предмет, направление и начальный статус.');
                    }
                    $db->table('student_groups')->insert($data + ['teacher_id'=>$teacher,'subject_id'=>$subject,
                        'direction_id'=>$direction,'exam_year'=>(int) $input['exam_year']]);
                    $saved = (int) $db->insertID();
                } else {
                    if ($data['max_members'] !== null && $data['max_members'] < (int) $before['enrolled']) {
                        throw new DomainException('Лимит меньше текущего состава.');
                    }
                    if ($before['enrolled'] && in_array($data['status'], ['completed','archived'], true)) {
                        throw new DomainException('Сначала завершите участие или переведите учеников.');
                    }
                    if ($data['status'] !== $before['status']) {
                        $data['archived_at'] = $data['status'] === 'archived' ? gmdate('Y-m-d H:i:s') : null;
                    }
                    $db->table('student_groups')->where(['id'=>$id,'teacher_id'=>$teacher])->update($data);
                    if ($db->affectedRows() === 0) {
                        return $id;
                    }
                    $saved = $id;
                }
                (new Events($db))->record($teacher,$teacher,'groups',$id === null ? 'group_created' : 'group_updated',
                    $saved, $before, $data);
                if ($id === null && isset($input['students'])) {
                    (new \App\Libraries\GroupRoster($db,$teacher))->add($saved,$input['students']);
                }
                return $saved;
            });
        } catch (DomainException $error) {
            return redirect()->to($back)->withInput()->with('error',$error->getMessage());
        } catch (PageNotFoundException $error) {
            throw $error;
        } catch (\Throwable) {
            return redirect()->to($back)->withInput()->with('error','Не удалось сохранить группу.');
        }
        unset($forms[$token]);
        session()->set('group_forms', $forms);
        return redirect()->to(site_url('teacher/groups/' . $saved))->with('success','Группа сохранена.');
    }
}




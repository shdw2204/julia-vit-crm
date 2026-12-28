<?php

namespace App\Controllers;

use App\Libraries\Ownership;
use App\Libraries\Teaching;
use App\Libraries\ListPage;
use App\Libraries\Finance\FinanceStore;
use CodeIgniter\Exceptions\PageNotFoundException;

class Preparations extends BaseController
{
    public function index()
    {
        $pager = new ListPage($this->request->getGet('page'));
        $rows = db_connect()->table('preparations p')
            ->select('p.*,s.full_name,sub.name AS subject_name,d.name AS direction_name')
            ->join('students s','s.id=p.student_id')->join('subjects sub','sub.id=p.subject_id')
            ->join('directions d','d.id=p.direction_id')->where(Ownership::preparation('p',$this->teacher()),null,false)->orderBy('p.created_at','DESC')->orderBy('p.id','DESC')->get($pager->limit(), $pager->offset())->getResultArray();

        return view('preparations/index', ['pageTitle'=>'Подготовки','preparations'=>$pager->take($rows),'pager'=>$pager,
            'success'=>session()->getFlashdata('success'),'error'=>session()->getFlashdata('error')]);
    }

    public function create()
    {
        $db=db_connect();
        $picker = new ListPage($this->request->getGet('page'));
        $q = $this->request->getGet('q');
        $q = is_string($q) ? trim($q) : '';
        $selected = filter_var($this->request->getPost('student_id') ?? $this->request->getGet('student_id'), FILTER_VALIDATE_INT);
        $owned = $db->table('students')->select('id,full_name')->where('created_by',$this->teacher())->where('status','active');
        $query = clone $owned;
        if ($q !== '') {
            $query->like('full_name',$q);
        }
        $students = $picker->take($query->orderBy('full_name')->orderBy('id')
            ->get($picker->limit(),$picker->offset())->getResultArray());
        if ($selected && ! in_array($selected,array_column($students,'id'))) {
            $card = $owned->where('id',$selected)->get()->getRowArray();
            if ($card) {
                array_unshift($students,$card);
            }
        }
        $subjects=$db->table('subjects')->where('status','active')->orderBy('sort_order')->get()->getResultArray();
        $directions=$db->table('directions')->where('status','active')->orderBy('sort_order')->get()->getResultArray();

        if($this->request->getMethod()!=='POST') return view('preparations/form',[
            'pageTitle'=>'Новая подготовка','students'=>$students,'picker'=>$picker,'q'=>$q,'subjects'=>$subjects,'directions'=>$directions,
            'errors'=>[],'selectedStudent'=>(int)$this->request->getGet('student_id')]);

        if(!$this->validate([
            'student_id'=>'required|is_natural_no_zero','subject_id'=>'required|is_natural_no_zero',
            'direction_id'=>'required|is_natural_no_zero','exam_year'=>'required|integer|greater_than_equal_to[2000]|less_than_equal_to[2200]',
            'format'=>'required|in_list[individual,group]','started_at'=>'permit_empty|valid_date[Y-m-d]'
        ])) return view('preparations/form',['pageTitle'=>'Новая подготовка','students'=>$students,'picker'=>$picker,'q'=>$q,
            'subjects'=>$subjects,'directions'=>$directions,'errors'=>$this->validator->getErrors(),
            'selectedStudent'=>(int)$this->request->getPost('student_id')]);

        $studentId=(int)$this->request->getPost('student_id');
        $subjectId=(int)$this->request->getPost('subject_id');
        $directionId=(int)$this->request->getPost('direction_id');
        $year=(int)$this->request->getPost('exam_year');

        $student=$db->table('students')->where(['id'=>$studentId,'created_by'=>$this->teacher()])->where('status','active')->get()->getRowArray()
            ?? throw PageNotFoundException::forPageNotFound();
        $subject=$db->table('subjects')->where('id',$subjectId)->where('status','active')->get()->getRowArray();
        $direction=$db->table('directions')->where('id',$directionId)->where('status','active')->get()->getRowArray();
        if(!$student||!$subject||!$direction) return redirect()->back()->withInput()->with('error','Выберите активного ученика, предмет и направление.');

        $rule=$db->table('subject_direction_rules')->where('subject_id',$subjectId)->where('direction_id',$directionId)->get()->getRowArray();
        if($rule && !(int)$rule['is_allowed']) return redirect()->back()->withInput()->with('error','Это сочетание предмета и направления запрещено.');
        $duplicate=$db->table('preparations')->where('student_id',$studentId)->where('subject_id',$subjectId)
            ->where('direction_id',$directionId)->where('exam_year',$year)->where('status','active')->countAllResults();
        if($duplicate) return redirect()->back()->withInput()->with('error','У ученика уже есть активная подготовка по этому предмету, направлению и году.');

        try {
        $id = FinanceStore::connect($db)->transaction(function () use ($db,$studentId,$subjectId,$directionId,$year): int {
            $db->table('preparations')->insert(['student_id'=>$studentId,'subject_id'=>$subjectId,'direction_id'=>$directionId,
                'exam_year'=>$year,'format'=>$this->request->getPost('format'),'status'=>'active',
                'started_at'=>$this->request->getPost('started_at')?:null,'created_by'=>(int)session('user_id')]);
            $id = (int) $db->insertID();
            if ($this->request->getPost('minutes') !== null) {
                (new Teaching($db,$this->teacher()))->configure($id,$this->request->getPost());
            }
            $this->recordEvent('preparations','created',$id);
            return $id;
        });
        } catch (\DomainException $e) {
            return redirect()->to(site_url('teacher/preparations/create'))->withInput()->with('error',$e->getMessage());
        }
        return redirect()->to(site_url('teacher/preparations/'.$id))->with('success','Подготовка создана.');
    }

    public function terms(int $id)
    {
        $this->owned($id);
        $service = new Teaching(db_connect(),$this->teacher());
        if ($this->request->getMethod() === 'POST') {
            try {
                $service->configure($id,$this->request->getPost());
                return redirect()->to(site_url("teacher/preparations/$id"))->with('success','Условия сохранены.');
            } catch (\DomainException $e) {
                return redirect()->to(site_url("teacher/preparations/$id/terms"))->withInput()->with('error',$e->getMessage());
            }
        }
        return view('preparations/edit_terms',['pageTitle'=>'Условия и расписание','values'=>$service->settings($id),'id'=>$id]);
    }

    public function show(int $id)
    {
        $db=db_connect();
        $prep=$db->table('preparations p')->select('p.*,s.full_name,sub.name AS subject_name,sub.color AS subject_color,d.name AS direction_name')
            ->join('students s','s.id=p.student_id')->join('subjects sub','sub.id=p.subject_id')
            ->join('directions d','d.id=p.direction_id')->where('p.id',$id)->where(Ownership::preparation('p',$this->teacher()),null,false)->get()->getRowArray();
        if(!$prep) throw PageNotFoundException::forPageNotFound();

        $groupPage = new ListPage($this->request->getGet('groups'));
        $memberPage = new ListPage($this->request->getGet('members'));
        $cohort = $db->table('student_groups g')->where($this->groupScope(), null, false)
            ->where('g.subject_id', $prep['subject_id'])->where('g.direction_id', $prep['direction_id'])
            ->where('g.exam_year', $prep['exam_year']);
        $dest = new ListPage($this->request->getGet('dest'));
        $pick = new ListPage($this->request->getGet('pick'));
        $available = (clone $cohort)->select('g.id,g.name')->whereIn('g.status', ['forming','active'])
            ->orderBy('g.created_at', 'DESC')->orderBy('g.id','DESC')->get($dest->limit(),$dest->offset())->getResultArray();
        $groups = $cohort->select("g.*,(SELECT COUNT(*) FROM group_memberships gm
                JOIN preparations gp ON gp.id=gm.preparation_id
                WHERE gm.group_id=g.id AND gm.status='active' AND gp.created_by=" . $this->teacher() . ') AS members_count', false)
            ->orderBy('g.created_at', 'DESC')->orderBy('g.id','DESC')
            ->get($groupPage->limit(), $groupPage->offset())->getResultArray();

        $members=$db->table('group_memberships gm')
            ->select('gm.*,g.name AS group_name,s.full_name,p.id AS student_preparation_id')
            ->join('student_groups g','g.id=gm.group_id')->join('students s','s.id=gm.student_id')
            ->join('preparations p','p.id=gm.preparation_id')->where($this->groupScope(),null,false)
            ->where(Ownership::preparation('p',$this->teacher()),null,false)->where('g.subject_id',$prep['subject_id'])->where('g.direction_id',$prep['direction_id'])
            ->where('g.exam_year',$prep['exam_year'])->orderBy('gm.joined_at','DESC')->orderBy('gm.id','DESC')
            ->get($memberPage->limit(), $memberPage->offset())->getResultArray();

        $eligible=$db->table('preparations p')->select('p.id AS preparation_id,s.full_name')
            ->join('students s','s.id=p.student_id')
            ->where(Ownership::preparation('p',$this->teacher()),null,false)->where('p.subject_id',$prep['subject_id'])->where('p.direction_id',$prep['direction_id'])
            ->where('p.exam_year',$prep['exam_year'])->where('p.format','group')->where('p.status','active')
            ->where('s.status','active')->orderBy('s.full_name')->orderBy('p.id')
            ->get($pick->limit(),$pick->offset())->getResultArray();

        $reader = new \App\Libraries\Finance\FinanceRead(FinanceStore::connect($db),$this->teacher());
        $balances = $reader->preparationBalances([$id]);
        $income = $reader->cardIncome($id);
        $receiptOptions = $reader->receiptOptions([$id]);
        return view('preparations/show',['goalZone'=>\App\Libraries\UserTimeZone::forUser($db,$this->teacher()),'goalHistory'=>(new \App\Libraries\Progress\ProgressGoals($db))->history($id,$this->teacher(),true),'balance'=>$balances[$id] ?? [],'income'=>$income,'receiptOptions'=>$receiptOptions,'pageTitle'=>'Подготовка','preparation'=>$prep,'groups'=>$groupPage->take($groups),'groupPage'=>$groupPage,'memberPage'=>$memberPage,
            'members'=>$memberPage->take($members),'eligiblePreparations'=>$pick->take($eligible),'availableGroups'=>$dest->take($available),
            'pick'=>$pick,'dest'=>$dest,
            'success'=>session()->getFlashdata('success'),'error'=>session()->getFlashdata('error')]);
    }

    public function changeStatus(int $id)
    {
        $this->owned($id);
        $status=(string)$this->request->getPost('status');
        if(!in_array($status,['active','paused','completed','archived'],true))
            return redirect()->to(site_url('teacher/preparations/'.$id))->with('error','Недопустимый статус.');
        $db=db_connect();
        FinanceStore::connect($db)->transaction(function () use ($db,$id,$status): void {
            $before = $this->owned($id);
            $db->table('preparations p')->where('p.id',$id)->where(Ownership::preparation('p',$this->teacher()),null,false)->update([
                'status'=>$status,'ended_at'=>in_array($status,['completed','archived'],true)?gmdate('Y-m-d'):null,
                'archived_at'=>$status==='archived'?gmdate('Y-m-d H:i:s'):null]);
            $this->recordEvent('preparations','status_changed',$id,['status'=>$before['status']],['status'=>$status]);
        });
        return redirect()->to(site_url('teacher/preparations/'.$id))->with('success','Статус изменён.');
    }

    public function createGroup(int $prepId)
    {
        $db=db_connect();
        $prep=$this->owned($prepId);
        if($prep['format']!=='group' || $prep['status']!=='active') return redirect()->to(site_url('teacher/preparations/'.$prepId))->with('error','Группу можно создать только из активной групповой подготовки.');
        $name=trim((string)$this->request->getPost('name'));
        $color=trim((string)$this->request->getPost('color'))?:null;
        $raw = $this->request->getPost('max_members');
        $raw = is_string($raw) ? trim($raw) : $raw;
        $limit = $raw === '' || $raw === null ? null : filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
        if($name===''||mb_strlen($name)>150||($color!==null&&!preg_match('/^#[0-9A-Fa-f]{6}$/',$color))||$limit===false)
            return redirect()->to(site_url('teacher/preparations/'.$prepId))->with('error','Проверьте название, цвет и лимит группы.');

        $created = FinanceStore::connect($db)->transaction(function () use ($db,$prepId,$name,$color,$limit): bool {
            $prep = $this->owned($prepId);
            if ($prep['format'] !== 'group' || $prep['status'] !== 'active') {
                return false;
            }
            $db->table('student_groups')->insert(['teacher_id'=>$this->teacher(),'subject_id'=>$prep['subject_id'],'direction_id'=>$prep['direction_id'],
                'exam_year'=>$prep['exam_year'],'name'=>$name,'color'=>$color,'max_members'=>$limit,'status'=>'forming']);
            $this->recordEvent('groups','group_created',(int) $db->insertID());
            return true;
        });
        if (! $created) {
            return redirect()->to(site_url('teacher/preparations/'.$prepId))->with('error','Подготовка уже изменилась.');
        }
        return redirect()->to(site_url('teacher/preparations/'.$prepId))->with('success','Общая группа создана. Теперь добавьте в неё учеников с такой же подготовкой.');
    }

    public function enroll(int $groupId)
    {
        $student = $this->request->getPost('student_id');
        if ($student !== null) {
            return $this->groupChange($groupId, function () use ($groupId,$student) {
                (new \App\Libraries\GroupRoster(db_connect(),$this->teacher()))->add($groupId,[$student]);
                return redirect()->to(site_url('teacher/groups/'.$groupId))->with('success','Ученик добавлен в группу.');
            });
        }
        return $this->groupChange($groupId, fn () => $this->addMemberLocked(null, $groupId));
    }

    public function changeMember(int $groupId, int $memberId, string $action)
    {
        return $this->groupChange($groupId, fn () => $action === 'move'
            ? $this->moveMemberLocked(null, $memberId, $groupId)
            : $this->endMembershipLocked(null, $memberId, $groupId));
    }

    private function groupChange(int $groupId, callable $change)
    {
        try {
            return FinanceStore::connect()->transaction($change);
        } catch (PageNotFoundException $error) {
            throw $error;
        } catch (\DomainException $error) {
            return redirect()->to(site_url('teacher/groups/' . $groupId))->with('error',$error->getMessage());
        } catch (\Throwable) {
            return redirect()->to(site_url('teacher/groups/' . $groupId))
                ->with('error', 'Состав группы не изменён. Повторите попытку.');
        }
    }

    public function addMember(int $contextPrepId,int $groupId)
    {
        return FinanceStore::connect()->transaction(fn () => $this->addMemberLocked($contextPrepId, $groupId));
    }

    private function addMemberLocked(?int $contextPrepId, int $groupId)
    {
        $db=db_connect();

        $group = $this->lockEnrollmentTarget($groupId);
        $studentPrepId=(int) filter_var($this->request->getPost('preparation_id'), FILTER_VALIDATE_INT);
        $studentPrep=$this->owned($studentPrepId);
        $context = $contextPrepId === null ? $studentPrep : $this->owned($contextPrepId);
        $back = $contextPrepId === null ? 'teacher/groups/'.$groupId : 'teacher/preparations/'.$contextPrepId;
        if (! $this->activeStudent((int) $studentPrep['student_id'])) {
            return redirect()->to(site_url($back))->with('error','Карточка ученика неактивна.');
        }

        if($context['format']!=='group'||$context['status']!=='active'||!$group||$studentPrep['format']!=='group'||$studentPrep['status']!=='active'
            ||(int)$context['subject_id']!==(int)$group['subject_id']
            ||(int)$context['direction_id']!==(int)$group['direction_id']
            ||(int)$context['exam_year']!==(int)$group['exam_year']
            ||(int)$studentPrep['subject_id']!==(int)$group['subject_id']
            ||(int)$studentPrep['direction_id']!==(int)$group['direction_id']
            ||(int)$studentPrep['exam_year']!==(int)$group['exam_year'])
            return redirect()->to(site_url($back))->with('error','Подготовка ученика не соответствует предмету, направлению и году этой группы.');

        $already=$db->table('group_memberships')->where('preparation_id',$studentPrepId)->where('status','active')->countAllResults();
        if($already) return redirect()->to(site_url($back))->with('error','Ученик уже состоит в группе этой подготовки.');
        if($group['max_members']!==null && $db->table('group_memberships')->where('group_id',$groupId)->where('status','active')->countAllResults()>=(int)$group['max_members'])
            return redirect()->to(site_url($back))->with('error','В группе достигнут лимит участников.');

        $db->table('group_memberships')->insert(['group_id'=>$groupId,'preparation_id'=>$studentPrepId,
            'student_id'=>$studentPrep['student_id'],'status'=>'active','joined_at'=>$this->membershipTimestamp(),
            'created_by'=>(int)session('user_id')]);
        $this->recordEvent('groups','member_added',$groupId);
        return redirect()->to(site_url($back))->with('success','Ученик добавлен в общую группу.');
    }

    public function moveMember(int $contextPrepId,int $membershipId)
    {
        return FinanceStore::connect()->transaction(fn () => $this->moveMemberLocked($contextPrepId, $membershipId));
    }

    private function moveMemberLocked(?int $contextPrepId, int $membershipId, ?int $source = null)
    {
        $db=db_connect();

        $member=$db->table('group_memberships gm')->select('gm.*,g.subject_id,g.direction_id,g.exam_year')
            ->join('student_groups g','g.id=gm.group_id')->join('preparations owned','owned.id=gm.preparation_id')
            ->where(['gm.id'=>$membershipId,'gm.status'=>'active'])
            ->where(Ownership::preparation('owned', $this->teacher()), null, false)
            ->where(Ownership::group('g', $this->teacher()), null, false)->get()->getRowArray()
            ?? throw PageNotFoundException::forPageNotFound();
        if ($source !== null && (int) $member['group_id'] !== $source) {
            throw PageNotFoundException::forPageNotFound();
        }
        $back = $source === null ? 'teacher/preparations/'.$contextPrepId : 'teacher/groups/'.$source;
        $context = $this->owned($contextPrepId ?? (int) $member['preparation_id']);
        $participant = $contextPrepId === null ? $context : $this->owned((int) $member['preparation_id']);
        if ($participant['status'] !== 'active' || $participant['format'] !== 'group'
            || ! $this->activeStudent((int) $member['student_id'])) {
            return redirect()->to(site_url($back))->with('error','Перевод доступен только для активного ученика и групповой подготовки.');
        }
        $targetId=(int) filter_var($this->request->getPost('target_group_id'), FILTER_VALIDATE_INT);
        $target = $this->lockEnrollmentTarget($targetId);
        if(!$context||$context['format']!=='group'||$context['status']!=='active'||!$member||!$target
            ||(int)$member['subject_id']!==(int)$context['subject_id']
            ||(int)$member['direction_id']!==(int)$context['direction_id']
            ||(int)$member['exam_year']!==(int)$context['exam_year']
            ||(int)$target['subject_id']!==(int)$member['subject_id']
            ||(int)$target['direction_id']!==(int)$member['direction_id']
            ||(int)$target['exam_year']!==(int)$member['exam_year']
            ||(int)$member['group_id']===$targetId)
            return redirect()->to(site_url($back))->with('error','Перевод возможен только между группами одной подготовки.');
        if($target['max_members']!==null && $db->table('group_memberships')->where('group_id',$targetId)->where('status','active')->countAllResults()>=(int)$target['max_members'])
            return redirect()->to(site_url($back))->with('error','В целевой группе нет свободных мест.');

        $movedAt = $this->membershipTimestamp();
        $db->table('group_memberships')->where(['id'=>$membershipId,'status'=>'active'])->update(['status'=>'ended','left_at'=>$movedAt]);
        if ($db->affectedRows() !== 1) {
            return redirect()->to(site_url($back))->with('error','Участие уже изменилось.');
        }
        $db->table('group_memberships')->insert(['group_id'=>$targetId,'preparation_id'=>$member['preparation_id'],
            'student_id'=>$member['student_id'],'status'=>'active','joined_at'=>$movedAt,
            'created_by'=>(int)session('user_id')]);
        $this->recordEvent('groups','member_moved',$targetId);
        return redirect()->to(site_url($back))->with('success','Ученик переведён. История сохранена, баланс не менялся.');
    }

    public function endMembership(int $contextPrepId,int $membershipId)
    {
        return FinanceStore::connect()->transaction(fn () => $this->endMembershipLocked($contextPrepId, $membershipId));
    }

    private function endMembershipLocked(?int $contextPrepId, int $membershipId, ?int $source = null)
    {
        $db=db_connect();

        $member=$db->table('group_memberships gm')->select('gm.id,gm.group_id,gm.preparation_id,g.subject_id,g.direction_id,g.exam_year')
            ->join('student_groups g','g.id=gm.group_id')->join('preparations owned','owned.id=gm.preparation_id')
            ->where(['gm.id'=>$membershipId,'gm.status'=>'active'])
            ->where(Ownership::preparation('owned', $this->teacher()), null, false)
            ->where(Ownership::group('g', $this->teacher()), null, false)->get()->getRowArray()
            ?? throw PageNotFoundException::forPageNotFound();
        if ($source !== null && (int) $member['group_id'] !== $source) {
            throw PageNotFoundException::forPageNotFound();
        }
        $back = $source === null ? 'teacher/preparations/'.$contextPrepId : 'teacher/groups/'.$source;
        $context = $this->owned($contextPrepId ?? (int) $member['preparation_id']);
        if($context['format']!=='group'||($source === null && $context['status']!=='active')||(int)$context['subject_id']!==(int)$member['subject_id']
            ||(int)$context['direction_id']!==(int)$member['direction_id']||(int)$context['exam_year']!==(int)$member['exam_year'])
            return redirect()->to(site_url($back))->with('error','Не удалось подтвердить принадлежность участника к этому потоку.');
        $db->table('group_memberships')->where(['id'=>$membershipId,'status'=>'active'])->update(['status'=>'ended','left_at'=>$this->membershipTimestamp()]);
        $this->recordEvent('groups','membership_ended',$membershipId);
        return redirect()->to(site_url($back))->with('success','Участие завершено, история сохранена.');
    }

    private function recordEvent(string $category, string $action, int $object, ?array $before = null, ?array $after = null): void
    {
        $db = db_connect();
        if ($db->tableExists('system_events')) {
            (new \App\Libraries\System\Events($db))->record($this->teacher(),$this->teacher(),$category,$action,$object,$before,$after);
        }
    }

    private function teacher(): int
    {
        return (int) session('user_id');
    }

    private function owned(int $id): array
    {
        return db_connect()->table('preparations p')->where('p.id',$id)->where(Ownership::preparation('p',$this->teacher()),null,false)
            ->get()->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
    }

    private function groupScope(): string
    {
        return Ownership::group('g', $this->teacher());
    }

    private function lockEnrollmentTarget(int $id): array
    {
        // Read the current status and hold the destination row until the membership transaction ends.
        $scope = $this->groupScope();
        return db_connect()->query(
            "SELECT g.* FROM student_groups g
             WHERE g.id = ? AND g.status IN ('forming', 'active') AND ($scope)
             FOR UPDATE",
            [$id]
        )->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
    }

    private function activeStudent(int $studentId): bool
    {
        $card = db_connect()->query('SELECT status FROM students WHERE id=? AND created_by=? FOR UPDATE',
            [$studentId, $this->teacher()])->getRowArray();
        return ($card['status'] ?? '') === 'active';
    }

    private function membershipTimestamp(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    }

}



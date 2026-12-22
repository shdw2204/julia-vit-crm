<?php

namespace App\Controllers;

use CodeIgniter\Exceptions\PageNotFoundException;

class Students extends BaseController
{
    public function index()
    {
        $query = $this->request->getGet('q');
        $query = is_string($query) ? trim($query) : '';
        $status = $this->request->getGet('status');
        $pager = new \App\Libraries\ListPage($this->request->getGet('page'));
        if (! in_array($status, ['active', 'archived', 'all'], true)) $status = 'active';

        $db = db_connect();
        $owner=(int)session('user_id');
        $sort=$this->request->getGet('sort')==='desc'?'desc':'asc';
        $subject=filter_var($this->request->getGet('subject'),FILTER_VALIDATE_INT) ?: 0;
        $direction=filter_var($this->request->getGet('direction'),FILTER_VALIDATE_INT) ?: 0;
        $counts=$this->directoryCounts($owner);
        $pairs=$db->table('preparations p')->select('sub.id AS subject_id,sub.name AS subject,d.id AS direction_id,d.name AS direction')
            ->join('subjects sub','sub.id=p.subject_id')->join('directions d','d.id=p.direction_id')
            ->where(\App\Libraries\Ownership::preparation('p',$owner),null,false)->distinct()->get()->getResultArray();
        $builder = $db->table('students s')
            ->select('s.id,s.full_name,s.phone,s.birth_date,s.school_grade,s.status,s.created_at,s.archived_at,u.email,
                (SELECT COUNT(*) FROM preparations p WHERE p.student_id=s.id AND p.created_by=s.created_by) AS preparations_count', false)
            ->join('users u', 'u.id=s.user_id', 'left')
            ->where('s.created_by', $owner)
            ->orderBy('s.full_name', $sort)->orderBy('s.id');
        if ($subject || $direction) {
            $filter=$db->table('preparations p')->select('p.student_id')->where(\App\Libraries\Ownership::preparation('p',$owner),null,false);
            if ($subject) $filter->where('p.subject_id',$subject);
            if ($direction) $filter->where('p.direction_id',$direction);
            $builder->whereIn('s.id',$filter);
        }

        if ($status !== 'all') $builder->where('s.status', $status);
        if ($query !== '') {
            $builder->groupStart()->like('s.full_name', $query)
                ->orLike('s.phone', $query)->orLike('u.email', $query)->groupEnd();
        }

        $students = $pager->take($builder->get($pager->limit(), $pager->offset())->getResultArray());
        if ($students && ! $this->request->getGet()) {
            return $this->show((int) $students[0]['id']);
        }
        $studentPairs=[];
        if ($students) foreach ($db->table('preparations p')->select('p.student_id,sub.name AS subject,d.name AS direction')
            ->join('subjects sub','sub.id=p.subject_id')->join('directions d','d.id=p.direction_id')->whereIn('p.student_id',array_column($students,'id'))
            ->where(\App\Libraries\Ownership::preparation('p',$owner),null,false)->distinct()->get()->getResultArray() as $pair) {
            $studentPairs[$pair['student_id']][]=$pair['subject'].' · '.$pair['direction'];
        }
        return view('students/index', [
            'pageTitle' => 'Ученики',
            'students' => $students,
            'pager' => $pager,
            'query' => $query,
            'status' => $status,'sort'=>$sort,'subject'=>$subject,'direction'=>$direction,'counts'=>$counts,'pairs'=>$pairs,'studentPairs'=>$studentPairs,
            'success' => session()->getFlashdata('success'),
            'error' => session()->getFlashdata('error'),
        ]);
    }

    private function directoryCounts(int $owner): array
    {
        return array_column(db_connect()->table('students')->select('status,COUNT(*) AS total',false)
            ->where('created_by',$owner)->groupBy('status')->get()->getResultArray(),'total','status');
    }

    public function create()
    {
        if ($this->request->getMethod() !== 'POST') {
            return view('students/form', [
                'pageTitle' => 'Новый ученик', 'student' => null, 'contacts' => [],
                'errors' => [], 'oldContacts' => [],
            ]);
        }

        if (! $this->validate([
            'full_name' => 'required|min_length[2]|max_length[255]',
            'birth_date' => 'permit_empty|valid_date[Y-m-d]',
            'school_grade' => 'permit_empty|in_list[1,2,3,4,5,6,7,8,9,10,11]',
            'phone' => 'permit_empty|max_length[32]',
        ])) {
            return view('students/form', [
                'pageTitle' => 'Новый ученик', 'student' => null, 'contacts' => [],
                'errors' => $this->validator->getErrors(),
                'oldContacts' => $this->submittedContacts(),
            ]);
        }

        $db = db_connect();
        $data = [
            'full_name' => trim((string) $this->request->getPost('full_name')),
            'birth_date' => $this->request->getPost('birth_date') ?: null,
            'phone' => trim((string) $this->request->getPost('phone')) ?: null,
            'school_grade' => $this->request->getPost('school_grade') ? (int) $this->request->getPost('school_grade') : null,
            'status' => 'active',
            'created_by' => (int) session('user_id'),
        ];

        try {
            if (! $db->transBegin() || ! $db->table('students')->insert($data)) {
                throw new \RuntimeException('Student insert failed.');
            }
            $studentId = (int) $db->insertID();
            $this->insertContacts($db, $studentId, $this->submittedContacts());
            $data['contacts'] = $this->contactSnapshot($db, $studentId);
            $this->writeHistory($db, $studentId, [], $data, 'Создание карточки ученика');
            if (! $db->transStatus() || ! $db->transCommit()) {
                throw new \RuntimeException('Student creation could not be committed.');
            }
        } catch (\Throwable) {
            $db->transRollback();
            return redirect()->back()->withInput()->with('error', 'Не удалось создать карточку ученика.');
        }

        return redirect()->to(site_url("teacher/students/{$studentId}"))->with('success', 'Карточка ученика создана.');
    }

    public function show(int $id)
    {
        $db = db_connect();
        $student = $db->table('students s')
            ->select('s.*,u.email,u.status AS account_status,u.email_verified_at')
            ->join('users u', 'u.id=s.user_id', 'left')
            ->where(['s.id'=>$id,'s.created_by'=>(int) session('user_id')])->get()->getRowArray();

        if (! $student) throw PageNotFoundException::forPageNotFound();

        $contacts = $db->table('student_contacts')->where('student_id', $id)
            ->orderBy('is_primary', 'DESC')->orderBy('full_name', 'ASC')->get()->getResultArray();

        $historyPage = new \App\Libraries\ListPage($this->request->getGet('history'));
        $groupScope = \App\Libraries\Ownership::group('g', (int) session('user_id'));
        $notePage = new \App\Libraries\ListPage($this->request->getGet('notes'));
        $prepPage = new \App\Libraries\ListPage($this->request->getGet('preparations'));
        $notes = $db->table('student_notes')->where(['student_id'=>$id,'created_by'=>(int) session('user_id'),'status'=>'active'])
            ->orderBy('is_pinned', 'DESC')->orderBy('updated_at', 'DESC')->orderBy('id','DESC')
            ->get($notePage->limit(), $notePage->offset())->getResultArray();

        $preparations = $db->table('preparations p')
            ->select('p.*,sub.name AS subject_name,sub.color AS subject_color,d.name AS direction_name,g.id AS group_id,g.name AS group_name')
            ->join('subjects sub', 'sub.id=p.subject_id')
            ->join('directions d', 'd.id=p.direction_id')
            ->join('group_memberships gm', "gm.preparation_id=p.id AND gm.status='active'", 'left')
            ->join('student_groups g', 'g.id=gm.group_id AND ' . $groupScope, 'left', false)
            ->where(['p.student_id'=>$id,'p.created_by'=>(int) session('user_id')])->orderBy('p.created_at', 'DESC')->orderBy('p.id','DESC')
            ->get($prepPage->limit(), $prepPage->offset())->getResultArray();

        $history = $db->table('student_profile_history h')
            ->select('h.*,u.email AS changed_by_email')->join('users u', 'u.id=h.changed_by')
            ->where('h.student_id', $id)->orderBy('h.created_at', 'DESC')->orderBy('h.id', 'DESC')
            ->get($historyPage->limit(), $historyPage->offset())->getResultArray();

        $directory = $db->table('students')->select('id, full_name AS name, status, school_grade')
            ->where('created_by', (int) session('user_id'))->where('status',$student['status'])->where('id !=',$id)
            ->orderBy('full_name')->orderBy('id')->get(18)->getResultArray();
        array_unshift($directory, ['id'=>$id, 'name'=>$student['full_name'], 'status'=>$student['status'], 'school_grade'=>$student['school_grade']]);

        $owner = (int) session('user_id');
        $pairs = [];
        foreach ($db->table('preparations p')->select('p.student_id,sub.name AS subject,d.name AS direction')
            ->join('subjects sub','sub.id=p.subject_id')->join('directions d','d.id=p.direction_id')
            ->where('p.created_by',$owner)->whereIn('p.student_id',array_column($directory,'id'))
            ->distinct()->orderBy('subject')->get()->getResultArray() as $pair) {
            $pairs[$pair['student_id']][] = [$pair['subject'],$pair['direction']];
        }
        foreach ($directory as $i=>$item) {
            $directory[$i]['pairs'] = $pairs[$item['id']] ?? [];
        }
        $summary = [];
        if ($preparations) {
            $requested = filter_var($this->request->getGet('overview'),FILTER_VALIDATE_INT);
            $overview = $preparations[0];
            foreach ($preparations as $candidate) {
                if ((int)$candidate['id'] === $requested) $overview = $candidate;
            }
            $summary = $this->summary($owner, $id, (int)$overview['id']);
            $summary['overview'] = $overview;
        }
        return view('students/show', [
            'summary'=>$summary,
            'studentGroups'=>$db->table('group_memberships m')->select('g.id,g.name')
                ->join('student_groups g','g.id=m.group_id')
                ->where(['m.student_id'=>$id,'m.status'=>'active'])->where($groupScope,null,false)
                ->distinct()->orderBy('g.name')->orderBy('g.id')->get(25)->getResultArray(),
            'pageTitle' => 'Ученики',
            'directory' => $directory,'directoryCounts'=>$this->directoryCounts($owner), 'student' => $student, 'contacts' => $contacts, 'notes' => $notePage->take($notes),
            'notePage' => $notePage, 'prepPage' => $prepPage,
            'invitation' => (new \App\Libraries\Accounts\StudentInvitations($db))->status($id),
            'registrationEnabled' => (new \App\Libraries\System\Settings($db))->global()['registration_enabled'],
            'preparations' => $prepPage->take($preparations), 'history' => $historyPage->take($history), 'historyPage' => $historyPage,
            'success' => session()->getFlashdata('success'),
            'error' => session()->getFlashdata('error'),
        ]);
    }

    public function edit(int $id)
    {
        $db = db_connect();
        $student = $this->owned($id);
        if (! $student) throw PageNotFoundException::forPageNotFound();
        if ($student['status'] !== 'active') return redirect()->to(site_url("teacher/students/{$id}"));

        if ($this->request->getMethod() !== 'POST') {
            $contacts = $db->table('student_contacts')->where('student_id', $id)->get()->getResultArray();
            return view('students/form', [
                'pageTitle' => 'Редактирование ученика', 'student' => $student,
                'contacts' => $contacts, 'errors' => [], 'oldContacts' => [],
            ]);
        }

        if (! $this->validate([
            'full_name' => 'required|min_length[2]|max_length[255]',
            'birth_date' => 'permit_empty|valid_date[Y-m-d]',
            'school_grade' => 'permit_empty|in_list[1,2,3,4,5,6,7,8,9,10,11]',
            'phone' => 'permit_empty|max_length[32]',
        ])) {
            return view('students/form', [
                'pageTitle' => 'Редактирование ученика', 'student' => $student,
                'contacts' => [], 'errors' => $this->validator->getErrors(),
                'oldContacts' => $this->submittedContacts(),
            ]);
        }

        $after = [
            'full_name' => trim((string) $this->request->getPost('full_name')),
            'birth_date' => $this->request->getPost('birth_date') ?: null,
            'phone' => trim((string) $this->request->getPost('phone')) ?: null,
        ];

        try {
            if (! $db->transBegin()) {
                throw new \RuntimeException('Student edit transaction could not be started.');
            }
            // Serialize edits on the card before taking the previous contact snapshot.
            $student = $this->owned($id, forUpdate: true);
            if ($student['status'] !== 'active') {
                $db->transRollback();
                return redirect()->to(site_url("teacher/students/{$id}"));
            }
            $before = [
                'full_name' => $student['full_name'],
                'birth_date' => $student['birth_date'],
                'phone' => $student['phone'],
            ];
            $grade = $this->request->getPost('school_grade');
            $before['school_grade'] = $student['school_grade'] === null ? null : (int) $student['school_grade'];
            $after['school_grade'] = $grade === null ? $before['school_grade'] : ($grade === '' ? null : (int) $grade);
            $oldContacts = $this->contactSnapshot($db, $id);
            if (! $db->table('students')->where('id', $id)->update($after)) {
                throw new \RuntimeException('Student update failed.');
            }
            $this->replaceContacts($db, $id, $this->submittedContacts());
            $newContacts = $this->contactSnapshot($db, $id);
            if ($oldContacts !== $newContacts) {
                $before['contacts'] = $oldContacts;
                $after['contacts'] = $newContacts;
            }
            if ($before !== $after) {
                $this->writeHistory($db, $id, $before, $after, trim((string) $this->request->getPost('change_reason')) ?: null);
            }
            if (! $db->transStatus() || ! $db->transCommit()) {
                throw new \RuntimeException('Student edit could not be committed.');
            }
        } catch (PageNotFoundException $error) {
            $db->transRollback();
            throw $error;
        } catch (\Throwable) {
            $db->transRollback();
            return redirect()->back()->withInput()->with('error', 'Не удалось сохранить изменения.');
        }
        return redirect()->to(site_url("teacher/students/{$id}"))->with('success', 'Карточка ученика обновлена.');
    }

    public function archive(int $id)
    {
        $db = db_connect();
        $student = $this->owned($id);
        if (! $student || $student['status'] !== 'active') {
            return redirect()->to(site_url("teacher/students/{$id}"))->with('error', 'Ученик не найден или уже архивирован.');
        }

        $reason = trim((string) $this->request->getPost('reason'));
        if ($reason === '') return redirect()->to(site_url("teacher/students/{$id}"))->with('error', 'Укажите причину архивации.');

        $now = gmdate('Y-m-d H:i:s');
        $db->transBegin();
        $student = $db->query("SELECT user_id FROM students WHERE id=? AND created_by=? AND status='active' FOR UPDATE",
            [$id, (int) session('user_id')])->getRowArray();
        if ($student === null) {
            $db->transRollback();
            return redirect()->to(site_url("teacher/students/{$id}"))->with('error', 'Карточка уже изменилась.');
        }
        $db->table('students')->where('id', $id)->update(['status' => 'archived', 'archived_at' => $now]);

        $db->query("UPDATE student_invitations SET status='revoked',closed_at=UTC_TIMESTAMP()
            WHERE student_id=? AND status='pending'", [$id]);
        if ($db->affectedRows() === 1) {
            $actor = (int) session('user_id');
            (new \App\Libraries\System\Events($db))->record($actor, $actor, 'registration', 'invitation_revoked', $id);
        }

        if (! empty($student['user_id'])) {
            $db->query("UPDATE users SET resume_status=CASE WHEN status IN ('pending','active','rejected') THEN status
                ELSE resume_status END, status='archived', archived_at=? WHERE id=? AND role='student'", [$now,$student['user_id']]);
            $db->table('user_sessions')->where('user_id', $student['user_id'])
                ->where('revoked_at', null)->update(['revoked_at' => $now]);
        }

        $this->writeHistory($db, $id, ['status' => 'active'], ['status' => 'archived'], $reason);
        if (! $db->transStatus()) {
            $db->transRollback();
            return redirect()->to(site_url("teacher/students/{$id}"))->with('error', 'Не удалось архивировать ученика.');
        }
        $db->transCommit();
        return redirect()->to(site_url('teacher/students?status=archived'))->with('success', 'Ученик архивирован. История сохранена.');
    }

    public function restore(int $id)
    {
        $db = db_connect();
        $student = $this->owned($id);
        if (! $student || $student['status'] !== 'archived') {
            return redirect()->to(site_url('teacher/students'))->with('error', 'Архивная карточка не найдена.');
        }

        $db->transBegin();
        $student = $db->query("SELECT user_id FROM students WHERE id=? AND created_by=? AND status='archived' FOR UPDATE",
            [$id,(int) session('user_id')])->getRowArray();
        if ($student === null) {
            $db->transRollback();
            return redirect()->to(site_url("teacher/students/{$id}"))->with('error','Карточка уже изменилась.');
        }
        $db->table('students')->where('id', $id)->update(['status' => 'active', 'archived_at' => null]);
        if (! empty($student['user_id'])) {
            // Student profile restoration does not silently reactivate the login.
            $db->table('users')->where('id', $student['user_id'])->update(['status' => 'blocked', 'archived_at' => null]);
        }
        $this->writeHistory($db, $id, ['status' => 'archived'], ['status' => 'active'], 'Восстановление карточки ученика');

        if (! $db->transStatus()) {
            $db->transRollback();
            return redirect()->to(site_url("teacher/students/{$id}"))->with('error', 'Не удалось восстановить карточку.');
        }
        $db->transCommit();
        return redirect()->to(site_url("teacher/students/{$id}"))
            ->with('success', 'Карточка восстановлена. Старое расписание и участие в группах не восстанавливались.');
    }

    public function addNote(int $id)
    {
        $student = $this->owned($id);
        $content = trim((string) $this->request->getPost('content'));
        if ($student['status'] !== 'active' || $content === '') return redirect()->to(site_url("teacher/students/{$id}"))->with('error', 'Проверьте карточку и текст заметки.');

        db_connect()->table('student_notes')->insert([
            'student_id' => $id, 'created_by' => (int) session('user_id'),
            'title' => trim((string) $this->request->getPost('title')) ?: null,
            'content' => $content, 'is_pinned' => $this->request->getPost('is_pinned') ? 1 : 0,
            'status' => 'active',
        ]);
        return redirect()->to(site_url("teacher/students/{$id}"))->with('success', 'Заметка добавлена.');
    }

    public function updateNote(int $studentId, int $noteId)
    {
        $this->owned($studentId);
        $db = db_connect();
        $note = $db->table('student_notes')->where('id', $noteId)->where(['student_id'=>$studentId,'created_by'=>(int) session('user_id'),'status'=>'active'])->get()->getRowArray();
        $content = trim((string) $this->request->getPost('content'));
        if (! $note || $content === '') return redirect()->to(site_url("teacher/students/{$studentId}"))->with('error', 'Заметка не найдена или текст пуст.');
        $db->table('student_notes')->where(['id'=>$noteId,'student_id'=>$studentId,'created_by'=>(int) session('user_id'),'status'=>'active'])->update([
            'title' => trim((string) $this->request->getPost('title')) ?: null,
            'content' => $content, 'is_pinned' => $this->request->getPost('is_pinned') ? 1 : 0,
        ]);
        return redirect()->to(site_url("teacher/students/{$studentId}"))->with('success', 'Заметка обновлена.');
    }

    public function archiveNote(int $studentId, int $noteId)
    {
        $this->owned($studentId);
        db_connect()->table('student_notes')->where(['id'=>$noteId,'student_id'=>$studentId,'created_by'=>(int) session('user_id'),'status'=>'active'])->update(['status' => 'archived', 'archived_at' => gmdate('Y-m-d H:i:s')]);
        return redirect()->to(site_url("teacher/students/{$studentId}"))->with('success', 'Заметка архивирована.');
    }

    private function owned(int $student, bool $forUpdate = false): array
    {
        $sql = 'SELECT * FROM students WHERE id=? AND created_by=?' . ($forUpdate ? ' FOR UPDATE' : '');
        return db_connect()->query($sql, [$student, (int) session('user_id')])->getRowArray()
            ?? throw PageNotFoundException::forPageNotFound();
    }

    private function submittedContacts(): array
    {
        $raw = $this->request->getPost('contacts');
        if (! is_array($raw)) {
            return [];
        }
        $rows = [];
        foreach ($raw as $contact) {
            if (! is_array($contact)) {
                continue;
            }
            $rows[] = array_intersect_key(array_filter($contact,'is_string'),
                array_flip(['full_name','relationship','phone','email','comment','is_primary']));
        }
        return $rows;
    }

    private function cleanContacts(array $contacts): array
    {
        $clean = [];
        $primary = false;
        foreach ($contacts as $contact) {
            if (! is_array($contact)) continue;
            $name = trim((string) ($contact['full_name'] ?? ''));
            if ($name === '') continue;
            $isPrimary = ! empty($contact['is_primary']) && ! $primary;
            if ($isPrimary) $primary = true;
            $clean[] = [
                'full_name' => mb_substr($name, 0, 255),
                'relationship' => mb_substr(trim((string) ($contact['relationship'] ?? '')), 0, 100) ?: null,
                'phone' => mb_substr(trim((string) ($contact['phone'] ?? '')), 0, 32) ?: null,
                'email' => mb_substr(trim((string) ($contact['email'] ?? '')), 0, 254) ?: null,
                'comment' => mb_substr(trim((string) ($contact['comment'] ?? '')), 0, 500) ?: null,
                'is_primary' => $isPrimary ? 1 : 0,
            ];
        }
        return $clean;
    }

    private function insertContacts($db, int $studentId, array $contacts): void
    {
        foreach ($this->cleanContacts($contacts) as $contact) {
            if (! $db->table('student_contacts')->insert(['student_id' => $studentId] + $contact)) {
                throw new \RuntimeException('Student contact insert failed.');
            }
        }
    }

    private function replaceContacts($db, int $studentId, array $contacts): void
    {
        if (! $db->table('student_contacts')->where('student_id', $studentId)->delete()) {
            throw new \RuntimeException('Student contact replacement failed.');
        }
        $this->insertContacts($db, $studentId, $contacts);
    }

    private function contactSnapshot($db, int $studentId): array
    {
        $contacts = $db->table('student_contacts')->select('full_name,relationship,phone,email,comment,is_primary')
            ->where('student_id', $studentId)->get()->getResultArray();
        foreach ($contacts as &$contact) {
            foreach (['relationship', 'phone', 'email', 'comment'] as $field) {
                $value = trim((string) $contact[$field]);
                $contact[$field] = $value === '' ? null : $value;
            }
            $contact['is_primary'] = (int) $contact['is_primary'];
        }
        unset($contact);
        // Compare the entire normalized rows. IDs and submission order are immaterial.
        usort($contacts, static fn (array $a, array $b): int => strcmp(serialize($a), serialize($b)));
        return $contacts;
    }

    private function writeHistory($db, int $studentId, array $old, array $new, ?string $reason): void
    {
        $db->table('student_profile_history')->insert([
            'student_id' => $studentId, 'changed_by' => (int) session('user_id'),
            'old_values' => json_encode($old, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'new_values' => json_encode($new, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'change_reason' => $reason,
        ]);
    }

    private function summary(int $teacher, int $student, int $prep): array
    {
        $db = db_connect();
        $store = \App\Libraries\Finance\FinanceStore::connect($db);
        $reader = new \App\Libraries\Finance\FinanceRead($store,$teacher);
        $balances = $reader->preparationBalances([$prep]);
        $income = $reader->cardIncome($prep);
        $chart = (new \App\Libraries\Progress\CardProgress($db,$teacher,
            \App\Libraries\UserTimeZone::forUser($db,$teacher)))->series($prep,null);
        $receiptOptions = $reader->receiptOptions(array_column($db->table('preparations')
            ->select('id')->where(['student_id'=>$student,'created_by'=>$teacher])->get()->getResultArray(), 'id') ?: [$prep]);
        $plan = null;
        if ($db->tableExists('learning_plan_lessons') && $db->tableExists('learning_assignments')
            && $db->tableExists('learning_programs')) {
            $scope = \App\Libraries\Ownership::lesson('e',$teacher);
            $plan = $db->query("SELECT a.id,COUNT(e.id) AS total,COALESCE(SUM(e.status='confirmed'),0) AS done,
                MAX(IF(e.status='confirmed',e.starts_at,NULL)) AS last_at,
                MIN(IF(e.status='scheduled' AND e.starts_at>=UTC_TIMESTAMP(),e.starts_at,NULL)) AS next_at
                FROM learning_assignments a JOIN learning_programs p ON p.id=a.program_id
                LEFT JOIN learning_plan_lessons r ON r.assignment_id=a.id
                LEFT JOIN calendar_entries e ON e.id=r.entry_id AND ($scope)
                WHERE p.teacher_id=? AND a.student_id=? AND a.preparation_id=?
                GROUP BY a.id ORDER BY a.id DESC LIMIT 1",[$teacher,$student,$prep])->getRowArray();
        }
        return ['finance'=>$balances[$prep] ?? [],'income'=>$income,'chart'=>$chart,'receiptOptions'=>$receiptOptions,'plan'=>$plan];
    }
}




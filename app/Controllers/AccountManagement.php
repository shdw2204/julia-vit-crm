<?php
namespace App\Controllers;

use App\Libraries\ListPage;
use App\Libraries\Notifications\NotificationStore;
use CodeIgniter\Exceptions\PageNotFoundException;

class AccountManagement extends BaseController
{
    public function index()
    {
        $db = db_connect();
        $pendingPage = new ListPage($this->request->getGet('pending'));
        $accountPage = new ListPage($this->request->getGet('page'));
        $pending = $db->table('users u')
            ->select('u.id,u.email,u.status,u.email_verified_at,u.created_at,s.full_name')
            ->join('students s', 's.user_id=u.id', 'left')
            ->where(['u.role'=>'student','s.created_by'=>(int)session('user_id')])->where('u.status','pending')
            ->orderBy('u.created_at','ASC')->orderBy('u.id')->get($pendingPage->limit(), $pendingPage->offset())->getResultArray();

        $accounts = $db->table('users u')
            ->select('u.id,u.email,u.status,u.email_verified_at,u.last_login_at,u.created_at,s.full_name')
            ->join('students s', 's.user_id=u.id', 'left')
            ->where(['u.role'=>'student','s.created_by'=>(int)session('user_id')])->whereIn('u.status',['active','rejected','blocked','archived'])
            ->orderBy('u.created_at','DESC')->orderBy('u.id','DESC')->get($accountPage->limit(), $accountPage->offset())->getResultArray();

        return view('accounts/index', [
            'pending'=>$pendingPage->take($pending), 'accounts'=>$accountPage->take($accounts),
            'pendingPage'=>$pendingPage, 'accountPage'=>$accountPage,
            'success'=>session()->getFlashdata('success'),
            'error'=>session()->getFlashdata('error'),
        ]);
    }

    public function approve(int $id) { return $this->changeStatus($id, 'approve'); }
    public function reject(int $id) { return $this->changeStatus($id, 'reject'); }
    public function block(int $id) { return $this->changeStatus($id, 'block'); }
    public function unblock(int $id) { return $this->changeStatus($id, 'unblock'); }

    public function sessions(int $id)
    {
        $db = db_connect();
        $target = $this->ownedAccount($id);
        if (!$target) return redirect()->to(site_url('teacher/accounts'))->with('error','Аккаунт не найден.');

        $sessions = $db->table('user_sessions')->where('user_id',$id)
            ->orderBy('created_at','DESC')->limit(100)->get()->getResultArray();

        return view('accounts/sessions', [
            'target'=>$target, 'sessions'=>$sessions,
            'success'=>session()->getFlashdata('success'),
            'error'=>session()->getFlashdata('error'),
        ]);
    }

    public function revokeSession(int $userId, int $sessionId)
    {
        $db = db_connect();
        $teacher = (int) session('user_id');
        $changed = (new NotificationStore($db))->transaction(function () use ($db,$userId,$sessionId,$teacher): bool {
            $this->lockedAccount($db,$userId,$teacher);
            $db->table('user_sessions')->where(['id'=>$sessionId,'user_id'=>$userId,'revoked_at'=>null])
                ->where('expires_at >',gmdate('Y-m-d H:i:s'))->update(['revoked_at'=>gmdate('Y-m-d H:i:s')]);
            if ($db->affectedRows() !== 1) {
                return false;
            }
            $this->logAction($db,$userId,'revoke_session',null,null,null,['session_id'=>$sessionId]);
            return true;
        });
        if (! $changed) {
            return redirect()->to(site_url("teacher/accounts/{$userId}/sessions"))->with('error','Активный сеанс не найден.');
        }

        return redirect()->to(site_url("teacher/accounts/{$userId}/sessions"))->with('success','Сеанс завершён.');
    }

    private function changeStatus(int $id, string $action)
    {
        $db = db_connect();
        $reason = $this->request->getPost('reason');
        $reason = is_string($reason) ? trim($reason) : '';
        $back = redirect()->to(site_url('teacher/accounts'));
        if ((in_array($action, ['reject','block'], true) && $reason === '') || mb_strlen($reason) > 1000) {
            return $back->with('error','Укажите причину действия длиной до 1000 символов.');
        }

        $teacher = (int) session('user_id');
        try {
            $status = (new NotificationStore($db))->transaction(function () use ($db,$id,$action,$reason,$teacher): string {
                [$card,$target] = $this->lockedAccount($db,$id,$teacher);
                $previous = $target['status'];
                $allowed = match ($action) {
                    'approve','reject' => ['pending'],
                    'block' => ['active','pending'],
                    'unblock' => ['blocked'],
                };
                if ($card['status'] !== 'active' || ! in_array($previous, $allowed, true)) {
                    throw new \DomainException('Действие недоступно для текущего статуса.');
                }

                $next = match ($action) {
                    'approve' => 'active',
                    'reject' => 'rejected',
                    'block' => 'blocked',
                    'unblock' => $target['resume_status'] ?? $this->legacyResumeStatus($db, $id, $target),
                };
                if ($next === 'active' && $target['email_verified_at'] === null) {
                    throw new \DomainException('Сначала ученик должен подтвердить email.');
                }
                $now = gmdate('Y-m-d H:i:s');
                $db->table('users')->where('id',$id)->update([
                    'status'=>$next, 'blocked_at'=>$action === 'block' ? $now : null,
                    'resume_status'=>$action === 'block' ? $previous : null,
                ]);
                if (in_array($action,['block','reject'],true)) {
                    $db->table('user_sessions')->where(['user_id'=>$id,'revoked_at'=>null])->update(['revoked_at'=>$now]);
                }
                $this->logAction($db,$id,$action,$previous,$next,$reason ?: null);
                return $next;
            });
        } catch (\DomainException $error) {
            return $back->with('error', $error->getMessage());
        }

        $messages = [
            'approve'=>'Аккаунт ученика подтверждён.',
            'reject'=>'Заявка отклонена.',
            'block'=>'Аккаунт заблокирован, сеансы завершены.',
            'unblock'=>match ($status) {
                'active'=>'Аккаунт разблокирован.',
                'rejected'=>'Восстановлен статус отклонённой заявки.',
                default=>'Блокировка снята. Заявка ожидает одобрения.',
            },
        ];
        return redirect()->to(site_url('teacher/accounts'))->with('success',$messages[$action]);
    }

    private function lockedAccount($db, int $id, int $teacher): array
    {
        // Use the same card → account lock order as archiving and restoration.
        $card = $db->query('SELECT status FROM students WHERE user_id=? AND created_by=? FOR UPDATE',
            [$id,$teacher])->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
        $target = $db->query("SELECT status,email_verified_at,resume_status,blocked_at FROM users
            WHERE id=? AND role='student' FOR UPDATE", [$id])->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
        return [$card,$target];
    }

    private function legacyResumeStatus($db, int $id, array $account): string
    {
        if ($account['blocked_at'] === null) {
            return 'pending';
        }
        $event = $db->table('account_action_logs')->select('old_status,action')
            ->where('target_user_id', $id)->whereIn('action',['approve','reject','block','unblock'])
            ->orderBy('id','DESC')->get(1)->getRowArray();
        return ($event['action'] ?? null) === 'block' && $event['old_status'] === 'active' ? 'active' : 'pending';
    }

    private function ownedAccount(int $id): array
    {
        return db_connect()->table('users u')->select('u.*')->join('students s','s.user_id=u.id')
            ->where(['u.id'=>$id,'u.role'=>'student','s.created_by'=>(int) session('user_id')])
            ->get()->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
    }

    private function logAction($db, int $targetId, string $action, ?string $old, ?string $new, ?string $reason, ?array $metadata=null): void
    {
        $db->table('account_action_logs')->insert([
            'actor_user_id'=>(int)session('user_id'),
            'target_user_id'=>$targetId,
            'action'=>$action,
            'old_status'=>$old,
            'new_status'=>$new,
            'reason'=>$reason,
            'metadata'=>$metadata ? json_encode($metadata,JSON_UNESCAPED_UNICODE) : null,
        ]);
        if (! $db->transStatus()) {
            return;
        }
        $id = (int) $db->insertID();
        [$category, $title, $critical] = match ($action) {
            'approve' => ['registration', 'Аккаунт подтверждён', false],
            'reject' => ['registration', 'Заявка на аккаунт отклонена', false],
            'block' => ['security', 'Доступ к аккаунту заблокирован', true],
            'unblock' => ['security', $new === 'active' ? 'Доступ к аккаунту восстановлен' : 'Блокировка аккаунта снята', true],
            'revoke_session' => ['security', 'Сеанс CRM завершён', true],
        };
        (new NotificationStore($db))->publish([$targetId], "account-action:$id", $category, $title,
            'Подробности уточните у преподавателя CRM.', critical: $critical);

    }
}

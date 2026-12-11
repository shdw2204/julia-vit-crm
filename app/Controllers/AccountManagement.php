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
        $this->ownedAccount($userId);
        $db = db_connect();
        $row = $db->table('user_sessions')->where('id',$sessionId)
            ->where('user_id',$userId)->where('revoked_at',null)->get()->getRowArray();
        if (!$row) return redirect()->to(site_url("teacher/accounts/{$userId}/sessions"))->with('error','Активный сеанс не найден.');

        $db->transBegin();
        $db->table('user_sessions')->where('id',$sessionId)->update(['revoked_at'=>gmdate('Y-m-d H:i:s')]);
        $this->logAction($db,$userId,'revoke_session',null,null,null,['session_id'=>$sessionId]);
        $db->transCommit();

        return redirect()->to(site_url("teacher/accounts/{$userId}/sessions"))->with('success','Сеанс завершён.');
    }

    private function changeStatus(int $id, string $action)
    {
        $db = db_connect();
        $target = $this->ownedAccount($id);
        if (!$target) return redirect()->to(site_url('teacher/accounts'))->with('error','Аккаунт ученика не найден.');

        $rules = [
            'approve'=>[['pending'],'active'],
            'reject'=>[['pending'],'rejected'],
            'block'=>[['active','pending'],'blocked'],
            'unblock'=>[['blocked'],'active'],
        ];
        [$allowed,$newStatus] = $rules[$action];
        if (!in_array($target['status'],$allowed,true)) {
            return redirect()->to(site_url('teacher/accounts'))->with('error','Действие недоступно для текущего статуса.');
        }
        if (in_array($action,['approve','unblock'],true) && empty($target['email_verified_at'])) {
            return redirect()->to(site_url('teacher/accounts'))->with('error','Сначала ученик должен подтвердить email.');
        }

        $reason = trim((string)$this->request->getPost('reason'));
        if (in_array($action,['reject','block'],true) && $reason==='') {
            return redirect()->to(site_url('teacher/accounts'))->with('error','Укажите причину действия.');
        }

        $now = gmdate('Y-m-d H:i:s');
        $updates = ['status'=>$newStatus];
        if ($action==='block') $updates['blocked_at']=$now;
        if ($action==='unblock') $updates['blocked_at']=null;

        $db->transBegin();
        $db->table('users')->where('id',$id)->update($updates);
        if (in_array($action,['block','reject'],true)) {
            $db->table('user_sessions')->where('user_id',$id)->where('revoked_at',null)->update(['revoked_at'=>$now]);
        }
        $this->logAction($db,$id,$action,$target['status'],$newStatus,$reason ?: null);
        $db->transCommit();

        $messages = [
            'approve'=>'Аккаунт ученика подтверждён.',
            'reject'=>'Заявка отклонена.',
            'block'=>'Аккаунт заблокирован, сеансы завершены.',
            'unblock'=>'Аккаунт разблокирован.',
        ];
        return redirect()->to(site_url('teacher/accounts'))->with('success',$messages[$action]);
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
            'unblock' => ['security', 'Доступ к аккаунту восстановлен', true],
            'revoke_session' => ['security', 'Сеанс CRM завершён', true],
        };
        (new NotificationStore($db))->publish([$targetId], "account-action:$id", $category, $title,
            'Подробности уточните у преподавателя CRM.', critical: $critical);

    }
}

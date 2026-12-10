<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

class TeacherFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (! session('logged_in') || ! session('user_id')) {
            return redirect()->to(site_url('auth/login'));
        }

        if (session('user_role') !== 'teacher') {
            return redirect()->to(site_url('/'))->with('error', 'Недостаточно прав.');
        }

        $db = db_connect();
        $userId = (int) session('user_id');
        $user = $db->table('users')->where('id', $userId)
            ->where('role', 'teacher')->where('status', 'active')->get()->getRowArray();
        $sessionId = session_id();
        $storedSession = $db->table('user_sessions')->where('user_id', $userId)
            ->where('session_token_hash', hash('sha256', $sessionId))
            ->where('revoked_at', null)->where('expires_at >', gmdate('Y-m-d H:i:s'))
            ->get()->getRowArray();

        if (! $user || ! $storedSession) {
            session()->destroy();
            return redirect()->to(site_url('auth/login'))
                ->with('error', 'Сеанс завершён. Войдите повторно.');
        }

        $db->table('user_sessions')->where('id', $storedSession['id'])
            ->update(['last_seen_at' => gmdate('Y-m-d H:i:s')]);
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}

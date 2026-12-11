<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

class AuthFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (! session('logged_in') || ! session('user_id')) {
            return redirect()->to(site_url('auth/login'));
        }

        $sessionId = session_id();
        $db = db_connect();

        $user = $db->table('users')
            ->where('id', (int) session('user_id'))
            ->where('status', 'active')->where('role', session('user_role'))
            ->get()->getRowArray();

        $storedSession = $db->table('user_sessions')
            ->where('user_id', (int) session('user_id'))
            ->where('session_token_hash', hash('sha256', $sessionId))
            ->where('revoked_at', null)
            ->where('expires_at >', gmdate('Y-m-d H:i:s'))
            ->get()->getRowArray();

        if (! $user || ! $storedSession) {
            session()->destroy();
            return redirect()->to(site_url('auth/login'))
                ->with('error', 'Сеанс завершён. Войдите повторно.');
        }

        $db->table('user_sessions')
            ->where('id', $storedSession['id'])
            ->update(['last_seen_at' => gmdate('Y-m-d H:i:s')]);
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}

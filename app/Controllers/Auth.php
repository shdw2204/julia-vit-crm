<?php

namespace App\Controllers;

use App\Libraries\Notifications\NotificationStore;

class Auth extends BaseController
{
    public function register()
    {
        if ($this->request->getMethod() !== 'POST') {
            return view('auth/register');
        }

        $rules = [
            'full_name' => 'required|min_length[2]|max_length[255]',
            'email' => 'required|valid_email|max_length[254]',
            'password' => 'required|min_length[10]|max_length[255]',
            'confirm_password' => 'required|matches[password]',
        ];
        if (! $this->validate($rules)) {
            return view('auth/register', ['validation' => $this->validator]);
        }

        $email = mb_strtolower(trim((string) $this->request->getPost('email')));
        $db = db_connect();

        if ($db->table('users')->where('email', $email)->countAllResults() > 0) {
            return view('auth/register', ['error' => 'Не удалось создать аккаунт. Проверьте email или войдите.']);
        }

        $owner = (new \App\Libraries\System\Settings($db))->registrationOwner();
        $teacher = $owner === null ? null : ['id'=>$owner];
        if (! $teacher) {
            return view('auth/register', ['error' => 'Регистрация временно недоступна.']);
        }

        $db->transBegin();
        try {
            if ($db->query("SELECT id FROM users WHERE id=? AND role='teacher' AND status='active' FOR SHARE",
                [$owner])->getRowArray() === null) {
                throw new \DomainException('Registration unavailable.');
            }
            $db->table('users')->insert([
                'email' => $email,
                'password_hash' => password_hash((string) $this->request->getPost('password'), PASSWORD_DEFAULT),
                'role' => 'student',
                'status' => 'pending',
                'timezone' => 'UTC',
            ]);
            $userId = (int) $db->insertID();

            $db->table('students')->insert([
                'user_id' => $userId,
                'full_name' => trim((string) $this->request->getPost('full_name')),
                'status' => 'active',
                'created_by' => (int) $teacher['id'],
            ]);

            if ($db->tableExists('system_events')) {
                (new \App\Libraries\System\Events($db))->record($owner,$userId,'registration','registered',$userId);
            }
            $rawToken = bin2hex(random_bytes(32));
            $db->table('auth_tokens')->insert([
                'user_id' => $userId,
                'purpose' => 'email_verification',
                'token_hash' => hash('sha256', $rawToken),
                'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
            ]);

            if ($userId > 0 && $db->transStatus()) {
                (new NotificationStore($db))->publish([(int) $teacher['id']], "registration:$userId", 'registration',
                    'Новая заявка на регистрацию', 'Проверьте заявку в списке аккаунтов.', 'accounts');
            }
            if (! $db->transStatus()) {
                throw new \RuntimeException('Registration transaction failed.');
            }
            $db->transCommit();
            $this->sendTokenEmail($email, 'Подтверждение электронной почты', $rawToken, 'verify-email');
            return view('auth/message', [
                'title' => 'Проверьте электронную почту',
                'message' => 'На адрес отправлена ссылка подтверждения. После подтверждения заявка ожидает одобрения преподавателем.',
            ]);
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', 'Registration failed.');
            return view('auth/register', ['error' => 'Не удалось завершить регистрацию. Попробуйте позже.']);
        }
    }

    public function verifyEmail(string $token)
    {
        $db = db_connect();
        $row = $db->table('auth_tokens')->where('token_hash', hash('sha256', $token))
            ->where('purpose', 'email_verification')->where('consumed_at', null)
            ->where('expires_at >', gmdate('Y-m-d H:i:s'))->get()->getRowArray();

        $verified = $row !== null && (new NotificationStore($db))->transaction(static function () use ($db, $row): bool {
            $now = gmdate('Y-m-d H:i:s');
            $db->table('auth_tokens')->where(['id'=>$row['id'],'consumed_at'=>null])
                ->where('expires_at >', $now)->update(['consumed_at'=>$now]);
            if ($db->affectedRows() !== 1) {
                return false;
            }
            $db->table('users')->where('id', $row['user_id'])->update(['email_verified_at'=>$now]);
            return true;
        });
        if (! $verified) {
            return view('auth/message', ['title' => 'Ссылка недействительна', 'message' => 'Запросите новую ссылку подтверждения.']);
        }

        return view('auth/message', ['title' => 'Email подтверждён', 'message' => 'Аккаунт ожидает подтверждения преподавателем.']);
    }

    public function login()
    {
        if ($this->request->getMethod() !== 'POST') {
            return view('auth/login');
        }

        $email = mb_strtolower(trim((string) $this->request->getPost('email')));
        if (! $this->loginRateAllowed($email)) {
            return view('auth/login', ['error' => 'Слишком много попыток. Попробуйте позже.']);
        }

        $db = db_connect();
        $user = $db->table('users')->where('email', $email)->get()->getRowArray();
        $ok = $user && password_verify((string) $this->request->getPost('password'), $user['password_hash']);
        $db->table('login_attempts')->insert([
            'email_normalized' => $email,
            'ip_address' => $this->request->getIPAddress(),
            'was_successful' => $ok ? 1 : 0,
        ]);

        if (! $ok || $user['status'] !== 'active' || $user['email_verified_at'] === null) {
            return view('auth/login', ['error' => 'Не удалось войти. Проверьте данные и статус аккаунта.']);
        }

        if ($user['role'] === 'teacher') {
            $code = (string) random_int(100000, 999999);
            $db->table('auth_tokens')->where('user_id', $user['id'])
                ->where('purpose', 'teacher_email_otp')->where('consumed_at', null)
                ->update(['consumed_at' => gmdate('Y-m-d H:i:s')]);
            $db->table('auth_tokens')->insert([
                'user_id' => $user['id'],
                'purpose' => 'teacher_email_otp',
                'token_hash' => hash('sha256', $code),
                'expires_at' => gmdate('Y-m-d H:i:s', time() + 600),
            ]);
            $this->sendEmail($email, 'Код входа в CRM', "Ваш код входа: {$code}. Код действует 10 минут.");
            session()->set('pending_teacher_id', (int) $user['id']);
            return redirect()->to(site_url('auth/teacher-code'));
        }

        return $this->establishSession($user);
    }

    public function teacherCode()
    {
        $userId = (int) session('pending_teacher_id');
        if (! $userId) {
            return redirect()->to(site_url('auth/login'));
        }
        if ($this->request->getMethod() !== 'POST') {
            return view('auth/teacher_code');
        }

        $code = trim((string) $this->request->getPost('code'));
        $row = db_connect()->table('auth_tokens')->where('user_id', $userId)
            ->where('purpose', 'teacher_email_otp')->where('token_hash', hash('sha256', $code))
            ->where('consumed_at', null)->where('expires_at >', gmdate('Y-m-d H:i:s'))
            ->get()->getRowArray();

        if (! $row) {
            return view('auth/teacher_code', ['error' => 'Код неверен или срок действия истёк.']);
        }

        $db = db_connect();
        $db->table('auth_tokens')->where('id', $row['id'])->update(['consumed_at' => gmdate('Y-m-d H:i:s')]);
        $user = $db->table('users')->where('id', $userId)->get()->getRowArray();
        session()->remove('pending_teacher_id');

        if (! $user || $user['status'] !== 'active' || $user['email_verified_at'] === null) {
            return redirect()->to(site_url('auth/login'));
        }
        return $this->establishSession($user);
    }

    public function forgotPassword()
    {
        if ($this->request->getMethod() === 'POST') {
            $email = mb_strtolower(trim((string) $this->request->getPost('email')));
            $db = db_connect();
            $allowed = (new \App\Libraries\System\Security($db))->allow('request',$this->request->getIPAddress(),$email);
            $user = $allowed ? $db->table('users')->where('email', $email)->get()->getRowArray() : null;
            if ($user && $user['status'] === 'active' && $user['email_verified_at'] !== null) {
                $token = bin2hex(random_bytes(32));
                db_connect()->table('auth_tokens')->insert([
                    'user_id' => $user['id'],
                    'purpose' => 'password_reset',
                    'token_hash' => hash('sha256', $token),
                    'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600),
                ]);
                $this->sendTokenEmail($email, 'Восстановление пароля', $token, 'reset-password');
            }
            return view('auth/message', [
                'title' => 'Проверьте почту',
                'message' => 'Если активный аккаунт существует, инструкция отправлена на его email.',
            ]);
        }
        return view('auth/forgot_password');
    }

    public function resetPassword(string $token)
    {
        $db = db_connect();
        $allowed = (new \App\Libraries\System\Security($db))->allow('redeem',$this->request->getIPAddress());
        $row = $allowed && preg_match('/^[a-f0-9]{64}$/D',$token) ? $db->table('auth_tokens')->where('token_hash', hash('sha256', $token))
            ->where('purpose', 'password_reset')->where('consumed_at', null)
            ->where('expires_at >', gmdate('Y-m-d H:i:s'))->get()->getRowArray() : null;

        if (! $row) {
            return view('auth/message', ['title' => 'Ссылка недействительна', 'message' => 'Запросите новую ссылку восстановления.']);
        }

        if ($this->request->getMethod() !== 'POST') {
            return view('auth/reset_password', ['token' => $token]);
        }
        if (! $this->validate([
            'password' => 'required|min_length[10]|max_length[255]',
            'confirm_password' => 'required|matches[password]',
        ])) {
            return view('auth/reset_password', ['token' => $token, 'validation' => $this->validator]);
        }

        $now = gmdate('Y-m-d H:i:s');
        $store = new NotificationStore($db);
        $changed = $store->transaction(function () use ($db, $row, $now, $store): bool {
            // Serialize reset attempts for the same account, including requests using different tokens.
            $user = $db->query("SELECT id FROM users WHERE id=? AND status='active' FOR UPDATE",
                [$row['user_id']])->getRowArray();
            if ($user === null) {
                return false;
            }
            $db->table('auth_tokens')->where(['id'=>$row['id'],'consumed_at'=>null])
                ->where('expires_at >',$now)->update(['consumed_at'=>$now]);
            if ($db->affectedRows() !== 1) {
                return false;
            }
            $db->table('users')->where('id',$row['user_id'])->update([
                'password_hash'=>password_hash((string) $this->request->getPost('password'), PASSWORD_DEFAULT),
            ]);
            $db->table('auth_tokens')->where(['user_id'=>$row['user_id'],'purpose'=>'password_reset','consumed_at'=>null])
                ->update(['consumed_at'=>$now]);
            $db->table('user_sessions')->where(['user_id'=>$row['user_id'],'revoked_at'=>null])->update(['revoked_at'=>$now]);
            if ($db->tableExists('system_events')) {
                (new \App\Libraries\System\Events($db))->record((int) $row['user_id'],(int) $row['user_id'],'security','password_recovered');
            }
            $store->publish([(int) $row['user_id']], 'password-reset:' . $row['id'], 'security',
                'Пароль аккаунта изменён', 'Если это сделали не вы, обратитесь к администратору CRM.', 'sessions', critical: true);
            return true;
        });
        if (!$changed) {
            return view('auth/message', ['title'=>'Ссылка недействительна','message'=>'Запросите новую ссылку восстановления.']);
        }

        return view('auth/message', ['title' => 'Пароль изменён', 'message' => 'Теперь можно войти с новым паролем.']);
    }

    public function logout()
    {
        $sid = session_id();
        if ($sid !== '') {
            db_connect()->table('user_sessions')->where('session_token_hash', hash('sha256', $sid))
                ->update(['revoked_at' => gmdate('Y-m-d H:i:s')]);
        }
        session()->destroy();
        return redirect()->to(site_url('auth/login'));
    }

    private function establishSession(array $user)
    {
        session()->regenerate(true);
        session()->set([
            'user_id' => (int) $user['id'],
            'user_role' => $user['role'],
            'user_email' => $user['email'],
            'logged_in' => true,
        ]);
        $sid = session_id();
        $db = db_connect();
        (new NotificationStore($db))->transaction(function () use ($db,$user,$sid): void {
            $db->table('user_sessions')->insert([
                'user_id' => $user['id'],
                'session_token_hash' => hash('sha256', $sid),
                'ip_address' => $this->request->getIPAddress(),
                'user_agent' => substr((string) $this->request->getUserAgent(), 0, 500),
                'expires_at' => gmdate('Y-m-d H:i:s', time() + 604800),
            ]);
            $db->table('users')->where('id', $user['id'])->update(['last_login_at' => gmdate('Y-m-d H:i:s')]);
            if ($db->tableExists('system_events')) {
                (new \App\Libraries\System\Events($db))->record((int) $user['id'],(int) $user['id'],'security','signed_in');
            }
        });
        return redirect()->to(site_url('/'));
    }

    private function loginRateAllowed(string $email): bool
    {
        $since = gmdate('Y-m-d H:i:s', time() - 900);
        $count = db_connect()->table('login_attempts')
            ->groupStart()->where('email_normalized', $email)
            ->orWhere('ip_address', $this->request->getIPAddress())->groupEnd()
            ->where('was_successful', 0)->where('created_at >=', $since)->countAllResults();
        return $count < 10;
    }

    private function sendTokenEmail(string $email, string $subject, string $token, string $path): void
    {
        $this->sendEmail($email, $subject, 'Откройте ссылку для продолжения: ' . site_url('auth/' . $path . '/' . $token));
    }

    private function sendEmail(string $email, string $subject, string $message): void
    {
        if ((new \App\Libraries\System\Mail())->send($email,$subject,$message,true) !== 'sent') {
            log_message('error', 'Authentication email delivery failed.');
        }
    }
}

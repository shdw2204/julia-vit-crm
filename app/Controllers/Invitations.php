<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Accounts\StudentInvitations;
use App\Libraries\System\Settings;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;
use Throwable;

final class Invitations extends BaseController
{
    public function change(int $student, string $action)
    {
        $invites = new StudentInvitations(db_connect());
        $teacher = (int) session('user_id');
        $back = redirect()->to(site_url("teacher/students/$student"), 303);
        try {
            if ($action === 'revoke') {
                $invites->revoke($teacher, $student);
                return $back->with('success', 'Приглашение отозвано.');
            }
            $email = $this->request->getPost('email');
            $sent = $invites->send($teacher, $student, is_string($email) ? mb_strtolower(trim($email)) : '',
                $action === 'resend');
            return $sent ? $back->with('success', 'Приглашение отправлено.')
                : $back->with('error', 'Доставка письма не подтверждена. Проверьте почту и повторите отправку.');
        } catch (DomainException $error) {
            return $back->with('error', $error->getMessage());
        } catch (PageNotFoundException $error) {
            throw $error;
        } catch (Throwable) {
            log_message('error', 'Student invitation operation failed.');
            return $back->with('error', 'Операцию не удалось завершить. Обновите карточку и проверьте состояние приглашения.');
        }
    }

    public function accept(string $token)
    {
        $this->response->setHeader('Referrer-Policy', 'no-referrer')->setHeader('Cache-Control', 'no-store');
        $db = db_connect();
        $invites = new StudentInvitations($db);
        if (! (new Settings($db))->global()['registration_enabled']) {
            return $this->response->setStatusCode(403)->setBody(view('auth/message', [
                'title' => 'Регистрация временно недоступна', 'message' => 'Обратитесь к преподавателю.',
            ]));
        }
        if (! $invites->available($token)) {
            return $this->response->setStatusCode(410)->setBody(view('auth/message', [
                'title' => 'Ссылка недоступна',
                'message' => 'Приглашение просрочено, отозвано или уже использовано. Обратитесь к преподавателю.',
            ]));
        }
        if ($this->request->getMethod() !== 'POST') {
            return view('auth/invitation', ['token' => $token]);
        }
        if (! $this->validate(['password' => 'required|min_length[10]|max_length[72]',
            'confirm_password' => 'required|matches[password]'])) {
            return view('auth/invitation', ['token' => $token, 'error' => 'Проверьте длину пароля и его подтверждение.']);
        }
        $password = $this->request->getPost('password');
        if (! is_string($password) || strlen($password) > 72 || str_contains($password, "\0")) {
            return view('auth/invitation', ['token' => $token, 'error' => 'Используйте пароль длиной до 72 байт.']);
        }
        try {
            $invites->accept($token, password_hash($password, PASSWORD_DEFAULT));
        } catch (DomainException $error) {
            return $this->response->setStatusCode(409)->setBody(view('auth/message', [
                'title' => 'Регистрация не завершена', 'message' => $error->getMessage(),
            ]));
        } catch (Throwable) {
            log_message('error', 'Student invitation registration failed.');
            return $this->response->setStatusCode(409)->setBody(view('auth/message', [
                'title' => 'Регистрация не завершена', 'message' => 'Обратитесь к преподавателю или попробуйте ещё раз.',
            ]));
        }
        return redirect()->to(site_url('auth/invitation-accepted'), 303)
            ->setHeader('Referrer-Policy', 'no-referrer')->setHeader('Cache-Control', 'no-store');
    }

    public function accepted(): string
    {
        return view('auth/message', ['title' => 'Приглашение принято',
            'message' => 'Email подтверждён. Войти можно после одобрения аккаунта преподавателем.']);
    }
}

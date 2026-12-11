<?php

declare(strict_types=1);

namespace App\Libraries\Accounts;

use App\Libraries\Notifications\NotificationStore;
use App\Libraries\System\Events;
use App\Libraries\System\Mail;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;

final class StudentInvitations
{
    private const UNAVAILABLE = 'Ссылка недействительна, отозвана, уже использована или просрочена. Обратитесь к преподавателю.';

    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function status(int $student): ?array
    {
        return $this->db->table('student_invitations')->select('email,expires_at,status,delivery')
            ->where('student_id', $student)->get()->getRowArray();
    }

    public function send(int $teacher, int $student, string $email, bool $resend): bool
    {
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $store = new NotificationStore($this->db);
        $email = $store->transaction(function () use ($teacher, $student, $email, $resend, $hash): string {
            $this->requireRegistration();
            $this->card($student, $teacher);
            $previous = $this->db->table('student_invitations')->where('student_id', $student)->get()->getRowArray();
            if ($resend) {
                if ($previous === null || $previous['status'] === 'used') {
                    throw new DomainException('Приглашение для повторной отправки отсутствует.');
                }
                $email = $previous['email'];
            }
            if ($previous !== null && $previous['status'] === 'pending'
                && $previous['issued_at'] > gmdate('Y-m-d H:i:s', time() - 60)) {
                throw new DomainException('Повторная отправка доступна через минуту.');
            }
            if (strlen($email) > 254 || ! filter_var($email, FILTER_VALIDATE_EMAIL)
                || $this->db->table('users')->where('email', $email)->countAllResults() > 0) {
                throw new DomainException('Укажите корректный email, который ещё не используется в CRM.');
            }
            if ($previous === null) {
                $this->db->query(<<<'SQL'
INSERT INTO student_invitations (student_id,email,token_hash,issued_at,expires_at,status,delivery)
VALUES (?,?,UNHEX(?),UTC_TIMESTAMP(),UTC_TIMESTAMP()+INTERVAL 1 DAY,'pending','pending')
SQL, [$student, $email, $hash]);
            } else {
                $this->db->query(<<<'SQL'
UPDATE student_invitations SET email=?,token_hash=UNHEX(?),issued_at=UTC_TIMESTAMP(),
    expires_at=UTC_TIMESTAMP()+INTERVAL 1 DAY,status='pending',delivery='pending',closed_at=NULL WHERE student_id=?
SQL, [$email, $hash, $student]);
            }
            (new Events($this->db))->record($teacher, $teacher, 'registration',
                $resend ? 'invitation_resent' : 'invitation_issued', $student);
            return $email;
        });

        $sent = (new Mail())->send($email, 'Приглашение в Julia Vit CRM',
            'Откройте ссылку и задайте пароль в течение 24 часов: ' . site_url('auth/invitation/' . $token), true) === 'sent';
        $store->transaction(function () use ($teacher, $student, $hash, $sent): void {
            $this->db->query('UPDATE student_invitations SET delivery=? WHERE student_id=? AND token_hash=UNHEX(?)',
                [$sent ? 'sent' : 'failed', $student, $hash]);
            if ($this->db->affectedRows() === 1) {
                (new Events($this->db))->record($teacher, $teacher, 'registration',
                    $sent ? 'invitation_sent' : 'invitation_delivery_failed', $student);
            }
        });
        return $sent;
    }

    public function revoke(int $teacher, int $student): void
    {
        (new NotificationStore($this->db))->transaction(function () use ($teacher, $student): void {
            $this->card($student, $teacher, false);
            $this->db->query("UPDATE student_invitations SET status='revoked',closed_at=UTC_TIMESTAMP()
                WHERE student_id=? AND status='pending'", [$student]);
            if ($this->db->affectedRows() !== 1) {
                throw new DomainException('Действующее приглашение отсутствует.');
            }
            (new Events($this->db))->record($teacher, $teacher, 'registration', 'invitation_revoked', $student);
        });
    }

    public function available(string $token): bool
    {
        return $this->lookup($token) !== null;
    }

    public function accept(string $token, string $passwordHash): void
    {
        $invite = $this->lookup($token) ?? throw new DomainException(self::UNAVAILABLE);
        $store = new NotificationStore($this->db);
        $store->transaction(function () use ($invite, $token, $passwordHash, $store): void {
            $this->requireRegistration();
            $teacher = (int) $invite['created_by'];
            $student = (int) $invite['student_id'];
            $this->card($student, $teacher);
            // Lock in the same order as issuance/revocation and recheck after waiting.
            $current = $this->db->query("SELECT email FROM student_invitations
                WHERE student_id=? AND token_hash=UNHEX(?) AND status='pending' AND expires_at>UTC_TIMESTAMP() FOR UPDATE",
                [$student, hash('sha256', $token)])->getRowArray();
            if ($current === null) {
                throw new DomainException(self::UNAVAILABLE);
            }
            if ($this->db->table('users')->where('email', $current['email'])->countAllResults() > 0) {
                throw new DomainException('Этот email уже используется. Обратитесь к преподавателю.');
            }
            if (! $this->db->table('users')->insert(['email' => $current['email'], 'password_hash' => $passwordHash,
                'role' => 'student', 'status' => 'pending', 'timezone' => 'UTC',
                'email_verified_at' => gmdate('Y-m-d H:i:s')])) {
                throw new DomainException('Создать аккаунт не удалось. Обратитесь к преподавателю.');
            }
            $user = (int) $this->db->insertID();
            $this->db->table('students')->where('id', $student)->update(['user_id' => $user]);
            $this->db->query("UPDATE student_invitations SET status='used',closed_at=UTC_TIMESTAMP() WHERE student_id=?", [$student]);
            (new Events($this->db))->record($teacher, $user, 'registration', 'invitation_accepted', $student);
            $store->publish([$teacher], "registration:$user", 'registration',
                'Ученик принял приглашение', 'Проверьте заявку в списке аккаунтов.', 'accounts');
        });
    }

    private function lookup(string $token): ?array
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return null;
        }
        return $this->db->query(<<<'SQL'
SELECT i.student_id,s.created_by FROM student_invitations i
JOIN students s ON s.id=i.student_id JOIN users t ON t.id=s.created_by
WHERE i.token_hash=UNHEX(?) AND i.status='pending' AND i.expires_at>UTC_TIMESTAMP()
AND s.user_id IS NULL AND s.status='active' AND t.role='teacher' AND t.status='active'
SQL, [hash('sha256', $token)])->getRowArray();
    }

    private function card(int $student, int $teacher, bool $unlinked = true): void
    {
        $card = $this->db->query('SELECT status,user_id FROM students WHERE id=? AND created_by=? FOR UPDATE',
            [$student, $teacher])->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
        if ($unlinked && ($card['status'] !== 'active' || $card['user_id'] !== null)) {
            throw new DomainException('Приглашение доступно для активной карточки без аккаунта.');
        }
        if ($this->db->query("SELECT id FROM users WHERE id=? AND role='teacher' AND status='active' FOR SHARE",
            [$teacher])->getRowArray() === null) {
            throw new DomainException('Регистрация временно недоступна.');
        }
    }

    private function requireRegistration(): void
    {
        // Serialize against changes to the installation-wide registration switch.
        $settings = $this->db->query('SELECT values_json FROM system_preferences WHERE scope_id=0 FOR SHARE')->getRowArray();
        if (! (json_decode($settings['values_json'] ?? '{}', true, flags: JSON_THROW_ON_ERROR)['registration_enabled'] ?? true)) {
            throw new DomainException('Регистрация временно недоступна.');
        }
    }
}

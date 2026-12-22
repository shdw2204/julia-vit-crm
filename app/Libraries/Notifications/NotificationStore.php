<?php

declare(strict_types=1);

namespace App\Libraries\Notifications;

use CodeIgniter\Database\BaseConnection;
use App\Libraries\Ownership;
use App\Libraries\Finance\FinanceOwnership;
use DomainException;
use RuntimeException;

final class NotificationStore
{
    public const CATEGORIES = [
        'lesson' => 'Занятия', 'payment' => 'Оплаты', 'package' => 'Пакеты занятий',
        'homework' => 'Домашние задания', 'results' => 'Успеваемость', 'feedback' => 'Обратная связь',
        'registration' => 'Регистрация', 'security' => 'Безопасность',
    ];
    public const CHANNELS = ['internal' => 'В CRM', 'email' => 'Email', 'external' => 'Внешний канал'];

    public function __construct(public readonly BaseConnection $db)
    {
    }

    public function transaction(callable $work): mixed
    {
        if (! $this->db->transBegin()) {
            throw new RuntimeException('Cannot begin notification transaction.');
        }
        try {
            $result = $work();
            if (! $this->db->transStatus() || ! $this->db->transCommit()) {
                throw new RuntimeException('Cannot commit notification transaction.');
            }
            return $result;
        } catch (\Throwable $error) {
            $this->db->transRollback();
            $this->db->resetTransStatus();
            throw $error;
        }
    }

    /** Publish within the caller's business transaction. Keys identify a stable source event. */
    public function publish(
        array $recipients,
        string $key,
        string $category,
        string $title,
        string $message,
        ?string $object = null,
        ?int $objectId = null,
        bool $critical = false,
        ?string $reminderStart = null,
        ?string $reminderExpires = null,
    ): void {
        if (! isset(self::CATEGORIES[$category]) || ($critical && $category !== 'security')
            || mb_strlen($title) > 180 || mb_strlen($message) > 1000
            || ($object !== null && ! in_array($object, ['lesson', 'personal', 'finance', 'package', 'payment', 'accounts', 'sessions', 'homework_task', 'homework_work', 'progress_result', 'feedback_thread', 'learning_assignment'], true))) {
            throw new DomainException('Invalid notification.');
        }

        if ($object === 'personal') {
            $owner=$this->db->query("SELECT e.teacher_id FROM calendar_entries e JOIN users u ON u.id=e.teacher_id
                WHERE e.id=? AND e.type='personal' AND e.status='scheduled' AND u.role='teacher'",[$objectId])->getRowArray();
            if (!$owner || $category!=='lesson' || $recipients!==[(int)$owner['teacher_id']]) return;
        } elseif ($category === 'lesson' || $object === 'lesson') {
            $scope = self::lessonScope('l');
            if ($object !== 'lesson' || $objectId === null
                || $this->db->query("SELECT 1 FROM calendar_entries l WHERE l.id=? AND ($scope)", [$objectId])->getRowArray() === null) {
                return;
            }
        }

        // Stable write order limits deadlocks when the same event targets several users.
        $recipients = array_unique(array_map('intval', $recipients));
        sort($recipients, SORT_NUMERIC);
        $now = time();
        foreach ($recipients as $user) {
            if ($user <= 0) {
                continue;
            }
            $prefs = $this->preferences($user);
            $event = hash('sha256', $key);
            $this->write(
                'INSERT INTO notification_inbox
                 (user_id,event_key,category,title,message,object_type,object_id,critical,in_app,created_at,reminder_start,reminder_expires)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id',
                [$user, $event, $category, $title, $message, $object, $objectId, (int) $critical,
                    (int) ($critical || $prefs['channels'][$category]['internal']), self::utc($now), $reminderStart, $reminderExpires],
            );
            if ($this->db->affectedRows() !== 1) {
                continue;
            }
            $id = (int) $this->db->insertID();
            if ($critical || $prefs['channels'][$category]['internal']) {
                $this->write(
                    "INSERT INTO notification_deliveries (notification_id,channel,status,available_at) VALUES (?,'internal','sent',?)",
                    [$id, self::utc($now)],
                );
                $this->write(
                    "INSERT INTO notification_delivery_log (delivery_id,occurred_at,outcome,attempt) VALUES (?,?,'sent',0)",
                    [(int) $this->db->insertID(), self::utc($now)],
                );
            }
            foreach (['email', 'external'] as $channel) {
                $enabled = $critical ? $channel === 'email' : $prefs['channels'][$category][$channel];
                if ($enabled) {
                    $this->write(
                        'INSERT INTO notification_deliveries (notification_id,channel,available_at) VALUES (?,?,?)',
                        [$id, $channel, self::utc($now + ($critical || $reminderStart !== null ? 0 : 300))],
                    );
                }
            }
        }
    }

    public static function utc(int $time): string
    {
        return gmdate('Y-m-d H:i:s', $time);
    }

    public function preferences(int $user): array
    {
        $row = $this->db->table('notification_preferences')->where('user_id', $user)->get()->getRowArray();
        $saved = json_decode($row['channels'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $channels = [];
        foreach (self::CATEGORIES as $category => $_) {
            foreach (self::CHANNELS as $channel => $_label) {
                $channels[$category][$channel] = $saved[$category][$channel] ?? ($channel === 'internal');
            }
        }
        return ['channels' => $channels, 'quiet_start' => $row['quiet_start'] ?? null, 'quiet_end' => $row['quiet_end'] ?? null];
    }

    public function savePreferences(int $user, array $input, string $start, string $end): void
    {
        if (($start === '') !== ($end === '') || ($start !== '' &&
            (! preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $start)
             || ! preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $end) || $start === $end))) {
            throw new DomainException('Укажите разные время начала и окончания тихих часов или оставьте оба поля пустыми.');
        }
        $settings = [];
        foreach (self::CATEGORIES as $category => $_) {
            foreach (self::CHANNELS as $channel => $_label) {
                $settings[$category][$channel] = ($input[$category][$channel] ?? null) === '1';
            }
        }
        $this->write(
            'INSERT INTO notification_preferences (user_id,channels,quiet_start,quiet_end) VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE channels=?,quiet_start=?,quiet_end=?',
            [$user, json_encode($settings, JSON_THROW_ON_ERROR), $start ?: null, $end ?: null,
                json_encode($settings, JSON_THROW_ON_ERROR), $start ?: null, $end ?: null],
        );
    }

    private static function lessonScope(string $alias): string
    {
        return "$alias.type='lesson' AND " . Ownership::lesson($alias,"$alias.teacher_id");
    }

    /** A reschedule can legitimately notify the roster at the former start time. */
    private static function lessonStudentScope(string $lesson, string $notice, int $user): string
    {
        return "EXISTS (SELECT 1 FROM students lesson_student WHERE lesson_student.user_id=$user AND (
            EXISTS (SELECT 1 FROM calendar_participants frozen
                WHERE frozen.entry_id=$lesson.id AND frozen.student_id=lesson_student.id)
            OR ($lesson.status NOT IN ('confirmed','cancelled') AND EXISTS (
                SELECT 1 FROM preparations direct
                WHERE direct.id=$lesson.preparation_id AND direct.student_id=lesson_student.id))
            OR EXISTS (SELECT 1 FROM group_memberships roster
                WHERE roster.group_id=$lesson.group_id AND roster.student_id=lesson_student.id AND (
                    ($lesson.status NOT IN ('confirmed','cancelled') AND roster.joined_at<=$lesson.starts_at
                        AND (roster.left_at IS NULL OR roster.left_at>$lesson.starts_at))
                    OR EXISTS (SELECT 1 FROM calendar_history moved
                        WHERE moved.entity_type='entry' AND moved.entity_id=$lesson.id AND moved.action='rescheduled'
                            AND $notice.event_key=SHA2(CONCAT('calendar:',moved.id),256)
                            AND roster.joined_at<=CAST(moved.before_state->>'$.starts_at' AS DATETIME)
                            AND (roster.left_at IS NULL OR roster.left_at>CAST(moved.before_state->>'$.starts_at' AS DATETIME)))
                ))
        ))";
    }

    public static function visibleSql(int $user, string $table): string
    {
        $lesson = self::lessonScope('visible_lesson');
        $lessonStudent = self::lessonStudentScope('visible_lesson',$table,$user);
        $homework = Ownership::homework('visible_homework', $user);
        $payment = FinanceOwnership::payment('visible_payment', $user);
        $package = FinanceOwnership::package('visible_package', $user);
        $teacher = "EXISTS (SELECT 1 FROM users visible_user WHERE visible_user.id=$user AND visible_user.role='teacher')";
        $studentPackage = FinanceOwnership::package('sp', 'card.created_by');
        $studentPayment = FinanceOwnership::payment('pay', 'card.created_by');
        $studentLedger = FinanceOwnership::ledger('fin', 'card.created_by');
        $ledgerOwner = "(EXISTS (SELECT 1 FROM preparations own_p WHERE own_p.id=fin.preparation_id AND own_p.student_id=card.id)
            OR (fin.preparation_id IS NULL AND EXISTS (SELECT 1 FROM finance_payments own_pay
                WHERE own_pay.id=fin.payment_id AND own_pay.student_id=card.id)))";
        return "(CASE WHEN $table.object_type='personal' THEN ($teacher) AND EXISTS
            (SELECT 1 FROM calendar_entries own_personal WHERE own_personal.id=$table.object_id
             AND own_personal.type='personal' AND own_personal.teacher_id=$user)
            WHEN $table.category='lesson' OR $table.object_type='lesson' THEN
            $table.object_type='lesson' AND EXISTS (SELECT 1 FROM calendar_entries visible_lesson
                WHERE visible_lesson.id=$table.object_id AND ($lesson)
                AND (CASE WHEN $teacher THEN visible_lesson.teacher_id=$user ELSE ($lessonStudent) END))
            WHEN NOT ($teacher) THEN CASE
                WHEN $table.object_type='package' THEN EXISTS (SELECT 1 FROM students card
                    JOIN preparations pp ON pp.student_id=card.id JOIN finance_packages sp ON sp.preparation_id=pp.id
                    WHERE card.user_id=$user AND sp.id=$table.object_id AND ($studentPackage))
                WHEN $table.object_type='payment' THEN EXISTS (SELECT 1 FROM students card
                    JOIN finance_payments pay ON pay.student_id=card.id
                    WHERE card.user_id=$user AND pay.id=$table.object_id AND ($studentPayment))
                WHEN $table.object_type='finance' THEN EXISTS (SELECT 1 FROM students card
                    JOIN finance_ledger fin ON fin.id=$table.object_id
                    WHERE card.user_id=$user AND ($ledgerOwner) AND ($studentLedger))
                ELSE TRUE END
            ELSE CASE $table.object_type
                WHEN 'payment' THEN EXISTS (SELECT 1 FROM finance_payments visible_payment WHERE visible_payment.id=$table.object_id AND ($payment))
                WHEN 'package' THEN EXISTS (SELECT 1 FROM finance_packages visible_package WHERE visible_package.id=$table.object_id AND ($package))
                WHEN 'homework_task' THEN EXISTS (SELECT 1 FROM homework_assignments visible_homework
                    WHERE visible_homework.id=$table.object_id AND ($homework))
                WHEN 'finance' THEN FALSE ELSE TRUE END END)";
    }

    public function canDeliver(int $id, int $user): bool
    {
        $scope = self::visibleSql($user,'n');
        return $this->db->query("SELECT 1 FROM notification_inbox n WHERE n.id=? AND n.user_id=? AND ($scope)",
            [$id,$user])->getRowArray() !== null;
    }

    public function countUnread(int $user): int
    {
        return $this->db->table('notification_inbox')->where(self::visibleSql($user,'notification_inbox'),null,false)->where(['user_id' => $user, 'in_app' => 1,
            'hidden_at' => null, 'read_at' => null])->countAllResults();
    }

    public function history(int $user, string $category, string $filter, int $before): array
    {
        $query = $this->db->table('notification_inbox')->where(['user_id' => $user, 'in_app' => 1])->where(self::visibleSql($user,'notification_inbox'),null,false);
        if (isset(self::CATEGORIES[$category])) {
            $query->where('category', $category);
        }
        if ($filter === 'hidden') {
            $query->where('hidden_at IS NOT NULL', null, false);
        } else {
            $query->where('hidden_at', null);
            if ($filter === 'unread') {
                $query->where('read_at', null);
            }
        }
        if ($before > 0) {
            $query->where('id <', $before);
        }
        return $query->orderBy('id', 'DESC')->limit(31)->get()->getResultArray();
    }

    public static function link(array $row, bool $teacher): ?string
    {
        return match ($row['object_type']) {
            'personal' => $teacher ? 'teacher/calendar/'.(int)$row['object_id'] : null,
            'lesson' => ($teacher ? 'teacher/calendar/' : 'student/calendar/') . (int) $row['object_id'],
            'finance' => $teacher ? 'teacher/finance' : 'student/finance',
            'package' => ($teacher ? 'teacher/finance/packages' : 'student/finance') . '#finance-package-' . (int) $row['object_id'],
            'payment' => $teacher ? 'teacher/finance/payment/' . (int) $row['object_id'] : 'student/finance',
            'accounts' => $teacher ? 'teacher/accounts' : null,
            'sessions' => 'profile/timezone',
            'learning_assignment' => $teacher ? null : 'student/learning/plan/' . (int) $row['object_id'],
            'feedback_thread' => ($teacher ? 'teacher' : 'student') . '/feedback/' . (int) $row['object_id'],
            'progress_result' => $teacher ? null : 'student/progress/result/' . (int) $row['object_id'],
            'homework_task' => $teacher ? 'teacher/homework/' . (int) $row['object_id'] : null,
            'homework_work' => $teacher ? null : 'student/homework/' . (int) $row['object_id'],
            default => null,
        };
    }

    public function deliveryStates(int $user, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->table('notification_deliveries d')->select('d.notification_id,d.channel,d.status')
            ->join('notification_inbox n', 'n.id=d.notification_id')
            ->where('n.user_id', $user)->where('n.in_app',1)->where(self::visibleSql($user,'n'),null,false)
            ->whereIn('d.notification_id', $ids)->get()->getResultArray();
        $states = [];
        foreach ($rows as $row) {
            $states[$row['notification_id']][$row['channel']] = $row['status'];
        }
        return $states;
    }

    public function change(int $user, ?int $id, string $action): void
    {
        [$where, $values] = match ($action) {
            'read' => ['read_at IS NULL AND hidden_at IS NULL', 'read_at=?'],
            'hide' => ['hidden_at IS NULL', 'hidden_at=?'],
            'restore' => ['hidden_at IS NOT NULL', 'hidden_at=NULL'],
            default => throw new DomainException('Invalid notification operation.'),
        };
        $args = $action === 'restore' ? [] : [self::utc(time())];
        $scope = self::visibleSql($user,'notification_inbox');
        $sql = "UPDATE notification_inbox SET $values WHERE user_id=? AND in_app=1 AND $where AND $scope";
        $args[] = $user;
        if ($id !== null) {
            $sql .= ' AND id=?';
            $args[] = $id;
        }
        $this->write($sql, $args);
    }

    public function write(string $sql, array $args = []): void
    {
        if ($this->db->query($sql, $args) === false) {
            throw new RuntimeException('Notification database write failed.');
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Libraries\Notifications;

use App\Libraries\Calendar\CalendarService;
use App\Libraries\Ownership;
use App\Libraries\Finance\FinanceOwnership;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

final class NotificationEvents
{
    private const LESSON_ACTIONS = [
        'created' => 'Запланировано занятие',
        'rescheduled' => 'Занятие перенесено',
        'cancelled' => 'Занятие отменено',
        'confirmed' => 'Занятие проведено',
        'series_superseded' => 'Занятие заменено при изменении серии',
        'vacation_conflict' => 'Расписание занятия требует уточнения',
    ];
    private const PAYMENTS = [
        'received' => 'Оплата подтверждена', 'allocated' => 'Оплата распределена',
        'receipt_correction' => 'Оплата скорректирована', 'allocation_reversed' => 'Распределение оплаты отменено',
    ];
    private const PACKAGES = [
        'package_created' => 'Пакет занятий оформлен', 'package_voided' => 'Пакет занятий отменён',
        'freeze' => 'Пакет занятий заморожен', 'thaw' => 'Пакет занятий разморожен',
        'extension' => 'Срок действия пакета изменён', 'expiry' => 'Срок действия пакета истёк',
        'debit' => 'Занятие списано из пакета', 'return' => 'Занятие возвращено в пакет',
    ];

    public function __construct(private readonly NotificationStore $store)
    {
    }

    public function lessonOwner(array $entry): array
    {
        $teacher = (int) ($entry['teacher_id'] ?? 0);
        if ($teacher < 1) {
            return [];
        }
        try {
            (new Ownership($this->store->db))->requireLesson((int) $entry['id'], $teacher);
            return [$teacher];
        } catch (DomainException) {
            return [];
        }
    }

    private function studentUsers(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }
        return array_column($this->store->db->table('students s')->select('u.id')
            ->join('users u', 'u.id=s.user_id')->where('u.role', 'student')
            ->whereIn('s.id', array_unique($studentIds))->get()->getResultArray(), 'id');
    }

    public function lessonUsers(CalendarService $calendar, array $entry): array
    {
        return $this->lessonOwner($entry) === [] ? [] : $this->studentRecipients($calendar,$entry);
    }

    /** Frozen membership grants access to the student's history, independent of delivery eligibility. */
    public function studentHistoryUsers(CalendarService $calendar, array $entry): array
    {
        if (in_array($entry['status'], ['confirmed', 'cancelled'], true)) {
            return $this->studentRecipients($calendar,$entry);
        }
        return $this->lessonUsers($calendar,$entry);
    }

    private function studentRecipients(CalendarService $calendar, array $entry): array
    {
        $roster = in_array($entry['status'], ['confirmed', 'cancelled'], true)
            ? $this->store->db->table('calendar_participants')->select('student_id')
                ->where('entry_id', $entry['id'])->get()->getResultArray()
            : $calendar->roster($entry, $entry['starts_at']);
        return $this->studentUsers(array_column($roster, 'student_id'));
    }

    public function calendar(CalendarService $calendar, int $history, string $action, array $entry, ?array $before): void
    {
        if (! isset(self::LESSON_ACTIONS[$action]) || ($entry['type'] ?? null) !== 'lesson'
            || ($action === 'created' && $entry['status'] !== 'scheduled')) {
            return;
        }
        $owners = $this->lessonOwner($entry);
        if ($owners === []) {
            return;
        }
        $users = $this->studentRecipients($calendar, $entry);
        if ($action === 'rescheduled' && $before !== null) {
            $users = array_merge($users, $this->lessonUsers($calendar, $before));
        }
        $this->store->publish(array_merge($users, $owners), "calendar:$history", 'lesson',
            self::LESSON_ACTIONS[$action], 'Откройте CRM, чтобы проверить расписание.', 'lesson', (int) $entry['id']);
    }

    public function reminders(int $now): int
    {
        $zone = new DateTimeZone('UTC');
        $calendar = new CalendarService($this->store->db, $zone, new DateTimeImmutable('@' . $now));
        $count = 0;
        foreach ([86400 => '24 часа', 10800 => '3 часа', 3600 => '1 час', 900 => '15 минут'] as $offset => $label) {
            $rows = $this->store->db->table('calendar_entries')
                ->whereIn('type',['lesson','personal'])->where('status','scheduled')
                ->where('starts_at >', NotificationStore::utc($now + $offset - 600))
                ->where('starts_at <=', NotificationStore::utc($now + $offset))
                ->orderBy('id')->get()->getResultArray();
            foreach ($rows as $entry) {
                $count += $this->store->transaction(function () use ($entry, $calendar, $offset, $label): int {
                    $locked = $this->store->db->query('SELECT * FROM calendar_entries WHERE id=? FOR UPDATE', [$entry['id']])->getRowArray();
                    if ($locked === null || $locked['status'] !== 'scheduled' || $locked['starts_at'] !== $entry['starts_at']) {
                        return 0;
                    }
                    if ($locked['type']==='personal') {
                        $opts=json_decode($locked['personal_options'] ?? 'null',true);
                        if (!in_array($offset,$opts['alerts'] ?? [],true)) return 0;
                        $start=strtotime($locked['starts_at'].' UTC');
                        $this->store->publish([(int)$locked['teacher_id']],
                            "personal:{$locked['id']}:{$locked['starts_at']}:$offset", 'lesson',
                            'Напоминание о личном деле', "До начала около $label. Откройте календарь для просмотра.",
                            'personal',(int)$locked['id'],false,$locked['starts_at'],NotificationStore::utc($start-$offset+600));
                        return 1;
                    }
                    $owners = $this->lessonOwner($locked);
                    if ($owners === []) {
                        return 0;
                    }
                    $start = (new DateTimeImmutable($entry['starts_at'], new DateTimeZone('UTC')))->getTimestamp();
                    $this->store->publish(
                        array_merge($this->studentRecipients($calendar, $locked), $owners),
                        "reminder:{$entry['id']}:{$entry['starts_at']}:$offset", 'lesson', 'Напоминание о занятии',
                        "До занятия около $label. Актуальное время указано в CRM.",
                        'lesson', (int) $entry['id'], false, $entry['starts_at'], NotificationStore::utc($start - $offset + 600),
                    );
                    return 1;
                });
            }
        }
        return $count;
    }

    public function finance(int $ledger, string $kind, array $values): void
    {
        if (! isset(self::PAYMENTS[$kind]) && ! isset(self::PACKAGES[$kind])) {
            return;
        }
        $preparation = (int) ($values['preparation_id'] ?? 0);
        $payment = (int) ($values['payment_id'] ?? 0);
        $student = $preparation > 0
            ? $this->store->db->table('preparations')->select('student_id,created_by')->where('id', $preparation)->get()->getRowArray()
            : ($payment > 0 ? $this->store->db->table('finance_payments')->select('student_id,created_by')->where('id', $payment)->get()->getRowArray() : null);
        $category = isset(self::PAYMENTS[$kind]) ? 'payment' : 'package';
        $title = self::PAYMENTS[$kind] ?? self::PACKAGES[$kind];
        $users = isset($student['student_id']) ? $this->studentUsers([(int) $student['student_id']]) : [];
        $package = isset($values['package_id']) ? (int) $values['package_id'] : null;
        $teacher = (int) ($student['created_by'] ?? 0);
        $scope = FinanceOwnership::ledger('l', $teacher);
        if ($teacher < 1 || $this->store->db->query("SELECT 1 FROM finance_ledger l WHERE l.id=? AND ($scope)", [$ledger])->getRowArray() === null) {
            return;
        }
        $this->store->publish($users, "finance:$ledger", $category, $title, 'Подробности доступны в разделе финансов.',
            $package === null ? 'finance' : 'package', $package ?? $ledger);
        $this->store->publish([$teacher], "finance:$ledger", $category, $title, 'Подробности доступны в разделе финансов.',
            $payment > 0 ? 'payment' : ($package === null ? 'finance' : 'package'), $payment > 0 ? $payment : $package);
    }

    public function remaining(int $preparation, int $ledger, int $remaining): void
    {
        $scope = FinanceOwnership::ledger('l','p.created_by');
        $student = $this->store->db->query("SELECT p.student_id FROM preparations p
            JOIN finance_ledger l ON l.preparation_id=p.id WHERE p.id=? AND l.id=? AND ($scope)",
            [$preparation,$ledger])->getRowArray();
        if ($student !== null) {
            $this->store->publish($this->studentUsers([(int) $student['student_id']]), "remaining:$ledger", 'package',
                'Остаток занятий изменился', "Доступно занятий: $remaining.", 'finance', $ledger);
        }
    }

    /** Publish to the relevant side of a homework event, within its business transaction. */
    public function homework(int $student, int $teacher, int $assignment, int $recipient, string $event, string $title, bool $toTeacher, ?string $deadline = null): void
    {
        $this->store->publish(
            $toTeacher ? [$teacher] : $this->studentUsers([$student]),
            "homework:$assignment:$recipient:$event", 'homework', $title, 'Подробности доступны в CRM.',
            $toTeacher ? 'homework_task' : 'homework_work', $toTeacher ? $assignment : $recipient,
            reminderStart: $deadline, reminderExpires: $deadline,
        );
    }

    public function learningPlan(int $recipient, int $assignment, int $history, string $event): void
    {
        $titles = ['assigned'=>'Назначен новый учебный план','upgraded'=>'Учебный план обновлён',
            'commented'=>'Новый комментарий к учебному плану','deadline'=>'Изменён срок важной темы','completed'=>'Учебная программа завершена'];
        $this->store->publish([$recipient], "learning-plan:$history:$event", 'results', $titles[$event],
            'Подробности доступны в учебном плане.', 'learning_assignment', $assignment);
    }

    public function feedback(int $recipient, int $thread, int $message, string $event): void
    {
        $titles = ['student_review'=>'Новый отзыв ученика о занятии', 'teacher_review'=>'Новый отзыв преподавателя о занятии',
            'recommendation'=>'Новая рекомендация преподавателя', 'reply'=>'Новый ответ в обсуждении'];
        $this->store->publish([$recipient], "feedback:$thread:$message", 'feedback', $titles[$event],
            'Сообщение доступно в разделе обратной связи.', 'feedback_thread', $thread);
    }

    public function assessment(int $student, int $result, int $version): void
    {
        $this->store->publish(
            $this->studentUsers([$student]), "assessment:$result:$version", 'results',
            $version === 1 ? 'Добавлен результат проверки знаний' : 'Результат проверки знаний изменён',
            'Подробности доступны в разделе успеваемости.', 'progress_result', $result,
        );
    }

    /** Called by a learning module after its own authorization, inside the transaction that records the event. */
    public function learning(int $studentId, string $eventId, string $category, string $title, string $message): void
    {
        if (! in_array($category, ['homework', 'results', 'feedback'], true) || $eventId === '') {
            throw new DomainException('Invalid learning notification.');
        }
        $card = $this->store->db->table('students')->select('created_by')->where('id',$studentId)->get()->getRowArray();
        $owner = isset($card['created_by']) ? [(int) $card['created_by']] : [];
        $this->store->publish(array_merge($this->studentUsers([$studentId]), $owner),
            "learning:$category:$studentId:$eventId", $category, $title, $message);
    }
}

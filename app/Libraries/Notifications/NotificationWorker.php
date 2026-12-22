<?php

declare(strict_types=1);

namespace App\Libraries\Notifications;

use App\Libraries\Calendar\CalendarService;
use App\Libraries\UserTimeZone;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

final class NotificationWorker
{
    /** Transport returns sent, retry, failed, or uncertain. */
    public function __construct(private readonly NotificationStore $store, private readonly \Closure $transport)
    {
    }

    public function run(int $now): int
    {
        $db = $this->store->db;
        $lock = 'crm-notifications-' . substr(hash('sha256', $db->getDatabase()), 0, 40);
        if ((int) $db->query('SELECT GET_LOCK(?,0) AS acquired', [$lock])->getRowArray()['acquired'] !== 1) {
            return 0;
        }
        try {
            // An interrupted process might have sent a message before it could record the result.
            // Keep the ambiguous outcome for review rather than resending it automatically.
            $this->store->transaction(function () use ($now): void {
                $this->store->write(
                    "INSERT INTO notification_delivery_log (delivery_id,occurred_at,outcome,attempt)
                     SELECT id,?,'uncertain',attempts FROM notification_deliveries WHERE status='sending'",
                    [NotificationStore::utc($now)],
                );
                $this->store->write("UPDATE notification_deliveries SET status='uncertain' WHERE status='sending'");
            });
            (new NotificationEvents($this->store))->reminders($now);
            (new \App\Libraries\Homework\HomeworkService($db))->remind($now);
            return $this->deliver($now);
        } finally {
            $db->query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private function deliver(int $now): int
    {
        $at = NotificationStore::utc($now);
        $db = $this->store->db;
        $rows = $db->query(
            "SELECT d.id AS delivery_id,d.channel,d.attempts,d.batch_key,n.*,u.email,u.email_verified_at,u.status AS user_status,u.role AS user_role
             FROM notification_deliveries d JOIN notification_inbox n ON n.id=d.notification_id
             JOIN users u ON u.id=n.user_id
             WHERE d.status='pending' AND d.available_at<=?
             ORDER BY n.critical DESC,d.id LIMIT 200",
            [$at],
        )->getResultArray();
        $groups = [];
        foreach ($rows as $row) {
            $id = (int) $row['delivery_id'];
            $critical = (bool) $row['critical'];
            $allowed = $this->store->canDeliver((int) $row['id'], (int) $row['user_id']);
            $prefs = $this->store->preferences((int) $row['user_id']);
            if (! $allowed || $row['email_verified_at'] === null ||
                (! $critical && ($row['user_status'] !== 'active' || $row['hidden_at'] !== null
                    || ! $prefs['channels'][$row['category']][$row['channel']] || ! $this->validReminder($row, $now)))) {
                $this->store->transaction(fn () => $this->transition($row, 'cancelled', $at));
                continue;
            }
            if (! $critical && $this->quiet($prefs, (int) $row['user_id'], $now)) {
                $this->store->write("UPDATE notification_deliveries SET available_at=? WHERE id=? AND status='pending'",
                    [NotificationStore::utc($now + 60), $id]);
                continue;
            }
            $key = $row['batch_key'] ?? (($critical || $row['reminder_start'] !== null)
                ? "single:$id" : implode(':', [$row['user_id'], $row['channel'], $row['category']]));
            $groups[$key][] = $row;
        }

        $count = 0;
        $deadline = hrtime(true) + 35_000_000_000;
        foreach ($groups as $rows) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            // Keep one recipient and channel per group. Existing retry groups retain their provider key.
            $batch = $rows[0]['batch_key'] ?? hash('sha256', implode(',', array_column($rows, 'delivery_id')));
            $rows = $this->store->transaction(function () use ($rows, $at, $batch): array {
                $claimed = [];
                foreach ($rows as $row) {
                    if (($row['category'] === 'lesson' || $row['object_type'] === 'lesson')
                        && ! $this->store->canDeliver((int) $row['id'], (int) $row['user_id'])) {
                        $this->transition($row, 'cancelled', $at);
                        continue;
                    }
                    $this->store->write(
                        "UPDATE notification_deliveries SET status='sending',attempts=attempts+1,batch_key=? WHERE id=? AND status='pending'",
                        [$batch, $row['delivery_id']],
                    );
                    if ($this->store->db->affectedRows() !== 1) {
                        throw new RuntimeException('Notification claim lost.');
                    }
                    $this->log((int) $row['delivery_id'], (int) $row['attempts'] + 1, 'sending', $at);
                    $claimed[] = $row;
                }
                return $claimed;
            });
            if ($rows === []) {
                continue;
            }
            try {
                $result = ($this->transport)($rows[0]['channel'], $rows[0], $rows, $batch);
                if (! in_array($result, ['sent', 'retry', 'failed', 'uncertain'], true)) {
                    $result = 'uncertain';
                }
            } catch (Throwable) {
                // Transport exceptions can happen after the recipient server accepted the request.
                $result = 'uncertain';
            }

            $this->store->transaction(function () use ($rows, $now, $result): void {
                foreach ($rows as $row) {
                    $row['attempts']++;
                    $outcome = $result === 'retry' && (int) $row['attempts'] >= 4 ? 'failed' : $result;
                    $retryAt = $outcome === 'retry' ? NotificationStore::utc($now + 60 * (2 ** ((int) $row['attempts'] - 1))) : null;
                    $this->transition($row, $outcome, NotificationStore::utc($now), $retryAt);
                }
            });
            $count += count($rows);
        }
        return $count;
    }

    private function transition(array $row, string $outcome, string $at, ?string $retryAt = null): void
    {
        $status = $retryAt === null ? $outcome : 'pending';
        $this->store->write(
            'UPDATE notification_deliveries SET status=?,available_at=COALESCE(?,available_at) WHERE id=?',
            [$status, $retryAt, $row['delivery_id']],
        );
        $this->log((int) $row['delivery_id'], (int) $row['attempts'], $outcome, $at);
    }

    private function log(int $id, int $attempt, string $outcome, string $at): void
    {
        $this->store->write('INSERT INTO notification_delivery_log (delivery_id,occurred_at,outcome,attempt) VALUES (?,?,?,?)',
            [$id, $at, $outcome, $attempt]);
    }

    private function quiet(array $prefs, int $user, int $now): bool
    {
        if ($prefs['quiet_start'] === null || $prefs['quiet_end'] === null) {
            return false;
        }
        $zone = UserTimeZone::forUser($this->store->db, $user);
        $wallTime = (new DateTimeImmutable('@' . $now))->setTimezone($zone)->format('H:i');
        $start = $prefs['quiet_start'];
        $end = $prefs['quiet_end'];
        return $start < $end ? $wallTime >= $start && $wallTime < $end : $wallTime >= $start || $wallTime < $end;
    }

    private function validReminder(array $row, int $now): bool
    {
        if ($row['reminder_start'] === null) {
            return true;
        }
        if ($row['reminder_expires'] <= NotificationStore::utc($now)) {
            return false;
        }
        $db = $this->store->db;
        if ($row['object_type']==='personal') {
            $event=$db->table('calendar_entries')->where(['id'=>$row['object_id'],'teacher_id'=>$row['user_id'],
                'type'=>'personal','status'=>'scheduled','starts_at'=>$row['reminder_start']])->get()->getRowArray();
            $options=json_decode($event['personal_options'] ?? 'null',true);
            foreach ($options['alerts'] ?? [] as $offset) {
                if ($row['event_key']===hash('sha256',"personal:{$event['id']}:{$event['starts_at']}:$offset")) return true;
            }
            return false;
        }
        if ($row['object_type'] === 'homework_work') {
            return $db->query(<<<'SQL'
SELECT r.id FROM homework_recipients r JOIN homework_assignments a ON a.id=r.assignment_id
JOIN students s ON s.id=r.student_id
WHERE r.id=? AND s.user_id=? AND a.status='published' AND a.due_at=?
AND r.status IN ('assigned','in_progress','returned')
SQL, [$row['object_id'], $row['user_id'], $row['reminder_start']])->getRowArray() !== null;
        }
        $entry = $db->table('calendar_entries')->where(['id' => $row['object_id'], 'status' => 'scheduled', 'type' => 'lesson'])
            ->get()->getRowArray();
        $zone = new DateTimeZone('UTC');
        if ($entry === null || new DateTimeImmutable($entry['starts_at'], $zone) != new DateTimeImmutable($row['reminder_start'], $zone)) {
            return false;
        }
        $calendar = new CalendarService($db, $zone, new DateTimeImmutable('@' . $now));
        $events = new NotificationEvents($this->store);
        $allowed = array_merge($events->lessonOwner($entry), $events->lessonUsers($calendar, $entry));
        return in_array((int) $row['user_id'], array_map('intval', $allowed), true);
    }
}

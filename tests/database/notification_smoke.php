<?php

declare(strict_types=1);

use App\Libraries\Notifications\NotificationEvents;
use App\Libraries\Notifications\NotificationStore;
use App\Libraries\Notifications\NotificationWorker;
use CodeIgniter\Boot;
use Config\Database;
use Config\Paths;

define('FCPATH', dirname(__DIR__, 2) . '/public/');
define('ENVIRONMENT', 'development');
chdir(dirname(__DIR__, 2));
require 'app/Config/Paths.php';
$paths = new Paths();
require $paths->systemDirectory . '/Boot.php';
Boot::bootConsole($paths);
$db = Database::connect(null, false);
if (PHP_SAPI !== 'cli' || $db->getDatabase() !== ($argv[1] ?? '')
    || $db->table('users')->countAllResults() !== 0) {
    throw new RuntimeException('Use an empty migrated test database.');
}

function verify(bool $condition, string $label): void
{
    if (! $condition) {
        throw new RuntimeException($label);
    }
    echo "OK: $label\n";
}
$store = new NotificationStore($db);
$now = time();
for ($i = 1; $i <= 3; $i++) {
    $db->table('users')->insert(['id' => $i, 'email' => "user$i@example.test", 'password_hash' => 'test-only',
        'role' => $i === 1 ? 'teacher' : 'student', 'status' => 'active', 'timezone' => 'Asia/Tokyo',
        'email_verified_at' => NotificationStore::utc($now)]);
}
$db->table('students')->insert(['id' => 10, 'user_id' => 2, 'full_name' => 'Тестовый ученик', 'created_by' => 1]);
$db->table('preparations')->insert(['id' => 10, 'student_id' => 10, 'subject_id' => 1, 'direction_id' => 1,
    'exam_year' => 2027, 'format' => 'individual', 'created_by' => 1]);

$events = new NotificationEvents($store);
try {
    $store->transaction(static function () use ($store): void {
        $store->publish([2], 'rolled-back', 'security', 'Rollback', 'This event must not survive.', critical: true);
        throw new LogicException('Rollback fixture.');
    });
} catch (LogicException) {
    verify($db->table('notification_inbox')->countAllResults() === 0
        && $db->table('notification_deliveries')->countAllResults() === 0, 'notification and delivery roll back together');
}

$store->transaction(static function () use ($events): void {
    foreach (['homework', 'results', 'feedback', 'feedback'] as $category) {
        $events->learning(10, 'one', $category, 'Тестовое событие', 'Только для участников.');
    }
});
verify($store->countUnread(1) === 3 && $store->countUnread(2) === 3 && $store->countUnread(3) === 0,
    'academic producer deduplicates per recipient and never publishes to another student');
$id = (int) $store->history(2, 'homework', '', 0)[0]['id'];
$store->change(3, $id, 'read');
$store->change(3, $id, 'hide');
verify($store->countUnread(2) === 3, 'cross-student updates do not alter the owner’s state');
$store->change(2, $id, 'hide');
verify($store->countUnread(2) === 2 && count($store->history(2, 'homework', 'hidden', 0)) === 1,
    'hide retains history but excludes unread count');
$store->change(2, $id, 'restore');
$store->change(2, null, 'read');
verify($store->countUnread(2) === 0 && $store->countUnread(1) === 3, 'read-all updates only the current recipient');

foreach ([86400, 10800, 3600, 900] as $offset) {
    $db->table('calendar_entries')->insert([
        'type' => 'lesson', 'title' => 'Private title', 'preparation_id' => 10,
        'starts_at' => NotificationStore::utc($now + $offset), 'ends_at' => NotificationStore::utc($now + $offset + 300),
        'status' => 'scheduled', 'teacher_id' => 1,
    ]);
}
$events->reminders($now);
$events->reminders($now);
verify($store->countUnread(2) === 4 && $store->countUnread(1) === 7 && $store->countUnread(3) === 0,
    'all four reminder offsets are idempotent and owner-scoped');

$pref = ['payment' => ['email' => '1', 'external' => '1'], 'lesson' => ['email' => '1']];
$tokyo = (new DateTimeImmutable('@' . ($now + 360)))->setTimezone(new DateTimeZone('Asia/Tokyo'));
$store->savePreferences(2, $pref, $tokyo->modify('-1 minute')->format('H:i'), $tokyo->modify('+3 minutes')->format('H:i'));
$store->transaction(static function () use ($store): void {
    $store->publish([2], 'pay-one', 'payment', 'One', 'Payment one.');
    $store->publish([2], 'pay-two', 'payment', 'Two', 'Payment two.');
    $store->publish([2], 'critical', 'security', 'Critical', 'Password changed.', critical: true);
});

$calls = [];
$secondDb = Database::connect(null, false);
$worker = new NotificationWorker($store, function ($channel, $row, $batch, $key) use (&$calls, $now, $secondDb): string {
    $calls[] = [$channel, $row['category'], count($batch), $key];
    $contender = new NotificationWorker(new NotificationStore($secondDb), static function (): string {
        throw new RuntimeException('The competing worker must not call transport.');
    });
    if ($contender->run($now + 360) !== 0) {
        throw new RuntimeException('The competing worker acquired the MySQL lock.');
    }
    return $channel === 'external' && count(array_filter($calls, static fn ($call) => $call[0] === 'external')) === 1 ? 'retry' : 'sent';
});
$worker->run($now + 360);
verify(count($calls) === 1 && $calls[0][0] === 'email' && $calls[0][1] === 'security',
    'critical security bypasses channel opt-outs and local quiet hours while ordinary messages wait');
$worker->run($now + 601);
verify(count($calls) === 3 && $calls[1][2] === 2 && $calls[2][2] === 2,
    'ordinary messages are grouped by recipient and channel and handed to each transport once');
$worker->run($now + 662);
verify(count($calls) === 4 && $calls[3][0] === 'external' && $calls[2][3] === $calls[3][3],
    'transient failure retries with the same group idempotency key and sent email is not repeated');
$worker->run($now + 663);
verify(count($calls) === 4 && $db->table('notification_delivery_log')->where('outcome', 'retry')->countAllResults() === 2
    && $db->table('notification_deliveries')->where('status', 'pending')->countAllResults() === 0,
    'retry outcomes recorded and competing worker or replay does not duplicate sends');
$db->table('notification_deliveries')->where('channel', 'external')->update(['status' => 'sending']);
$worker->run($now + 700);
verify(count($calls) === 4 && $db->table('notification_delivery_log')->where('outcome', 'uncertain')->countAllResults() === 2,
    'an interrupted attempt is recorded with unknown outcome and is not resent');

$store->savePreferences(2, ['lesson' => ['email' => '1']], '', '');
$reminderNow = $now + 90_000;
$lessonIds = [];
for ($i = 0; $i < 2; $i++) {
    $db->table('calendar_entries')->insert([
        'type' => 'lesson', 'title' => 'Reminder transport fixture', 'preparation_id' => 10,
        'starts_at' => NotificationStore::utc($reminderNow + 900), 'ends_at' => NotificationStore::utc($reminderNow + 1200),
        'status' => 'scheduled', 'teacher_id' => 1,
    ]);
    $lessonIds[] = (int) $db->insertID();
}
$events->reminders($reminderNow);
$db->table('calendar_entries')->where('id', $lessonIds[0])->update([
    'starts_at' => NotificationStore::utc($reminderNow + 1200), 'ends_at' => NotificationStore::utc($reminderNow + 1500),
]);
$worker->run($reminderNow);
verify(count($calls) === 5 && $calls[4][0] === 'email' && $calls[4][1] === 'lesson'
    && $db->table('notification_deliveries')->where('status', 'cancelled')->countAllResults() === 1,
    'unchanged reminder is delivered and the old reminder for a moved lesson is cancelled');

// Revalidate personal reminders immediately before delivery, including quiet hours.
$at=$reminderNow+10000;
$local=(new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone('Asia/Tokyo'));
$store->savePreferences(1,['lesson'=>['email'=>'1','internal'=>'1']],
    $local->modify('-1 minute')->format('H:i'),$local->modify('+2 minutes')->format('H:i'));
$ids=[];
foreach (['move','cancel','disable','keep'] as $kind) {
    $db->table('calendar_entries')->insert([
        'teacher_id'=>1,'type'=>'personal','title'=>'Private '.$kind,'status'=>'scheduled','informational'=>1,
        'starts_at'=>NotificationStore::utc($at+900),'ends_at'=>NotificationStore::utc($at+1800),
        'personal_options'=>json_encode(['alerts'=>[900]]),
    ]);
    $ids[$kind]=(int)$db->insertID();
}
$worker->run($at);
verify(count($calls)===5,'personal reminders wait during Tokyo quiet hours');
$db->table('calendar_entries')->where('id',$ids['move'])->update(['starts_at'=>NotificationStore::utc($at+1500)]);
$db->table('calendar_entries')->where('id',$ids['cancel'])->update(['status'=>'cancelled']);
$db->table('calendar_entries')->where('id',$ids['disable'])->update(['personal_options'=>'{"alerts":[]}']);
$worker->run($at+180);
$worker->run($at+180);
verify(count($calls)===6 && $calls[5][0]==='email' && $db->table('notification_deliveries')
    ->where('status','cancelled')->countAllResults()===4,'only unchanged teacher reminder is sent after quiet hours');
$worker->run($at+600);
$worker->run($at+601);
verify(count($calls)===7,'moved personal reminder sent once at its updated time');

// The runner invokes the real spark command and asserts the resulting local message.
$store->transaction(static fn () => $store->publish(
    [2], 'smtp-fixture', 'security', 'A critical fixture', 'Delivery through the configured mail transport.', critical: true,
));

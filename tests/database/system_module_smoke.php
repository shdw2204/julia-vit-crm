<?php

declare(strict_types=1);

use App\Libraries\System\Audit;
use App\Libraries\System\BackupQueue;
use App\Libraries\System\Security;
use App\Libraries\System\Settings;
use CodeIgniter\Boot;
use Config\Database;
use Config\Paths;

define('FCPATH', dirname(__DIR__,2).'/public/');
define('ENVIRONMENT', 'development');
chdir(dirname(__DIR__,2));
require 'app/Config/Paths.php';
$paths = new Paths();
require $paths->systemDirectory.'/Boot.php';
Boot::bootConsole($paths);
$db = Database::connect(null,false);
if (PHP_SAPI !== 'cli' || $db->getDatabase() !== ($argv[1] ?? '') || ! str_ends_with($db->getDatabase(),'_ownership')) {
    throw new RuntimeException('Run system checks on the disposable ownership schema.');
}

$settings = new Settings($db);
if (! $settings->operator(1) || $settings->operator(2) || $settings->operator(4)) {
    throw new RuntimeException('Unexpected operator scope.');
}
$settings->save(1,'registration',0,['registration_enabled'=>'0']);
if ($settings->registrationOwner() !== null) {
    throw new RuntimeException('Disabled registration was still allowed.');
}
$settings->save(1,'registration',1,['registration_enabled'=>'1','registration_recipient'=>'4']);
if ($settings->registrationOwner() !== 4) {
    throw new RuntimeException('Registration recipient override did not take effect.');
}
$settings->save(1,'mail',2,['mail_enabled'=>'0']);
$mail = new App\Libraries\System\Mail();
if ($mail->send('system-check@example.test','Synthetic optional mail','Fixture') !== 'failed'
    || $mail->send('system-check@example.test','Synthetic essential mail','Fixture',true) !== 'sent') {
    throw new RuntimeException('Disabling optional mail took down essential account mail.');
}
$settings->save(1,'mail',3,['mail_enabled'=>'1']);
$security = new Security($db);
for ($i=0; $i<5; $i++) {
    if (! $security->allow('request','192.0.2.1','synthetic@example.test')) {
        throw new RuntimeException('Recovery limited too soon.');
    }
}
if ($security->allow('request','192.0.2.2','synthetic@example.test')) {
    throw new RuntimeException('Recovery account cap did not hold across IP addresses.');
}
$files = new App\Libraries\Homework\HomeworkFiles($db);
try {
    $files->path('../outside');
    throw new LogicException('Expected an invalid private key to be rejected.');
} catch (RuntimeException) {
    // The path is rejected before resolving it against the storage directory.
}
$queue = new BackupQueue($db);
$otherConnection = Database::connect(null,false);
$queue->locked(function () use ($otherConnection): void {
    try {
        (new BackupQueue($otherConnection))->request(1);
        throw new RuntimeException('An independent connection took the backup lock.');
    } catch (DomainException) {
        if ($otherConnection->table('system_backups')->countAllResults() !== 0) {
            throw new RuntimeException('Backup lock rejection changed the queue.');
        }
    }
});
$otherConnection->close();
$queue->request(1);
try {
    $queue->request(1);
    throw new RuntimeException('Backup queue accepted a concurrent request.');
} catch (DomainException) {
    if ($db->table('system_backups')->countAllResults() !== 1) {
        throw new RuntimeException('Rejected backup request affected the queue.');
    }
}

$db->query("INSERT INTO system_events (owner_id,actor_id,category,action,object_id)
    WITH RECURSIVE seq(n) AS (SELECT 0 UNION ALL SELECT n+1 FROM seq WHERE n<999),
      hundreds AS (SELECT n FROM seq WHERE n<100)
    SELECT IF(MOD(seq.n,2)=0,1,4),IF(MOD(seq.n,2)=0,1,4),'load_test','synthetic',100*seq.n+hundreds.n
    FROM seq CROSS JOIN hundreds");
$reader = new Audit($db);
$started = hrtime(true);
$first = $reader->page(1,true,true,['category'=>'load_test','page'=>'100']);
$other = $reader->page(4,true,false,['category'=>'load_test','page'=>'1']);
$stream = fopen('php://temp/maxmemory:1048576','w+b');
$reader->csv($stream,1,true,true,['category'=>'load_test']);
$bytes = ftell($stream);
fclose($stream);
$ms = (hrtime(true)-$started)/1000000;
if (count($first['rows']) !== 40 || count($other['rows']) !== 40 || $bytes < 1000
    || array_unique(array_map('intval',array_column($first['rows'],'actor_id'))) !== [1]
    || array_unique(array_map('intval',array_column($other['rows'],'actor_id'))) !== [4]
    || $ms > 10000) {
    throw new RuntimeException("Scoped audit load test failed ($ms ms).");
}
printf("OK: 100000 synthetic audit rows, two pages and 1000-row CSV: %.1f ms, %d export bytes, %d PHP peak bytes.\n",
    $ms,$bytes,memory_get_peak_usage(true));


$uaCases = [
    ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/125.0.0.0 Edg/125.0','Edge · Windows · Компьютер'],
    ['Mozilla/5.0 (Linux; Android 13; SM-A505F) Chrome/125.0 Mobile Safari/537.36','Chrome · Android · Телефон'],
    ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Version/17.0 Mobile Safari/604.1','Safari · iOS · Телефон'],
    ['Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) Version/17.0 Mobile Safari/604.1','Safari · iOS · Планшет'],
    ['Mozilla/5.0 (Linux; Android 13) Chrome/125.0 Safari/537.36','Chrome · Android · Тип неизвестен'],
    ['curl/8.0','Браузер неизвестен · ОС неизвестна · Тип неизвестен'],
    [null,'Устройство неизвестно'],
];
foreach ($uaCases as [$ua,$expected]) {
    if (App\Libraries\System\TeacherDisplay::device($ua)!==$expected) {
        throw new RuntimeException('UA classification failed: '.($ua ?? 'empty'));
    }
}
if (App\Libraries\System\TeacherDisplay::size(1048575)!=='1 024 КБ') {
    throw new RuntimeException('Binary file unit boundary failed.');
}
echo "OK: explicit UA evidence and unknown device fallbacks\n";

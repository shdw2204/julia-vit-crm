<?php

declare(strict_types=1);

namespace App\Libraries\System;

use App\Libraries\Notifications\NotificationStore;
use CodeIgniter\Database\BaseConnection;
use DomainException;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

final class BackupWorker
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function run(): ?int
    {
        if (PHP_SAPI !== 'cli') {
            throw new DomainException('Создание резервной копии доступно через CLI.');
        }
        $pending = $this->db->table('system_backups')->select('id')->whereIn('status', ['queued','running'])->get(1)->getRowArray();
        if ($pending === null) {
            return null;
        }
        $queue = new BackupQueue($this->db);
        return WriteGate::snapshot(fn () => $queue->locked(fn () => $this->create()));
    }

    private function create(): ?int
    {
        foreach ($this->db->table('system_backups')->select('id')->where('status','running')->get()->getResultArray() as $stale) {
            $id = (int) $stale['id'];
            $this->transition($id, ['status'=>'failed','finished_at'=>gmdate('Y-m-d H:i:s')], 'interrupted');
        }
        $job = $this->db->table('system_backups')->where('status','queued')->orderBy('id')->get(1)->getRowArray();
        if ($job === null) {
            return null;
        }
        $id = (int) $job['id'];
        $requester = (int) $job['requested_by'];
        $this->transition($id, ['status'=>'running'], 'running');
        $dir = null;
        $result = null;
        $stage = 'initialization';
        $oldMask = umask(0077);
        try {
            if (! (new Settings($this->db))->operator($requester)) {
                throw new RuntimeException('Backup operator changed.');
            }
            $base = BackupQueue::directory();
            $key = bin2hex(random_bytes(32));
            $dir = "$base/work-$key";
            $result = "$base/$key.tar.gpg";
            if (disk_free_space($base) < 128 * 1024 * 1024 || ! mkdir($dir,0700)) {
                throw new RuntimeException('Insufficient backup storage.');
            }
            $dbName = $this->db->getDatabase();
            if (! preg_match('/^[a-zA-Z0-9_]{1,64}$/D',$dbName)) {
                throw new RuntimeException('Unsupported database name.');
            }
            $cnf = self::configFile('system.backupMysqlCnf',true);
            $recipient = self::configFile('system.backupRecipient',false);
            $stage = 'database-identity';
            $proof = $this->db->query("SELECT DATABASE() AS db, @@server_uuid AS uuid")->getRowArray();
            self::command(['mysql','--defaults-file='.$cnf,'--batch','--skip-column-names',$dbName,
                '-e','SELECT DATABASE(),@@server_uuid'],null,"$dir/identity");
            if (trim((string) file_get_contents("$dir/identity")) !== $proof['db']."\t".$proof['uuid']) {
                throw new RuntimeException('Database identity differs.');
            }
            unlink("$dir/identity");
            $events = $this->db->query("SELECT 1 FROM information_schema.events
                WHERE event_schema=DATABASE() AND status='ENABLED' AND @@GLOBAL.event_scheduler='ON' LIMIT 1")->getRowArray();
            if ($events !== null) {
                throw new RuntimeException('An enabled database event can write outside the CRM gate.');
            }
            $stage = 'database-dump';
            $inventory = self::inventory($cnf,$dbName,$dir);
            self::command(['mysqldump','--defaults-file='.$cnf,'--single-transaction','--no-tablespaces',
                '--routines','--triggers','--events','--set-gtid-purged=OFF','--hex-blob',$dbName],null,"$dir/database.sql");
            $stage = 'private-files';
            $uploads = WRITEPATH.'uploads';
            if (! is_dir($uploads) && ! mkdir($uploads,0700)) {
                throw new RuntimeException('Uploads directory unavailable.');
            }
            self::regularTree($uploads);
            self::fileReferences($cnf, $dbName, $dir, $uploads);
            self::command(['tar','-C',rtrim(WRITEPATH,'/'),'--format=posix','-cf',"$dir/private.tar",'uploads']);
            $app = (string) env('system.releaseId','local');
            if (! preg_match('/^[a-zA-Z0-9._-]{1,64}$/D',$app)) {
                throw new RuntimeException('Invalid release metadata.');
            }
            $version = $this->db->query("SELECT MAX(version) AS version FROM migrations WHERE namespace='App'")->getRowArray()['version'];
            $manifest = ['database'=>$dbName,'server_uuid'=>$proof['uuid'],'schema'=>$version,'release'=>$app,
                'inventory'=>$inventory,'files'=>['database.sql'=>hash_file('sha256',"$dir/database.sql"),'private.tar'=>hash_file('sha256',"$dir/private.tar")]];
            file_put_contents("$dir/manifest.json",json_encode($manifest,JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
            self::command(['tar','-C',$dir,'-cf',"$dir/bundle.tar",'database.sql','private.tar','manifest.json']);
            $stage = 'encryption';
            self::command(['gpg','--batch','--no-tty','--trust-model','always','--recipient-file',$recipient,'--encrypt','--output',$result,"$dir/bundle.tar"]);
            chmod($result,0600);
            $sha = hash_file('sha256',$result) ?: throw new RuntimeException('Backup checksum failed.');
            $this->transition($id, ['status'=>'created','artifact'=>$key,'bytes'=>filesize($result),'sha256'=>$sha,
                'app_version'=>$app,'schema_version'=>$version,'finished_at'=>gmdate('Y-m-d H:i:s')], 'created', ['sha256'=>$sha]);
            return $id;
        } catch (Throwable $error) {
            if ($result !== null && is_file($result)) {
                unlink($result);
            }
            $this->transition($id, ['status'=>'failed','artifact'=>null,'finished_at'=>gmdate('Y-m-d H:i:s')], 'failed');
            log_message('error','System backup {id} failed at {stage}.',['id'=>$id,'stage'=>$stage]);
            throw new DomainException('Создание резервной копии завершилось ошибкой.');
        } finally {
            umask($oldMask);
            if ($dir !== null && is_dir($dir)) {
                foreach (new FilesystemIterator($dir) as $entry) {
                    unlink($entry->getPathname());
                }
                rmdir($dir);
            }
        }
    }

    public function verify(int $id): void
    {
        if (PHP_SAPI !== 'cli') {
            throw new DomainException('Проверка доступна через CLI.');
        }
        $queue = new BackupQueue($this->db);
        $queue->locked(function () use ($queue,$id): void {
            $row = $queue->artifact($id);
            if ($row['status'] === 'created') {
                $this->state($id,['status'=>'verified']);
            }
            (new Events($this->db))->record(0,null,'backup','checksum_verified',$id);
        });
    }

    public function restore(int $id): void
    {
        $target = (string) env('system.restoreDatabase','');
        if (PHP_SAPI !== 'cli' || ! preg_match('/^crm_restore_[a-z0-9_]{1,48}$/D',$target)
            || $target === $this->db->getDatabase() || env('system.restoreIsolation','') !== 'confirmed') {
            throw new DomainException('Укажите отдельную пустую базу для пробного восстановления.');
        }
        $queue = new BackupQueue($this->db);
        $queue->locked(function () use ($queue,$id,$target): void {
            $archive = $queue->artifact($id);
            $cnf = self::configFile('system.restoreMysqlCnf',true);
            $dir = BackupQueue::directory().'/restore-'.bin2hex(random_bytes(16));
            if (! mkdir($dir,0700)) {
                throw new RuntimeException('Restore workspace unavailable.');
            }
            $stage = 'target-identity';
            try {
                $configuredUuid = (string) env('system.restoreDatabaseUuid','');
                $keyring = (string) env('system.restoreGpgHome','');
                if ($configuredUuid === '' || $keyring !== realpath($keyring) || ! is_dir($keyring)
                    || (fileperms($keyring) & 0077) !== 0 || str_starts_with($keyring.'/',realpath(ROOTPATH).'/')) {
                    throw new RuntimeException('Restore destination configuration missing.');
                }
                $statement = "SELECT CONCAT_WS(':',DATABASE(),@@server_uuid,
                    (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()),
                    (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema=DATABASE()),
                    (SELECT COUNT(*) FROM information_schema.events WHERE event_schema=DATABASE()),@@GLOBAL.event_scheduler)";
                self::mysql($cnf,$target,$statement,"$dir/target");
                if (! in_array(trim((string) file_get_contents("$dir/target")),["$target:$configuredUuid:0:0:0:OFF", "$target:$configuredUuid:0:0:0:DISABLED"],true)) {
                    throw new RuntimeException('Restore destination is not the expected empty schema.');
                }
                $stage = 'decryption';
                self::command(['gpg','--homedir',$keyring,'--batch','--no-tty','--decrypt',$archive['path']],null,"$dir/bundle.tar");
                self::command(['tar','-C',$dir,'-xf',"$dir/bundle.tar",'database.sql','private.tar','manifest.json']);
                $manifest = json_decode((string) file_get_contents("$dir/manifest.json"),true,flags: JSON_THROW_ON_ERROR);
                foreach (['database.sql','private.tar'] as $name) {
                    if (! hash_equals($manifest['files'][$name] ?? '',hash_file('sha256',"$dir/$name") ?: '')) {
                        throw new RuntimeException('Backup component checksum differs.');
                    }
                }
                $stage = 'private-files';
                mkdir("$dir/files",0700);
                self::command(['tar','-C',"$dir/files",'-xf',"$dir/private.tar"]);
                self::regularTree("$dir/files");
                self::command(['tar','-C',"$dir/files",'-df',"$dir/private.tar"]);
                $stage = 'database-restore';
                self::command(['mysql','--defaults-file='.$cnf,'--binary-mode',$target],"$dir/database.sql");
                $stage = 'inventory';
                if ($manifest['inventory'] !== self::inventory($cnf,$target,$dir)
                    || $archive['schema_version'] !== $manifest['schema']) {
                    throw new RuntimeException('Restored database inventory differs.');
                }
                self::fileReferences($cnf, $target, $dir, "$dir/files/uploads");
                $this->state($id,['status'=>'restored']);
                (new Events($this->db))->record(0,null,'backup','restored',$id);
            } catch (Throwable $error) {
                $this->state($id,['status'=>'restore_failed']);
                (new Events($this->db))->record(0,null,'backup','restore_failed',$id);
                log_message('error','System trial restore {id} failed at {stage}.',['id'=>$id,'stage'=>$stage]);
                throw $error;
            } finally {
                self::clean($dir);
            }
        });
    }

    private static function clean(string $dir): void
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            if ($entry->isDir() && ! $entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($dir);
    }

    private static function mysql(string $cnf, string $db, string $statement, string $out): void
    {
        self::command(['mysql','--defaults-file='.$cnf,'--batch','--skip-column-names',$db,'-e',$statement],null,$out);
    }

    private static function inventory(string $cnf, string $db, string $dir): array
    {
        self::mysql($cnf,$db,"SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()
             AND table_type='BASE TABLE' ORDER BY table_name","$dir/tables");
        $records = [];
        foreach (file("$dir/tables",FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $table) {
            if (! preg_match('/^[a-zA-Z0-9_]+$/D',$table)) {
                throw new RuntimeException('Unexpected table identifier.');
            }
            self::mysql($cnf,$db,"SELECT COUNT(*) FROM `$table`; CHECKSUM TABLE `$table`","$dir/count");
            [$count,$digest] = array_pad(explode("\n",trim((string) file_get_contents("$dir/count"))),2,'');
            $hash = substr($digest,strrpos($digest,"\t")+1);
            if (! ctype_digit($count) || ! ctype_digit($hash)) {
                throw new RuntimeException('Table checksum unavailable.');
            }
            $records[$table] = [$count,$hash];
        }
        $sql = "SELECT 'trigger',trigger_name FROM information_schema.triggers WHERE trigger_schema=DATABASE()
            UNION ALL SELECT routine_type,routine_name FROM information_schema.routines WHERE routine_schema=DATABASE()
            UNION ALL SELECT 'event',event_name FROM information_schema.events WHERE event_schema=DATABASE() ORDER BY 1,2";
        self::mysql($cnf,$db,$sql,"$dir/definitions");
        return ['records'=>$records,'database_objects'=>trim((string) file_get_contents("$dir/definitions"))];
    }

    private static function fileReferences(string $cnf, string $db, string $dir, string $uploads): void
    {
        self::mysql($cnf, $db, <<<'SQL'
SELECT f.stored_name, f.byte_count, COALESCE(x.sha256,'-') FROM homework_files f
LEFT JOIN private_file_facts x ON x.file_id=f.id AND x.source='homework' WHERE f.removed_at IS NULL
UNION ALL
SELECT f.stored_name, f.byte_count, COALESCE(x.sha256,'-') FROM learning_files f
LEFT JOIN private_file_facts x ON x.file_id=f.id AND x.source='learning'
SQL, "$dir/file-references");
        $records = new \SplFileObject("$dir/file-references", 'r');
        while (! $records->eof()) {
            $line = rtrim($records->fgets(), "\r\n");
            if ($line === '' && $records->eof()) {
                break;
            }
            [$name, $size, $sha] = array_pad(explode("\t", $line), 3, '');
            $path = "$uploads/homework/$name";
            if (! preg_match('/^[a-f0-9]{64}$/D', $name) || ! ctype_digit($size)
                || ! is_file($path) || is_link($path) || filesize($path) !== (int) $size
                || ($sha !== '-' && ! hash_equals($sha, hash_file('sha256', $path) ?: ''))) {
                throw new RuntimeException('Private file does not match the database inventory.');
            }
        }
    }

    private function transition(int $id, array $update, string $action, ?array $after = null): void
    {
        (new NotificationStore($this->db))->transaction(function () use ($id, $update, $action, $after): void {
            $this->state($id, $update);
            if ($action === 'created') {
                (new BackupQueue($this->db))->artifact($id);
            }
            (new Events($this->db))->record(0, null, 'backup', $action, $id, after: $after);
        });
    }

    private function state(int $id, array $update): void
    {
        if (! $this->db->table('system_backups')->where('id',$id)->update($update)) {
            throw new RuntimeException('Backup status write failed.');
        }
    }

    public static function configFile(string $key, bool $secret): string
    {
        $path = (string) env($key,'');
        $base = realpath(ROOTPATH);
        $file = realpath($path);
        if ($file === false || $base === false || $path !== $file || ! is_file($file)
            || str_starts_with($file,$base.'/') || ($secret && (fileperms($file) & 0077) !== 0)) {
            throw new RuntimeException('External backup configuration missing or unsafe.');
        }
        return $file;
    }

    private static function regularTree(string $root): void
    {
        if (is_link($root)) {
            throw new RuntimeException('Unsafe uploads directory.');
        }
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST);
        foreach ($items as $item) {
            if ($item->isLink() || (! $item->isDir() && ! $item->isFile())) {
                throw new RuntimeException('Special objects are forbidden in backup data.');
            }
        }
    }

    public static function command(array $command, ?string $input = null, ?string $output = null): void
    {
        $process = proc_open($command,[
            0=>['file',$input ?? '/dev/null','r'],1=>['file',$output ?? '/dev/null','w'],2=>['file','/dev/null','w'],
        ],$pipes);
        if (! is_resource($process)) {
            throw new RuntimeException('Protected backup subprocess failed to start.');
        }
        $deadline = hrtime(true) + 600_000_000_000;
        do {
            $status = proc_get_status($process);
            if (! $status['running']) {
                proc_close($process);
                if ($status['exitcode'] !== 0) {
                    throw new RuntimeException('Protected backup subprocess failed.');
                }
                return;
            }
            usleep(100_000);
        } while (hrtime(true) < $deadline);
        proc_terminate($process, 9);
        proc_close($process);
        throw new RuntimeException('Protected backup subprocess timed out.');
    }
}

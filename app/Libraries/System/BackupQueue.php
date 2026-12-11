<?php

declare(strict_types=1);

namespace App\Libraries\System;

use App\Libraries\Notifications\NotificationStore;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;
use RuntimeException;

final class BackupQueue
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function request(int $actor): void
    {
        if (! (new Settings($this->db))->operator($actor)) {
            throw PageNotFoundException::forPageNotFound();
        }
        $this->locked(function () use ($actor): void {
            if ($this->db->table('system_backups')->whereIn('status',['queued','running'])->countAllResults()) {
                throw new DomainException('Копирование уже запрошено или выполняется.');
            }
            (new NotificationStore($this->db))->transaction(function () use ($actor): void {
                $this->db->table('system_backups')->insert(['requested_by'=>$actor,'status'=>'queued']);
                (new Events($this->db))->record(0,$actor,'backup','queued',(int) $this->db->insertID());
            });
        });
    }

    public function locked(callable $work): mixed
    {
        $key = 'crm-backup-'.substr(hash('sha256',$this->db->getDatabase()),0,40);
        if ((int) $this->db->query('SELECT GET_LOCK(?,0) AS ok',[$key])->getRowArray()['ok'] !== 1) {
            throw new DomainException('Другая операция резервирования выполняется.');
        }
        try {
            return $work();
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(?)',[$key]);
        }
    }

    public static function directory(): string
    {
        $writable = realpath(WRITEPATH);
        $public = realpath(FCPATH);
        if ($writable === false || $public === false || str_starts_with($writable.'/', $public.'/')) {
            throw new RuntimeException('Unsafe writable directory.');
        }
        $dir = $writable.'/system-backups';
        if (is_link($dir) || (! is_dir($dir) && ! @mkdir($dir,0700) && ! is_dir($dir))
            || realpath($dir) !== $dir || (fileperms($dir) & 0077) !== 0) {
            throw new RuntimeException('Unsafe backup directory.');
        }
        return $dir;
    }

    public function artifact(int $id): array
    {
        $row = $this->db->table('system_backups')->where('id',$id)
            ->whereIn('status',['created','verified','restored','restore_failed'])->get()->getRowArray();
        if ($row === null || ! preg_match('/^[a-f0-9]{64}$/D',$row['artifact'] ?? '')) {
            throw PageNotFoundException::forPageNotFound();
        }
        $path = self::directory().'/'.$row['artifact'].'.tar.gpg';
        if (! is_file($path) || is_link($path) || filesize($path) !== (int) $row['bytes']
            || ! hash_equals($row['sha256'],hash_file('sha256',$path) ?: '')) {
            throw new DomainException('Контроль целостности архива не пройден.');
        }
        return ['path'=>$path] + $row;
    }

    public function download(int $actor, int $id): string
    {
        if (! (new Settings($this->db))->operator($actor) || env('system.backupDownloads','') !== 'enabled') {
            throw PageNotFoundException::forPageNotFound();
        }
        $row = $this->artifact($id);
        (new Events($this->db))->record(0,$actor,'backup','downloaded',$id);
        return $row['path'];
    }
}

<?php

declare(strict_types=1);

namespace App\Libraries\Finance;

use FilesystemIterator;
use RuntimeException;
use Throwable;

final class RobokassaInbox
{
    private readonly string $directory;

    public function __construct(FinanceStore $store)
    {
        $base = realpath(WRITEPATH);
        $public = realpath(FCPATH);
        if ($base === false || $public === false || str_starts_with($base . '/', $public . '/')) {
            throw new RuntimeException('Unsafe payment inbox location.');
        }
        // Independent of the files in the backup snapshot.
        $this->directory = $base . '/robokassa-inbox-' . substr(hash('sha256', $store->db->getDatabase()), 0, 20);
        $dir = $this->directory;
        if (is_link($dir) || (! is_dir($dir) && ! @mkdir($dir, 0700) && ! is_dir($dir))
            || realpath($dir) !== $dir || (fileperms($dir) & 0077) !== 0) {
            throw new RuntimeException('Payment inbox unavailable.');
        }
    }

    public function publish(array $proof): string
    {
        $name = $proof['id'] . '-' . $proof['nonce'] . '.json';
        $temporary = $this->directory . '/tmp-' . bin2hex(random_bytes(16));
        $mask = umask(0077);
        try {
            $file = fopen($temporary, 'xb');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            throw new RuntimeException('Payment inbox write failed.');
        }
        try {
            try {
                $body = json_encode($proof, JSON_THROW_ON_ERROR);
                if (fwrite($file, $body) !== strlen($body) || ! fflush($file) || ! fsync($file)) {
                    throw new RuntimeException('Payment inbox flush failed.');
                }
            } finally {
                fclose($file);
            }
            if (! rename($temporary, $this->directory . '/' . $name)) {
                throw new RuntimeException('Payment inbox publish failed.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
        return $name;
    }

    public function acknowledge(string $name): void
    {
        // Another callback/worker may already have completed this order.
        $path = $this->directory . '/' . $name;
        if (! @unlink($path) && is_file($path)) {
            log_message('error', 'Could not remove settled Robokassa inbox record.');
        }
    }

    public function drain(Robokassa $service): bool
    {
        $ok = true;
        foreach (new FilesystemIterator($this->directory) as $entry) {
            if ($entry->isLink() || ! $entry->isFile()
                || ! preg_match('/^([1-9][0-9]{0,9})-([a-f0-9]{32})\.json$/D', $entry->getFilename(), $parts)) {
                continue;
            }
            try {
                $body = @file_get_contents($entry->getPathname(), length: 256);
                if ($body === false && ! is_file($entry->getPathname())) {
                    continue;
                }
                $proof = json_decode($body ?: '', true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($proof) || ($proof['id'] ?? null) !== (int) $parts[1] || ($proof['nonce'] ?? null) !== $parts[2]
                    || ! is_int($proof['amount'] ?? null)) {
                    throw new RuntimeException('Invalid payment inbox record.');
                }
                $service->settle($proof);
                $this->acknowledge($entry->getFilename());
            } catch (Throwable) {
                log_message('error', 'Robokassa inbox settlement failed for order {id}.', ['id' => (int) $parts[1]]);
                $ok = false;
            }
        }
        return $ok;
    }
}

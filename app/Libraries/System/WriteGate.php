<?php

declare(strict_types=1);

namespace App\Libraries\System;

use DomainException;
use RuntimeException;

final class WriteGate
{
    /** Request and command guards live through shutdown handlers and transaction cleanup. */
    private static mixed $writer = null;

    public static function enter(?string $writable = null): bool
    {
        if (is_resource(self::$writer)) {
            return true;
        }

        $admission = self::open('admission', $writable);
        try {
            if (! flock($admission, LOCK_SH | LOCK_NB)) {
                return false;
            }
            $work = self::open('work', $writable);
            if (! flock($work, LOCK_SH | LOCK_NB)) {
                fclose($work);
                return false;
            }
            self::$writer = $work;
            return true;
        } finally {
            fclose($admission);
        }
    }

    public static function snapshot(callable $work): mixed
    {
        $admission = self::open('admission');
        try {
            if (! flock($admission, LOCK_EX | LOCK_NB)) {
                throw new DomainException('Другая операция резервирования выполняется. Повторите запуск.');
            }
            $active = self::open('work');
            try {
                $deadline = hrtime(true) + 60_000_000_000;
                do {
                    if (flock($active, LOCK_EX | LOCK_NB)) {
                        return $work();
                    }
                    usleep(100_000);
                } while (hrtime(true) < $deadline);
                throw new DomainException('Текущие операции не успели завершиться. Повторите запуск.');
            } finally {
                fclose($active);
            }
        } finally {
            fclose($admission);
        }
    }

    private static function open(string $name, ?string $writable = null)
    {
        $directory = realpath($writable ?? WRITEPATH);
        $public = realpath(FCPATH);
        if ($directory === false || $public === false || str_starts_with($directory . '/', $public . '/')) {
            throw new RuntimeException('Unsafe write gate directory.');
        }
        // Never unlink these files while any CRM process is running.
        $path = "$directory/.crm-$name.lock";
        $handle = is_link($path) ? false : @fopen($path, 'c+e');
        if ($handle === false) {
            throw new RuntimeException('Write gate unavailable.');
        }
        return $handle;
    }
}

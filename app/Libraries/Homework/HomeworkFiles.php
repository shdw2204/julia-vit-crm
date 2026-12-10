<?php

declare(strict_types=1);

namespace App\Libraries\Homework;

use CodeIgniter\HTTP\Files\UploadedFile;
use DomainException;
use RuntimeException;

final class HomeworkFiles
{
    public const MAX_BYTES = 20 * 1024 * 1024;
    private const TYPES = [
        'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg', 'txt' => 'text/plain',
    ];

    /** @param list<UploadedFile> $uploads */
    public function stage(array $uploads): array
    {
        $uploads = array_values(array_filter($uploads, static fn (UploadedFile $file): bool => $file->getError() !== UPLOAD_ERR_NO_FILE));
        if (count($uploads) > 5) {
            throw new DomainException('За один раз можно прикрепить до пяти файлов.');
        }
        $saved = [];
        try {
            foreach ($uploads as $file) {
                if (! $file->isValid() || $file->hasMoved() || $file->getSize() < 1 || $file->getSize() > self::MAX_BYTES) {
                    throw new DomainException('Файл недоступен или превышает 20 МБ.');
                }
                $ext = strtolower($file->getClientExtension());
                $mime = self::TYPES[$ext] ?? null;
                if ($mime === null || $file->getMimeType() !== $mime || ! $this->validContent($file->getTempName(), $mime)) {
                    throw new DomainException('Допустимы корректные файлы PDF, PNG, JPEG и TXT.');
                }
                $name = preg_replace('/[^\pL\pN ._()\-]/u', '_', $file->getClientName()) ?: 'file.' . $ext;
                $name = mb_substr($name, 0, 170);
                $key = bin2hex(random_bytes(32));
                $size = $file->getSize();
                $file->move($this->directory(), $key);
                $saved[] = ['stored_name' => $key, 'display_name' => $name, 'mime_type' => $mime, 'byte_count' => $size];
                if (! $file->hasMoved() || ! chmod($this->path($key), 0600)) {
                    throw new RuntimeException('Could not secure the stored homework file.');
                }
            }
        } catch (\Throwable $error) {
            $this->discard($saved);
            throw $error;
        }
        return $saved;
    }

    public function discard(array $files): void
    {
        foreach ($files as $file) {
            $path = $this->path($file['stored_name']);
            if (is_file($path) && ! is_link($path)) {
                if (! @unlink($path)) {
                    log_message('error', 'Could not discard an uncommitted homework file.');
                }
            }
        }
    }

    public function path(string $key): string
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $key)) {
            throw new RuntimeException('Invalid homework storage key.');
        }
        return $this->directory() . DIRECTORY_SEPARATOR . $key;
    }

    private function directory(): string
    {
        $writable = realpath(WRITEPATH);
        $public = realpath(FCPATH);
        if ($writable === false || $public === false || $writable === $public
            || str_starts_with($writable . DIRECTORY_SEPARATOR, $public . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Homework storage must be outside the public directory.');
        }
        foreach (['uploads', 'homework'] as $folder) {
            $writable .= DIRECTORY_SEPARATOR . $folder;
            if (is_link($writable) || (! is_dir($writable) && ! @mkdir($writable, 0700) && ! is_dir($writable))
                || realpath($writable) !== $writable) {
                throw new RuntimeException('Unsafe homework storage.');
            }
        }
        return $writable;
    }

    private function validContent(string $path, string $mime): bool
    {
        if ($mime === 'text/plain') {
            $content = file_get_contents($path);
            return $content !== false && mb_check_encoding($content, 'UTF-8')
                && ! preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $content);
        }
        if ($mime === 'application/pdf') {
            $start = file_get_contents($path, false, null, 0, 8);
            $size = filesize($path);
            $end = $size !== false ? file_get_contents($path, false, null, max(0, $size - 1024), 1024) : false;
            return is_string($start) && preg_match('/^%PDF-[12]\.[0-9]$/D', $start)
                && is_string($end) && str_ends_with(rtrim($end), '%%EOF');
        }
        $image = @getimagesize($path);
        return is_array($image) && $image['mime'] === $mime && $image[0] > 0 && $image[1] > 0
            && $image[0] * $image[1] <= 40_000_000;
    }
}

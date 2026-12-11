<?php

declare(strict_types=1);

namespace App\Libraries\System;

use CodeIgniter\HTTP\Files\UploadedFile;
use DomainException;
use RuntimeException;

final class Images
{
    private const TYPES = ['image/png'=>'png','image/jpeg'=>'jpg'];

    public static function stage(UploadedFile $upload): string
    {
        if (! $upload->isValid() || $upload->hasMoved() || $upload->getSize() > 1048576) {
            throw new DomainException('Загрузите PNG или JPEG размером до 1 МБ.');
        }
        $image = @getimagesize($upload->getTempName());
        $ext = self::TYPES[$upload->getMimeType()] ?? null;
        if ($ext === null || $image === false || $image['mime'] !== $upload->getMimeType()
            || $image[0] < 1 || $image[1] < 1 || $image[0] > 2048 || $image[1] > 2048
            || ! in_array(strtolower($upload->getClientExtension()),[$ext,$ext === 'jpg' ? 'jpeg' : 'png'],true)) {
            throw new DomainException('Некорректное изображение.');
        }
        $key = bin2hex(random_bytes(32)).'.'.$ext;
        $upload->move(self::directory(),$key);
        $path = self::path($key);
        if (! $upload->hasMoved() || ! chmod($path,0600)) {
            @unlink($path);
            throw new RuntimeException('Cannot secure image.');
        }
        return $key;
    }

    public static function path(string $key): string
    {
        if (! preg_match('/^[a-f0-9]{64}\.(?:png|jpg)$/D',$key)) {
            throw new DomainException('Изображение недоступно.');
        }
        return self::directory().'/'.$key;
    }

    private static function directory(): string
    {
        $base = realpath(WRITEPATH);
        $public = realpath(FCPATH);
        if ($base === false || $public === false || str_starts_with($base.'/',$public.'/')) {
            throw new RuntimeException('Unsafe image storage.');
        }
        foreach (['uploads','settings-images'] as $name) {
            $base .= '/'.$name;
            if (is_link($base) || (! is_dir($base) && ! @mkdir($base,0700) && ! is_dir($base)) || realpath($base) !== $base) {
                throw new RuntimeException('Unsafe image directory.');
            }
        }
        return $base;
    }
}

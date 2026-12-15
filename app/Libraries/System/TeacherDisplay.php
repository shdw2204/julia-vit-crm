<?php
namespace App\Libraries\System;

use App\Libraries\UserTimeZone;

final class TeacherDisplay
{
    private \DateTimeZone $zone;
    private string $pattern;

    public function __construct(int $actor)
    {
        $db = db_connect();
        $this->zone = UserTimeZone::forUser($db,$actor);
        $format = (new Settings($db))->display($actor);
        $this->pattern = $format['date_format'].' '.$format['time_format'];
    }

    public function time(?string $utc): string
    {
        return $utc ? (new \DateTimeImmutable($utc,new \DateTimeZone('UTC')))->setTimezone($this->zone)->format($this->pattern) : '—';
    }

    public static function size(int $bytes): string
    {
        if ($bytes < 1024) return $bytes.' Б';
        $power = $bytes >= 1073741824 ? 3 : ($bytes >= 1000000 ? 2 : 1);
        return rtrim(rtrim(number_format($bytes / (1024 ** $power),2,',',' '),'0'),',').' '.['Б','КБ','МБ','ГБ'][$power];
    }
}

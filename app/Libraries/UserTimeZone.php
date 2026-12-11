<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use DateTimeZone;
use DomainException;

final class UserTimeZone
{
    public static function names(): array
    {
        return DateTimeZone::listIdentifiers(DateTimeZone::ALL);
    }

    public static function valid(mixed $name): bool
    {
        return is_string($name) && strlen($name) <= 64
            && in_array($name, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);
    }

    public static function legacy(): DateTimeZone
    {
        $settings = (new \App\Libraries\System\Settings(db_connect()))->global();
        $name = $settings['system_timezone'] ?: config(\Config\Calendar::class)->timezone;
        return new DateTimeZone(self::valid($name) ? $name : 'Europe/Moscow');
    }

    public static function forUser(BaseConnection $db, int $userId): DateTimeZone
    {
        $row = $db->table('users')->select('timezone')->where('id', $userId)->get()->getRowArray();
        $name = $row['timezone'] ?? null;
        return self::valid($name) ? new DateTimeZone($name) : self::legacy();
    }

    public static function finance(BaseConnection $db): DateTimeZone
    {
        $row = $db->table('crm_time_settings')->where('id', 1)->get()->getRowArray();
        $name = $row['finance_timezone'] ?? null;
        if (! self::valid($name)) {
            throw new DomainException('Часовой пояс финансового учёта отсутствует или недействителен.');
        }
        return new DateTimeZone($name);
    }
}

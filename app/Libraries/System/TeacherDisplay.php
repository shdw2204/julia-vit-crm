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
        if ($utc === null || !preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2})?$/D', $utc)) return '—';
        try {
            $value = new \DateTimeImmutable($utc,new \DateTimeZone('UTC'));
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) return '—';
            return $value->setTimezone($this->zone)->format($this->pattern);
        } catch (\Exception) {
            return '—';
        }
    }

    /** Display-only patterns; never use for form inputs, UTC storage or sorting. */
    public static function pattern(string $kind = 'datetime'): string
    {
        static $formats = [];
        $actor = (int) session('user_id');
        $f = $formats[$actor] ??= (new Settings(db_connect()))->display($actor);
        $time = $f['time_format'];
        return match ($kind) {
            'date' => $f['date_format'],
            'time' => $time,
            'seconds' => $f['date_format'].' '.($time === 'g:i A' ? 'g:i:s A' : 'H:i:s'),
            default => $f['date_format'].' '.$time,
        };
    }

    public static function device(?string $ua): string
    {
        if (!$ua) return 'Устройство неизвестно';
        $browser = match(true) {
            (bool)preg_match('~Edg(e|A|iOS)?/~i',$ua) => 'Edge',
            str_contains($ua,'SamsungBrowser/') => 'Samsung Internet',
            str_contains($ua,'YaBrowser/') => 'Яндекс Браузер',
            str_contains($ua,'OPR/') => 'Opera',
            (bool)preg_match('~Firefox|FxiOS~i',$ua) => 'Firefox',
            (bool)preg_match('~Chrome|CriOS~i',$ua) => 'Chrome',
            str_contains($ua,'Safari/') => 'Safari',
            default => 'Браузер неизвестен',
        };
        $os = match(true) {
            str_contains($ua,'Android')=>'Android',str_contains($ua,'Windows Phone')=>'Windows Phone',str_contains($ua,'Windows')=>'Windows',
            str_contains($ua,'CrOS')=>'ChromeOS',
            (bool)preg_match('/iPhone|iPad|iPod/',$ua)=>'iOS',str_contains($ua,'Mac OS')=>'macOS',
            str_contains($ua,'Linux')=>'Linux',default=>'ОС неизвестна',
        };
        $kind = preg_match('/iPad|Tablet/i',$ua) ? 'Планшет'
            : (preg_match('/iPhone|iPod|Android.*Mobile|Windows Phone/i',$ua) ? 'Телефон'
            : (preg_match('/Android|Mobile|Mac OS.*Touch/i',$ua) ? 'Тип неизвестен'
            : (in_array($os,['Windows','macOS','Linux','ChromeOS'],true) && $browser!=='Браузер неизвестен' ? 'Компьютер' : 'Тип неизвестен')));
        return implode(' · ',[$browser,$os,$kind]);
    }

    public static function size(int $bytes): string
    {
        if ($bytes < 1024) return $bytes.' Б';
        $power = $bytes >= 1073741824 ? 3 : ($bytes >= 1048576 ? 2 : 1);
        return rtrim(rtrim(number_format($bytes / (1024 ** $power),2,',',' '),'0'),',').' '.['Б','КБ','МБ','ГБ'][$power];
    }
}


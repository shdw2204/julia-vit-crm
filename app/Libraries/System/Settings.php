<?php

declare(strict_types=1);

namespace App\Libraries\System;

use App\Libraries\UserTimeZone;
use CodeIgniter\Database\BaseConnection;
use DomainException;
use Throwable;

final class Settings
{
    public const GLOBAL = [
        'branding'=>['crm_name','project_name','contact_email','contact_details','logo','icon'],
        'display'=>['system_timezone','date_format','time_format'],
        'registration'=>['registration_enabled','registration_recipient'],
        'files'=>['upload_mib'],
        'mail'=>['mail_enabled','mail_host','mail_port','mail_crypto','mail_user','mail_from','mail_name'],
        'integrations'=>['webhook_enabled','payment_available','payment_test','payment_merchant'],
        'security'=>['recovery_limit'],
    ];
    public const PERSONAL = ['profile_name','avatar','display_name','contact_details','personal_timezone','date_format','time_format'];
    public const DEFAULTS = [
        'palette'=>'coffee','mode'=>'light',
        'crm_name'=>'CRM преподавателя','project_name'=>'Julia Vit','contact_email'=>'','contact_details'=>'',
        'system_timezone'=>'','date_format'=>'d.m.Y','time_format'=>'H:i','registration_enabled'=>true,
        'registration_recipient'=>0,'upload_mib'=>20,'mail_enabled'=>true,'mail_host'=>'','mail_port'=>587,
        'mail_crypto'=>'tls','mail_user'=>'','mail_from'=>'','mail_name'=>'','webhook_enabled'=>true,
        'payment_available'=>false,'payment_test'=>true,'payment_merchant'=>'','recovery_limit'=>5,
        'profile_name'=>'','display_name'=>'','personal_timezone'=>'','avatar'=>'','logo'=>'','icon'=>'',
    ];

    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function operator(int $user): bool
    {
        return $user > 0 && $user === filter_var(env('system.operatorId', ''), FILTER_VALIDATE_INT)
            && $this->db->table('users')->where(['id'=>$user,'role'=>'teacher','status'=>'active'])->countAllResults() === 1;
    }

    public function scope(int $id): array
    {
        $row = $this->db->tableExists('system_preferences')
            ? $this->db->table('system_preferences')->where('scope_id',$id)->get()->getRowArray() : null;
        return ['version'=>(int) ($row['version'] ?? 0),
            'values'=>json_decode($row['values_json'] ?? '{}',true,flags: JSON_THROW_ON_ERROR)];
    }

    public function global(): array
    {
        return $this->scope(0)['values'] + self::DEFAULTS;
    }

    public function display(int $actor): array
    {
        $fields = array_flip(['date_format','time_format']);
        return array_intersect_key($this->scope($actor)['values'] + $this->global(),$fields);
    }

    public function registrationEnabledForUpdate(): bool
    {
        return $this->registrationSettingsForUpdate()['registration_enabled'];
    }

    private function registrationSettingsForUpdate(): array
    {
        $row = $this->db->query('SELECT values_json FROM system_preferences WHERE scope_id=0 FOR SHARE')->getRowArray();
        return json_decode($row['values_json'] ?? '{}',true,flags: JSON_THROW_ON_ERROR) + self::DEFAULTS;
    }

    public function registrationOwner(bool $lock = false): ?int
    {
        $settings = $lock ? $this->registrationSettingsForUpdate() : $this->global();
        if (! $settings['registration_enabled']) {
            return null;
        }
        $id = (int) ($settings['registration_recipient'] ?: filter_var(env('registration.teacherOwner',''), FILTER_VALIDATE_INT));
        return $id > 0 && $this->db->table('users')->where(['id'=>$id,'role'=>'teacher','status'=>'active'])->countAllResults() === 1 ? $id : null;
    }

    public function save(int $actor, string $section, int $version, array $input, array $images = []): void
    {
        $personal = in_array($section, ['profile','appearance'], true);
        $scope = $personal ? $actor : 0;
        $fields = match ($section) {
            'profile' => self::PERSONAL,
            'appearance' => ['palette','mode'],
            default => self::GLOBAL[$section] ?? [],
        };
        if ($actor < 1 || $fields === [] || (! $personal && ! $this->operator($actor))) {
            throw new DomainException('Настройка недоступна.');
        }
        $change = [];
        foreach ($fields as $field) {
            if (in_array($field,['avatar','logo','icon'],true)) {
                if (isset($images[$field])) {
                    $change[$field] = $images[$field];
                }
                continue;
            }
            if (array_key_exists($field,$input)) {
                $change[$field] = $this->value($field,$input[$field]);
            }
        }
        $this->db->transBegin();
        try {
            $this->db->query("INSERT INTO system_preferences(scope_id,version,values_json) VALUES (?,0,JSON_OBJECT())
                ON DUPLICATE KEY UPDATE scope_id=scope_id",[$scope]);
            $row = $this->db->query('SELECT version,values_json FROM system_preferences WHERE scope_id=? FOR UPDATE',[$scope])->getRowArray();
            if ((int) $row['version'] !== $version) {
                throw new DomainException('Настройки уже изменились. Откройте страницу заново.');
            }
            $old = json_decode($row['values_json'],true,flags: JSON_THROW_ON_ERROR);
            $next = $change + $old;
            if ($section === 'registration' && ! empty($next['registration_recipient'])) {
                $owner = $this->db->query("SELECT id FROM users WHERE id=? AND role='teacher' AND status='active' FOR SHARE",
                    [$next['registration_recipient']])->getRowArray();
                if ($owner === null) {
                    throw new DomainException('Выберите активного преподавателя.');
                }
            }
            if ($personal && isset($change['personal_timezone'])) {
                $this->db->table('users')->where('id',$actor)->update(['timezone'=>$change['personal_timezone']]);
                unset($next['personal_timezone']);
            }
            $this->db->table('system_preferences')->where('scope_id',$scope)->update([
                'version'=>$version + 1,'values_json'=>json_encode($next,JSON_THROW_ON_ERROR),
            ]);
            (new Events($this->db))->record($scope,$actor,'settings',$section,$scope,
                array_intersect_key($old,$change), $change);
            if (! $this->db->transStatus() || ! $this->db->transCommit()) {
                throw new DomainException('Сохранить настройки не удалось.');
            }
        } catch (Throwable $e) {
            $this->db->transRollback();
            $this->db->resetTransStatus();
            throw $e;
        }
    }

    private function value(string $key, mixed $raw): mixed
    {
        if (! is_string($raw)) {
            throw new DomainException('Проверьте значения полей.');
        }
        $v = trim($raw);
        $limits = ['upload_mib'=>[1,20],'mail_port'=>[1,65535],'registration_recipient'=>[0,PHP_INT_MAX],'recovery_limit'=>[1,10]];
        $allowed = match ($key) {
            'palette' => in_array($v,['coffee','green'],true),
            'mode' => in_array($v,['light','dark'],true),
            'system_timezone','personal_timezone' => UserTimeZone::valid($v),
            'date_format' => in_array($v,['d.m.Y','Y-m-d','d/m/Y'],true),
            'time_format' => in_array($v,['H:i','g:i A'],true),
            'mail_crypto' => in_array($v,['tls','ssl'],true),
            'mail_from','contact_email' => $v === '' || filter_var($v,FILTER_VALIDATE_EMAIL) !== false,
            'mail_host' => preg_match('/^[a-zA-Z0-9.-]{0,253}$/D',$v),
            'crm_name','project_name' => $v !== '' && mb_strlen($v) <= 100,
            default => mb_check_encoding($v,'UTF-8') && mb_strlen($v) <= 255 && ! preg_match('/[\x00-\x1f\x7f]/',$v),
        };
        if (isset($limits[$key])) {
            $number = filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>$limits[$key][0],'max_range'=>$limits[$key][1]]]);
            if ($number !== false) {
                return $number;
            }
            throw new DomainException('Число вне допустимого диапазона.');
        }
        if (is_bool(self::DEFAULTS[$key]) && in_array($v,['0','1'],true)) {
            return $v === '1';
        }
        if (! $allowed || is_bool(self::DEFAULTS[$key])) {
            throw new DomainException('Проверьте формат настроек.');
        }
        return $v;
    }
}

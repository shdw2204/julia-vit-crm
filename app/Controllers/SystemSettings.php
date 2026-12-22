<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\System\Events;
use App\Libraries\System\Mail;
use App\Libraries\System\Security;
use App\Libraries\System\Settings;
use App\Libraries\UserTimeZone;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;

final class SystemSettings extends BaseController
{
    public const SYSTEM_SECTIONS = [
        'branding'=>'Общие','registration'=>'Регистрация','security'=>'Безопасность установки',
        'display'=>'Дата и время','mail'=>'Электронная почта','integrations'=>'Интеграции и платежи','files'=>'Файлы установки',
        'backups'=>'Резервные копии',
    ];

    private function actor(): int
    {
        return (int) session('user_id');
    }

    private function authorize(Settings $settings, string $section): void
    {
        if (! in_array($section,['profile','appearance','account','audit','storage'],true)
            && (! isset(self::SYSTEM_SECTIONS[$section]) || ! $settings->operator($this->actor()))) {
            throw PageNotFoundException::forPageNotFound();
        }
    }

    public function show(string $section = 'profile')
    {
        $db = db_connect();
        $settings = new Settings($db);
        $actor = $this->actor();
        $this->authorize($settings,$section);
        $operator = $settings->operator($actor);
        $scope = $settings->scope(in_array($section,['profile','appearance'],true) ? $actor : 0);
        $values = $scope['values'] + Settings::DEFAULTS;
        if ($section === 'profile') {
            $values['personal_timezone'] = UserTimeZone::forUser($db,$actor)->getName();
        }
        $sections = ['profile'=>'Профиль','appearance'=>'Внешний вид','account'=>'Пароль и сеансы','audit'=>'Журнал действий','storage'=>'Мои файлы'];
        if ($operator) {
            $sections += self::SYSTEM_SECTIONS;
        }
        $audit = null;
        if ($section === 'audit') {
            $audit = (new \App\Libraries\System\Audit($db))->page($actor,session('user_role') === 'teacher',$operator,$this->request->getGet());
        }
        $files = $section === 'storage' ? (new \App\Libraries\System\FileCatalog($db))->page($actor,session('user_role') === 'teacher',$this->request->getGet()) : null;
        return view('system/settings', [
            'pageTitle'=>'Настройки','section'=>$section,'sections'=>$sections,'values'=>$values,'version'=>$scope['version'],
            'fields'=>$section === 'profile' ? Settings::PERSONAL : (Settings::GLOBAL[$section] ?? []),
            'sessions'=>$section === 'account' ? (new Security($db))->sessions($actor,session_id()) : [],
            'audit'=>$audit,'files'=>$files,'operator'=>$operator,'zones'=>UserTimeZone::names(),
            'backups'=>$section === 'backups' ? $db->table('system_backups')->orderBy('id','DESC')->get(50)->getResultArray() : [],
            'externalStatus'=>$section === 'integrations' ? $db->table('notification_delivery_log l')
                ->select('l.occurred_at,l.outcome')->join('notification_deliveries d','d.id=l.delivery_id')
                ->where('d.channel','external')->whereIn('l.outcome',['sent','failed','retry','uncertain'])
                ->orderBy('l.id','DESC')->get(1)->getRowArray() : null,
            'registrationOpen'=>$section === 'registration' && $settings->registrationOwner() !== null,
        ]);
    }

    public function save(string $section)
    {
        $db = db_connect();
        $settings = new Settings($db);
        $this->authorize($settings,$section);
        $actor = $this->actor();
        $input = $this->request->getPost();
        try {
            if ($section === 'account') {
                $security = new Security($db);
                if (($input['action'] ?? '') === 'revoke') {
                    $security->revoke($actor,(int) ($input['session'] ?? 0),session_id());
                } else {
                    if (! $security->allow('password_change',$this->request->getIPAddress(),(string) $actor)) {
                        throw new DomainException('Лимит попыток смены пароля исчерпан.');
                    }
                    $security->changePassword($actor,(string) ($input['current'] ?? ''),(string) ($input['next'] ?? ''),
                        (string) ($input['confirmation'] ?? ''),session_id());
                }
            } elseif ($section === 'mail' && ($input['action'] ?? '') === 'test') {
                $address = (string) ($input['address'] ?? '');
                if ($address === '' || ! hash_equals((string) env('system.testMailRecipient',''),$address)
                    || ! filter_var($address,FILTER_VALIDATE_EMAIL)) {
                    throw new DomainException('Укажите разрешённый адрес проверки.');
                }
                if (! (new Security($db))->allow('mail_test',$this->request->getIPAddress(),$address)) {
                    throw new DomainException('Лимит тестовых отправок исчерпан.');
                }
                $result = (new Mail())->send($address,'Проверка почты CRM','Тестовое сообщение CRM.');
                (new Events($db))->record(0,$actor,'integration','mail_test',null,null,['result'=>$result]);
                if ($result !== 'sent') {
                    throw new DomainException('Доставку подтвердить не удалось.');
                }
            } elseif ($section === 'backups') {
                (new \App\Libraries\System\BackupQueue($db))->request($actor);
            } else {
                $images = [];
                try {
                    foreach ($section === 'profile' ? ['avatar'] : ($section === 'branding' ? ['logo','icon'] : []) as $field) {
                        $file = $this->request->getFile($field);
                        if ($file !== null && $file->getError() !== UPLOAD_ERR_NO_FILE) {
                            $images[$field] = \App\Libraries\System\Images::stage($file);
                        }
                    }
                    $settings->save($actor,$section,(int) ($input['version'] ?? -1),$input,$images);
                } catch (\Throwable $e) {
                    foreach ($images as $key) {
                        @unlink(\App\Libraries\System\Images::path($key));
                    }
                    throw $e;
                }
            }
            return redirect()->to(site_url('settings/'.$section))->with('success','Операция выполнена.');
        } catch (DomainException $error) {
            return redirect()->to(site_url('settings/'.$section))->with('error',$error->getMessage());
        }
    }

    public function export()
    {
        $user = $this->actor();
        $db = db_connect();
        $out = fopen('php://temp/maxmemory:1048576','w+b');
        $audit = new \App\Libraries\System\Audit($db);
        $audit->csv($out,$user,session('user_role') === 'teacher',(new Settings($db))->operator($user),$this->request->getGet());
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);
        return $this->response->setHeader('Content-Type','text/csv; charset=utf-8')
            ->setHeader('Content-Disposition','attachment; filename="crm-audit.csv"')->setHeader('Cache-Control','private, no-store')->setBody($csv);
    }

    public function image(string $kind)
    {
        $settings = new Settings(db_connect());
        $values = match ($kind) {
            'logo','icon'=>$settings->global(),
            'avatar'=>$settings->scope($this->actor())['values'],
            default=>[],
        };
        try {
            $path = \App\Libraries\System\Images::path($values[$kind] ?? '');
            if (! is_file($path) || is_link($path)) {
                throw new DomainException('Invalid image.');
            }
        } catch (DomainException) {
            throw PageNotFoundException::forPageNotFound();
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw PageNotFoundException::forPageNotFound();
        }
        if ($kind === 'avatar') {
            $actor = $this->actor();
            (new Events(db_connect()))->record($actor,$actor,'files','downloaded',null,null,
                ['source'=>'avatar','sha256'=>hash('sha256',$bytes),'byte_count'=>strlen($bytes)]);
        }
        return $this->response->setContentType(str_ends_with($path,'.png') ? 'image/png' : 'image/jpeg')
            ->setHeader('X-Content-Type-Options','nosniff')->setHeader('Cache-Control','private, no-store')->setBody($bytes);
    }

    public function backup(int $id)
    {
        $db = db_connect();
        $this->authorize(new Settings($db),'backups');
        try {
            $path = (new \App\Libraries\System\BackupQueue($db))->download($this->actor(),$id);
        } catch (DomainException $error) {
            return $this->response->setStatusCode(409)->setBody(esc($error->getMessage()));
        }
        return $this->response->download($path,null)->setFileName("crm-$id.tar.gpg")
            ->setHeader('Cache-Control','private, no-store')->setHeader('X-Content-Type-Options','nosniff');
    }
}

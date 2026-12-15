<?php

declare(strict_types=1);

namespace App\Libraries\System;

use App\Libraries\Notifications\NotificationStore;
use CodeIgniter\Database\BaseConnection;
use DomainException;

final class Security
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function allow(string $kind, string $address, string $email = ''): bool
    {
        if (! $this->db->tableExists('auth_recovery_limits')) {
            return true;
        }
        $limit = (new Settings($this->db))->global()['recovery_limit'];
        $window = intdiv(time(),900) * 900;
        return (new NotificationStore($this->db))->transaction(function () use ($kind,$address,$email,$limit,$window): bool {
            $buckets = [hash('sha256',"$kind:ip:$address") => $limit * 5];
            if ($email !== '') {
                $buckets[hash('sha256',"$kind:account:$email")] = $limit;
            }
            $allowed = true;
            foreach ($buckets as $key=>$maximum) {
                $this->db->query('INSERT INTO auth_recovery_limits(bucket,window_start,hits) VALUES (UNHEX(?),?,1)
                    ON DUPLICATE KEY UPDATE hits=LEAST(hits+1,1000)',[$key,$window]);
                $row = $this->db->query('SELECT hits FROM auth_recovery_limits WHERE bucket=UNHEX(?) AND window_start=?',[$key,$window])->getRowArray();
                $allowed = $allowed && (int) $row['hits'] <= $maximum;
            }
            $this->db->query('DELETE FROM auth_recovery_limits WHERE window_start < ? LIMIT 1000',[$window-86400]);
            return $allowed;
        });
    }

    public function changePassword(int $user, string $current, string $next, string $confirmation, string $session): void
    {
        if (strlen($current)>255 || strlen($next)<10 || strlen($next)>72 || ! hash_equals($next,$confirmation)
            || str_contains($next,"\0") || hash_equals($next,$current)) {
            throw new DomainException('Укажите другой пароль длиной от 10 до 72 байт и повторите его.');
        }
        $store = new NotificationStore($this->db);
        $store->transaction(function () use ($user,$current,$next,$session,$store): void {
            $account = $this->db->query("SELECT password_hash FROM users WHERE id=? AND status='active' FOR UPDATE",[$user])->getRowArray();
            if ($account === null || ! password_verify($current,$account['password_hash'])) {
                throw new DomainException('Текущий пароль неверен.');
            }
            $now = gmdate('Y-m-d H:i:s');
            $this->db->table('users')->where('id',$user)->update(['password_hash'=>password_hash($next,PASSWORD_DEFAULT)]);
            $this->db->table('user_sessions')->where(['user_id'=>$user,'revoked_at'=>null])
                ->where('session_token_hash !=',hash('sha256',$session))->update(['revoked_at'=>$now]);
            $this->db->table('auth_tokens')->where(['user_id'=>$user,'consumed_at'=>null])->whereIn('purpose',['password_reset','teacher_email_otp'])
                ->update(['consumed_at'=>$now]);
            (new Events($this->db))->record($user,$user,'security','password_changed');
            $store->publish([$user],bin2hex(random_bytes(16)),'security','Пароль изменён',
                'Остальные сеансы завершены.',critical:true);
        });
    }

    public function sessions(int $user, string $current): array
    {
        $rows = $this->db->query('SELECT id,created_at,ip_address,user_agent,last_seen_at,expires_at,session_token_hash=? AS is_current
            FROM user_sessions WHERE user_id=? AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP()
            ORDER BY id DESC LIMIT 100',[hash('sha256',$current),$user])->getResultArray();
        return $rows;
    }

    public function revoke(int $user, int $id, string $session): void
    {
        (new NotificationStore($this->db))->transaction(function () use ($user,$id,$session): void {
            $this->db->table('user_sessions')->where(['id'=>$id,'user_id'=>$user,'revoked_at'=>null])
                ->where('session_token_hash !=',hash('sha256',$session))->update(['revoked_at'=>gmdate('Y-m-d H:i:s')]);
            if ($this->db->affectedRows() !== 1) {
                throw new DomainException('Сеанс недоступен.');
            }
            (new Events($this->db))->record($user,$user,'security','session_revoked',$id);
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Libraries\Feedback;

use App\Libraries\Notifications\NotificationEvents;
use App\Libraries\Notifications\NotificationStore;
use App\Libraries\Progress\ProgressScore;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;
use RuntimeException;

final class FeedbackService
{
    private readonly FeedbackRead $read;
    private readonly NotificationStore $notifications;

    public const REVIEW_FIELDS = ['liked'=>'Что понравилось', 'difficulty'=>'Что вызвало сложности', 'suggestions'=>'Предложения и пожелания'];
    public const RECOMMENDATION_FIELDS = ['strengths'=>'Сильные стороны', 'focus'=>'Области, требующие внимания', 'next'=>'Дальнейшая работа'];

    public function __construct(private readonly BaseConnection $db)
    {
        $this->read = new FeedbackRead($db);
        $this->notifications = new NotificationStore($db);
    }

    private function text(mixed $value, int $limit = 4000, bool $required = false): string
    {
        if ($value !== null && ! is_string($value)) {
            throw new DomainException('Ожидалось текстовое поле.');
        }
        $text = trim($value ?? '');
        if (! mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > $limit || ($required && $text === '')) {
            throw new DomainException("Проверьте текстовое поле. Допустимо до $limit символов.");
        }
        return $text;
    }

    private function version(mixed $value): int
    {
        if (! is_string($value) || ! preg_match('/^[1-9][0-9]{0,9}$/D', $value)) {
            throw new DomainException('Откройте свежую версию обсуждения.');
        }
        return (int) $value;
    }

    private function insert(string $table, array $data): int
    {
        if (! $this->db->table($table)->insert($data)) {
            throw new RuntimeException('Could not insert feedback record.');
        }
        return (int) $this->db->insertID();
    }

    private function update(string $table, array $key, array $data): void
    {
        if (! $this->db->table($table)->where($key)->update($data)) {
            throw new RuntimeException('Could not update feedback record.');
        }
    }

    private function log(int $thread, int $user, ?int $message, string $action, ?array $before, array $after, string $now): void
    {
        $this->insert('feedback_history', [
            'thread_id'=>$thread, 'actor_id'=>$user, 'message_id'=>$message, 'action'=>$action,
            'before_state'=>$before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_state'=>json_encode($after, JSON_THROW_ON_ERROR), 'occurred_at'=>$now,
        ]);
    }

    private function once(int $user, mixed $key, array $payload, callable $work): int
    {
        if (! is_string($key) || ! preg_match('/^[a-f0-9]{32}$/D', $key)) {
            throw new DomainException('Форма устарела. Откройте её заново.');
        }
        $fingerprint = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        return $this->notifications->transaction(function () use ($user, $key, $fingerprint, $work): int {
            if (! $this->db->query('INSERT INTO feedback_requests (actor_id,request_key,fingerprint) VALUES (?,?,?)
                ON DUPLICATE KEY UPDATE request_key=request_key', [$user,$key,$fingerprint])) {
                throw new RuntimeException('Could not reserve feedback request.');
            }
            $saved = $this->db->query('SELECT fingerprint,thread_id FROM feedback_requests WHERE actor_id=? AND request_key=? FOR UPDATE',
                [$user,$key])->getRowArray();
            if (! hash_equals($saved['fingerprint'], $fingerprint)) {
                throw new DomainException('Ключ формы уже был использован для другого запроса.');
            }
            if ($saved['thread_id'] !== null) {
                return (int) $saved['thread_id'];
            }
            $thread = $work(gmdate('Y-m-d H:i:s'));
            $this->update('feedback_requests', ['actor_id'=>$user, 'request_key'=>$key], ['thread_id'=>$thread]);
            return $thread;
        });
    }

    public function create(int $user, bool $teacher, int $participant, array $input): int
    {
        $role = $teacher ? 'teacher' : 'student';
        $body = $this->text($input['body'] ?? null, 4000, true);
        $details = [];
        foreach (array_keys($participant > 0 ? self::REVIEW_FIELDS : self::RECOMMENDATION_FIELDS) as $field) {
            $details[$field] = $this->text($input[$field] ?? null, 1500);
        }
        if ($participant > 0) {
            $category = 'lesson';
            $details += ProgressScore::parse($input['scale'] ?? null, $input['score'] ?? null, $input['max_score'] ?? null);
            $preparation = 0;
        } else {
            if (! $teacher) {
                throw PageNotFoundException::forPageNotFound();
            }
            $category = $input['category'] ?? null;
            if (! is_string($category) || $category === 'lesson' || ! isset(FeedbackRead::CATEGORIES[$category])) {
                throw new DomainException('Выберите категорию рекомендации.');
            }
            $preparation = $this->version($input['preparation_id'] ?? null);
        }

        return $this->once($user, $input['request_key'] ?? null, ['create',$role,$participant,$category,$preparation,$body,$details],
            function (string $now) use ($user, $teacher, $role, $participant, $category, $preparation, $body, $details): int {
                if ($participant > 0) {
                    $target = $this->read->lessons($user, $teacher, $participant, true, true)[0]
                        ?? throw PageNotFoundException::forPageNotFound();
                    $existing = $this->db->query('SELECT id FROM feedback_threads WHERE participant_id=? AND origin=? FOR UPDATE',
                        [$participant,$role])->getRowArray();
                    if ($existing !== null) {
                        throw new DomainException('Отзыв уже сохранён. Откройте его в истории занятия.');
                    }
                } else {
                    $target = $this->db->query('SELECT p.id AS preparation_id,p.student_id,p.created_by AS teacher_id,s.user_id AS student_user
                        FROM preparations p JOIN students s ON s.id=p.student_id WHERE p.id=? AND p.created_by=? AND s.created_by=p.created_by FOR SHARE',
                        [$preparation,$user])->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
                    $membership = $this->db->table('group_memberships')->select('group_id')
                        ->where(['preparation_id'=>$preparation, 'status'=>'active'])->orderBy('joined_at','DESC')
                        ->orderBy('id','DESC')->get(1)->getRowArray();
                    $target['group_id'] = $membership['group_id'] ?? null;
                }
                $waiting = $teacher ? 'student' : 'teacher';
                $thread = $this->insert('feedback_threads', [
                    'teacher_id'=>$target['teacher_id'], 'student_id'=>$target['student_id'],
                    'preparation_id'=>$target['preparation_id'], 'group_id'=>$target['group_id'],
                    'participant_id'=>$participant ?: null, 'category'=>$category, 'origin'=>$role,
                    'waiting_for'=>$waiting, 'created_at'=>$now, 'updated_at'=>$now,
                ]);
                $message = $this->insert('feedback_messages', [
                    'thread_id'=>$thread, 'author_id'=>$user, 'author_role'=>$role, 'body'=>$body,
                    'details'=>json_encode($details, JSON_THROW_ON_ERROR), 'created_at'=>$now,
                ]);
                $this->log($thread,$user,$message,'created',null,[
                    'category'=>$category,'body'=>$body,'details'=>$details,'waiting_for'=>$waiting,
                ],$now);
                $this->notify($target,$teacher,$thread,$message,$category === 'lesson' ? $role . '_review' : 'recommendation');
                return $thread;
            });
    }

    public function change(int $user, bool $teacher, int $thread, string $action, int $message, array $input): int
    {
        $role = $teacher ? 'teacher' : 'student';
        $body = $action === 'processed' ? '' : $this->text($input['body'] ?? null, 4000, true);
        $version = $action === 'edited' ? $this->version($input['version'] ?? null) : null;
        return $this->once($user,$input['request_key'] ?? null,[$action,$role,$thread,$message,$version,$body],
            function (string $now) use ($user, $teacher, $role, $thread, $action, $message, $body, $version): int {
                $target = $this->read->thread($user, $teacher, $thread, true);
                if ($action === 'edited') {
                    $old = $this->db->table('feedback_messages')->where(['id'=>$message,'thread_id'=>$thread,'author_id'=>$user,
                        'author_role'=>$role])->get()->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
                    if ((int) $old['version'] !== $version) {
                        throw new DomainException('Сообщение уже изменилось. Откройте обсуждение заново.');
                    }
                    if ($old['body'] !== $body) {
                        $next = ['body'=>$body,'version'=>$version + 1,'edited_at'=>$now];
                        $this->update('feedback_messages',['id'=>$message],$next);
                        $this->log($thread,$user,$message,$action,['body'=>$old['body'],'version'=>$version],$next,$now);
                        $this->update('feedback_threads',['id'=>$thread],['updated_at'=>$now]);
                    }
                    return $thread;
                }

                $before = ['waiting_for'=>$target['waiting_for'],'processed_at'=>$target['processed_at']];
                if ($action === 'processed' && $teacher) {
                    if ($before['processed_at'] === null) {
                        $after = ['waiting_for'=>null,'processed_at'=>$now];
                        $this->update('feedback_threads',['id'=>$thread],$after + ['updated_at'=>$now]);
                        $this->log($thread,$user,null,$action,$before,$after,$now);
                    }
                    return $thread;
                }
                if ($action !== 'replied') {
                    throw PageNotFoundException::forPageNotFound();
                }
                $reply = $this->insert('feedback_messages', ['thread_id'=>$thread,'author_id'=>$user,'author_role'=>$role,
                    'body'=>$body,'created_at'=>$now]);
                $after = ['waiting_for'=>$teacher ? 'student' : 'teacher','processed_at'=>null];
                $this->update('feedback_threads',['id'=>$thread],$after + ['updated_at'=>$now]);
                $this->log($thread,$user,$reply,$action,$before,$after + ['body'=>$body],$now);
                $this->notify($target,$teacher,$thread,$reply,'reply');
                return $thread;
            });
    }

    private function notify(array $target, bool $teacher, int $thread, int $message, string $event): void
    {
        (new NotificationEvents($this->notifications))->feedback(
            (int) ($teacher ? $target['student_user'] : $target['teacher_id']),$thread,$message,$event,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Libraries\Progress;

use App\Libraries\Ownership;

use App\Libraries\Calendar\Schedule;
use App\Libraries\Notifications\NotificationEvents;
use App\Libraries\Notifications\NotificationStore;
use App\Libraries\UserTimeZone;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;
use RuntimeException;
use Throwable;

final class ProgressService
{
    private const FIELDS = ['preparation_id', 'student_id', 'group_id', 'lesson_id', 'title', 'scale',
        'score', 'max_score', 'comment', 'strengths', 'focus', 'assessed_at', 'version'];

    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function result(int $teacher, int $id, bool $lock = false): array
    {
        return $this->db->query(
            'SELECT r.*,s.full_name FROM progress_results r JOIN preparations p ON p.id=r.preparation_id
             JOIN students s ON s.id=r.student_id WHERE r.id=? AND r.teacher_id=? AND p.created_by=? AND s.created_by=p.created_by' . ($lock ? ' FOR UPDATE' : ''),
            [$id, $teacher, $teacher],
        )->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
    }

    public function history(int $teacher, int $id): array
    {
        $this->result($teacher, $id);
        return $this->db->table('progress_history h')->select('h.*,u.email AS actor_email')
            ->join('users u', 'u.id=h.actor_id')->where('h.result_id', $id)->orderBy('h.version', 'DESC')->get()->getResultArray();
    }

    public function preparations(int $teacher): array
    {
        return $this->db->table('preparations p')->select('p.id,p.student_id,p.format,p.exam_year,d.name AS direction,s.full_name,sub.name AS subject')
            ->join('directions d','d.id=p.direction_id')->join('students s', 's.id=p.student_id')->join('subjects sub', 'sub.id=p.subject_id')
            ->where(Ownership::preparation('p',$teacher),null,false)->orderBy('s.full_name')->orderBy('p.id')->get()->getResultArray();
    }

    public function studentName(int $teacher, int $student): string
    {
        $row = $this->db->table('preparations p')->select('s.full_name')->join('students s', 's.id=p.student_id')
            ->where(Ownership::preparation('p',$teacher),null,false)->where('p.student_id',$student)->get(1)->getRowArray();
        return $row['full_name'] ?? throw PageNotFoundException::forPageNotFound();
    }

    private function integer(mixed $value): int
    {
        if (($value === null || $value === '')) {
            return 0;
        }
        if ((! is_string($value) && ! is_int($value)) || ! preg_match('/^[0-9]{1,18}$/D', (string) $value)) {
            throw new DomainException('Некорректный идентификатор или версия.');
        }
        return (int) $value;
    }

    private function text(mixed $value, int $length, bool $required = false): string
    {
        if ($value !== null && ! is_string($value)) {
            throw new DomainException('Ожидалось текстовое поле.');
        }
        $text = trim($value ?? '');
        if (! mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > $length || ($required && $text === '')) {
            throw new DomainException("Проверьте текстовое поле. Допустимо до $length символов.");
        }
        return $text;
    }

    private function group(int $preparation, int $student, ?int $lesson, string $at): ?int
    {
        if ($lesson !== null) {
            $row = $this->db->query(
                "SELECT e.group_id,e.starts_at,e.ends_at FROM calendar_entries e JOIN calendar_participants c ON c.entry_id=e.id
                 WHERE e.id=? AND e.type='lesson' AND e.status='confirmed' AND c.preparation_id=? AND c.student_id=?",
                [$lesson, $preparation, $student],
            )->getRowArray();
            if ($row === null || $at < $row['starts_at'] || $at > $row['ends_at']) {
                throw new DomainException('Укажите подтверждённое занятие этой подготовки и время результата в пределах занятия.');
            }
            return $row['group_id'] === null ? null : (int) $row['group_id'];
        }
        $row = $this->db->query(
            'SELECT group_id FROM group_memberships WHERE preparation_id=? AND student_id=? AND joined_at<=?
             AND (left_at IS NULL OR left_at>?) ORDER BY joined_at DESC,id DESC LIMIT 1',
            [$preparation, $student, $at, $at],
        )->getRowArray();
        return $row === null ? null : (int) $row['group_id'];
    }

    public function save(int $teacher, ?int $id, array $input): int
    {
        $key = $input['request_key'] ?? null;
        if (! is_string($key) || ! preg_match('/^[a-f0-9]{32}$/D', $key)) {
            throw new DomainException('Форма устарела. Откройте её заново.');
        }
        $prepId = $this->integer($input['preparation_id'] ?? null);
        $version = $this->integer($input['version'] ?? null);
        if ($id === null && $version !== 0) {
            throw new DomainException('Версия нового результата должна быть нулевой.');
        }
        $localDate = $this->text($input['assessed_at'] ?? null, 16, true);
        $zone = UserTimeZone::forUser($this->db, $teacher);
        $stored = $id === null ? null : $this->result($teacher, $id)['assessed_at'];
        $assessed = $stored !== null && Schedule::fromUtc($stored, $zone)->format('Y-m-d\TH:i') === $localDate
            ? $stored
            : Schedule::utc(Schedule::localDateTime($localDate, $zone));
        if ($assessed > gmdate('Y-m-d H:i:s')) {
            throw new DomainException('Дата результата не может быть в будущем.');
        }
        $lesson = $this->integer($input['lesson_id'] ?? null) ?: null;
        $data = ProgressScore::parse($input['scale'] ?? null, $input['score'] ?? null, $input['max_score'] ?? null) + [
            'title' => $this->text($input['title'] ?? null, 180, true),
            'comment' => $this->text($input['comment'] ?? null, 4000),
            'strengths' => $this->text($input['strengths'] ?? null, 2000),
            'focus' => $this->text($input['focus'] ?? null, 2000),
            'lesson_id' => $lesson, 'assessed_at' => $assessed,
        ];
        $reason = $this->text($input['reason'] ?? null, 500);
        $fingerprint = hash('sha256', json_encode([$id, $prepId, $version, $data, $reason], JSON_THROW_ON_ERROR));
        if (! $this->db->transBegin()) {
            throw new RuntimeException('Cannot start a progress transaction.');
        }
        try {
            $this->write(
                'INSERT INTO progress_requests (actor_id,request_key,fingerprint) VALUES (?,?,?)
                 ON DUPLICATE KEY UPDATE request_key=request_key',
                [$teacher, $key, $fingerprint],
            );
            $saved = $this->db->query(
                'SELECT fingerprint,result_id FROM progress_requests WHERE actor_id=? AND request_key=? FOR UPDATE',
                [$teacher, $key],
            )->getRowArray();
            if (! hash_equals($saved['fingerprint'], $fingerprint)) {
                throw new DomainException('Ключ формы уже был использован для другого запроса.');
            }
            if ($saved['result_id'] !== null) {
                $savedId = (int) $saved['result_id'];
                $this->result($teacher, $savedId);
                $this->commit();
                return $savedId;
            }
            $old = $id === null ? null : $this->result($teacher, $id, true);
            if ($old !== null && ($version !== (int) $old['version'] || $prepId !== (int) $old['preparation_id'])) {
                throw new DomainException('Результат уже изменился или подготовка указана неверно. Откройте запись заново.');
            }
            $ownership = new Ownership($this->db);
            $ownership->requirePreparation($prepId,$teacher);
            if ($lesson !== null) {
                $ownership->requireLesson($lesson,$teacher);
            }
            $prep = $this->db->query('SELECT student_id FROM preparations WHERE id=? AND created_by=? FOR SHARE',
                [$prepId, $teacher])->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
            $student = (int) $prep['student_id'];
            $nextVersion = $version + 1;
            $group = $old !== null && $assessed === $old['assessed_at'] && $lesson === ($old['lesson_id'] === null ? null : (int) $old['lesson_id'])
                ? $old['group_id']
                : $this->group($prepId, $student, $lesson, $assessed);
            $values = $data + ['teacher_id' => $teacher, 'preparation_id' => $prepId, 'student_id' => $student,
                'group_id' => $group, 'version' => $nextVersion];
            $changed = $id === null
                ? $this->db->table('progress_results')->insert($values)
                : $this->db->table('progress_results')->where('id', $id)->update($values);
            if (! $changed) {
                throw new RuntimeException('Could not write progress result.');
            }
            $id ??= (int) $this->db->insertID();
            $snapshot = array_intersect_key($values, array_flip(self::FIELDS));
            $this->write(
                'INSERT INTO progress_history (result_id,actor_id,version,before_state,after_state,reason,occurred_at) VALUES (?,?,?,?,?,?,?)',
                [$id, $teacher, $nextVersion, $old === null ? null : json_encode(array_intersect_key($old, array_flip(self::FIELDS)), JSON_THROW_ON_ERROR),
                    json_encode($snapshot, JSON_THROW_ON_ERROR), $reason === '' ? null : $reason, gmdate('Y-m-d H:i:s')],
            );
            $this->write('UPDATE progress_requests SET result_id=? WHERE actor_id=? AND request_key=?', [$id, $teacher, $key]);
            (new NotificationEvents(new NotificationStore($this->db)))->assessment($student, $id, $nextVersion);
            $this->commit();
            return $id;
        } catch (Throwable $error) {
            $this->db->transRollback();
            $this->db->resetTransStatus();
            throw $error;
        }
    }

    private function write(string $sql, array $bindings): void
    {
        if ($this->db->query($sql, $bindings) === false) {
            throw new RuntimeException('Progress write failed.');
        }
    }

    private function commit(): void
    {
        if (! $this->db->transStatus() || ! $this->db->transCommit()) {
            throw new RuntimeException('Cannot commit progress transaction.');
        }
    }
}

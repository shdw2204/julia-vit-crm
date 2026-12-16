<?php

declare(strict_types=1);

namespace App\Libraries\Homework;

use App\Libraries\Ownership;
use App\Libraries\Calendar\Schedule;
use App\Libraries\Notifications\NotificationEvents;
use App\Libraries\Notifications\NotificationStore;
use App\Libraries\UserTimeZone;
use App\Libraries\ListPage;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;
use RuntimeException;
use Throwable;

final class HomeworkService
{
    public const STATES = [
        'draft' => 'Черновик', 'published' => 'Опубликовано', 'assigned' => 'Назначено',
        'in_progress' => 'Выполняется', 'submitted' => 'Отправлено на проверку',
        'returned' => 'Возвращено на доработку', 'accepted' => 'Принято',
        'overdue' => 'Просрочено', 'cancelled' => 'Отменено', 'archived' => 'В архиве',
    ];
    private readonly HomeworkFiles $files;

    public function __construct(public readonly BaseConnection $db)
    {
        $this->files = new HomeworkFiles($db);
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private function transaction(callable $change, array $files = []): mixed
    {
        $commitStarted = false;
        try {
            if (! $this->db->transBegin()) {
                throw new RuntimeException('Cannot start homework transaction.');
            }
            $result = $change();
            if (! $this->db->transStatus()) {
                throw new RuntimeException('Homework transaction contains a failed write.');
            }
            $commitStarted = true;
            if (! $this->db->transCommit()) {
                throw new RuntimeException('Cannot confirm homework transaction commit.');
            }
            return $result;
        } catch (Throwable $error) {
            $this->db->transRollback();
            $this->db->resetTransStatus();
            if (! $commitStarted) {
                $this->files->discard($files);
            } elseif ($files !== []) {
                // A disconnected client may not know whether COMMIT succeeded.
                log_message('error', 'Homework commit outcome unknown. Retain the files for reconciliation.');
            }
            throw $error;
        }
    }

    private function put(string $table, array $values): int
    {
        if (! $this->db->table($table)->insert($values)) {
            throw new RuntimeException('Homework insert failed.');
        }
        return (int) $this->db->insertID();
    }

    private function update(string $table, int $id, array $values): void
    {
        if (! $this->db->table($table)->where('id', $id)->update($values)) {
            throw new RuntimeException('Homework update failed.');
        }
    }

    private function record(int $assignment, int $actor, string $action, ?int $recipient = null, array $details = []): void
    {
        $this->put('homework_history', [
            'assignment_id' => $assignment, 'recipient_id' => $recipient, 'actor_id' => $actor,
            'action' => $action, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'occurred_at' => $this->now(),
        ]);
    }

    private function notify(array $task, array $work, string $event, string $title, bool $teacher = false, ?string $deadline = null): void
    {
        (new NotificationEvents(new NotificationStore($this->db)))->homework(
            (int) $work['student_id'], (int) $task['teacher_id'], (int) $task['id'], (int) $work['id'], $event, $title, $teacher, $deadline,
        );
    }

    private function text(mixed $value, int $limit, bool $required = false): string
    {
        if ($value !== null && ! is_string($value)) {
            throw new DomainException('Ожидалось текстовое поле.');
        }
        $text = trim($value ?? '');
        if (($required && $text === '') || ! mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > $limit) {
            throw new DomainException("Проверьте текстовое поле. Допустимо до $limit символов.");
        }
        return $text;
    }

    private function materialUrl(mixed $value): ?string
    {
        $url = $this->text($value, 4096);
        if ($url === '') {
            return null;
        }
        $parts = parse_url($url);
        if (! filter_var($url, FILTER_VALIDATE_URL) || empty($parts['host'])
            || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || str_contains($url, '\\')
            || preg_match('/[\x00-\x20\x7f<>"{}]|%(?![0-9a-f]{2})/i', $url)) {
            throw new DomainException('Укажите корректную ссылку на материал с http:// или https://.');
        }
        return $url;
    }

    private function ids(mixed $values): array
    {
        if (! is_array($values) || count($values) > 100) {
            throw new DomainException('Выберите до ста подготовок или групп.');
        }
        $ids = [];
        foreach ($values as $value) {
            $id = $this->number($value);
            if ($id === 0) {
                throw new DomainException('Некорректный идентификатор назначения.');
            }
            $ids[$id] = $id;
        }
        return array_values($ids);
    }

    private function number(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if ((! is_string($value) && ! is_int($value)) || ! preg_match('/^[0-9]{1,18}$/D', (string) $value)) {
            throw new DomainException('Некорректный идентификатор или версия.');
        }
        return (int) $value;
    }

    private function checkVersion(array $row, mixed $version): void
    {
        if ($this->number($version) !== (int) $row['version']) {
            throw new DomainException('Запись уже изменилась. Откройте её заново.');
        }
    }

    public function teacherTask(int $teacher, int $assignment, bool $lock = false): array
    {
        return $this->db->query(
            'SELECT a.* FROM homework_assignments a WHERE a.id=? AND ' . Ownership::homework('a',$teacher) . ($lock ? ' FOR UPDATE OF a' : ''),
            [$assignment],
        )->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
    }

    public function rosterOptions(int $teacher): array
    {
        $preparations = $this->db->table('preparations p')->select('p.id,p.format,p.exam_year,d.name AS direction,s.full_name,s.id AS student_id,sub.name AS subject')
            ->join('students s', 's.id=p.student_id')->join('subjects sub', 'sub.id=p.subject_id')->join('directions d','d.id=p.direction_id')
            ->where(['p.created_by' => $teacher, 'p.status' => 'active', 's.status' => 'active'])
            ->where(Ownership::preparation('p',$teacher),null,false)
            ->orderBy('s.full_name')->orderBy('p.id')->get()->getResultArray();
        $groupScope = Ownership::group('g',$teacher);
        $groups = $this->db->query(<<<SQL
SELECT g.id,g.name
FROM student_groups g
WHERE g.status IN ('forming','active') AND ($groupScope)
AND EXISTS (
    SELECT 1 FROM group_memberships m JOIN preparations p ON p.id=m.preparation_id
    WHERE m.group_id=g.id AND m.status='active' AND p.status='active' AND p.created_by=?
)
AND NOT EXISTS (
    SELECT 1 FROM group_memberships m JOIN preparations p ON p.id=m.preparation_id
    WHERE m.group_id=g.id AND m.status='active' AND p.created_by<>?
)
ORDER BY g.name,g.id
SQL, [$teacher, $teacher])->getResultArray();
        $scope = Ownership::lesson('e',$teacher);
        $lessons = $this->db->query("SELECT e.id,e.starts_at,e.title,e.group_id,e.preparation_id,
            COALESCE(g.name,s.full_name) AS person,n.topic FROM calendar_entries e
            LEFT JOIN student_groups g ON g.id=e.group_id LEFT JOIN preparations p ON p.id=e.preparation_id
            LEFT JOIN students s ON s.id=p.student_id LEFT JOIN teaching_notes n ON n.preparation_id=p.id
            AND n.reference_key=CONCAT('lesson:',e.id)
            WHERE ($scope) AND e.type='lesson' AND e.status IN ('scheduled','confirmed') ORDER BY e.starts_at DESC")->getResultArray();
        $topics = $this->topicChoices($teacher);
        return compact('preparations','groups','lessons','topics');
    }

    private function topicChoices(int $teacher): array
    {
        if (!$this->db->tableExists('learning_assignments')) return [];
        $plans = new \App\Libraries\Learning\LearningAssignments(new \App\Libraries\Learning\LearningStore($this->db));
        $choices = $seen = [];
        foreach ($plans->list($teacher,true,[],1000,0) as $a) {
            if ($a['archived_at'] !== null) continue;
            $target = $a['group_id'] ? 'g'.$a['group_id'] : 'p'.$a['preparation_id'];
            $key = $target.':'.$a['version_id'];
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $tree = $plans->tree((int)$a['version_id']);
            $walk = function ($parent,$prefix) use (&$walk,&$choices,$tree,$target,$key) {
                foreach ($tree[$parent] ?? [] as $node) {
                    if (!$node['effective']) continue;
                    $label = $prefix.' › '.$node['title'];
                    $choices[$key.':'.$node['node_key']] = compact('target','label');
                    $walk($node['node_key'],$label);
                }
            };
            $walk('',$a['title']);
        }
        return $choices;
    }

    private function recipients(int $teacher, array $preparations, array $groups): array
    {
        $result = [];
        if ($preparations !== []) {
            $rows = $this->db->table('preparations p')->select('p.id,p.student_id')->join('students s', 's.id=p.student_id')
                ->where(['p.created_by' => $teacher, 'p.status' => 'active', 's.status' => 'active'])
            ->where(Ownership::preparation('p',$teacher),null,false)
                ->whereIn('p.id', $preparations)->get()->getResultArray();
            if (count($rows) !== count($preparations)) {
                throw new DomainException('Некоторые подготовки недоступны для назначения.');
            }
            foreach ($rows as $row) {
                $result[$row['student_id']][] = ['preparation_id' => (int) $row['id'], 'group_id' => null];
            }
        }
        foreach ($groups as $group) {
            $row = $this->db->table('student_groups g')->where('g.id', $group)->whereIn('g.status', ['forming', 'active'])->where(Ownership::group('g',$teacher),null,false)->get()->getRowArray();
            $members = $this->db->table('group_memberships m')->select('m.preparation_id,m.student_id,p.created_by,p.status AS prep_status,s.status AS student_status')
                ->join('preparations p', 'p.id=m.preparation_id AND p.student_id=m.student_id')
                ->join('students s', 's.id=m.student_id')->where(['m.group_id' => $group, 'm.status' => 'active'])->get()->getResultArray();
            if ($row === null || $members === [] || count(array_filter($members, static fn (array $member): bool => (int) $member['created_by'] !== $teacher)) > 0) {
                throw new DomainException('Группа недоступна для назначения или содержит чужие подготовки.');
            }
            $eligible = array_filter($members, static fn (array $member): bool => $member['prep_status'] === 'active' && $member['student_status'] === 'active');
            if ($eligible === []) {
                throw new DomainException('В выбранной группе нет активных учеников.');
            }
            foreach ($eligible as $member) {
                $result[$member['student_id']][] = ['preparation_id' => (int) $member['preparation_id'], 'group_id' => $group];
            }
        }
        ksort($result, SORT_NUMERIC);
        return $result;
    }

    private function checkLesson(int $teacher, int $lesson, array $groups, array $recipients): void
    {
        if ($lesson === 0) {
            return;
        }
        (new Ownership($this->db))->requireLesson($lesson,$teacher);
        $entry = $this->db->table('calendar_entries')->where(['id' => $lesson, 'type' => 'lesson'])->get()->getRowArray();
        foreach ($recipients as $sources) {
            $eligible = $entry !== null && ($entry['group_id'] !== null
                ? in_array((int) $entry['group_id'], $groups, true) && in_array((int) $entry['group_id'], array_column($sources, 'group_id'), true)
                : in_array((int) $entry['preparation_id'], array_column($sources, 'preparation_id'), true));
            if (! $eligible) {
                throw new DomainException('Связанное занятие должно относиться к назначению каждого ученика.');
            }
        }
        if ($recipients === []) {
            throw new DomainException('Чтобы связать занятие, укажите его подготовку или группу.');
        }
    }

    public function save(int $teacher, ?int $id, array $input, array $uploads, bool $publish): int
    {
        // Check the owner before moving a file into private storage, then check again under the write lock.
        if ($id !== null) {
            $this->teacherTask($teacher, $id);
        }
        $title = $this->text($input['title'] ?? null, 180, true);
        $description = $this->text($input['description'] ?? null, 4000, true);
        $materialUrl = $this->materialUrl($input['material_url'] ?? null);
        $instructions = $this->text($input['instructions'] ?? null, 12000);
        $due = Schedule::utc(Schedule::localDateTime($this->text($input['due'] ?? null, 16, true), UserTimeZone::forUser($this->db, $teacher)));
        $files = $this->files->stage($uploads);
        return $this->transaction(function () use ($teacher, $id, $input, $title, $description, $instructions, $materialUrl, $due, $files, $publish): int {
            $task = $id === null ? null : $this->teacherTask($teacher, $id, true);
            $draft = $task === null || $task['status'] === 'draft';
            if ($task !== null) {
                $this->checkVersion($task, $input['version'] ?? null);
                if (! $draft && ($task['status'] !== 'published' || $publish)) {
                    throw new DomainException('Это задание больше нельзя редактировать или публиковать.');
                }
            }
            if (($publish || (! $draft && $due !== $task['due_at'])) && $due <= $this->now()) {
                throw new DomainException('Срок публикации или новый срок должен быть в будущем.');
            }
            $data = ['title' => $title, 'description' => $description, 'instructions' => $instructions, 'due_at' => $due, 'updated_at' => $this->now()];
            $details = ['version' => $task === null ? 1 : (int) $task['version'] + 1, 'due_at' => $due];
            // Older clients omit the field. Only a submitted empty value clears an existing link.
            if (array_key_exists('material_url', $input) && ($task['material_url'] ?? null) !== $materialUrl) {
                $data['material_url'] = $materialUrl;
                $details['material_url'] = ['before' => $task['material_url'] ?? null, 'after' => $materialUrl];
            }
            if ($draft) {
                $preparations = $this->ids($input['preparations'] ?? []);
                $groups = $this->ids($input['groups'] ?? []);
                $lesson = $this->number($input['lesson_id'] ?? null);
                $recipients = $this->recipients($teacher, $preparations, $groups);
                $this->checkLesson($teacher, $lesson, $groups, $recipients);
                $previous = json_decode($task['plan_topic'] ?? 'null',true);
                $selected = $input['plan_topic'] ?? ($previous['key'] ?? '');
                if (!is_string($selected)) throw new DomainException('Проверьте выбранную тему.');
                $next = null;
                if ($selected !== '') {
                    $topic = $this->topicChoices($teacher)[$selected] ?? null;
                    if (!$topic && $selected === ($previous['key'] ?? null)) $topic = $previous;
                    $targets = array_merge(array_map(fn($v)=>'p'.$v,$preparations),array_map(fn($v)=>'g'.$v,$groups));
                    if (!$topic || count($targets)!==1 || $targets[0] !== $topic['target']) {
                        throw new DomainException('Тема должна относиться к выбранной подготовке или группе.');
                    }
                    $next = ['key'=>$selected]+$topic;
                }
                if ($previous !== $next) {
                    $data['plan_topic'] = $next ? json_encode($next,JSON_THROW_ON_ERROR) : null;
                    $details['plan_topic'] = ['before'=>$previous,'after'=>$next];
                }
                if ($publish && $recipients === []) {
                    throw new DomainException('Выберите хотя бы одного ученика или группу.');
                }
                $data += ['preparation_ids' => json_encode($preparations, JSON_THROW_ON_ERROR),
                    'group_ids' => json_encode($groups, JSON_THROW_ON_ERROR), 'lesson_id' => $lesson ?: null];
            }
            if ($publish) {
                $data += ['status' => 'published', 'published_at' => $this->now()];
            }
            if ($id === null) {
                $id = $this->put('homework_assignments', $data + ['teacher_id' => $teacher, 'status' => 'draft', 'created_at' => $this->now()]);
            } else {
                $this->update('homework_assignments', $id, $data + ['version' => (int) $task['version'] + 1]);
            }
            $this->attach($id, null, $files, $teacher);
            $this->record($id, $teacher, $publish ? 'published' : ($task === null ? 'created' : 'edited'), details: $details);
            if ($publish) {
                foreach ($recipients as $student => $sources) {
                    $work = ['assignment_id' => $id, 'student_id' => $student, 'sources' => json_encode($sources, JSON_THROW_ON_ERROR)];
                    $work['id'] = $this->put('homework_recipients', $work);
                    $this->notify(['id' => $id, 'teacher_id' => $teacher], $work, 'assigned', 'Назначено домашнее задание');
                }
            }
            return $id;
        }, $files);
    }

    public function close(int $teacher, int $assignment, mixed $version, string $action): void
    {
        $this->transaction(function () use ($teacher, $assignment, $version, $action): void {
            $task = $this->teacherTask($teacher, $assignment, true);
            $this->checkVersion($task, $version);
            $allowed = match ($action) {
                'cancelled' => ['draft', 'published'],
                'archived' => ['published', 'cancelled'],
                default => [],
            };
            if (! in_array($task['status'], $allowed, true)) {
                throw new DomainException('Недопустимый переход задания.');
            }
            $this->update('homework_assignments', $assignment, ['status' => $action, 'updated_at' => $this->now(), 'version' => (int) $task['version'] + 1]);
            $this->record($assignment, $teacher, $action);
        });
    }

    private function attach(int $assignment, ?int $attempt, array $files, int $actor): void
    {
        if ($files === []) {
            return;
        }
        $count = $this->db->table('homework_files')->where(['assignment_id' => $assignment, 'attempt_id' => $attempt, 'removed_at' => null])->countAllResults();
        if ($count + count($files) > 10) {
            throw new DomainException('К заданию или попытке можно прикрепить до десяти файлов.');
        }
        $owner = (int) $this->db->table('homework_assignments')->select('teacher_id')->where('id',$assignment)->get()->getRowArray()['teacher_id'];
        foreach ($files as $file) {
            $id = $this->put('homework_files', $file + ['assignment_id' => $assignment, 'attempt_id' => $attempt]);
            $this->files->inspect('homework',$file + ['id'=>$id],$actor,$owner,true);
        }
    }

    public function studentWork(int $user, int $recipient): array
    {
        return $this->db->query(<<<'SQL'
SELECT r.*, a.teacher_id,a.lesson_id,a.title,a.description,a.instructions,a.due_at,a.status AS task_status,
       CASE WHEN a.status='published' THEN a.material_url END AS material_url
FROM homework_recipients r JOIN homework_assignments a ON a.id=r.assignment_id
JOIN students s ON s.id=r.student_id
WHERE r.id=? AND s.user_id=? AND a.status<>'draft'
SQL, [$recipient, $user])->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
    }

    private function workForTask(int $assignment, int $recipient): array
    {
        return $this->db->query(
            'SELECT * FROM homework_recipients WHERE id=? AND assignment_id=? FOR UPDATE',
            [$recipient, $assignment],
        )->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
    }

    private function lastAttempt(int $recipient): ?array
    {
        return $this->db->table('homework_attempts')->where('recipient_id', $recipient)
            ->orderBy('attempt_no', 'DESC')->get(1)->getRowArray();
    }

    public function answer(int $user, int $recipient, array $input, array $uploads, bool $submit): void
    {
        $scope = $this->studentWork($user, $recipient);
        $answer = $this->text($input['answer'] ?? null, 12000);
        $files = $this->files->stage($uploads);
        $this->transaction(function () use ($user, $recipient, $scope, $input, $answer, $files, $submit): void {
            $assignment = (int) $scope['assignment_id'];
            $task = $this->db->query('SELECT * FROM homework_assignments WHERE id=? FOR UPDATE', [$assignment])->getRowArray();
            $locked = $this->workForTask($assignment, $recipient);
            // Revalidate the live account binding after acquiring the business locks.
            if ($this->db->query('SELECT id FROM students WHERE id=? AND user_id=? FOR SHARE',
                [$locked['student_id'], $user])->getRowArray() === null) {
                throw PageNotFoundException::forPageNotFound();
            }
            $this->checkVersion($locked, $input['version'] ?? null);
            if ($task['status'] !== 'published' || ! in_array($locked['status'], ['assigned', 'in_progress', 'returned'], true)) {
                throw new DomainException('Ответ сейчас нельзя отправить или изменить.');
            }
            $previous = $this->lastAttempt($recipient);
            $draft = $previous !== null && $previous['submitted_at'] === null;
            $attempt = $draft ? (int) $previous['id'] : $this->put('homework_attempts', [
                'recipient_id' => $recipient, 'attempt_no' => (int) ($previous['attempt_no'] ?? 0) + 1, 'answer' => '',
            ]);
            $this->attach($assignment, $attempt, $files, $user);
            if ($submit && $answer === '' && ! $this->db->table('homework_files')
                ->where(['attempt_id' => $attempt, 'removed_at' => null])->countAllResults()) {
                throw new DomainException('Добавьте текст ответа или файл.');
            }
            $values = ['answer' => $answer];
            if ($submit) {
                $values += ['submitted_at' => $this->now(), 'submitted_due_at' => $task['due_at']];
            }
            $this->update('homework_attempts', $attempt, $values);
            $status = $submit ? 'submitted' : ($locked['status'] === 'returned' ? 'returned' : 'in_progress');
            $this->update('homework_recipients', $recipient, ['status' => $status, 'version' => (int) $locked['version'] + 1]);
            $this->record($assignment, $user, $submit ? 'submitted' : 'answer_saved', $recipient, ['attempt_id' => $attempt]);
            if ($submit) {
                $this->notify($task, $locked, "submitted:$attempt", 'Работа отправлена на проверку', true);
            }
        }, $files);
    }

    public function review(int $teacher, int $assignment, int $recipient, array $input, string $decision): void
    {
        $this->transaction(function () use ($teacher, $assignment, $recipient, $input, $decision): void {
            $task = $this->teacherTask($teacher, $assignment, true);
            $work = $this->workForTask($assignment, $recipient);
            $this->checkVersion($work, $input['version'] ?? null);
            if ($task['status'] !== 'published' || $work['status'] !== 'submitted'
                || ! in_array($decision, ['returned', 'accepted'], true)) {
                throw new DomainException('Эта работа сейчас недоступна для проверки.');
            }
            $latest = $this->lastAttempt($recipient);
            if ($latest === null || $latest['submitted_at'] === null || $latest['reviewed_at'] !== null) {
                throw new DomainException('Текущая попытка уже проверена или не отправлена.');
            }
            $feedback = $this->text($input['feedback'] ?? null, 8000, $decision === 'returned');
            $grade = $this->text($input['grade'] ?? null, 40);
            $scale = $this->text($input['grade_scale'] ?? null, 16);
            $normalized = $scale === '' ? null :
                \App\Libraries\Progress\ProgressScore::parse($scale, $grade, $input['grade_max'] ?? null);
            $this->update('homework_attempts', (int) $latest['id'], [
                'feedback' => $feedback, 'grade' => $normalized === null ? ($grade === '' ? null : $grade) :
                    \App\Libraries\Progress\ProgressScore::label($normalized['score']),
                'grade_scale' => $normalized['scale'] ?? null, 'grade_max' => $normalized['max_score'] ?? null,
                'reviewed_at' => $this->now(), 'decision' => $decision,
            ]);
            $this->update('homework_recipients', $recipient, ['status' => $decision, 'version' => (int) $work['version'] + 1]);
            $this->record($assignment, $teacher, $decision, $recipient, ['attempt_id' => (int) $latest['id']]);
            $this->notify($task, $work, $decision . ':' . $latest['id'],
                $decision === 'accepted' ? 'Домашняя работа принята' : 'Домашняя работа возвращена на доработку');
        });
    }

    public function materials(int $assignment): array
    {
        return $this->db->table('homework_files')->where(['assignment_id' => $assignment, 'attempt_id' => null, 'removed_at' => null])
            ->orderBy('id')->get()->getResultArray();
    }

    public function removeMaterial(int $teacher, int $assignment, int $file, mixed $version): void
    {
        $this->transaction(function () use ($teacher, $assignment, $file, $version): void {
            $task = $this->teacherTask($teacher, $assignment, true);
            $this->checkVersion($task, $version);
            if (! in_array($task['status'], ['draft', 'published'], true)) {
                throw new DomainException('Материалы закрытого задания нельзя изменить.');
            }
            $row = $this->db->table('homework_files')->where(['id' => $file, 'assignment_id' => $assignment,
                'attempt_id' => null, 'removed_at' => null])->get()->getRowArray();
            if ($row === null) {
                throw PageNotFoundException::forPageNotFound();
            }
            $this->update('homework_files', $file, ['removed_at' => $this->now()]);
            if ($this->db->tableExists('system_events')) {
                (new \App\Libraries\System\Events($this->db))->record($teacher,$teacher,'files','archived',$file,null,
                    ['source'=>'homework']);
            }
            $this->update('homework_assignments', $assignment, ['version' => (int) $task['version'] + 1, 'updated_at' => $this->now()]);
            $this->record($assignment, $teacher, 'material_removed', details: ['file_id' => $file]);
        });
    }

    public function download(int $actor, bool $teacher, int $file): array
    {
        $query = $this->db->table('homework_files f')->select('f.*,a.teacher_id')
            ->join('homework_assignments a', 'a.id=f.assignment_id')
            ->join('homework_attempts v', 'v.id=f.attempt_id', 'left')
            ->where('f.id', $file)->where('f.removed_at', null);
        if ($teacher) {
            $query->where(Ownership::homework('a',$actor),null,false)->groupStart()->where('f.attempt_id', null)
                ->orWhere('v.submitted_at IS NOT NULL', null, false)->groupEnd();
        } else {
            $query->join('homework_recipients r', 'r.assignment_id=a.id')
                ->join('students s', 's.id=r.student_id')->where('s.user_id', $actor)->where('a.status <>', 'draft')
                ->groupStart()->where('f.attempt_id', null)
                ->orWhere('v.recipient_id=r.id', null, false)->groupEnd();
        }
        $row = $query->get(1)->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
        $row['path'] = $this->files->inspect('homework',$row,$actor,(int) $row['teacher_id']);
        $this->record((int) $row['assignment_id'], $actor, 'file_downloaded', details: ['file_id' => $file]);
        return $row;
    }

    public function attempts(int $recipient, bool $teacher): array
    {
        $query = $this->db->table('homework_attempts')->where('recipient_id', $recipient);
        if ($teacher) {
            $query->where('submitted_at IS NOT NULL', null, false);
        }
        $rows = $query->orderBy('attempt_no', 'DESC')->get()->getResultArray();
        if ($rows === []) {
            return [];
        }
        $files = $this->db->table('homework_files')->whereIn('attempt_id', array_column($rows, 'id'))
            ->where('removed_at', null)->orderBy('id')->get()->getResultArray();
        $byAttempt = [];
        foreach ($files as $file) {
            $byAttempt[$file['attempt_id']][] = $file;
        }
        foreach ($rows as &$row) {
            $row['files'] = $byAttempt[$row['id']] ?? [];
        }
        unset($row);
        return $rows;
    }

    public function assigned(int $assignment, ListPage $pager): array
    {
        return $this->db->table('homework_recipients r')->select('r.*,s.full_name')->join('students s', 's.id=r.student_id')
            ->where('r.assignment_id', $assignment)->orderBy('s.full_name')->orderBy('r.id')->get($pager->limit(), $pager->offset())->getResultArray();
    }

    public function reviewWork(int $teacher, int $assignment, int $recipient): array
    {
        $task = $this->teacherTask($teacher, $assignment);
        $work = $this->db->table('homework_recipients r')->select('r.*,s.full_name')->join('students s', 's.id=r.student_id')
            ->where(['r.id' => $recipient, 'r.assignment_id' => $assignment])->get()->getRowArray();
        return [$task, $work ?? throw PageNotFoundException::forPageNotFound()];
    }

    public static function displayState(string $task, string $work, string $due): string
    {
        if ($task !== 'published') {
            return $task;
        }
        return in_array($work, ['assigned', 'in_progress', 'returned'], true) && $due < gmdate('Y-m-d H:i:s') ? 'overdue' : $work;
    }

    public function remind(int $now): int
    {
        $at = NotificationStore::utc($now);
        $until = NotificationStore::utc($now + 86400);
        $rows = $this->db->query(<<<'SQL'
SELECT r.id,r.assignment_id
FROM homework_assignments a JOIN homework_recipients r ON r.assignment_id=a.id
JOIN students s ON s.id=r.student_id JOIN users u ON u.id=s.user_id AND u.status='active' AND u.role='student'
WHERE a.status='published' AND r.status IN ('assigned','in_progress','returned') AND a.due_at>? AND a.due_at<=?
AND (r.reminded_due_at IS NULL OR r.reminded_due_at<>a.due_at)
ORDER BY a.due_at,r.id LIMIT 150
SQL, [$at, $until])->getResultArray();
        $count = 0;
        foreach ($rows as $row) {
            $count += $this->transaction(function () use ($row, $at, $until): int {
                $task = $this->db->query('SELECT * FROM homework_assignments WHERE id=? FOR UPDATE', [$row['assignment_id']])->getRowArray();
                $work = $this->workForTask((int) $row['assignment_id'], (int) $row['id']);
                if ($task['status'] !== 'published' || ! in_array($work['status'], ['assigned', 'in_progress', 'returned'], true)
                    || $task['due_at'] <= $at || $task['due_at'] > $until || $work['reminded_due_at'] === $task['due_at']) {
                    return 0;
                }
                $this->notify($task, $work, 'deadline:' . $task['due_at'], 'Приближается срок домашнего задания', deadline: $task['due_at']);
                $this->update('homework_recipients', (int) $work['id'], ['reminded_due_at' => $task['due_at']]);
                return 1;
            });
        }
        return $count;
    }
}

<?php

declare(strict_types=1);

namespace App\Libraries\Learning;

use App\Libraries\Homework\HomeworkFiles;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;

final class LearningPrograms
{
    public const LEVELS = ['basic'=>'Начальный','intermediate'=>'Средний','advanced'=>'Продвинутый'];

    public function __construct(private readonly LearningStore $store)
    {
    }

    public function program(int $teacher, int $id, bool $lock = false): array
    {
        return $this->store->db->query('SELECT * FROM learning_programs WHERE id=? AND teacher_id=?' . ($lock ? ' FOR UPDATE' : ''),
            [$id,$teacher])->getRowArray() ?? throw PageNotFoundException::forPageNotFound();
    }

    public function version(int $program, bool $published = false): ?array
    {
        $query = $this->store->db->table('learning_versions')->where('program_id',$program);
        if ($published) {
            $query->where('published_at IS NOT NULL',null,false);
        }
        return $query->orderBy('number','DESC')->get(1)->getRowArray();
    }

    public function library(int $teacher, int $limit, int $offset): array
    {
        return $this->store->db->query('SELECT p.id,p.archived_at,v.title,v.number,v.published_at,v.updated_at,
            v.id AS version_id,s.name AS subject,d.name AS direction FROM learning_programs p
            JOIN learning_versions v ON v.program_id=p.id AND v.number=(SELECT MAX(x.number) FROM learning_versions x WHERE x.program_id=p.id)
            JOIN subjects s ON s.id=v.subject_id JOIN directions d ON d.id=v.direction_id
            WHERE p.teacher_id=? ORDER BY p.updated_at DESC,p.id DESC LIMIT ? OFFSET ?',[$teacher,$limit,$offset])->getResultArray();
    }

    public function choices(): array
    {
        return $this->store->db->query("SELECT s.id AS subject_id,d.id AS direction_id,s.name AS subject,d.name AS direction
            FROM subjects s CROSS JOIN directions d LEFT JOIN subject_direction_rules r ON r.subject_id=s.id AND r.direction_id=d.id
            WHERE s.status='active' AND d.status='active' AND COALESCE(r.is_allowed,1)=1 ORDER BY s.name,d.name")->getResultArray();
    }

    private function metadata(array $input): array
    {
        $pair = explode(':',LearningStore::text($input['curriculum'] ?? null,40,true));
        $subject = LearningStore::number($pair[0] ?? null);
        $direction = LearningStore::number($pair[1] ?? null);
        $level = $input['difficulty'] ?? null;
        if (count($pair) !== 2 || ! is_string($level) || ! isset(self::LEVELS[$level])
            || $this->store->db->query("SELECT s.id FROM subjects s CROSS JOIN directions d
                LEFT JOIN subject_direction_rules r ON r.subject_id=s.id AND r.direction_id=d.id
                WHERE s.id=? AND d.id=? AND s.status='active' AND d.status='active' AND COALESCE(r.is_allowed,1)=1",
                [$subject,$direction])->getRowArray() === null) {
            throw new DomainException('Выберите допустимые предмет, направление и уровень.');
        }
        return ['title'=>LearningStore::text($input['title'] ?? null,180,true),
            'description'=>LearningStore::text($input['description'] ?? null,6000),
            'exam_year'=>LearningStore::number($input['exam_year'] ?? null,2000,2200),
            'duration_hours'=>LearningStore::number($input['duration_hours'] ?? null,1,10000),
            'subject_id'=>$subject,'direction_id'=>$direction,'difficulty'=>$level];
    }

    public function create(int $teacher, array $input, ?int $source = null): int
    {
        $key = LearningStore::key($input['request_key'] ?? null);
        return $this->store->transaction(function () use ($teacher,$input,$source,$key): int {
            $this->store->db->query('SELECT id FROM users WHERE id=? FOR UPDATE',[$teacher])->getRowArray();
            $existing = $this->store->db->table('learning_programs')->where(['teacher_id'=>$teacher,'request_key'=>$key])->get()->getRowArray();
            if ($existing !== null) {
                return (int) $existing['id'];
            }
            $now = $this->store->now();
            $seed = null;
            if ($source !== null) {
                $this->program($teacher,$source,true);
                $seed = $this->version($source);
            }
            $id = $this->store->insert('learning_programs',['teacher_id'=>$teacher,'request_key'=>$key,'created_at'=>$now,'updated_at'=>$now]);
            if ($seed === null) {
                $this->store->insert('learning_versions',$this->metadata($input) + ['program_id'=>$id,'number'=>1,'created_at'=>$now,'updated_at'=>$now]);
            } else {
                $this->copyVersion($seed,$id,1,mb_substr($seed['title'],0,165) . ' (копия)');
            }
            $this->store->record($id,$teacher,$seed === null ? 'created' : 'copied',null,['source'=>$source]);
            return $id;
        });
    }

    public function change(int $teacher, int $id, string $action, array $input): void
    {
        $this->store->transaction(function () use ($teacher,$id,$action,$input): void {
            $program = $this->program($teacher,$id,true);
            $version = $this->version($id);
            $now = $this->store->now();
            if ($action === 'archive') {
                if ($program['archived_at'] === null) {
                    $this->store->update('learning_programs',['id'=>$id],['archived_at'=>$now,'updated_at'=>$now]);
                    $this->store->record($id,$teacher,'archived',null,['archived_at'=>$now]);
                }
                return;
            }
            if ($program['archived_at'] !== null) {
                throw new DomainException('Архивная программа доступна только для просмотра и копирования.');
            }
            if ($action === 'draft') {
                $base = LearningStore::number($input['version_id'] ?? null);
                if ($version['published_at'] !== null && (int) $version['id'] === $base) {
                    $number = (int) $version['number'] + 1;
                    $this->copyVersion($version,$id,$number,$version['title']);
                    $this->store->update('learning_programs',['id'=>$id],['updated_at'=>$now]);
                    $this->store->record($id,$teacher,'new_version',null,['number'=>$number]);
                }
                return;
            }
            $this->checkDraft($version,$input);
            $values = $action === 'publish' ? ['published_at'=>$now] : $this->metadata($input);
            $this->store->update('learning_versions',['id'=>$version['id']],$values + ['updated_at'=>$now,'revision'=>(int) $version['revision'] + 1]);
            $this->store->update('learning_programs',['id'=>$id],['updated_at'=>$now]);
            $this->store->record($id,$teacher,$action === 'publish' ? 'published' : 'metadata',$version,$values);
        });
    }

    private function checkDraft(array $version, array $input): void
    {
        if ($version['published_at'] !== null || (int) $version['id'] !== LearningStore::number($input['version_id'] ?? null)
            || (int) $version['revision'] !== LearningStore::number($input['revision'] ?? null)) {
            throw new DomainException('Откройте свежий черновик. Опубликованная версия неизменяема.');
        }
    }

    private function copyVersion(array $source, int $program, int $number, string $title): void
    {
        $now = $this->store->now();
        $new = $this->store->insert('learning_versions',array_intersect_key($source,array_flip([
            'description','subject_id','direction_id','exam_year','duration_hours','difficulty',
        ])) + ['program_id'=>$program,'number'=>$number,'title'=>$title,'created_at'=>$now,'updated_at'=>$now]);
        foreach ($this->nodes((int) $source['id']) as $row) {
            $values = array_intersect_key($row,array_flip([
                'node_key','parent_key','depth','position','title','description','goal','expected','duration_minutes','material_url','active',
            ]));
            $this->store->insert('learning_nodes',['version_id'=>$new] + $values);
        }
        foreach ($this->store->db->table('learning_node_files')->where('version_id',$source['id'])->get()->getResultArray() as $file) {
            $this->store->insert('learning_node_files',['version_id'=>$new,'node_key'=>$file['node_key'],'file_id'=>$file['file_id']]);
        }
    }

    public function nodes(int $version): array
    {
        return $this->store->db->table('learning_nodes')->where('version_id',$version)
            ->orderBy('depth')->orderBy('position')->orderBy('title')->orderBy('node_key')->get()->getResultArray();
    }

    public function editNode(int $teacher, int $id, array $input, array $uploads): void
    {
        $staged = [];
        $storage = new HomeworkFiles($this->store->db);
        try {
            $this->store->transaction(function () use ($teacher,$id,$input,$uploads,$storage,&$staged): void {
                $program = $this->program($teacher,$id,true);
                $version = $this->version($id);
                if ($program['archived_at'] !== null) {
                    throw new DomainException('Архивную программу нельзя редактировать.');
                }
                $this->checkDraft($version,$input);
                $vid = (int) $version['id'];
                $nodes = array_column($this->nodes($vid),null,'node_key');
                $key = empty($input['node_key']) ? bin2hex(random_bytes(16)) : LearningStore::key($input['node_key']);
                $old = $nodes[$key] ?? null;
                if ($old === null && ! empty($input['node_key'])) {
                    throw PageNotFoundException::forPageNotFound();
                }
                if ($old === null && count($nodes) >= 300) {
                    throw new DomainException('В программе может быть до 300 элементов.');
                }
                $parent = $old === null
                    ? (empty($input['parent_key']) ? null : LearningStore::key($input['parent_key']))
                    : $old['parent_key'];
                if ($parent !== null && (! isset($nodes[$parent]) || (int) $nodes[$parent]['depth'] === 3)) {
                    throw new DomainException('Выберите допустимый раздел или тему.');
                }
                $link = LearningStore::text($input['material_url'] ?? null,1000);
                if ($link !== '' && (! filter_var($link,FILTER_VALIDATE_URL) || ! in_array(strtolower((string) parse_url($link,PHP_URL_SCHEME)),['https','http'],true))) {
                    throw new DomainException('Укажите ссылку HTTP или HTTPS.');
                }
                $values = ['parent_key'=>$parent,'depth'=>$parent === null ? 1 : (int) $nodes[$parent]['depth'] + 1,
                    'position'=>LearningStore::number($input['position'] ?? null,1,65000),
                    'title'=>LearningStore::text($input['title'] ?? null,180,true),
                    'description'=>LearningStore::text($input['description'] ?? null,4000),
                    'goal'=>LearningStore::text($input['goal'] ?? null,1600),'expected'=>LearningStore::text($input['expected'] ?? null,1600),
                    'duration_minutes'=>LearningStore::number($input['duration_minutes'] ?? null,0,65000),
                    'material_url'=>$link === '' ? null : $link,'active'=>($input['active'] ?? null) === '1' ? 1 : 0];
                // Reorder only peers of this node, under the existing draft lock and revision check.
                if (isset($input['move_target'])) {
                    $target = LearningStore::key($input['move_target']);
                    if (!$old || $target === $key || !isset($nodes[$target]) || $nodes[$target]['parent_key'] !== $parent) {
                        throw new DomainException('Перемещать можно только элементы одного раздела и уровня.');
                    }
                    $peers = array_keys(array_filter($nodes, static fn($n) => $n['parent_key'] === $parent));
                    $from = array_search($key, $peers, true);
                    $to = array_search($target, $peers, true);
                    array_splice($peers, $from, 1);
                    array_splice($peers, $to, 0, [$key]);
                    foreach ($peers as $index => $peer) {
                        $position = ($index + 1) * 10;
                        if ($peer === $key) {
                            $values['position'] = $position;
                        } elseif ((int) $nodes[$peer]['position'] !== $position) {
                            $where = ['version_id'=>$vid,'node_key'=>$peer];
                            $this->store->update('learning_nodes', $where, ['position'=>$position]);
                            $this->store->record($id, $teacher, 'structure', $nodes[$peer],
                                array_replace($nodes[$peer], ['position'=>$position]), null, $peer);
                        }
                    }
                }
                $scope = ['version_id'=>$vid,'node_key'=>$key];
                if ($old === null) {
                    $this->store->insert('learning_nodes',$scope + $values);
                } else {
                    $this->store->update('learning_nodes',$scope,$values);
                }
                $staged = $storage->stage($uploads);
                $existing = $this->store->db->table('learning_node_files')->where($scope)->countAllResults();
                if ($existing + count($staged) > 10) {
                    throw new DomainException('Для одного элемента доступно до десяти файлов.');
                }
                foreach ($staged as $file) {
                    $fileId = $this->store->insert('learning_files',$file + ['teacher_id'=>$teacher]);
                    $storage->inspect('learning',$file + ['id'=>$fileId],$teacher,$teacher,true);
                    $this->store->insert('learning_node_files',$scope + ['file_id'=>$fileId]);
                }
                $this->store->update('learning_versions',['id'=>$vid],['revision'=>(int) $version['revision'] + 1,'updated_at'=>$this->store->now()]);
                $this->store->update('learning_programs',['id'=>$id],['updated_at'=>$this->store->now()]);
                $this->store->record($id,$teacher,'structure',$old,$values + ['version_id'=>$vid],null,$key);
            });
        } catch (\Throwable $e) {
            $storage->discard($staged);
            throw $e;
        }
    }

    public function files(int $version): array
    {
        return $this->store->db->table('learning_node_files n')->select('n.node_key,f.id,f.display_name')
            ->join('learning_files f','f.id=n.file_id')->where('n.version_id',$version)
            ->orderBy('f.id')->get()->getResultArray();
    }
}


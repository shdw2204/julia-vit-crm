<?php

declare(strict_types=1);

namespace App\Libraries\System;

use CodeIgniter\Database\BaseConnection;
use RuntimeException;

final class Events
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function record(int $owner, ?int $actor, string $category, string $action, ?int $object = null,
        ?array $before = null, ?array $after = null): void
    {
        $allowed = Settings::DEFAULTS;
        if ($category !== 'settings') {
            $allowed = array_flip(['source','result','status','sha256','byte_count']);
        }
        if (! $this->db->table('system_events')->insert([
            'owner_id'=>$owner,'actor_id'=>$actor,'category'=>$category,'action'=>$action,'object_id'=>$object,
            'before_state'=>$before === null ? null : json_encode(array_intersect_key($before,$allowed),JSON_THROW_ON_ERROR),
            'after_state'=>$after === null ? null : json_encode(array_intersect_key($after,$allowed),JSON_THROW_ON_ERROR),
        ])) {
            throw new RuntimeException('Audit write failed.');
        }
    }
}

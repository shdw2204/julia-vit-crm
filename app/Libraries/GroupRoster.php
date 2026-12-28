<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Libraries\System\Events;
use CodeIgniter\Database\BaseConnection;
use DomainException;

final class GroupRoster
{
    public function __construct(private BaseConnection $db, private int $teacher) {}

    /** Caller owns the transaction, including creation of the group if applicable. */
    public function add(int $groupId, mixed $selection): void
    {
        if (!is_array($selection)) {
            throw new DomainException('Проверьте список учеников.');
        }
        $ids = [];
        foreach ($selection as $value) {
            $id = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
            if (!$id || $id < 1) {
                throw new DomainException('Проверьте список учеников.');
            }
            $ids[$id] = $id;
        }
        sort($ids, SORT_NUMERIC);
        $db = $this->db;
        $teacher = $this->teacher;
        $scope = Ownership::group('g',$teacher);
        $group = $db->query("SELECT g.* FROM student_groups g WHERE g.id=?
            AND g.status IN ('forming','active') AND ($scope) FOR UPDATE",[$groupId])->getRowArray();
        if (!$group) {
            throw new DomainException('Добавление в эту группу недоступно.');
        }
        $members = $db->query("SELECT student_id FROM group_memberships
            WHERE group_id=? AND status='active' FOR UPDATE",[$groupId])->getResultArray();
        $ids = array_diff($ids,array_column($members,'student_id'));
        if ($group['max_members'] !== null && count($members)+count($ids) > (int)$group['max_members']) {
            throw new DomainException('Для выбранных учеников не хватает мест. Увеличьте лимит или измените состав.');
        }
        $events = new Events($db);
        foreach ($ids as $id) {
            $student = $db->query("SELECT full_name FROM students WHERE id=? AND created_by=?
                AND status='active' FOR UPDATE",[$id,$teacher])->getRowArray();
            if (!$student) {
                throw new DomainException('Один из учеников недоступен. Обновите список.');
            }
            $matches = $db->query("SELECT id FROM preparations WHERE student_id=? AND created_by=?
                AND format='group' AND status='active' AND subject_id=? AND direction_id=? AND exam_year=?
                ORDER BY id FOR UPDATE",[$id,$teacher,$group['subject_id'],$group['direction_id'],$group['exam_year']])->getResultArray();
            if (count($matches) > 1) {
                throw new DomainException($student['full_name'].' — несколько подходящих подготовок. Выберите нужную в разделе «Подготовки».');
            }
            if ($matches) {
                $prep = (int)$matches[0]['id'];
                if ($db->query("SELECT id FROM group_memberships WHERE preparation_id=? AND status='active' FOR UPDATE",[$prep])->getRowArray()) {
                    throw new DomainException($student['full_name'].' уже занимается в другой группе по этой подготовке. Используйте перевод.');
                }
            } else {
                $db->table('preparations')->insert(['student_id'=>$id,'created_by'=>$teacher,
                    'format'=>'group','status'=>'active','subject_id'=>$group['subject_id'],
                    'direction_id'=>$group['direction_id'],'exam_year'=>$group['exam_year']]);
                $prep = (int)$db->insertID();
                $events->record($teacher,$teacher,'preparations','created',$prep);
            }
            $db->table('group_memberships')->insert(['student_id'=>$id,'group_id'=>$groupId,
                'preparation_id'=>$prep,'created_by'=>$teacher,'status'=>'active',
                'joined_at'=>(new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u')]);
            $events->record($teacher,$teacher,'groups','member_added',$groupId,null,['student_id'=>$id,'preparation_id'=>$prep]);
        }
    }
}

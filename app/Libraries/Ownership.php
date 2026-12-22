<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use DomainException;

final class Ownership
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /** SQL aliases and qualified owner expressions come exclusively from application queries. */
    public static function preparation(string $alias, int|string $teacher): string
    {
        return "$alias.created_by=$teacher AND EXISTS (
            SELECT 1 FROM students own_student WHERE own_student.id=$alias.student_id AND own_student.created_by=$teacher)";
    }

    public static function group(string $alias, int|string $teacher): string
    {
        $prep = self::preparation('own_gp', $teacher);
        return "$alias.teacher_id=$teacher AND NOT EXISTS (
            SELECT 1 FROM group_memberships own_gm JOIN preparations own_gp ON own_gp.id=own_gm.preparation_id
            WHERE own_gm.group_id=$alias.id AND (own_gm.student_id<>own_gp.student_id OR NOT ($prep)))";
    }

    public static function series(string $alias, int|string $teacher): string
    {
        $prep = self::preparation('own_sp', $teacher);
        $group = self::group('own_sg', $teacher);
        $root = "COALESCE($alias.root_series_id,$alias.id)";
        return "$alias.teacher_id=$teacher
            AND EXISTS (SELECT 1 FROM users own_series_teacher WHERE own_series_teacher.id=$teacher AND own_series_teacher.role='teacher')
            AND EXISTS (SELECT 1 FROM calendar_series own_root WHERE own_root.id=$root AND own_root.root_series_id IS NULL
                AND own_root.teacher_id=$teacher AND (own_root.preparation_id <=> $alias.preparation_id)
                AND (own_root.group_id <=> $alias.group_id))
            AND NOT EXISTS (SELECT 1 FROM calendar_series own_version WHERE own_version.root_series_id=$root
                AND (NOT (own_version.teacher_id <=> $teacher)
                    OR NOT (own_version.preparation_id <=> $alias.preparation_id)
                    OR NOT (own_version.group_id <=> $alias.group_id)
                    OR EXISTS (SELECT 1 FROM calendar_series own_nested WHERE own_nested.root_series_id=own_version.id)))
            AND (($alias.personal_options IS NOT NULL AND $alias.preparation_id IS NULL AND $alias.group_id IS NULL)
                OR (EXISTS (SELECT 1 FROM preparations own_sp WHERE own_sp.id=$alias.preparation_id AND $prep))
                OR (EXISTS (SELECT 1 FROM student_groups own_sg WHERE own_sg.id=$alias.group_id AND $group)))";
    }

    public static function lesson(string $alias, int|string $teacher): string
    {
        $prep = self::preparation('own_lprep', $teacher);
        $group = self::group('own_lgroup', $teacher);
        $participant = self::preparation('own_pprep', $teacher);
        $series = self::series('own_series', $teacher);
        return "$alias.teacher_id=$teacher
            AND EXISTS (SELECT 1 FROM users own_teacher WHERE own_teacher.id=$teacher AND own_teacher.role='teacher')
            AND ($alias.confirmed_by IS NULL OR $alias.confirmed_by=$teacher)
            AND ($alias.preparation_id IS NULL OR EXISTS (SELECT 1 FROM preparations own_lprep WHERE own_lprep.id=$alias.preparation_id AND $prep))
            AND ($alias.group_id IS NULL OR EXISTS (SELECT 1 FROM student_groups own_lgroup WHERE own_lgroup.id=$alias.group_id AND $group))
            AND ($alias.series_id IS NULL OR EXISTS (SELECT 1 FROM calendar_series own_series WHERE own_series.id=$alias.series_id AND ($series)
                AND (own_series.preparation_id <=> $alias.preparation_id) AND (own_series.group_id <=> $alias.group_id)))
            AND NOT EXISTS (SELECT 1 FROM calendar_participants own_part JOIN preparations own_pprep ON own_pprep.id=own_part.preparation_id
                WHERE own_part.entry_id=$alias.id AND (
                    own_part.student_id<>own_pprep.student_id OR NOT ($participant)
                    OR ($alias.preparation_id IS NOT NULL AND own_part.preparation_id<>$alias.preparation_id)
                    OR (own_part.membership_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM group_memberships own_frozen WHERE own_frozen.id=own_part.membership_id
                            AND own_frozen.group_id=$alias.group_id AND own_frozen.preparation_id=own_part.preparation_id
                            AND own_frozen.student_id=own_part.student_id))))";
    }

    public static function homework(string $alias, int|string $teacher): string
    {
        $lesson = self::lesson('hw_lesson',$teacher);
        return "$alias.teacher_id=$teacher AND NOT EXISTS (
            SELECT 1 FROM homework_recipients hw_recipient JOIN students hw_student ON hw_student.id=hw_recipient.student_id
            WHERE hw_recipient.assignment_id=$alias.id AND hw_student.created_by<>$teacher)
            AND ($alias.lesson_id IS NULL OR EXISTS (SELECT 1 FROM calendar_entries hw_lesson
                WHERE hw_lesson.id=$alias.lesson_id AND ($lesson)))";
    }

    public function requirePreparation(int $id, int $teacher): void
    {
        $this->require('preparations', $id, self::preparation('owned', $teacher));
    }

    public function requireGroup(int $id, int $teacher): void
    {
        $this->require('student_groups', $id, self::group('owned', $teacher));
    }

    public function requireLesson(int $id, int $teacher): void
    {
        $this->require('calendar_entries', $id, self::lesson('owned', $teacher));
    }

    public function require(string $table, int $id, string $constraint): void
    {
        if ($this->db->query("SELECT 1 FROM $table owned WHERE owned.id=? AND ($constraint)", [$id])->getRowArray() === null) {
            throw new DomainException('Запись недоступна.');
        }
    }

    public function teacher(int $id): void
    {
        $this->require('users', $id, "owned.role='teacher' AND owned.status='active'");
    }
}

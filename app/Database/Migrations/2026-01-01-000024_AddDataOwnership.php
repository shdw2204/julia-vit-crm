<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class AddDataOwnership extends Migration
{
    private const TABLES = ['student_groups','calendar_series','calendar_entries','calendar_work_hours'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            $this->run("ALTER TABLE $table ADD COLUMN teacher_id BIGINT UNSIGNED NULL,
                ADD INDEX ownership_teacher (teacher_id,id), ADD FOREIGN KEY (teacher_id) REFERENCES users(id)");
        }

        // Every membership ever recorded must point to preparations and cards of the same teacher.
        $this->run(<<<'SQL'
UPDATE student_groups g JOIN (
    SELECT m.group_id,MIN(p.created_by) AS owner
    FROM group_memberships m JOIN preparations p ON p.id=m.preparation_id
    JOIN students s ON s.id=p.student_id JOIN users u ON u.id=p.created_by
    GROUP BY m.group_id HAVING COUNT(DISTINCT p.created_by)=1
        AND SUM(p.created_by<>s.created_by OR m.student_id<>p.student_id OR u.role<>'teacher')=0
) known ON known.group_id=g.id SET g.teacher_id=known.owner
SQL);
        $this->run(<<<'SQL'
UPDATE calendar_series e
JOIN (SELECT entity_id, MIN(actor_id) AS owner FROM calendar_history WHERE entity_type='series' AND action='created'
      GROUP BY entity_id HAVING COUNT(DISTINCT actor_id)=1 AND COUNT(actor_id)=COUNT(*)) h ON h.entity_id=e.id
JOIN users u ON u.id=h.owner AND u.role='teacher'
LEFT JOIN preparations p ON p.id=e.preparation_id LEFT JOIN students s ON s.id=p.student_id
LEFT JOIN student_groups g ON g.id=e.group_id
SET e.teacher_id=h.owner
WHERE (p.created_by=h.owner AND s.created_by=h.owner) OR g.teacher_id=h.owner
SQL);
        // DISTINCT materializes the invalid family members before the owner column is updated.
        $this->run(<<<'SQL'
UPDATE calendar_series r JOIN (
    SELECT DISTINCT candidate.id FROM calendar_series candidate
    LEFT JOIN calendar_series family_root ON family_root.id=COALESCE(candidate.root_series_id,candidate.id)
    WHERE candidate.teacher_id IS NOT NULL AND (
        family_root.id IS NULL OR family_root.root_series_id IS NOT NULL
        OR NOT (family_root.teacher_id <=> candidate.teacher_id)
        OR NOT (family_root.preparation_id <=> candidate.preparation_id)
        OR NOT (family_root.group_id <=> candidate.group_id)
        OR EXISTS (SELECT 1 FROM calendar_series version WHERE version.root_series_id=family_root.id AND (
            NOT (version.teacher_id <=> candidate.teacher_id)
            OR NOT (version.preparation_id <=> candidate.preparation_id)
            OR NOT (version.group_id <=> candidate.group_id)
            OR EXISTS (SELECT 1 FROM calendar_series nested WHERE nested.root_series_id=version.id)))
    )
) invalid ON invalid.id=r.id SET r.teacher_id=NULL
SQL);
        $this->run(<<<'SQL'
UPDATE calendar_entries e
LEFT JOIN (SELECT entity_id, MIN(actor_id) AS owner, COUNT(DISTINCT actor_id) AS owners, COUNT(*) AS events, COUNT(actor_id) AS actors FROM calendar_history
      WHERE entity_type='entry' AND action='created' GROUP BY entity_id) h ON h.entity_id=e.id
LEFT JOIN calendar_series r ON r.id=e.series_id
LEFT JOIN preparations p ON p.id=e.preparation_id LEFT JOIN students s ON s.id=p.student_id
LEFT JOIN student_groups g ON g.id=e.group_id
JOIN users u ON u.id=COALESCE(h.owner,r.teacher_id) AND u.role='teacher'
SET e.teacher_id=u.id
WHERE (h.entity_id IS NULL OR (h.owners=1 AND h.events=h.actors))
  AND (e.series_id IS NULL OR (r.teacher_id=u.id
       AND (r.preparation_id <=> e.preparation_id) AND (r.group_id <=> e.group_id)))
  AND (e.confirmed_by IS NULL OR e.confirmed_by=u.id)
  AND (e.type<>'lesson' OR (p.created_by=u.id AND s.created_by=u.id) OR g.teacher_id=u.id)
  AND NOT EXISTS (SELECT 1 FROM calendar_participants c JOIN preparations cp ON cp.id=c.preparation_id
      JOIN students cs ON cs.id=cp.student_id WHERE c.entry_id=e.id AND (
          cp.created_by<>u.id OR cs.created_by<>u.id OR c.student_id<>cp.student_id
          OR (e.preparation_id IS NOT NULL AND c.preparation_id<>e.preparation_id)
          OR (c.membership_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM group_memberships m
              WHERE m.id=c.membership_id AND m.group_id=e.group_id AND m.preparation_id=c.preparation_id AND m.student_id=c.student_id))))
SQL);
        $this->run(<<<'SQL'
UPDATE calendar_work_hours w JOIN (
    SELECT entity_id,MIN(actor_id) AS owner FROM calendar_history WHERE entity_type='work_hours' AND action='created'
    GROUP BY entity_id HAVING COUNT(DISTINCT actor_id)=1
) h ON h.entity_id=w.id JOIN users u ON u.id=h.owner AND u.role='teacher'
SET w.teacher_id=u.id
SQL);
        // Tariffs and ledger are immutable. Existing tariffs use a separate ownership table.
        $this->run("CREATE TABLE finance_tariff_owners (
            tariff_id BIGINT UNSIGNED PRIMARY KEY, teacher_id BIGINT UNSIGNED NOT NULL,
            FOREIGN KEY (tariff_id) REFERENCES finance_tariffs(id), FOREIGN KEY (teacher_id) REFERENCES users(id)
        ) ENGINE=InnoDB");
        $this->run(<<<'SQL'
INSERT INTO finance_tariff_owners(tariff_id,teacher_id)
SELECT t.id,MIN(l.actor_id) FROM finance_tariffs t JOIN finance_ledger l
    ON CAST(l.details->>'$.after.id' AS UNSIGNED)=t.id
JOIN users u ON u.id=l.actor_id AND u.role='teacher'
WHERE l.kind IN ('tariff_created','tariff_revised')
GROUP BY t.id HAVING COUNT(DISTINCT l.actor_id)=1
SQL);
        do {
            $this->run(<<<'SQL'
DELETE x FROM finance_tariff_owners x JOIN finance_tariffs t ON t.id=x.tariff_id
LEFT JOIN finance_tariff_owners p ON p.tariff_id=t.previous_id
WHERE t.previous_id IS NOT NULL AND (p.teacher_id IS NULL OR p.teacher_id<>x.teacher_id)
SQL);
        } while ($this->db->affectedRows() > 0);
        // Hide old broadcasts and cancel pending deliveries before a worker can consume a guessed recipient.
        $this->run(<<<'SQL'
UPDATE notification_inbox n JOIN users u ON u.id=n.user_id AND u.role='teacher'
LEFT JOIN calendar_entries e ON e.id=n.object_id AND n.object_type='lesson'
SET n.in_app=0
WHERE (n.category IN ('payment','package') OR (n.category='lesson' AND NOT (e.teacher_id <=> n.user_id)))
SQL);
        $this->run(<<<'SQL'
UPDATE notification_deliveries d JOIN notification_inbox n ON n.id=d.notification_id
JOIN users u ON u.id=n.user_id AND u.role='teacher'
LEFT JOIN calendar_entries e ON e.id=n.object_id AND n.object_type='lesson'
SET d.status='cancelled'
WHERE d.status IN ('pending','sending') AND
  (n.category IN ('payment','package') OR (n.category='lesson' AND NOT (e.teacher_id <=> n.user_id)))
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the verified pre-024 backup instead of discarding ownership.');
    }

    private function run(string $sql): void
    {
        if ($this->db->query($sql) === false) {
            throw new RuntimeException('Could not establish data ownership.');
        }
    }
}

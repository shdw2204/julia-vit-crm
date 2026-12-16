<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/progress.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$base = $teacher ? 'teacher/learning/plans' : 'student/learning';
$percent = static fn (array $stats): string => $stats['total'] === 0 ? 'Пока нет данных'
    : number_format($stats['done'] * 100 / $stats['total'],1,',','') . '%';
?>
<section class="panel progress-screen">
    <h2><?= $teacher ? 'Назначенные учебные планы' : 'Мой учебный план' ?></h2>
    <?php if ($teacher): ?>
        <p><a class="button primary" data-drawer-link href="<?= site_url('teacher/learning/plans/new') ?>">+ Создать план</a></p>
        <form method="get" class="progress-filters" action="<?= site_url($base) ?>">
            <?php if ($filters['batch']): ?><input type="hidden" name="batch" value="<?= $filters['batch'] ?>"><?php endif; ?>
            <?php foreach (['student'=>'Ученик','preparation'=>'Подготовка','group'=>'Группа'] as $key=>$label): ?>
                <label><?= esc($label) ?> <select name="<?= esc($key,'attr') ?>"><option value="">Все</option>
                    <?php foreach ($options[$key] as $choice): ?>
                        <option value="<?= (int) $choice['id'] ?>" <?= $filters[$key] === (int) $choice['id'] ? 'selected' : '' ?>>
                            <?= esc($choice['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select></label>
            <?php endforeach; ?>
            <button class="button secondary" type="submit">Применить</button>
        </form>
        <?php if ($filters['group'] || $filters['batch']): ?>
            <p><?= $pager->number === 1 && ! $pager->hasNext() ? 'Групповая сводка' : 'Групповая сводка по странице' ?> · участников <?= count($rows) ?> · прохождение <?= esc($percent($summary)) ?>
                · просрочено тем <?= (int) $summary['overdue'] ?> · завершено позже срока <?= (int) $summary['late_done'] ?></p>
        <?php endif; ?>
    <?php endif; ?>
    <div class="plan-table-scroll">
        <table aria-label="Учебные планы">
            <thead><tr><th>Название</th><?php if ($teacher): ?><th>Ученик</th><?php endif; ?><th>Группа</th><th>Версия</th><th>Прогресс</th><th>Просрочено</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr <?= $teacher?'data-object-row':'' ?>>
                    <th scope="row"><a href="<?= site_url("$role/learning/plan/" . (int) $row['id']) ?>" <?= $teacher?'data-object-primary':'' ?>><?= esc($row['title']) ?><?= $teacher && $row['archived_at'] ? ' · Архив' : '' ?></a></th>
                    <?php if ($teacher): ?><td><?= esc($row['full_name']) ?></td><?php endif; ?>
                    <td><?php if ($teacher && $row['group_name'] !== null): ?>
                        <a href="<?= site_url($base) ?>?batch=<?= (int) $row['group_assignment_id'] ?>"><?= esc($row['group_name']) ?></a>
                        <?php else: ?><?= esc($row['group_name'] ?? '—') ?><?php endif; ?>
                    </td>
                    <td><?= (int) $row['number'] ?></td>
                    <td><?= esc($percent($row['stats'])) ?>
                        <?php if ($row['stats']['total'] > 0): ?><progress aria-label="Завершено тем" value="<?= (int) $row['stats']['done'] ?>" max="<?= (int) $row['stats']['total'] ?>"></progress><?php endif; ?>
                    </td>
                    <td><?= (int) $row['stats']['overdue'] ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($rows === []): ?><tr><td colspan="<?= $teacher ? 6 : 5 ?>">Учебных планов по выбранным условиям пока нет.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?= view('layouts/list_page', ['pager' => $pager, 'path' => $base, 'filters' => array_filter($filters)]) ?>
</section>
<?= $this->endSection() ?>


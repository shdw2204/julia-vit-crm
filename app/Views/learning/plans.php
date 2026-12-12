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
        <p><a href="<?= site_url('teacher/learning') ?>">Библиотека программ</a></p>
        <form method="get" class="progress-filters" action="<?= site_url($base) ?>">
            <?php if ($filters['batch']): ?><input type="hidden" name="batch" value="<?= $filters['batch'] ?>"><?php endif; ?>
            <?php foreach (['student'=>'Ученик','preparation'=>'Подготовка','group'=>'Группа','program'=>'Программа'] as $key=>$label): ?>
                <label><?= esc($label) ?> <select name="<?= esc($key,'attr') ?>"><option value="">Все</option>
                    <?php foreach ($options[$key] as $choice): ?>
                        <option value="<?= (int) $choice['id'] ?>" <?= $filters[$key] === (int) $choice['id'] ? 'selected' : '' ?>>
                            <?= esc($choice['name']) ?><?= $key === 'preparation' ? ' · №' . (int) $choice['id'] : '' ?>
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
    <?php if ($rows === []): ?><p>Учебных планов по выбранным условиям пока нет.</p><?php endif; ?>
    <?php foreach ($rows as $row): ?>
        <article class="card plan-row">
            <h3><a href="<?= site_url("$role/learning/plan/" . (int) $row['id']) ?>"><?= esc($row['title']) ?></a></h3>
            <p><?= $teacher ? esc($row['full_name']) . ' · ' : '' ?>версия <?= (int) $row['number'] ?> · <?= esc($percent($row['stats'])) ?>
                · просрочено тем <?= (int) $row['stats']['overdue'] ?></p>
            <?php if ($row['group_name'] !== null): ?>
                <p><?= $teacher ? '<a href="' . site_url($base) . '?batch=' . (int) $row['group_assignment_id'] . '">' . esc($row['group_name']) . '</a>' : esc($row['group_name']) ?></p>
            <?php endif; ?>
            <?php if ($row['stats']['total'] > 0): ?>
                <progress aria-label="Завершено тем" value="<?= (int) $row['stats']['done'] ?>" max="<?= (int) $row['stats']['total'] ?>"></progress>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    <?= view('layouts/list_page', ['pager' => $pager, 'path' => $base, 'filters' => array_filter($filters)]) ?>
</section>
<?= $this->endSection() ?>

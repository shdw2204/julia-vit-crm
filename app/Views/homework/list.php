<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/homework.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Calendar\Schedule;
use App\Libraries\Homework\HomeworkService;
$base = $teacher ? 'teacher/homework' : 'student/homework';
$last = $rows === [] ? null : end($rows)['id'];
?>
<section class="panel homework-screen">
    <div class="module-head">
    <h2><?= $teacher ? 'Домашние задания' : 'Мои задания' ?></h2>
    <?php if ($teacher): ?>
        <p><a data-drawer-link class="button primary" href="<?= site_url("$base/create") ?>">Создать задание</a></p>
        </div>
    <?php if ($filterError): ?><p role="alert"><?= esc($filterError) ?></p><?php endif; ?>
        <details open class="filter-drawer"><summary>Фильтры</summary>
    <form method="get" action="<?= site_url($base) ?>">
            <label>Ученик <select name="student"><option value="">Все</option>
                <?php foreach ($options['students'] as $row): ?>
                    <option value="<?= (int) $row['student_id'] ?>" <?= $filters['student'] === (int) $row['student_id'] ? 'selected' : '' ?>><?= esc($row['full_name']) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>Группа <select name="group"><option value="">Все</option>
                <?php foreach ($options['groups'] as $row): ?>
                    <option value="<?= (int) $row['id'] ?>" <?= $filters['group'] === (int) $row['id'] ? 'selected' : '' ?>><?= esc($row['name']) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>Состояние <select name="status"><option value="">Все</option>
                <?php foreach (HomeworkService::STATES as $key => $label): ?>
                    <option value="<?= esc($key, 'attr') ?>" <?= $filters['status'] === $key ? 'selected' : '' ?>><?= esc($label) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>Срок с <input type="date" name="from" value="<?= esc($filters['from'], 'attr') ?>"></label>
            <label>По <input type="date" name="through" value="<?= esc($filters['through'], 'attr') ?>"></label>
            <button type="submit" class="button">Применить</button>
        </form>
    </details>
    <?php else: ?>
        <nav class="tabs" aria-label="Список заданий">
            <a href="<?= site_url($base) ?>" <?= $filters['history'] === 0 ? 'aria-current="page"' : '' ?>>Активные</a>
            <a href="<?= site_url($base) ?>?history=1" <?= $filters['history'] === 1 ? 'aria-current="page"' : '' ?>>История</a>
        </nav>
    <?php endif; ?>
    <?php if ($rows === []): ?><p class="module-empty">Заданий пока нет.</p><?php endif; ?>
    <?php if ($rows): ?><div class="task-columns" aria-hidden="true"><span>Задание</span><span>Статус</span><span>Срок сдачи</span></div><?php endif; ?>
    <ul class="homework-list">
        <?php foreach ($rows as $row): ?>
            <?php $status = $teacher ? $row['status'] : HomeworkService::displayState($row['status'], $row['work_status'], $row['due_at']); ?>
            <li><a href="<?= site_url("$base/" . (int) $row['id']) ?>"><?= esc($row['title']) ?></a>
                <span class="status-pill"><?= esc(HomeworkService::STATES[$status]) ?></span>
                <span class="muted">до <?= esc(Schedule::fromUtc($row['due_at'], $zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?></span>
            </li>
        <?php endforeach; ?>
    </ul>
    <p>Часовой пояс: <?= esc($zone->getName()) ?></p>
    <?php if ($hasNext && $last !== null): ?>
        <a href="<?= esc(site_url($base) . '?' . http_build_query($filters + ['before' => $last]), 'attr') ?>">Более ранние</a>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>


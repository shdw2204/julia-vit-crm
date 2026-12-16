<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/homework.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Calendar\Schedule;
use App\Libraries\Homework\HomeworkService;
$teacher = true;
$url = 'teacher/homework/' . (int) $task['id'];
$events = ['created' => 'Черновик создан', 'edited' => 'Условия изменены', 'published' => 'Опубликовано',
    'answer_saved' => 'Черновик ответа сохранён', 'submitted' => 'Работа отправлена', 'returned' => 'Возвращено',
    'accepted' => 'Принято', 'cancelled' => 'Отменено', 'archived' => 'В архиве', 'material_removed' => 'Материал скрыт', 'file_downloaded' => 'Файл выдан'];
?>
<section class="panel homework-screen">
    <p><a href="<?= site_url('teacher/homework') ?>">Все задания</a></p>
    <?php foreach (['success', 'error'] as $kind): ?>
        <?php if ($flash = session()->getFlashdata($kind)): ?><p role="status"><?= esc($flash) ?></p><?php endif; ?>
    <?php endforeach; ?>
    <?php if ($linked = json_decode($task['plan_topic'] ?? 'null',true)): ?><p><?= esc($linked['label']) ?></p><?php endif; ?>
    <?php if ($task['status']==='draft'): ?>
        <form method="post" action="<?= site_url("$url/edit") ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="version" value="<?= (int)$task['version'] ?>">
            <button type="submit" class="button primary" name="action" value="publish_saved">Опубликовать</button>
        </form>
    <?php endif; ?>
    <?php require __DIR__ . '/summary.php'; ?>
    <?php if (in_array($task['status'], ['draft', 'published'], true)): ?>
        <p><a data-drawer-link href="<?= site_url("$url/edit") ?>">Редактировать</a></p>
    <?php endif; ?>
    <?php foreach (['cancelled' => 'Отменить задание', 'archived' => 'Архивировать задание'] as $action => $label): ?>
        <?php if (($action === 'cancelled' && in_array($task['status'], ['draft', 'published'], true))
            || ($action === 'archived' && in_array($task['status'], ['published', 'cancelled'], true))): ?>
            <form method="post" action="<?= site_url("$url/$action") ?>"><?= csrf_field() ?>
                <input type="hidden" name="version" value="<?= (int) $task['version'] ?>"><button class="button" type="submit"><?= esc($label) ?></button>
            </form>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($materials !== []): ?>
        <h3>Учебные материалы</h3>
        <ul><?php foreach ($materials as $file): ?>
            <li><a href="<?= site_url('homework/files/' . (int) $file['id']) ?>"><?= esc($file['display_name']) ?></a>
                <?php if (in_array($task['status'], ['draft', 'published'], true)): ?>
                    <form method="post" action="<?= site_url("$url/materials/" . (int) $file['id'] . '/remove') ?>">
                        <?= csrf_field() ?><input type="hidden" name="version" value="<?= (int) $task['version'] ?>">
                        <button type="submit">Скрыть материал</button>
                    </form>
                <?php endif; ?>
            </li>
        <?php endforeach; ?></ul>
    <?php endif; ?>
    <h3>Назначенные ученики</h3>
    <?php if ($assigned === []): ?><p>Задание ещё никому не назначено.</p><?php endif; ?>
    <ul><?php foreach ($assigned as $row): ?>
        <li><a href="<?= site_url("$url/work/" . (int) $row['id']) ?>"><?= esc($row['full_name']) ?></a>
            · <?= esc(HomeworkService::STATES[HomeworkService::displayState($task['status'], $row['status'], $task['due_at'])]) ?></li>
    <?php endforeach; ?></ul>
    <?= view('layouts/list_page', ['pager' => $pager, 'path' => $url]) ?>
    <h3>Журнал действий</h3>
    <ul><?php foreach ($history as $event): ?>
        <li><?= esc(Schedule::fromUtc($event['occurred_at'], $zone)->format(\App\Libraries\System\TeacherDisplay::pattern('seconds'))) ?>
            · <?= esc($events[$event['action']] ?? $event['action']) ?>
            <?php $change = json_decode($event['details'], true)['material_url'] ?? null; ?>
            <?php if ($change !== null): ?>
                <details><summary>Ссылка на материал</summary>
                    <p>Было · <?= esc($change['before'] ?? 'Без ссылки') ?></p>
                    <p>Стало · <?= esc($change['after'] ?? 'Без ссылки') ?></p>
                </details>
            <?php endif; ?>
            <?php if ($event['recipient_id'] !== null): ?>· работа №<?= (int) $event['recipient_id'] ?><?php endif; ?>
        </li>
    <?php endforeach; ?></ul>
</section>
<?= $this->endSection() ?>


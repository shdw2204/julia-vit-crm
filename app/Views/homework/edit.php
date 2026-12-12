<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/homework.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Calendar\Schedule;
$url = $task === null ? 'teacher/homework/create' : 'teacher/homework/' . (int) $task['id'] . '/edit';
$preparations = (array) old('preparations', json_decode($task['preparation_ids'] ?? '[]', true), false);
$groups = (array) old('groups', json_decode($task['group_ids'] ?? '[]', true), false);
$materialUrl = old('material_url', $task['material_url'] ?? '', false);
$due = isset($task['due_at']) ? Schedule::fromUtc($task['due_at'], $zone)->format('Y-m-d\TH:i') : '';
?>
<div data-drawer-page="<?= esc($task === null ? 'Новое домашнее задание' : 'Редактировать задание', 'attr') ?>" data-back="<?= esc(site_url($task === null ? 'teacher/homework' : 'teacher/homework/'.(int) $task['id']), 'attr') ?>">
<section class="panel homework-screen">
    <h2><?= $task === null ? 'Новое домашнее задание' : 'Редактирование задания' ?></h2>
    <p><a href="<?= site_url($task === null ? 'teacher/homework' : 'teacher/homework/' . (int) $task['id']) ?>">Назад</a></p>
    <?php if ($error = session()->getFlashdata('error')): ?><p role="alert"><?= esc($error) ?></p><?php endif; ?>
    <form method="post" enctype="multipart/form-data" action="<?= site_url($url) ?>" class="homework-form">
        <?= csrf_field() ?>
        <input type="hidden" name="version" value="<?= (int) ($task['version'] ?? 0) ?>">
        <fieldset><legend>Задание</legend>
        <p><label>Название <input name="title" maxlength="180" required value="<?= esc((string) old('title', $task['title'] ?? '', false), 'attr') ?>"></label></p>
        <p><label>Описание <textarea name="description" rows="3" maxlength="4000" required><?= esc((string) old('description', $task['description'] ?? '', false)) ?></textarea></label></p>
        <p><label>Подробные инструкции <textarea name="instructions" rows="6" maxlength="12000"><?= esc((string) old('instructions', $task['instructions'] ?? '', false)) ?></textarea></label></p>
        <p><label>Ссылка на материал
            <input type="url" name="material_url" maxlength="4096" placeholder="https://…"
                value="<?= esc(is_string($materialUrl) ? $materialUrl : '', 'attr') ?>">
        </label></p>
        <p><label>Срок выполнения (<?= esc($zone->getName()) ?>)
            <input name="due" type="datetime-local" value="<?= esc((string) old('due', $due, false), 'attr') ?>" required>
        </label></p>
        </fieldset>
        <?php if (($task['status'] ?? 'draft') === 'draft'): ?>
            <fieldset><legend>Назначить по подготовкам</legend>
                <?php if (!$options['preparations']): ?><p>Доступных подготовок нет.</p><?php endif; ?>
                <?php foreach ($options['preparations'] as $row): ?>
                    <div><label><input type="checkbox" name="preparations[]" value="<?= (int) $row['id'] ?>"
                        <?= in_array((int) $row['id'], array_map('intval', $preparations), true) ? 'checked' : '' ?>>
                        <?= esc($row['full_name'] . ' · ' . $row['subject']) ?></label></div>
                <?php endforeach; ?>
            </fieldset>
            <fieldset><legend>Назначить группам</legend>
                <?php if (!$options['groups']): ?><p>Доступных групп нет.</p><?php endif; ?>
                <?php foreach ($options['groups'] as $row): ?>
                    <div><label><input type="checkbox" name="groups[]" value="<?= (int) $row['id'] ?>"
                        <?= in_array((int) $row['id'], array_map('intval', $groups), true) ? 'checked' : '' ?>> <?= esc($row['name']) ?></label></div>
                <?php endforeach; ?>
            </fieldset>
            <p><label>Номер связанного занятия <input name="lesson_id" type="number" min="1"
                value="<?= esc((string) old('lesson_id', $task['lesson_id'] ?? '', false), 'attr') ?>"></label>
                <a href="<?= site_url('teacher/calendar') ?>">Календарь</a></p>
        <?php else: ?>
            <p>Список назначений зафиксирован при публикации.</p>
        <?php endif; ?>
        <fieldset><legend>Вложения</legend>
        <p><label>Учебные материалы <input type="file" name="files[]" multiple accept=".pdf,.png,.jpg,.jpeg,.txt"></label></p>
        <p>PDF, PNG, JPEG или TXT. До 20 МБ на файл, не более пяти за одну загрузку.</p>
        </fieldset>
        <button class="button primary" type="submit" name="action" value="save"><?= ($task['status'] ?? 'draft') === 'draft' ? 'Сохранить черновик' : 'Сохранить изменения' ?></button>
        <?php if (($task['status'] ?? 'draft') === 'draft'): ?>
            <button class="button" type="submit" name="action" value="publish">Опубликовать</button>
        <?php endif; ?>
    </form>
</section>
</div>
<?= $this->endSection() ?>

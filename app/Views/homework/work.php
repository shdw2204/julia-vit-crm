<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/homework.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Calendar\Schedule;
use App\Libraries\Homework\HomeworkService;
$assignment = (int) $task['id'];
$recipient = (int) $work['id'];
$url = $teacher ? "teacher/homework/$assignment/work/$recipient" : "student/homework/$recipient";
?>
<section class="panel homework-screen">
    <p><a href="<?= site_url($teacher ? "teacher/homework/$assignment" : 'student/homework') ?>"><?= $teacher ? 'К заданию' : 'К моим заданиям' ?></a></p>
    <?php foreach (['success', 'error'] as $kind): ?>
        <?php if ($flash = session()->getFlashdata($kind)): ?><p role="status"><?= esc($flash) ?></p><?php endif; ?>
    <?php endforeach; ?>
    <?php require __DIR__ . '/summary.php'; ?>
    <?php if ($teacher): ?><h3><?= esc($work['full_name']) ?></h3><?php endif; ?>
    <p>Работа · <?= esc(HomeworkService::STATES[HomeworkService::displayState($task['status'], $work['status'], $task['due_at'])]) ?></p>
    <?php if ($materials !== []): ?>
        <h3>Учебные материалы</h3><ul><?php foreach ($materials as $file): ?>
            <li><a href="<?= site_url('homework/files/' . (int) $file['id']) ?>"><?= esc($file['display_name']) ?></a></li>
        <?php endforeach; ?></ul>
    <?php endif; ?>
    <?php if (!$teacher && $task['status'] === 'published' && in_array($work['status'], ['assigned', 'in_progress', 'returned'], true)): ?>
        <h3>Ответ</h3>
        <form data-drawer-form="Ответить на задание" method="post" enctype="multipart/form-data" action="<?= site_url("$url/draft") ?>">
            <?= csrf_field() ?><input type="hidden" name="version" value="<?= (int) $work['version'] ?>">
            <p><label>Ваш ответ <textarea name="answer" rows="6" maxlength="12000"><?= esc(($attempts[0]['submitted_at'] ?? null) === null ? ($attempts[0]['answer'] ?? '') : '') ?></textarea></label></p>
            <p><label>Вложения <input name="files[]" type="file" multiple accept=".pdf,.png,.jpg,.jpeg,.txt"></label></p>
            <button class="button" type="submit">Сохранить черновик</button>
            <button class="button" type="submit" formaction="<?= site_url("$url/submit") ?>">Отправить работу</button>
        </form>
    <?php endif; ?>
    <?php if ($teacher && $task['status'] === 'published' && $work['status'] === 'submitted'): ?>
        <h3>Проверка</h3>
        <form data-drawer-form="Проверить работу" method="post" action="<?= site_url("$url/accepted") ?>">
            <?= csrf_field() ?><input type="hidden" name="version" value="<?= (int) $work['version'] ?>">
            <p><label>Комментарий <textarea name="feedback" rows="4" maxlength="8000"></textarea></label></p>
            <p><label>Оценка <input name="grade" maxlength="40"></label></p>
            <p><label>Шкала <select name="grade_scale"><option value="">Текстовая или без шкалы</option>
                <?php foreach (\App\Libraries\Progress\ProgressScore::SCALES as $key => $label): ?>
                    <option value="<?= esc($key, 'attr') ?>"><?= esc($label) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>Максимум для шкалы «Баллы» <input name="grade_max" inputmode="decimal" maxlength="10"></label></p>
            <button class="button" type="submit">Принять работу</button>
            <button class="button" type="submit" formaction="<?= site_url("$url/returned") ?>">Вернуть на доработку</button>
        </form>
    <?php endif; ?>
    <h3>История попыток</h3>
    <?php if ($attempts === []): ?><p>Попыток пока нет.</p><?php endif; ?>
    <?php foreach ($attempts as $attempt): ?>
        <article class="card" id="attempt-<?= (int) $attempt['id'] ?>">
            <h4>Попытка №<?= (int) $attempt['attempt_no'] ?></h4>
            <p><?= $attempt['submitted_at'] === null ? 'Черновик' : esc(Schedule::fromUtc($attempt['submitted_at'], $zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?>
                <?php if ($attempt['submitted_at'] !== null && $attempt['submitted_at'] > $attempt['submitted_due_at']): ?> · Сдано после срока<?php endif; ?>
            </p>
            <p style="white-space: pre-wrap; overflow-wrap: anywhere"><?= esc($attempt['answer']) ?></p>
            <?php if ($attempt['files'] !== []): ?>
                <ul><?php foreach ($attempt['files'] as $file): ?>
                    <li><a href="<?= site_url('homework/files/' . (int) $file['id']) ?>"><?= esc($file['display_name']) ?></a></li>
                <?php endforeach; ?></ul>
            <?php endif; ?>
            <?php if ($attempt['reviewed_at'] !== null): ?>
                <p><?= esc(HomeworkService::STATES[$attempt['decision']]) ?><?= $attempt['grade'] !== null ? ' · Оценка: ' . esc($attempt['grade']) : '' ?></p>
                <?php if ($attempt['grade_scale'] !== null): ?>
                    <p><?= esc(\App\Libraries\Progress\ProgressScore::SCALES[$attempt['grade_scale']]) ?> · максимум <?= esc($attempt['grade_max']) ?></p>
                <?php endif; ?>
                <p style="white-space: pre-wrap; overflow-wrap: anywhere"><?= esc($attempt['feedback']) ?></p>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
</section>
<?= $this->endSection() ?>


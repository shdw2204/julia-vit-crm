<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/calendar.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?= $this->include('calendar/header') ?>
<div data-drawer-page="<?= esc('Редактировать серию', 'attr') ?>" data-back="<?= esc(site_url('teacher/calendar/settings'), 'attr') ?>">
<form class="panel student-form calendar-form" method="post" action="<?= site_url('teacher/calendar/' . $path) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="expected_series" value="<?= (int) $latest['id'] ?>">
    <?php if ($entry === null): ?>
        <input type="hidden" name="scope" value="unfinished">
        <p>Изменятся все незавершённые занятия серии.</p>
    <?php else: ?>
        <label>Область изменения
            <select name="scope">
                <option value="following">Выбранное и последующие занятия</option>
                <option value="unfinished" <?= old('scope', '', false) === 'unfinished' ? 'selected' : '' ?>>Все незавершённые занятия</option>
            </select>
        </label>
        <p class="muted">Исходный слот выбранного занятия: <?= esc(substr($entry['occurrence_local'], 0, 16)) ?> <?= esc($rule['timezone']) ?></p>
    <?php endif; ?>
    <label>Название <input name="title" maxlength="150" required value="<?= esc(old('title', $rule['title'], false), 'attr') ?>"></label>
    <div class="form-grid">
        <label>Начало первого занятия <input type="datetime-local" name="starts_at" required value="<?= esc(old('starts_at', $start->format('Y-m-d\TH:i'), false), 'attr') ?>"></label>
        <label>Окончание первого занятия <input type="datetime-local" name="ends_at" required value="<?= esc(old('ends_at', $end->format('Y-m-d\TH:i'), false), 'attr') ?>"></label>
    </div>
    <div class="form-grid">
        <label>Повторение
            <select name="frequency">
                <option value="daily" <?= old('frequency', $rule['frequency'], false) === 'daily' ? 'selected' : '' ?>>По дням</option>
                <option value="weekly" <?= old('frequency', $rule['frequency'], false) === 'weekly' ? 'selected' : '' ?>>По неделям</option>
            </select>
        </label>
        <label>Интервал <input type="number" name="repeat_every" min="1" max="12" value="<?= esc(old('repeat_every', $rule['repeat_every'], false), 'attr') ?>" required></label>
        <label>Последняя дата серии (<?= esc($rule['timezone']) ?>) <input type="date" name="until_date" value="<?= esc(old('until_date', $rule['until_date'] ?? '', false), 'attr') ?>"></label>
    </div>
    <label>Причина изменения <input name="reason" maxlength="255" required value="<?= esc(old('reason', '', false), 'attr') ?>"></label>
    <p class="muted">Подтверждённые и отменённые занятия сохраняются в серии. Заменённые записи остаются в истории.</p>
    <button class="button primary" type="submit">Сохранить правило</button>
</form>
</div>
<?= $this->endSection() ?>

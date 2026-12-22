<?php
use App\Libraries\Calendar\CalendarService;
use App\Libraries\Calendar\Schedule;
?>
<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/calendar.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?= $this->include('calendar/header') ?>
<div data-drawer-page="Подтверждение события" data-drawer-confirmation data-back="<?= esc(site_url('teacher/calendar/' . $back), 'attr') ?>">
<section class="panel calendar-panel">
    <p role="status"><?= esc($warning->getMessage()) ?></p>
    <?php if (isset($input['title'])): ?>
        <h2><?= esc($input['title']) ?></h2>
    <?php endif; ?>
    <p class="muted">
        <?php if (isset($input['plan_start'])): ?>
            <?= esc(str_replace('T',' ',$input['plan_start'])) ?>
        <?php elseif (($input['all_day'] ?? '') === '1'): ?>
            <?= esc(substr($input['starts_at'] ?? '', 0, 10)) ?> – <?= esc(substr($input['ends_at'] ?? '', 0, 10)) ?> · Весь день
        <?php else: ?>
            <?= esc(str_replace('T', ' ', $input['starts_at'] ?? '')) ?> – <?= esc(str_replace('T', ' ', $input['ends_at'] ?? '')) ?>
        <?php endif; ?>
        · <?= esc(($warning->vacationToken !== null && ($input['all_day'] ?? '') === '1')
            ? \App\Libraries\UserTimeZone::legacy()->getName() : $zone->getName()) ?>
    </p>
    <?php if ($warning->vacationToken !== null): ?>
        <h2>Конфликтующие занятия</h2>
        <?php if ($warning->lessons === []): ?>
            <p>На выбранный интервал занятий нет.</p>
        <?php else: ?>
            <ul>
                <?php foreach ($warning->lessons as $lesson): ?>
                    <li>
                        <a href="<?= site_url('teacher/calendar/' . (int) $lesson['id']) ?>"><?= esc($lesson['title']) ?></a>
                        · <?= esc(Schedule::fromUtc($lesson['starts_at'], $zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?>
                        – <?= esc(Schedule::fromUtc($lesson['ends_at'], $zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?>
                        · <?= esc(CalendarService::STATUSES[$lesson['status']]) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($warning->canConfirm): ?>
                <p>После подтверждения запланированные занятия из списка получат статус «Конфликт». Их можно перенести или отменить.</p>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
    <div class="calendar-actions">
        <?php if ($warning->canConfirm): ?>
            <form method="post" action="<?= esc($action, 'attr') ?>">
                <?= csrf_field() ?>
                <?php foreach ($input as $key => $value): ?>
                    <input type="hidden" name="<?= esc($key, 'attr') ?>" value="<?= esc($value, 'attr') ?>">
                <?php endforeach; ?>
                <?php if ($warning->vacationToken !== null): ?>
                    <input type="hidden" name="vacation_token" value="<?= esc($warning->vacationToken, 'attr') ?>">
                <?php else: ?>
                    <input type="hidden" name="accept_outside_hours" value="1">
                <?php endif; ?>
                <button class="button primary" type="submit"><?= $warning->vacationToken !== null ? 'Подтвердить отпуск' : 'Сохранить вне рабочих часов' ?></button>
            </form>
        <?php endif; ?>
        <a class="button secondary" href="<?= esc(site_url('teacher/calendar/' . $back), 'attr') ?>">Вернуться</a>
    </div>
</section>
</div>
<?= $this->endSection() ?>


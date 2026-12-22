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
<div class="calendar-toolbar">
    <p>Серия №<?= (int) ($latest['root_series_id'] ?? $latest['id']) ?> · <?= esc($latest['timezone']) ?>
        <?= $latest['stopped_at'] !== null ? ' · Завершена' : '' ?>
    </p>
    <?php if ($latest['stopped_at'] === null && !isset($latest['personal_options'])): ?>
        <a data-drawer-link class="button secondary" href="<?= site_url('teacher/calendar/series/' . (int) $latest['id'] . '/edit') ?>">Редактировать все незавершённые</a>
    <?php endif; ?>
</div>
<section class="panel calendar-panel">
    <details>
        <summary>История правил серии</summary>
        <ul>
            <?php foreach ($versions as $version): ?>
                <li><a href="<?= site_url('teacher/calendar/history') ?>?entity=series&amp;id=<?= (int) $version['id'] ?>"><?= esc($version['title']) ?> · правило №<?= (int) $version['id'] ?></a></li>
            <?php endforeach; ?>
        </ul>
    </details>
    <h2><?= isset($latest['personal_options'])?'Личные дела':'Ближайшие занятия' ?></h2>
    <?php if ($entries === []): ?><p class="muted">В текущем горизонте серии нет событий.</p><?php endif; ?>
    <?php foreach ($entries as $entry): ?>
        <div class="calendar-toolbar calendar-row">
            <div>
                <a href="<?= site_url('teacher/calendar/' . (int) $entry['id']) ?>">
                    <?= esc(Schedule::fromUtc($entry['starts_at'], $zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?>
                    – <?= esc(Schedule::fromUtc($entry['ends_at'], $zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?>
                </a>
                <?php if ($entry['conflict_note'] !== null): ?>
                    <p class="muted"><?= esc($entry['conflict_note']) ?></p>
                <?php endif; ?>
            </div>
            <span class="status-pill"><?= esc(CalendarService::STATUSES[$entry['status']]) ?></span>
        </div>
    <?php endforeach; ?>
    <?= view('layouts/list_page', ['pager' => $pager, 'path' => 'teacher/calendar/series/' . (int) $series['id']]) ?>
</section>
<?= $this->endSection() ?>

<?php $displayFormat = (new \App\Libraries\System\Settings(db_connect()))->display((int) session('user_id')); ?>
<?php
use App\Libraries\Calendar\CalendarService;
use App\Libraries\Calendar\Schedule;

$studentCalendar = $studentCalendar ?? false;
$calendarPath = $studentCalendar ? 'student/calendar' : 'teacher/calendar';
$statuses = $statuses ?? CalendarService::STATUSES;
$types = ['lesson' => 'Занятие'] + CalendarService::BLOCKS;
$groupId = $groupId ?? null;
$weekUrl = static fn ($date) => site_url($calendarPath) . '?' . http_build_query([
    'week' => $date->format('Y-m-d'), 'status' => $status, 'group'=>$groupId ?: null,
]);
$dayNames = [1 => 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];
$items = [];
foreach ($entries as $entry) {
    $items[] = [
        $entry,
        Schedule::fromUtc($entry['starts_at'], $zone),
        Schedule::fromUtc($entry['ends_at'], $zone),
    ];
}
?>
<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/calendar.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php if (! $studentCalendar): ?><?= $this->include('calendar/header') ?><?php endif; ?>
<div class="calendar-toolbar">
    <div>
        <h2><?= esc($from->format('d.m') . ' – ' . $to->modify('-1 day')->format($displayFormat['date_format'])) ?></h2>
        <p class="muted"><?= esc($zone->getName()) ?></p>
    </div>
    <?php if (! $studentCalendar): ?>
    <div class="calendar-actions">
        <a data-drawer-link class="button primary" href="<?= site_url('teacher/calendar/create') ?>">+ Занятие</a>
        <a data-drawer-link class="button secondary" href="<?= site_url('teacher/calendar/create') ?>?type=block">+ Отпуск или событие</a>
    </div>
    <?php endif; ?>
</div>
<div class="calendar-toolbar">
    <div class="calendar-actions">
        <a class="button secondary" href="<?= esc($weekUrl($from->modify('-7 days')), 'attr') ?>" aria-label="Предыдущая неделя">←</a>
        <a class="button secondary" href="<?= esc($weekUrl($now), 'attr') ?>">Эта неделя</a>
        <a class="button secondary" href="<?= esc($weekUrl($to), 'attr') ?>" aria-label="Следующая неделя">→</a>
    </div>
    <form class="calendar-actions" method="get" action="<?= site_url($calendarPath) ?>">
        <?php if ($groupId): ?>
            <input type="hidden" name="group" value="<?= (int) $groupId ?>">
            <a href="<?= site_url($calendarPath) ?>">Все группы ×</a>
        <?php endif; ?>
        <label>Неделя <input type="date" name="week" value="<?= esc($from->format('Y-m-d'), 'attr') ?>"></label>
        <label>Статус
            <select name="status">
                <option value="">Все</option>
                <?php foreach ($statuses as $value => $label): ?>
                    <option value="<?= esc($value, 'attr') ?>" <?= $status === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button class="button secondary" type="submit">Показать</button>
    </form>
</div>
<div class="view-options" hidden>
    <button type="button" aria-pressed="true" data-mode="week">Неделя</button>
    <button type="button" aria-pressed="false" data-mode="agenda">Список</button>
</div>
<div class="calendar-week">
    <?php for ($day = $from; $day < $to; $day = $tomorrow): ?>
        <?php $tomorrow = $day->modify('+1 day'); ?>
        <section class="calendar-day <?= $day->format('Y-m-d') === $now->format('Y-m-d') ? 'calendar-today' : '' ?>">
            <h3><?= esc($dayNames[(int) $day->format('N')]) ?> <time datetime="<?= $day->format('Y-m-d') ?>"><?= $day->format('d.m') ?></time></h3>
            <?php $empty = true; ?>
            <?php foreach ($items as [$entry, $start, $end]): ?>
                <?php if ($start >= $tomorrow || $end <= $day) { continue; } ?>
                <?php $empty = false; ?>
                <a class="calendar-item calendar-<?= esc($entry['status'], 'attr') ?>" href="<?= site_url($calendarPath . '/' . (int) $entry['id']) ?>">
                    <small><?= ! $studentCalendar && $entry['all_day'] && $entry['event_timezone'] === $zone->getName() ? 'Весь день' : esc(max($start, $day)->format($displayFormat['time_format']) . '–' . ($end >= $tomorrow ? '24:00' : $end->format($displayFormat['time_format']))) ?></small>
                    <?php if ($studentCalendar): ?>
                        <strong>Занятие</strong>
                        <?php if ($entry['moved']): ?><small>Перенесено</small><?php endif; ?>
                        <?php if ($entry['series_id'] !== null): ?><small>Повторяется</small><?php endif; ?>
                    <?php else: ?>
                    <strong><?= esc($entry['title']) ?></strong>
                    <small><?= esc($entry['group_name'] ?? $entry['student_name'] ?? $types[$entry['type']]) ?></small>
                    <?php if ($entry['informational']): ?><small>Информационное</small><?php endif; ?>
                    <?php endif; ?>
                    <?php if ($entry['status'] !== 'scheduled'): ?>
                        <small><?= esc($statuses[$entry['status']]) ?></small>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
            <?php if ($empty): ?><p class="muted calendar-empty">Свободно</p><?php endif; ?>
        </section>
    <?php endfor; ?>
</div>
<?= $this->endSection() ?>

<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php
$start = (new DateTimeImmutable($entry['starts_at'], new DateTimeZone('UTC')))->setTimezone($zone);
$end = (new DateTimeImmutable($entry['ends_at'], new DateTimeZone('UTC')))->setTimezone($zone);
$status = \App\Libraries\Calendar\CalendarService::STATUSES;
$format = $displayFormat['date_format'] . ' ' . $displayFormat['time_format'];
?>
<section class="card">
    <h2>Занятие</h2>
    <p><?= esc($status[$entry['status']] ?? 'Требует уточнения') ?></p>
    <p><?= esc($start->format($format)) ?> — <?= esc($end->format($format)) ?> · <?= esc($zone->getName()) ?></p>
    <?php if ($entry['status'] === 'confirmed'): ?>
        <p><a href="<?= site_url('student/feedback') ?>?lesson=<?= (int) $entry['id'] ?>">Отзывы о занятии</a></p>
    <?php endif; ?>
    <?php if ($entry['moved']): ?><p>Занятие перенесено.</p><?php endif; ?>
    <?php if ($entry['series_id'] !== null): ?><p>Занятие из серии.</p><?php endif; ?>
    <p><a href="<?= site_url('student/calendar') ?>?week=<?= esc($start->format('Y-m-d'), 'attr') ?>">К календарю</a></p>
    <p><a href="<?= site_url('notifications') ?>">К уведомлениям</a></p>
</section>
<?= $this->endSection() ?>

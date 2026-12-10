<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php
$start = (new DateTimeImmutable($entry['starts_at'], new DateTimeZone('UTC')))->setTimezone($zone);
$end = (new DateTimeImmutable($entry['ends_at'], new DateTimeZone('UTC')))->setTimezone($zone);
$status = ['scheduled' => 'Запланировано', 'confirmed' => 'Проведено', 'cancelled' => 'Отменено',
    'conflict' => 'Требует уточнения', 'superseded' => 'Заменено'];
?>
<section class="card">
    <h2>Занятие</h2>
    <p><?= esc($status[$entry['status']] ?? 'Требует уточнения') ?></p>
    <p><?= esc($start->format('d.m.Y H:i')) ?> — <?= esc($end->format('d.m.Y H:i')) ?> · <?= esc($zone->getName()) ?></p>
    <?php if ($entry['status'] === 'confirmed'): ?>
        <p><a href="<?= site_url('student/feedback') ?>?lesson=<?= (int) $entry['id'] ?>">Отзывы о занятии</a></p>
    <?php endif; ?>
    <p><a href="<?= site_url('notifications') ?>">К уведомлениям</a></p>
</section>
<?= $this->endSection() ?>

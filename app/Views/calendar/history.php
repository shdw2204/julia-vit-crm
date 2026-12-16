<?php
use App\Libraries\Calendar\Schedule;
$labels = [
    'created' => 'Создание', 'generated' => 'Генерация серии', 'rescheduled' => 'Перенос',
    'cancelled' => 'Отмена', 'confirmed' => 'Подтверждение проведения', 'attendance' => 'Посещаемость',
    'charge_decision' => 'Решение о списании', 'charge_default' => 'Решение о списании по умолчанию',
    'outside_hours' => 'Подтверждение записи вне рабочих часов', 'vacation_conflict' => 'Конфликт с отпуском',
    'series_revised' => 'Изменение правила серии', 'series_superseded' => 'Замена занятия при редактировании серии', 'stopped' => 'Завершение серии', 'disabled' => 'Отключение',
];
$entities = ['entry' => 'Событие', 'series' => 'Серия', 'work_hours' => 'Рабочий интервал'];
$displayJson = static fn (string $json): string => (string) json_encode(json_decode($json, true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
?>
<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/calendar.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?= $this->include('calendar/header') ?>
<section class="panel calendar-panel">
    <?php if ($type !== null && isset($entities[$type])): ?>
        <p><?= esc($entities[$type]) ?><?= $id === false ? '' : ' №' . (int) $id ?> · <a href="<?= site_url('teacher/calendar/history') ?>">Все изменения</a></p>
    <?php endif; ?>
    <?php if ($records === []): ?><p class="muted">Изменений пока нет.</p><?php endif; ?>
    <?php foreach ($records as $record): ?>
        <details class="calendar-row">
            <summary>
                <?= esc(Schedule::fromUtc($record['occurred_at'], $zone)->format(\App\Libraries\System\TeacherDisplay::pattern('seconds'))) ?>
                · <?= esc($labels[$record['action']] ?? $record['action']) ?>
                · <?= esc($entities[$record['entity_type']]) ?> №<?= (int) $record['entity_id'] ?>
            </summary>
            <p><?= esc($record['actor'] ?? 'Системная задача') ?><?= $record['reason'] === null ? '' : ' · ' . esc($record['reason']) ?></p>
            <?php if ($record['entity_type'] === 'entry'): ?>
                <p><a href="<?= site_url('teacher/calendar/' . (int) $record['entity_id']) ?>">Открыть событие</a></p>
            <?php endif; ?>
            <div class="calendar-two">
                <?php if ($record['before_state'] !== null): ?>
                    <div><h3>До изменения</h3><pre><?= esc($displayJson($record['before_state'])) ?></pre></div>
                <?php endif; ?>
                <div><h3>После изменения</h3><pre><?= esc($displayJson($record['after_state'])) ?></pre></div>
            </div>
        </details>
    <?php endforeach; ?>
    <?php if ($next): ?>
        <?php $params = ['entity' => $type, 'id' => $id ?: null, 'before' => end($records)['id']]; ?>
        <a class="button secondary" href="<?= esc(site_url('teacher/calendar/history') . '?' . http_build_query($params), 'attr') ?>">Более ранние изменения</a>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>


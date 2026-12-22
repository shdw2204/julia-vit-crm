<?php $displayFormat = (new \App\Libraries\System\Settings(db_connect()))->display((int) session('user_id')); ?>
<?php
use App\Libraries\Calendar\CalendarService;
use App\Libraries\Calendar\Schedule;

$path = 'teacher/calendar/' . (int) $entry['id'];
$start = Schedule::fromUtc($entry['starts_at'], $zone);
$end = Schedule::fromUtc($entry['ends_at'], $zone);
$editZone = CalendarService::editZone($entry, $zone);
$editStart = $start->setTimezone($editZone);
$editEnd = $end->setTimezone($editZone);
$endDisplay = $entry['all_day'] ? $editEnd->modify('-1 day') : $editEnd;
$displayStart = $entry['all_day'] ? $editStart : $start;
$displayEnd = $entry['all_day'] ? $endDisplay : $end;
$displayZone = $entry['all_day'] ? $editZone : $zone;
$format = \App\Libraries\System\TeacherDisplay::pattern($entry['all_day'] ? 'date' : 'datetime');
$type = $entry['type'] === 'lesson'
    ? ($group === null ? 'Индивидуальное занятие' : 'Групповое занятие · ' . $group['name'])
    : CalendarService::BLOCKS[$entry['type']] . ($entry['informational'] ? ' · Информационное' : '');
?>
<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/calendar.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?= $this->include('calendar/header') ?>
<div class="calendar-event-preview" data-event-date="<?= esc($displayStart->format('Y-m-d'),'attr') ?>" data-drawer-preview="<?= esc($recipient.($entry['title']!==$recipient?' · '.$entry['title']:''), 'attr') ?>">
<div class="panel calendar-panel">
    <div class="calendar-toolbar">
        <div>
            <div class="lesson-recipient"><span class="roster-face"><?= esc(mb_strtoupper(mb_substr($recipient,0,1))) ?></span><div><strong><?= esc($recipient) ?></strong><p class="muted"><?= esc($type) ?></p></div></div>
            <h2><?= esc($displayStart->format($format) . ' – ' . $displayEnd->format($format)) ?></h2>
            <p><?= esc($displayZone->getName()) ?><?= $entry['all_day'] ? ' · Весь день' : '' ?></p>
        </div>
        <span class="status-pill lesson-status-<?= esc($entry['status'],'attr') ?>"><?= esc(CalendarService::STATUSES[$entry['status']]) ?></span>
    </div>
    <?php if ($entry['type']==='personal'): ?>
        <?php if ($entry['conflict_note']): ?><p class="notice error"><?= esc($entry['conflict_note']) ?></p><?php endif; ?>
        <?php if ($open): ?>
            <?= view('calendar/personal',compact('zone','now','prefill','series','latestId')+['event'=>$entry]) ?>
        <?php else: ?>
            <p><?= esc(json_decode($entry['personal_options'] ?? '{}',true)['comment'] ?? '') ?></p>
        <?php endif; ?>
        <a href="<?= site_url('teacher/calendar/history') ?>?entity=entry&amp;id=<?= (int)$entry['id'] ?>">История события</a>
</div>
    <?php else: ?>
    <?php if ($series !== null): ?>
        <p><a href="<?= site_url('teacher/calendar/series/' . (int) $series['id']) ?>">Повторяющаяся серия</a> · исходный слот <?= esc(substr($entry['occurrence_local'], 0, 16)) ?> <?= esc($series['timezone']) ?></p>
    <?php endif; ?>
    <?php if ($entry['replacement_series_id'] !== null): ?>
        <p><a href="<?= site_url('teacher/calendar/series/' . (int) $entry['replacement_series_id']) ?>">Открыть новое правило серии</a></p>
    <?php elseif ($open && $series !== null): ?>
        <p><a data-drawer-link href="<?= site_url($path . '/edit-series') ?>">Редактировать несколько занятий серии</a></p>
    <?php endif; ?>
    <?php if ($entry['conflict_note'] !== null): ?>
        <p class="notice error"><?= esc($entry['conflict_note']) ?></p>
    <?php endif; ?>
    <?php if ($entry['confirmed_at'] !== null): ?>
        <?php if ((int) $entry['confirmed_by'] === (int) session('user_id')): ?>
            <p><a href="<?= site_url('teacher/feedback') ?>?lesson=<?= (int) $entry['id'] ?>">Отзывы о занятии</a></p>
        <?php endif; ?>
        <p>Подтверждено <?= esc(Schedule::fromUtc($entry['confirmed_at'], $zone)->format($displayFormat['date_format'].' '.$displayFormat['time_format'])) ?></p>
    <?php endif; ?>
    <a class="small-link" href="<?= site_url('teacher/calendar/history') ?>?entity=entry&amp;id=<?= (int) $entry['id'] ?>">История события</a>
</div>

<?php if ($cards): ?><?= view('calendar/conduct', compact('cards','context','balances','path','canConfirm','entry','displayStart','displayEnd')) ?><?php endif; ?>
<?php if ($open): ?>
    <div class="calendar-two">
        <details class="panel calendar-panel" <?= $prefill ? 'open' : '' ?>>
            <summary><?= $series === null ? 'Изменить событие' : 'Редактировать только это занятие' ?></summary>
            <form data-drawer-form="Перенести событие" class="student-form" method="post" action="<?= site_url($path . '/move') ?>">
                <?= csrf_field() ?>
                <label>Название <input name="title" maxlength="150" required value="<?= esc(old('title', $entry['title'], false), 'attr') ?>"></label>
                <?php if ($entry['type'] === 'personal'): ?>
                    <label>Вид личного события
                        <select name="personal_mode">
                            <option value="blocking">Блокирующее</option>
                            <option value="informational" <?= $entry['informational'] ? 'selected' : '' ?>>Информационное</option>
                        </select>
                    </label>
                <?php endif; ?>
                <p class="muted">Зона ввода <?= esc($editZone->getName()) ?></p>
                <div class="form-grid">
                    <label>Новое начало <input type="datetime-local" name="starts_at" required value="<?= esc(old('starts_at', $prefill['starts_at'] ?? $editStart->format('Y-m-d\TH:i'), false), 'attr') ?>"></label>
                    <label>Новое окончание <input type="datetime-local" name="ends_at" required value="<?= esc(old('ends_at', $prefill['ends_at'] ?? $endDisplay->format('Y-m-d\TH:i'), false), 'attr') ?>"></label>
                </div>
                <label>Причина изменения <input name="reason" maxlength="255" required></label>
                <button class="button primary" type="submit">Сохранить изменение</button>
            </form>
        </details>
        <details class="panel calendar-panel">
            <summary>Отменить событие</summary>
            <form data-drawer-form="Отменить событие" class="student-form" method="post" action="<?= site_url($path . '/cancel') ?>">
                <?= csrf_field() ?>
                <label>Причина отмены <input name="reason" maxlength="255" required></label>
                <button class="button secondary" type="submit">Отменить событие</button>
            </form>
        </details>
    </div>
<?php endif; ?>

<?php if ($entry['type'] === 'lesson'): ?>
    <section class="panel calendar-panel">
        <div class="calendar-toolbar">
            <h2>Участники</h2>
            <?php if ($canConfirm): ?>
                <form method="post" action="<?= site_url($path . '/confirm') ?>">
                    <?= csrf_field() ?>
                    <button class="button primary" type="submit">Подтвердить проведение</button>
                </form>
            <?php endif; ?>
        </div>
        <?php if ($participants === []): ?><p class="muted">В составе занятия пока нет участников.</p><?php endif; ?>
        <?php foreach ($participants as $participant): ?>
            <article class="calendar-participant">
                <h3><a href="<?= site_url('teacher/preparations/' . (int) $participant['preparation_id']) ?>"><?= esc($participant['full_name']) ?></a></h3>
                <p class="muted"><?= (int)($balances[$participant['preparation_id']]['lessons'] ?? 0) ?> зан. · Баланс <?= esc(\App\Libraries\Finance\Money::label($balances[$participant['preparation_id']]['cents'] ?? 0)) ?></p>
                <?php if ($entry['status'] === 'confirmed'): ?>
                    <p><a data-drawer-link href="<?= esc(site_url('teacher/progress/create') . '?' . http_build_query([
                        'lesson' => (int) $entry['id'], 'preparation' => (int) $participant['preparation_id'],
                    ]), 'attr') ?>">Добавить результат занятия</a></p>
                <?php endif; ?>
                <?php if (! $open && in_array($participant['charge_decision'],['charge','half'],true)): ?>
                    <?php if ($participant['active_debit_id'] !== null): ?>
                        <p class="muted">Списание проведено</p>
                    <?php else: ?>
                        <p><a href="<?= site_url('teacher/finance/corrections') ?>">Ожидает проведения в финансовом разделе</a></p>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if (! $open): ?>
                    <div class="calendar-two">
                    <?php
                    $fields = ['charge' => ['charge_decision', 'Решение о списании', CalendarService::CHARGE]];
                    if ($entry['status'] === 'confirmed') {
                        $fields = ['attendance' => ['attendance', 'Посещаемость', CalendarService::ATTENDANCE]] + $fields;
                    }
                    ?>
                    <?php foreach ($fields as $action => [$field, $label, $options]): ?>
                        <form data-drawer-form="Изменить участие" class="student-form" method="post" action="<?= site_url($path . '/participants/' . (int) $participant['id'] . '/' . $action) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="previous" value="<?= esc($participant[$field], 'attr') ?>">
                            <?php if ($action === 'charge'): ?>
                                <input type="hidden" name="previous_source" value="<?= esc($participant['charge_source'], 'attr') ?>">
                                <?php if ($participant['charge_source'] === 'default_absence'): ?>
                                    <p class="muted">Списание предложено по умолчанию из-за неявки. Решение можно изменить.</p>
                                <?php endif; ?>
                            <?php endif; ?>
                            <label><?= esc($label) ?>
                                <select name="value">
                                    <?php foreach ($options as $value => $text): ?>
                                        <option value="<?= esc($value, 'attr') ?>" <?= $participant[$field] === $value ? 'selected' : '' ?>><?= esc($text) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <?php if ($action === 'charge' || $participant[$field] !== 'pending'): ?>
                                <label>Причина <input name="reason" maxlength="255" required></label>
                            <?php endif; ?>
                            <button class="button secondary" type="submit">Сохранить</button>
                        </form>
                    <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
        <?= view('layouts/list_page', ['pager' => $pager, 'path' => $path]) ?>
    </section>
<?php endif; ?>
<?php endif; ?>
</div>
<?= $this->endSection() ?>

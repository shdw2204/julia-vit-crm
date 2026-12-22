<?php
use App\Libraries\Calendar\CalendarService;
use App\Libraries\Teaching;
$prior = static function (string $name, string $fallback = ''): string {
    $value = old($name, $fallback, false);
    return is_string($value) ? $value : $fallback;
};
$target = $prior('target');
$settings = $weeks[$target] ?? [];
$retrySchedule = $prior('frequency') === 'fixed_week';
$timezone = $settings['zone'] ?? $zone->getName();
$fromDefault = substr($prefill['starts_at'] ?? $now->format('Y-m-d'),0,10);
$weeklyData = static fn(string $key): string =>
    esc(json_encode($weeks[$key] ?? (object)[], JSON_THROW_ON_ERROR), 'attr');
?>
<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/calendar.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?= $this->include('calendar/header') ?>
<div data-drawer-page="<?= esc($type === 'lesson' ? 'Новое занятие' : 'Новое событие', 'attr') ?>" data-back="<?= esc(site_url('teacher/calendar'), 'attr') ?>">
<?php $personalRetry=old('personal_editor','',false)==='1'; ?>
<?php if ($type==='lesson'): ?>
<div class="personal-choices" role="group" aria-label="Тип события">
    <label><input type="radio" name="event_kind" data-event-kind value="lesson" <?= !$personalRetry?'checked':'' ?>> Занятие</label>
    <label><input type="radio" name="event_kind" data-event-kind value="personal" <?= $personalRetry?'checked':'' ?>> Личное дело</label>
</div>
<?php endif; ?>
<form class="panel student-form calendar-form" <?= $personalRetry?'hidden':'' ?> <?= $type === 'lesson' ? 'data-calendar-lesson' : '' ?>
    data-zone="<?= esc($zone->getName(),'attr') ?>" data-from="<?= esc($fromDefault,'attr') ?>" method="post" action="<?= site_url('teacher/calendar/create') ?>">
    <?= csrf_field() ?>
    <?php if ($type === 'lesson'): ?>
        <input type="hidden" name="type" value="lesson">
        <label>Подготовка или группа
            <select name="target" required>
                <option value="">Выберите</option>
                <optgroup label="Индивидуальные подготовки">
                    <?php foreach ($individuals as $p): ?>
                        <option data-minutes="<?= (int)($p['minutes'] ?? 90) ?>" data-price="<?= Teaching::rubles($p['unit_cents'] ?? null) ?>" data-schedule="<?= $weeklyData('preparation:'.$p['id']) ?>" value="preparation:<?= (int) $p['id'] ?>" <?= old('target', '', false) === 'preparation:' . $p['id'] ? 'selected' : '' ?>>
                            <?= esc(implode(' · ', [$p['full_name'], $p['subject'], $p['direction'], $p['exam_year'], 'Индивидуально'])) ?>
                        </option>
                    <?php endforeach; ?>
                </optgroup>
                <optgroup label="Группы">
                    <?php foreach ($groups as $g): ?>
                        <option data-minutes="<?= (int) ($weeks['group:'.$g['id']]['minutes'] ?? 90) ?>" data-schedule="<?= $weeklyData('group:'.$g['id']) ?>" value="group:<?= (int) $g['id'] ?>" <?= old('target', '', false) === 'group:' . $g['id'] ? 'selected' : '' ?>>
                            <?= esc(implode(' · ', [$g['name'], $g['subject'], $g['direction'], $g['exam_year'], 'Группа'])) ?>
                        </option>
                    <?php endforeach; ?>
                </optgroup>
            </select>
        </label>
    <?php else: ?>
        <label>Тип события
            <select name="type" required>
                <?php foreach (CalendarService::BLOCKS as $value => $label): ?>
                    <option value="<?= esc($value, 'attr') ?>" <?= old('type', '', false) === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Вид личного события
            <select name="personal_mode">
                <option value="blocking">Блокирующее</option>
                <option value="informational" <?= old('personal_mode', '', false) === 'informational' ? 'selected' : '' ?>>Информационное</option>
            </select>
        </label>
        <p class="muted">Для отпуска сначала откроется список конфликтующих занятий.</p>
    <?php endif; ?>
    <?php if ($type === 'lesson'): ?>
    <div class="form-grid">
        <label>Длительность, мин<input name="minutes" type="number" min="1" max="1440" value="<?= esc(old('minutes', '90', false), 'attr') ?>"></label>
        <label>Стоимость, ₽<input name="lesson_price" inputmode="decimal" value="<?= esc(old('lesson_price', '', false), 'attr') ?>"></label>
    </div>
    <label>Комментарий преподавателя<textarea name="private_note" maxlength="500" rows="2"><?= esc(old('private_note', '', false)) ?></textarea></label>
    <?php endif; ?>
    <label><?= $type==='lesson' ? 'Тема занятия' : 'Название' ?> <input type="text" name="title" maxlength="150" <?= $retrySchedule ? '' : 'required' ?> value="<?= esc(old('title', '', false), 'attr') ?>"></label>
    <p class="muted" data-lesson-zone <?= $retrySchedule ? 'hidden' : '' ?>>Зона ввода <?= esc($zone->getName()) ?>
        <?php if ($type === 'block'): ?> · Отпуска и праздники на весь день задаются по <?= esc(\App\Libraries\UserTimeZone::legacy()->getName()) ?><?php endif; ?></p>
    <fieldset class="form-grid" data-lesson-times <?= $retrySchedule ? 'hidden disabled' : '' ?>>
        <label>Начало <input type="datetime-local" name="starts_at" required value="<?= esc(old('starts_at', $prefill['starts_at'] ?? '', false), 'attr') ?>"></label>
        <label>Окончание <input type="datetime-local" name="ends_at" required value="<?= esc(old('ends_at', $prefill['ends_at'] ?? '', false), 'attr') ?>"></label>
    </fieldset>
    <?php if ($type === 'lesson'): ?>
        <div class="form-grid">
            <label>Повторение
                <select name="frequency">
                    <?php foreach (['once' => 'Без повторения', 'daily' => 'По дням', 'fixed_week' => 'Дни недели и время', 'weekly' => 'По неделям (один день)'] as $value => $label): ?>
                        <option value="<?= esc($value, 'attr') ?>" <?= old('frequency', '', false) === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <fieldset data-legacy-repeat <?= $retrySchedule ? 'hidden disabled' : '' ?>>
            <label>Интервал в днях или неделях <input type="number" name="repeat_every" min="1" max="12" value="<?= esc(old('repeat_every', '1', false), 'attr') ?>"></label>
            <label>Последняя дата серии <input type="date" name="until_date" value="<?= esc(old('until_date', '', false), 'attr') ?>"></label>
            </fieldset>
        </div>
        <p class="muted" data-legacy-hint <?= $retrySchedule ? 'hidden' : '' ?>>Оставьте последнюю дату пустой для бессрочной серии. Календарь формирует занятия на 90 дней вперёд.</p>
        <div data-teaching <?= $retrySchedule ? '' : 'hidden' ?> data-zone="<?= esc($timezone,'attr') ?>">
            <input type="hidden" name="week_revision" value="<?= esc($prior('week_revision',(string)($settings['revision'] ?? 0)),'attr') ?>">
            <?= view('components/teaching_week', compact('timezone','settings','target','prior','retrySchedule','fromDefault')) ?>
        </div>
    <?php else: ?>
        <label class="calendar-check">
            <input type="checkbox" name="all_day" value="1" <?= old('all_day', '', false) === '1' ? 'checked' : '' ?>>
            Весь день. Календарь учитывает обе выбранные даты целиком.
        </label>
    <?php endif; ?>
    <div class="form-actions"><button class="button primary" type="submit">Сохранить</button></div>
</form>
<?php if ($type==='lesson'): ?>
<?= view('calendar/personal',compact('zone','now','prefill')+['event'=>null,'series'=>null]) ?>
<?php endif; ?>
</div>
<?= $this->endSection() ?>

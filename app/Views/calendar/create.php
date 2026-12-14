<?php use App\Libraries\Calendar\CalendarService; ?>
<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/calendar.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?= $this->include('calendar/header') ?>
<div data-drawer-page="<?= esc($type === 'lesson' ? 'Новое занятие' : 'Новое событие', 'attr') ?>" data-back="<?= esc(site_url('teacher/calendar'), 'attr') ?>">
<form class="panel student-form calendar-form" method="post" action="<?= site_url('teacher/calendar/create') ?>">
    <?= csrf_field() ?>
    <?php if ($type === 'lesson'): ?>
        <input type="hidden" name="type" value="lesson">
        <label>Подготовка или группа
            <select name="target" required>
                <option value="">Выберите</option>
                <optgroup label="Индивидуальные подготовки">
                    <?php foreach ($individuals as $p): ?>
                        <option data-minutes="<?= (int)($p['minutes'] ?? 90) ?>" data-price="<?= \App\Libraries\Teaching::rubles($p['unit_cents'] ?? null) ?>" data-terms="<?= site_url('teacher/preparations/'.$p['id'].'/terms') ?>" value="preparation:<?= (int) $p['id'] ?>" <?= old('target', '', false) === 'preparation:' . $p['id'] ? 'selected' : '' ?>>
                            <?= esc(implode(' · ', [$p['full_name'], $p['subject'], $p['direction'], $p['exam_year']])) ?>
                        </option>
                    <?php endforeach; ?>
                </optgroup>
                <optgroup label="Группы">
                    <?php foreach ($groups as $g): ?>
                        <option data-minutes="<?= (int) $g['minutes'] ?>" value="group:<?= (int) $g['id'] ?>" <?= old('target', '', false) === 'group:' . $g['id'] ? 'selected' : '' ?>>
                            <?= esc(implode(' · ', [$g['name'], $g['subject'], $g['direction'], $g['exam_year']])) ?>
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
    <a hidden data-week-link>Дни недели и постоянное расписание</a>
    <label>Комментарий преподавателя<textarea name="private_note" maxlength="500" rows="2"><?= esc(old('private_note', '', false)) ?></textarea></label>
    <?php endif; ?>
    <label><?= $type==='lesson' ? 'Тема занятия' : 'Название' ?> <input type="text" name="title" maxlength="150" required value="<?= esc(old('title', '', false), 'attr') ?>"></label>
    <p class="muted">Зона ввода <?= esc($zone->getName()) ?>
        <?php if ($type === 'block'): ?> · Отпуска и праздники на весь день задаются по <?= esc(\App\Libraries\UserTimeZone::legacy()->getName()) ?><?php endif; ?></p>
    <div class="form-grid">
        <label>Начало <input type="datetime-local" name="starts_at" required value="<?= esc(old('starts_at', $prefill['starts_at'] ?? '', false), 'attr') ?>"></label>
        <label>Окончание <input type="datetime-local" name="ends_at" required value="<?= esc(old('ends_at', $prefill['ends_at'] ?? '', false), 'attr') ?>"></label>
    </div>
    <?php if ($type === 'lesson'): ?>
        <div class="form-grid">
            <label>Повторение
                <select name="frequency">
                    <?php foreach (['once' => 'Без повторения', 'daily' => 'По дням', 'weekly' => 'По неделям'] as $value => $label): ?>
                        <option value="<?= esc($value, 'attr') ?>" <?= old('frequency', '', false) === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Интервал в днях или неделях <input type="number" name="repeat_every" min="1" max="12" value="<?= esc(old('repeat_every', '1', false), 'attr') ?>"></label>
            <label>Последняя дата серии <input type="date" name="until_date" value="<?= esc(old('until_date', '', false), 'attr') ?>"></label>
        </div>
        <p class="muted">Оставьте последнюю дату пустой для бессрочной серии. Календарь формирует занятия на 90 дней вперёд.</p>
    <?php else: ?>
        <label class="calendar-check">
            <input type="checkbox" name="all_day" value="1" <?= old('all_day', '', false) === '1' ? 'checked' : '' ?>>
            Весь день. Календарь учитывает обе выбранные даты целиком.
        </label>
    <?php endif; ?>
    <div class="form-actions"><button class="button primary" type="submit">Сохранить</button></div>
</form>
</div>
<?= $this->endSection() ?>

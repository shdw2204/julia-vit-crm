<?php
use App\Libraries\Teaching;
$terms ??= [];
$settings ??= [];
$timezone ??= \App\Libraries\UserTimeZone::forUser(db_connect(),(int) session('user_id'))->getName();
$prior = static function (string $name, string $fallback = ''): string {
    $value = old($name, $fallback, false);
    return is_string($value) ? $value : $fallback;
};
$retrySchedule = $prior('apply_week') === '1' && old('format', '', false) !== 'group';
$packagePrice = $prior('pack_price', Teaching::rubles($terms['package_cents'] ?? null));

?>
<div data-teaching data-zone="<?= esc($timezone, 'attr') ?>">
<input type="hidden" name="terms_revision" value="<?= (int)($terms['revision'] ?? 0) ?>">
<input type="hidden" name="week_revision" value="<?= (int)($weekRevision ?? 0) ?>">
<?php if (isset($target)): ?><input type="hidden" name="schedule_target" value="<?= esc($target,'attr') ?>"><?php endif; ?>
<div class="form-grid">
    <label>Одно занятие, ₽<input name="unit_price" inputmode="decimal" value="<?= esc($prior('unit_price', Teaching::rubles($terms['unit_cents'] ?? null)), 'attr') ?>"></label>
    <label>Занятий в пакете<input type="number" min="1" max="10000" name="pack_count" value="<?= esc($prior('pack_count', (string)($terms['package_count'] ?? '')), 'attr') ?>"></label>
    <label>Стоимость пакета, ₽<input name="pack_price" inputmode="decimal" value="<?= esc($packagePrice, 'attr') ?>" data-custom="<?= (int)($prior('pack_price') !== '' || (isset($terms['package_cents']) && $terms['package_cents'] != $terms['unit_cents']*$terms['package_count'])) ?>"></label>
    <label>Длительность, мин<input name="minutes" type="number" min="1" max="1440" required value="<?= esc($prior('minutes', (string)($settings['minutes'] ?? $terms['minutes'] ?? 90)), 'attr') ?>"></label>
</div>
<p class="muted">Цена пакета рассчитывается автоматически. Для скидки введите свою сумму. Купленные пакеты не изменятся.</p>
<?php if (($target ?? null) === ''): ?>
<p>Расписание группы можно задать после зачисления ученика.</p>
<?php else: ?>
<label><input type="checkbox" name="apply_week" value="1" <?= $retrySchedule ? 'checked' : '' ?>> <?= $settings ? 'Изменить постоянное расписание' : 'Настроить постоянное расписание' ?></label>
<?php if ($settings): ?><p><?= count($settings['days']) ?> раз в неделю · <?= esc($settings['from'].' — '.$settings['until'].' · '.$settings['zone']) ?></p><?php endif; ?>
<div data-week <?= $retrySchedule ? '' : 'hidden' ?>>
<p><?= esc($timezone) ?> · <output data-total></output></p>
<?php if (str_starts_with($target ?? '', 'group:')): ?><p>Расписание общее для всей группы.</p><?php endif; ?>
<div class="form-grid"><label>С<input name="week_from" type="date" value="<?= esc($prior('week_from', $settings['from'] ?? ''), 'attr') ?>"></label>
<label>По<input name="week_until" type="date" value="<?= esc($prior('week_until', $settings['until'] ?? ''), 'attr') ?>"></label></div>
<?php foreach ([1=>'Понедельник','Вторник','Среда','Четверг','Пятница','Суббота','Воскресенье'] as $i=>$day): ?>
<div class="teaching-day"><label><input type="checkbox" name="day<?= $i ?>" value="1" <?= ($retrySchedule ? $prior('day'.$i) === '1' : isset($settings['days'][$i])) ? 'checked' : '' ?>> <?= $day ?></label>
<input aria-label="<?= $day ?> · начало" type="time" name="time<?= $i ?>" value="<?= esc($prior('time'.$i, $settings['days'][$i] ?? ''), 'attr') ?>"><output>—</output></div>
<?php endforeach; ?>
<p>Предпросмотр будущих занятий</p>
<div data-dates></div>
<label><input type="checkbox" name="outside" value="1" <?= $prior('outside') === '1' ? 'checked' : '' ?>> Разрешить занятия за пределами рабочих часов</label>
<label><input type="checkbox" name="confirm_week" value="1"> Подтверждаю даты и замену будущих занятий этого расписания. Лишние занятия будут отменены.</label>
</div>
<?php endif; ?>
</div>

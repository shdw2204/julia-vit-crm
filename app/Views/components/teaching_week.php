<fieldset data-week data-existing="<?= esc(json_encode(array_keys($settings['entries'] ?? [])), 'attr') ?>" data-duration="<?= (int)($settings['minutes'] ?? 0) ?>" <?= $retrySchedule ? '' : 'hidden disabled' ?>>
<p><span data-week-zone><?= esc($timezone) ?></span> · <output data-total></output></p>
<p data-shared-week <?= str_starts_with($target ?? '', 'group:') ? '' : 'hidden' ?>>Расписание общее для всей группы.</p>
<div class="form-grid"><label>С<input name="week_from" type="date" value="<?= esc($prior('week_from', $settings['from'] ?? ($fromDefault ?? '')), 'attr') ?>"></label>
<label>По<input name="week_until" type="date" value="<?= esc($prior('week_until', $settings['until'] ?? ''), 'attr') ?>"></label></div>
<div class="teaching-day"><span>День недели</span><span>Начало</span><span>Окончание</span></div>
<?php foreach ([1=>'Понедельник','Вторник','Среда','Четверг','Пятница','Суббота','Воскресенье'] as $i=>$day): ?>
<div class="teaching-day"><label><input type="checkbox" name="day<?= $i ?>" value="1" <?= ($retrySchedule ? $prior('day'.$i) === '1' : isset($settings['days'][$i])) ? 'checked' : '' ?>> <?= $day ?></label>
<input aria-label="<?= $day ?> · начало" type="time" name="time<?= $i ?>" value="<?= esc($prior('time'.$i, $settings['days'][$i] ?? ''), 'attr') ?>"><output>—</output></div>
<?php endforeach; ?>
<p>Предпросмотр будущих занятий</p>
<div data-dates></div>
<label><input type="checkbox" name="outside" value="1" <?= $prior('outside') === '1' ? 'checked' : '' ?>> Разрешить занятия за пределами рабочих часов</label>
<p data-warning hidden>Будущие занятия изменятся. Лишние занятия будут отменены.</p>
<label class="week-confirm"><input type="checkbox" name="confirm_week" value="1"><span>Подтверждаю даты занятий</span></label>
</fieldset>

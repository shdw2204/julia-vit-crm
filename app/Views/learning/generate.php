<?php
use App\Libraries\Calendar\Schedule;

$path = 'teacher/learning/plan/' . (int) $plan['id'];
$label = $proposal === null ? 'Сгенерировать учебный план' : 'Проверить изменения учебного плана';
?>
<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<section class="panel" data-drawer-page="<?= esc($label,'attr') ?>" data-back="<?= esc(site_url($path),'attr') ?>"
    <?= $proposal === null ? '' : 'data-drawer-confirmation' ?>>
    <h2><?= esc($label) ?></h2>
    <?php if ($error = session()->getFlashdata('error')): ?><p class="notice error" role="alert"><?= esc($error) ?></p><?php endif; ?>
    <?php if ($proposal === null): ?>
        <form class="student-form" method="post" action="<?= site_url("$path/generate/preview") ?>">
            <?= csrf_field() ?>
            <label>Действие <select name="mode">
                <option value="generate">Сгенерировать недостающие строки</option>
                <option value="recalculate" <?= old('mode') === 'recalculate' || service('request')->getGet('mode') === 'recalculate' ? 'selected' : '' ?>>Пересчитать автоматически заполненные строки</option>
            </select></label>
            <p class="muted"><?= esc($plan['title']) ?> · <?= esc($zone->getName()) ?></p>
            <fieldset>
                <legend>Период обучения</legend>
                <div class="form-grid">
                    <label>Дата начала <input type="date" name="from" required value="<?= esc(old('from',max($today->format('Y-m-d'),$plan['start_date'] ?? ''),false),'attr') ?>"></label>
                    <label>Дата окончания <input type="date" name="through" required value="<?= esc(old('through',$plan['target_date'] ?? $today->modify('+30 days')->format('Y-m-d'),false),'attr') ?>"></label>
                </div>
                <label>Резерв времени, % <input type="number" name="reserve" min="0" max="50" value="<?= esc(old('reserve','10',false),'attr') ?>" required></label>
                <label><input type="checkbox" name="split" value="1" <?= old('split','1') === '1' ? 'checked' : '' ?>> Разрешить делить тему между занятиями</label>
                <label><input type="checkbox" name="sections" value="1" <?= old('sections') === '1' ? 'checked' : '' ?>> Начинать новый раздел в новом занятии</label>
            </fieldset>
            <details>
                <summary>Содержание · <?= count($topics) ?> тем</summary>
                <?php foreach ($topics as $key=>$node): ?>
                    <?php if (in_array($node['status'],['done','skipped','in_progress'],true)) continue;
                    $prefix = 'topics[' . $key . ']';
                    $minutes = max(1,(int) $node['duration_minutes']); ?>
                    <fieldset>
                        <legend><?= esc($node['title']) ?></legend>
                        <div class="form-grid">
                            <label>Минимум, мин <input type="number" name="<?= $prefix ?>[minimum]" min="1" max="1440" value="<?= $minutes ?>"></label>
                            <label>Рекомендуемое время, мин <input type="number" name="<?= $prefix ?>[desired]" min="1" max="1440" value="<?= $minutes ?>"></label>
                            <label>Вес темы <input type="number" name="<?= $prefix ?>[weight]" min="1" max="10" value="1"></label>
                            <label><input type="checkbox" name="<?= $prefix ?>[optional]" value="1"> Необязательная тема</label>
                        </div>
                    </fieldset>
                <?php endforeach; ?>
            </details>
            <details>
                <summary>Дополнительные занятия</summary>
                <label><input type="checkbox" name="add_to_calendar" value="1" <?= old('add_to_calendar') === '1' ? 'checked' : '' ?>> Добавить недостающие занятия после подтверждения</label>
                <div class="form-grid">
                    <label>День недели <select name="weekday">
                        <?php foreach ([1=>'Понедельник','Вторник','Среда','Четверг','Пятница','Суббота','Воскресенье'] as $day=>$name): ?>
                            <option value="<?= $day ?>" <?= (int) old('weekday',1) === $day ? 'selected' : '' ?>><?= esc($name) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label>Начало <input type="time" name="time" value="<?= esc(old('time','16:00',false),'attr') ?>"></label>
                    <label>Длительность, мин <input type="number" name="duration" min="15" max="480" value="<?= esc(old('duration','60',false),'attr') ?>"></label>
                </div>
            </details>
            <button type="submit" class="button primary">Предварительный просмотр</button>
        </form>
    <?php else: ?>
        <p>Резерв на каждом занятии — <?= (int) $proposal['reserve'] ?>%. Новые занятия появятся после подтверждения.</p>
        <?php if ($proposal['unavailable']): ?><p>Недоступных интервалов в календаре — <?= (int) $proposal['unavailable'] ?>.</p><?php endif; ?>
        <?php if ($proposal['omitted'] !== []): ?><p>Необязательные темы без места в плане — <?= esc(implode(', ',$proposal['omitted'])) ?>.</p><?php endif; ?>
        <?php if ($proposal['slots'] === [] && $proposal['replaced'] === []): ?>
            <p>Изменений нет. Вернитесь к настройкам, чтобы выбрать другой период или темы.</p>
        <?php else: ?>
            <ul>
                <?php foreach ($proposal['slots'] as $slot): ?>
                    <li><?= esc(Schedule::fromUtc($slot['start'],$zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?>
                        · <?= $slot['id'] === 0 ? 'Новое занятие в календаре' : 'Существующее занятие' ?>
                        <ul>
                            <?php foreach ($slot['parts'] as $part): ?>
                                <li><?= esc($proposal['names'][$part['node']]) ?> · <?= (int) $part['minutes'] ?> мин</li>
                            <?php endforeach; ?>
                        </ul>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($proposal['replaced'] !== []): ?><p>Темы в незакреплённых строках периода будут пересчитаны. Календарные занятия сохранятся.</p><?php endif; ?>
            <form method="post" action="<?= site_url("$path/generate/apply") ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="preview_ticket" value="<?= esc($ticket,'attr') ?>">
                <button type="submit" class="button primary">Подтвердить</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>


<?php $days = [1 => 'Понедельник', 'Вторник', 'Среда', 'Четверг', 'Пятница', 'Суббота', 'Воскресенье']; ?>
<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/calendar.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?= $this->include('calendar/header') ?>
<div class="calendar-two">
    <section class="panel calendar-panel">
        <h2>Рабочие часы</h2>
        <p class="muted">Новые интервалы задаются в <?= esc($zone->getName()) ?>. Если список пуст, занятия доступны в любой день.</p>
        <?php foreach ($hours as $hour): ?>
            <form class="calendar-toolbar calendar-row" method="post" action="<?= site_url('teacher/calendar/hours/' . (int) $hour['id'] . '/end') ?>">
                <?= csrf_field() ?>
                <span><?= esc($days[(int) $hour['weekday']] . ' · ' . substr($hour['starts_at'], 0, 5) . '–' . substr($hour['ends_at'], 0, 5) . ' · ' . $hour['timezone']) ?></span>
                <button class="button secondary" type="submit">Отключить</button>
            </form>
        <?php endforeach; ?>
        <?= view('layouts/list_page', ['pager' => $hoursPage, 'path' => 'teacher/calendar/settings',
            'pageKey' => 'hours', 'filters' => ['series' => $seriesPage->number]]) ?>
        <form data-drawer-form="Добавить рабочие часы" class="student-form" method="post" action="<?= site_url('teacher/calendar/hours') ?>">
            <?= csrf_field() ?>
            <label>День недели
                <select name="weekday">
                    <?php foreach ($days as $number => $day): ?>
                        <option value="<?= $number ?>"><?= esc($day) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div class="form-grid">
                <label>С <input type="time" name="from" required value="09:00"></label>
                <label>До <input type="text" name="to" inputmode="numeric" pattern="[0-9]{2}:[0-9]{2}" required value="18:00" aria-describedby="hours-end-help"></label>
            </div>
            <p class="muted" id="hours-end-help">Формат ЧЧ:ММ. Для конца суток используйте 24:00.</p>
            <button class="button primary" type="submit">Добавить интервал</button>
        </form>
    </section>
    <section class="panel calendar-panel">
        <h2>Действующие серии</h2>
        <?php if ($series === []): ?><p class="muted">Действующих серий пока нет.</p><?php endif; ?>
        <?php foreach ($series as $rule): ?>
            <article class="calendar-row">
                <h3><a href="<?= site_url('teacher/calendar/series/' . (int) $rule['id']) ?>"><?= esc($rule['title']) ?></a></h3>
                <p class="muted"><?= esc(substr($rule['anchor_local'], 0, 16) . ' · ' . $rule['timezone']) ?><br>
                    <?= isset($rule['personal_options']) ? esc(\App\Libraries\Calendar\PersonalRule::TYPES[$rule['repeat_every']==2?'biweekly':$rule['frequency']]) : esc(($rule['frequency'] === 'weekly' ? 'Интервал в неделях' : 'Интервал в днях') . ' · ' . $rule['repeat_every']) ?>
                    <?= $rule['until_date'] === null ? ' · Бессрочно' : ' · до ' . esc($rule['until_date']) ?></p>
                <a class="small-link" href="<?= site_url('teacher/calendar/history') ?>?entity=series&amp;id=<?= (int) $rule['id'] ?>">История серии</a>
                <details>
                    <summary>Завершить серию</summary>
                    <form data-drawer-form="Завершить серию" class="student-form" method="post" action="<?= site_url('teacher/calendar/series/' . (int) $rule['id'] . '/stop') ?>">
                        <?= csrf_field() ?>
                        <p class="muted">Будущие занятия этой серии будут отменены.</p>
                        <label>Причина <input name="reason" maxlength="255" required></label>
                        <button class="button secondary" type="submit">Завершить серию</button>
                    </form>
                </details>
            </article>
        <?php endforeach; ?>
        <?= view('layouts/list_page', ['pager' => $seriesPage, 'path' => 'teacher/calendar/settings',
            'pageKey' => 'series', 'filters' => ['hours' => $hoursPage->number]]) ?>
    </section>
</div>
<?= $this->endSection() ?>

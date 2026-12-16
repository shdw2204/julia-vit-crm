<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Calendar\Schedule;
use App\Libraries\Calendar\CalendarService;
$base = $teacher ? 'teacher/' : 'student/';
$weekday = ['Вс','Пн','Вт','Ср','Чт','Пт','Сб'];
$month = ['','января','февраля','марта','апреля','мая','июня','июля','августа','сентября','октября','ноября','декабря'];
$peak = max(1, max(array_column($days,'count')));
$actions = $teacher
    ? ['students/create'=>['students','Добавить ученика'],'groups/create'=>['groups','Создать группу'],'homework/create'=>['homework','Задать работу'],'finance/payments'=>['finance','Оплаты']]
    : ['homework'=>['homework','Домашние задания'],'learning'=>['learning','Мой учебный план'],'finance'=>['finance','Мои занятия и пакеты'],'feedback'=>['feedback','Обратная связь']];
?>
<div class="page-head overview">
    <div><p class="eyebrow"><?= $teacher ? 'Обзор' : 'Мой кабинет' ?></p>
        <h2>Сегодня, <?= $today->format('j') ?> <?= $month[(int) $today->format('n')] ?></h2>
    </div>
    <a <?= $teacher ? 'data-drawer-link' : '' ?> class="button primary" href="<?= site_url($teacher ? 'teacher/calendar/create' : 'student/calendar') ?>"><?= $teacher ? '+ Новое занятие' : 'Мой календарь' ?></a>
</div>
<div class="overview-grid">
    <section class="panel agenda">
        <div class="page-head"><h2>Расписание</h2><a href="<?= site_url($base.'calendar') ?>">Календарь ↗</a></div>
        <p class="muted">Ближайшие 7 дней · <?= esc($zone->getName()) ?></p>
        <div class="date-strip">
            <?php foreach ($days as $key=>$slot): ?>
                <a class="<?= $slot['count'] ? 'busy' : '' ?>" href="<?= site_url($base.'calendar') ?>?week=<?= $key ?>">
                    <?= $weekday[(int) $slot['day']->format('w')] ?><strong><?= $slot['day']->format('j') ?></strong>
                </a>
            <?php endforeach; ?>
        </div>
        <?php if (! $entries): ?>
            <div class="empty-state"><?= view('layouts/icon',['symbol'=>'calendar']) ?><h3>В расписании свободно</h3>
                <p>На ближайшие семь дней записей нет.</p></div>
        <?php endif; ?>
        <?php foreach (array_slice($entries,0,8) as $entry): ?>
            <?php $start = Schedule::fromUtc($entry['starts_at'],$zone); ?>
            <a class="agenda-event" href="<?= site_url($base.'calendar/'.$entry['id']) ?>">
                <time><?= $start->format(\App\Libraries\System\TeacherDisplay::pattern('time')) ?><small><?= $start->format('d.m') ?></small></time>
                <span><strong><?= esc($entry['title'] ?? 'Занятие') ?></strong>
                    <small><?= esc(CalendarService::STATUSES[$entry['status']] ?? 'Занятие') ?></small></span>
                <span>→</span>
            </a>
        <?php endforeach; ?>
    </section>
    <div class="overview-side">
        <section class="panel workload">
            <h2>Нагрузка на неделю</h2>
            <strong><?= count($entries) ?><?= $more ? '+' : '' ?></strong> записей
            <?php if ($more): ?><small>Показаны первые 100 записей</small><?php endif; ?>
            <div class="bars">
                <?php foreach ($days as $slot): ?>
                    <div><b><?= $slot['count'] ?></b><i style="height:<?= (int) round($slot['count'] * 80 / $peak) ?>px"></i><?= $weekday[(int) $slot['day']->format('w')] ?></div>
                <?php endforeach; ?>
            </div>
            <?php if ($teacher): ?>
                <div class="roster-counts">
                    <a href="<?= site_url('teacher/students') ?>">Ученики <b><?= $studentCount ?></b></a>
                    <a href="<?= site_url('teacher/groups') ?>">Группы <b><?= $groupCount ?></b></a>
                </div>
            <?php endif; ?>
        </section>
        <section class="panel shortcuts">
            <h2>Быстрые действия</h2>
            <?php foreach ($actions as $route=>[$symbol,$title]): ?>
                <a href="<?= site_url($base.$route) ?>"><?= view('layouts/icon',compact('symbol')) ?><?= esc($title) ?><span>↗</span></a>
            <?php endforeach; ?>
        </section>
    </div>
</div>
<?= $this->endSection() ?>


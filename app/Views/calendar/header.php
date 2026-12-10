<?php if (session('success')): ?>
    <div class="notice success" role="status"><?= esc(session('success')) ?></div>
<?php endif; ?>
<?php if (session('error')): ?>
    <div class="notice error" role="alert"><?= esc(session('error')) ?></div>
<?php endif; ?>
<nav class="calendar-links" aria-label="Разделы календаря">
    <a class="button secondary" href="<?= site_url('teacher/calendar') ?>">Расписание</a>
    <a class="button secondary" href="<?= site_url('teacher/calendar/settings') ?>">Рабочие часы и серии</a>
    <a class="button secondary" href="<?= site_url('teacher/calendar/history') ?>">История</a>
</nav>

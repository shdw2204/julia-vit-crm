<!doctype html>
<html lang="ru">
<?php
$settings = new \App\Libraries\System\Settings(db_connect());
$branding = $settings->global();
$personal = $settings->scope((int) session('user_id'))['values'];
?>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= esc($pageTitle ?? 'CRM преподавателя') ?></title>
    <?php if ($branding['icon'] !== ''): ?><link rel="icon" href="<?= site_url('branding/icon') ?>"><?php endif; ?>
    <meta name="robots" content="noindex,nofollow">
    <link rel="stylesheet" href="<?= base_url('assets/css/app.css') ?>">
    <?= $this->renderSection('styles') ?>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
</head>
<body>
    <div class="app-shell">
        <aside class="sidebar">
            <div class="brand">
                <?php if ($branding['logo'] !== ''): ?><img class="brand-mark" src="<?= site_url('branding/logo') ?>" width="40" height="40" alt="">
                <?php else: ?><div class="brand-mark">JV</div><?php endif; ?>
                <div><strong><?= esc($branding['project_name']) ?></strong><small><?= esc($branding['crm_name']) ?></small></div>
            </div>
            <nav aria-label="Основная навигация">
                <a class="nav-link active" href="<?= site_url('/') ?>">Обзор</a>
                <span class="nav-section">Обучение</span>
                <?php if (session('user_role') === 'teacher'): ?>
                    <a class="nav-link" href="<?= site_url('teacher/accounts') ?>">Аккаунты учеников</a>
                    <a class="nav-link" href="<?= site_url('teacher/calendar') ?>">Календарь</a>
                    <a class="nav-link" href="<?= site_url('teacher/preparations') ?>">Подготовки и группы</a>
                <?php elseif (session('user_role') === 'student'): ?>
                    <a class="nav-link" href="<?= site_url('student/calendar') ?>">Мой календарь</a>
                <?php endif; ?>
                <a class="nav-link" href="<?= site_url(session('user_role') === 'teacher' ? 'teacher/learning' : 'student/learning') ?>"><?= session('user_role') === 'teacher' ? 'Учебные планы' : 'Мой учебный план' ?></a>
                <a class="nav-link" href="<?= site_url(session('user_role') === 'teacher' ? 'teacher/homework' : 'student/homework') ?>">Домашние задания</a>
                <a class="nav-link" href="<?= site_url(session('user_role') === 'teacher' ? 'teacher/progress' : 'student/progress') ?>">Успеваемость</a>
                <a class="nav-link" href="<?= site_url(session('user_role') === 'teacher' ? 'teacher/feedback' : 'student/feedback') ?>">Обратная связь</a>
                <span class="nav-section">Управление</span>
                <?php if (session('user_role') === 'teacher'): ?>
                    <a class="nav-link" href="<?= site_url('teacher/analytics') ?>">Аналитика</a>
                    <a class="nav-link" href="<?= site_url('teacher/finance') ?>">Финансы</a>
                <?php elseif (session('user_role') === 'student'): ?>
                    <a class="nav-link" href="<?= site_url('student/finance') ?>">Мои занятия и пакеты</a>
                <?php endif; ?>
                <?php $unread = (new \App\Libraries\Notifications\NotificationStore(db_connect()))->countUnread((int) session('user_id')); ?>
                <a class="nav-link" href="<?= site_url('notifications') ?>">Уведомления<?= $unread ? ' (' . $unread . ')' : '' ?></a>
                <a class="nav-link" href="<?= site_url('settings') ?>">Настройки</a>
            </nav>
            <div class="sidebar-footer" style="overflow-wrap:anywhere">
                <?= esc($branding['project_name']) ?> · <?= esc($branding['crm_name']) ?>
                <?php if ($branding['contact_details'] !== ''): ?><div><?= esc($branding['contact_details']) ?></div><?php endif; ?>
                <?php if ($branding['contact_email'] !== ''): ?>
                    <a href="mailto:<?= esc($branding['contact_email'],'attr') ?>"><?= esc($branding['contact_email']) ?></a>
                <?php endif; ?>
            </div>
        </aside>

        <main class="main-content">
            <header class="topbar">
                <div>
                    <p class="eyebrow"><?= esc($personal['display_name'] ?? $personal['profile_name'] ?? 'Рабочее пространство') ?></p>
                    <?php if (! empty($personal['avatar'])): ?><img src="<?= site_url('settings/avatar') ?>" width="32" height="32" alt=""><?php endif; ?>
                    <h1><?= esc($pageTitle ?? 'CRM преподавателя') ?></h1>
                </div>
                <form method="post" action="<?= site_url('auth/logout') ?>">
                    <?= csrf_field() ?>
                    <button class="button secondary" type="submit">Выйти</button>
                </form>
            </header>
            <?= $this->renderSection('content') ?>
        </main>
    </div>
</body>
</html>

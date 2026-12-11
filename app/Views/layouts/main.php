<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= esc($pageTitle ?? 'CRM преподавателя') ?></title>
    <meta name="robots" content="noindex,nofollow">
    <link rel="stylesheet" href="<?= base_url('assets/css/app.css') ?>">
    <?= $this->renderSection('styles') ?>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
</head>
<body>
    <div class="app-shell">
        <aside class="sidebar">
            <div class="brand">
                <div class="brand-mark">JV</div>
                <div><strong>Julia Vit</strong><small>CRM преподавателя</small></div>
            </div>
            <nav aria-label="Основная навигация">
                <a class="nav-link active" href="<?= site_url('/') ?>">Обзор</a>
                <span class="nav-section">Обучение</span>
                <?php if (session('user_role') === 'teacher'): ?>
                    <a class="nav-link" href="<?= site_url('teacher/accounts') ?>">Аккаунты учеников</a>
                    <a class="nav-link" href="<?= site_url('teacher/calendar') ?>">Календарь</a>
                    <a class="nav-link" href="<?= site_url('teacher/preparations') ?>">Подготовки и группы</a>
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
                <a class="nav-link" href="<?= site_url('profile/timezone') ?>">Настройки</a>
            </nav>
            <div class="sidebar-footer">Julia Vit CRM · v0.9.1</div>
        </aside>

        <main class="main-content">
            <header class="topbar">
                <div>
                    <p class="eyebrow">Рабочее пространство</p>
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

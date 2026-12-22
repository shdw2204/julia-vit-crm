<!doctype html>
<?php
$settings = new \App\Libraries\System\Settings(db_connect());
$branding = $settings->global();
$user = (int) session('user_id');
$preferences = $settings->scope($user);
$personal = $preferences['values'];
$teacher = session('user_role') === 'teacher';
$role = $teacher ? 'teacher' : 'student';
$name = ($personal['display_name'] ?? '') ?: (($personal['profile_name'] ?? '') ?: ($teacher ? 'Преподаватель' : 'Ученик'));
$unread = (new \App\Libraries\Notifications\NotificationStore(db_connect()))->countUnread($user);
$icon = static fn ($key) => view('layouts/icon', ['symbol'=>$key]);
$workspace = ['home'=>'Обзор','calendar'=>$teacher ? 'Календарь' : 'Мой календарь'];
if ($teacher) {
    $workspace += ['students'=>'Ученики','groups'=>'Группы','preparations'=>'Подготовки'];
}
$study = ['learning'=>$teacher ? 'Учебные планы' : 'Мой учебный план','homework'=>'Домашние задания',
    'progress'=>'Успеваемость','feedback'=>'Обратная связь'];
$manage = $teacher ? ['finance'=>'Финансы','analytics'=>'Аналитика','accounts'=>'Аккаунты учеников'] : ['finance'=>'Мои занятия и пакеты'];
$manage += ['notifications'=>'Уведомления','settings'=>'Настройки'];
$segments = service('uri')->getSegments();
$current = $segments[0] ?? 'home';
if ($current === $role) {
    $current = $segments[1] ?? 'home';
} elseif ($current === 'profile') {
    $current = 'settings';
}
$pageTitle ??= ($workspace + $study + $manage)[$current] ?? $branding['crm_name'];
$href = static fn ($key) => site_url(match ($key) {
    'home'=>'/', 'settings','notifications'=>$key, default=>$role . '/' . $key,
});
$moduleUI = in_array($current, ['home','accounts','analytics','homework','progress','preparations','notifications','settings'], true);
$sectionUI = in_array($current, ['students','groups','finance','feedback'],true);
$referenceShell = $teacher && ($sectionUI || $moduleUI || ($referenceShell ?? false));
$allLinks = $workspace + $study + $manage;
$referenceOrder = ['home','calendar','students','groups','learning','finance','feedback'];
$referenceLinks = array_replace(array_fill_keys($referenceOrder,''), array_intersect_key(['home'=>'Главная'] + $allLinks, array_flip($referenceOrder)));
?>
<html lang="ru" data-palette="<?= ($personal['palette'] ?? '') === 'green' ? 'green' : 'coffee' ?>"<?= ($personal['mode'] ?? '') === 'dark' ? ' data-theme="dark"' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <meta name="crm-csrf" data-field="<?= esc(csrf_token(), 'attr') ?>" content="<?= esc(csrf_hash(), 'attr') ?>">
    <?php foreach (['error', 'success'] as $kind): ?>
        <?php if (is_string($flash = session()->getFlashdata($kind)) && $flash !== ''): ?>
            <meta name="crm-<?= $kind ?>" content="<?= esc($flash, 'attr') ?>">
        <?php endif; ?>
    <?php endforeach; ?>
    <title><?= esc($pageTitle ?? $branding['crm_name']) ?></title>
    <?php if ($branding['icon'] !== ''): ?><link rel="icon" href="<?= site_url('branding/icon') ?>"><?php endif; ?>
    <link rel="stylesheet" href="<?= base_url('assets/css/app.css') ?>">
    <?= $this->renderSection('styles') ?>
    <link rel="stylesheet" id="workspace-style" href="<?= base_url('assets/css/workspace.css') ?>">
    <script src="<?= base_url('assets/js/workspace-theme.js') ?>"></script>
    <script defer src="<?= base_url('assets/js/workspace.js') ?>"></script>
    <script defer src="<?= base_url('assets/js/workspace-editors.js') ?>"></script>
    <?php if (session('user_role') === 'teacher'): ?>
    <script defer src="<?= base_url('assets/js/teaching.js') ?>"></script>
    <script defer src="<?= base_url('assets/js/object-picker.js') ?>"></script>
    <link rel="stylesheet" href="<?= base_url('assets/css/object-picker.css') ?>">
    <link rel="stylesheet" href="<?= base_url('assets/css/teaching.css') ?>">
    <?php endif; ?>
    <?php if ($moduleUI): ?>
        <link rel="stylesheet" href="<?= base_url('assets/css/modules.css') ?>">
    <?php endif; ?>
    <?php if ($sectionUI): ?>
        <link rel="stylesheet" href="<?= base_url('assets/css/sections.css') ?>">
        <script defer src="<?= base_url('assets/js/sections.js') ?>"></script>
    <?php endif; ?>
    <link rel="stylesheet" href="<?= base_url('assets/css/appearance.css') ?>">
</head>
<body<?= $referenceShell ? ' class="reference-shell"' : '' ?> data-crm-user="<?= $user ?>" data-section="<?= esc($current,'attr') ?>">
<a class="skip" href="#workspace">К содержанию</a>
<div class="app-shell">
    <aside class="sidebar" id="sidebar">
        <a class="brand" href="<?= site_url('/') ?>">
            <?php if ($branding['logo'] !== ''): ?><img class="brand-mark" src="<?= site_url('branding/logo') ?>" width="40" height="40" alt="">
            <?php else: ?><span class="brand-mark">JV</span><?php endif; ?>
            <span><strong><?= esc($branding['project_name']) ?></strong><small><?= esc($branding['crm_name']) ?></small></span>
        </a>
        <nav aria-label="Основная навигация">
            <?php if ($referenceShell): ?>
                <?php foreach ($referenceLinks as $key=>$label): ?>
                    <a class="nav-link" href="<?= $href($key) ?>" <?= $current === $key ? 'aria-current="page"' : '' ?>><?= $icon($key) ?><span><?= $label ?></span></a>
                <?php endforeach; ?>
                <details class="reference-more" <?= $moduleUI && !isset($referenceLinks[$current]) ? 'open' : '' ?>>
                    <summary>Ещё разделы</summary>
                    <?php foreach (array_diff_key($allLinks,$referenceLinks) as $key=>$label): ?>
                        <a class="nav-link" href="<?= $href($key) ?>" <?= $current === $key ? 'aria-current="page"' : '' ?>><?= $icon($key) ?><span><?= $label ?></span></a>
                    <?php endforeach; ?>
                </details>
            <?php else: ?>
            <?php foreach (['Рабочее пространство'=>$workspace,'Обучение'=>$study,'Управление'=>$manage] as $section=>$links): ?>
                <span class="nav-section"><?= $section ?></span>
                <?php foreach ($links as $key=>$label): ?>
                    <a class="nav-link" href="<?= $href($key) ?>" <?= $current === $key ? 'aria-current="page"' : '' ?>>
                        <?= $icon($key) ?><span><?= $label ?><?= $key === 'notifications' && $unread ? ' (' . $unread . ')' : '' ?></span>
                    </a>
                <?php endforeach; ?>
            <?php endforeach; ?>
            <?php endif; ?>
        </nav>
        <div class="sidebar-footer">
            <?php if ($branding['contact_details'] !== ''): ?><p><?= esc($branding['contact_details']) ?></p><?php endif; ?>
            <?php if ($branding['contact_email'] !== ''): ?><a href="mailto:<?= esc($branding['contact_email'],'attr') ?>"><?= esc($branding['contact_email']) ?></a><?php endif; ?>
            <form method="post" action="<?= site_url('auth/logout') ?>"><?= csrf_field() ?>
                <button class="nav-link" type="submit"><?= $icon('logout') ?>Выйти</button>
            </form>
        </div>
    </aside>
    <div class="main-content">
        <header class="topbar">
            <button type="button" class="icon-btn menu-open" aria-label="Открыть меню" aria-controls="sidebar"><?= $icon('menu') ?></button>
            <h1><?= esc($pageTitle ?? $branding['crm_name']) ?></h1>
            <button type="button" class="search-open" aria-label="Поиск по разделам"><?= $icon('search') ?><span>Поиск по разделам</span><kbd>Ctrl K</kbd></button>
            <a class="icon-btn bell" href="<?= site_url('notifications') ?>" aria-label="Уведомления, непрочитанных <?= $unread ?>"><?= $icon('notifications') ?><?php if ($unread): ?><b><?= $unread ?></b><?php endif; ?></a>
            <button type="button" class="icon-btn theme-toggle" data-theme-toggle data-save="<?= site_url('settings/appearance') ?>" data-version="<?= (int)$preferences['version'] ?>" aria-label="Тёмная тема" aria-pressed="false" hidden>◐</button>
            <a class="profile-link" href="<?= site_url('settings/profile') ?>" aria-label="Профиль">
                <?php if (! empty($personal['avatar'])): ?><img class="avatar" src="<?= site_url('settings/avatar') ?>" alt="">
                <?php else: ?><span class="avatar"><?= esc(mb_strtoupper(mb_substr($name,0,1))) ?></span><?php endif; ?>
                <span><?= esc($name) ?></span>
            </a>
        </header>
        <main class="workspace" id="workspace" tabindex="-1"><?= $this->renderSection('content') ?></main>
    </div>
</div>
<dialog id="navigation" aria-label="Основная навигация"><button class="icon-btn close" type="button" autofocus aria-label="Закрыть меню"><?= $icon('close') ?></button></dialog>
<dialog id="finder" aria-label="Поиск по разделам">
    <div class="inline-actions"><input autofocus type="search" aria-label="Название раздела" placeholder="Куда перейти?"><button class="icon-btn close" aria-label="Закрыть поиск"><?= $icon('close') ?></button></div>
    <div class="results"></div>
    <p hidden>Разделов по этому запросу нет.</p>
</dialog>
</body>
</html>

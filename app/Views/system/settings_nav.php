<?php
$sections = ['profile'=>'Профиль','appearance'=>'Внешний вид','account'=>'Пароль и сеансы','audit'=>'Журнал действий','storage'=>'Мои файлы'];
if ((new \App\Libraries\System\Settings(db_connect()))->operator((int)session('user_id'))) {
    $sections += \App\Controllers\SystemSettings::SYSTEM_SECTIONS;
}
?>
    <nav class="settings-nav panel" aria-label="Подразделы настроек">
    <?php foreach ($sections as $key=>$name): ?>
        <?php if ($key === 'profile' || $key === 'branding'): ?>
            <strong class="rail-title"><?= $key === 'profile' ? 'Личные' : 'Установка' ?></strong>
        <?php endif; ?>
        <a <?= $key === $section ? 'aria-current="page"' : '' ?> class="button secondary"  href="<?= site_url('settings/'.$key) ?>"><?= esc($name) ?></a>
    <?php endforeach; ?>
    <strong class="rail-title">Предпочтения</strong>
    <a <?= $section==='notifications'?'aria-current="page"':'' ?> class="button secondary" href="<?= site_url('notifications/settings') ?>">Уведомления</a>
    <a <?= $section==='timezone'?'aria-current="page"':'' ?> class="button secondary" href="<?= site_url('profile/timezone') ?>">Часовые пояса</a>
    </nav>

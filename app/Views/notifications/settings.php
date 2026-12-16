<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php if (session('user_role')==='teacher'): ?>
<div class="settings-layout"><?= view('system/settings_nav',['section'=>'notifications']) ?><div class="settings-content">
<?php endif; ?>
<?php use App\Libraries\Notifications\NotificationStore; ?>
<section class="card">
    <h2>Настройки уведомлений</h2>
    <p><a href="<?= site_url('notifications') ?>">К уведомлениям</a></p>
    <?php foreach (['success', 'error'] as $key): ?>
        <?php if ($value = session()->getFlashdata($key)): ?><p role="status"><?= esc($value) ?></p><?php endif; ?>
    <?php endforeach; ?>
    <form data-drawer-form="Настроить уведомления" method="post" action="<?= site_url('notifications/settings') ?>">
        <?= csrf_field() ?>
        <div class="channel-grid">
            <?php foreach (NotificationStore::CATEGORIES as $category => $label): ?>
                <fieldset>
                    <legend><?= esc($label) ?></legend>
                    <?php foreach (NotificationStore::CHANNELS as $channel => $channelLabel): ?>
                        <label>
                            <input type="checkbox" name="channels[<?= esc($category, 'attr') ?>][<?= esc($channel, 'attr') ?>]"
                                value="1" <?= $prefs['channels'][$category][$channel] ? 'checked' : '' ?>>
                            <?= esc($channelLabel) ?>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
            <?php endforeach; ?>
        </div>
        <fieldset><legend>Тихие часы для email и внешнего канала</legend>
            <p>Часовой пояс: <?= esc($zone->getName()) ?>. Пустые поля отключают тихие часы.</p>
            <label>С <input name="quiet_start" type="time" value="<?= esc($prefs['quiet_start'] ?? '', 'attr') ?>"></label>
            <label>До <input name="quiet_end" type="time" value="<?= esc($prefs['quiet_end'] ?? '', 'attr') ?>"></label>
        </fieldset>
        <p>Критические сообщения безопасности всегда появляются в CRM и отправляются на подтверждённый email.</p>
        <button class="button primary" type="submit">Сохранить</button>
    </form>
    <dl class="details-grid settings-summary">
        <div><dt>Тихие часы</dt><dd>
            <?= !empty($prefs['quiet_start']) && !empty($prefs['quiet_end'])
                ? esc(substr($prefs['quiet_start'],0,5) . ' — ' . substr($prefs['quiet_end'],0,5)) : 'Выключены' ?>
        </dd></div>
        <div><dt>Часовой пояс</dt><dd><?= esc($zone->getName()) ?></dd></div>
    </dl>
    <div class="table-card notification-channel-summary">
        <table aria-label="Активные каналы по категориям">
            <thead><tr><th>Категория</th><th>Активные каналы</th></tr></thead>
            <tbody>
            <?php foreach (NotificationStore::CATEGORIES as $category => $label): ?>
                <?php $enabled = array_intersect_key(NotificationStore::CHANNELS, array_filter($prefs['channels'][$category])); ?>
                <tr><td><?= esc($label) ?></td><td><?= $enabled === [] ? 'Выключены' : esc(implode(' · ', $enabled)) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php if (session('user_role')==='teacher'): ?></div></div><?php endif; ?>
<?= $this->endSection() ?>

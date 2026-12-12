<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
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
</section>
<?= $this->endSection() ?>

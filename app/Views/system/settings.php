<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php
$display = new \App\Libraries\System\TeacherDisplay((int)session('user_id'));
$example = static fn($key,$value)=>in_array($key,['date_format','time_format'],true)
    ? (new DateTimeImmutable('2026-12-15 14:30:00'))->format($value) : $value;
?>
<div class="settings-layout">
    <?= view('system/settings_nav',['section'=>$section]) ?>
    <section class="panel settings-content">
    <h2><?= esc($sections[$section]) ?></h2>
    <?php foreach (['success','error'] as $kind): ?>
        <?php if ($message = session()->getFlashdata($kind)): ?><p class="notice <?= $kind ?>" role="<?= $kind === 'error' ? 'alert' : 'status' ?>"><?= esc($message) ?></p><?php endif; ?>
    <?php endforeach; ?>
    <?php if ($section === 'appearance'): ?>
        <form method="post" action="<?= site_url('settings/appearance') ?>" data-appearance>
            <?= csrf_field() ?>
            <input type="hidden" name="version" value="<?= (int)$version ?>">
            <fieldset><legend>Цветовая тема</legend>
                <?php foreach (['coffee'=>'Коричневая','green'=>'Зелёная'] as $key=>$label): ?>
                    <label class="palette-choice">
                        <span class="palette-sample" data-palette="<?= $key ?>" aria-hidden="true"><i></i><i></i><i></i></span>
                        <input type="radio" name="palette" required value="<?= $key ?>" <?= $values['palette']===$key?'checked':'' ?>> <?= $label ?>
                    </label>
                <?php endforeach; ?>
            </fieldset>
            <fieldset><legend>Режим</legend>
                <?php foreach (['light'=>'Светлый','dark'=>'Тёмный'] as $key=>$label): ?>
                    <label><input type="radio" name="mode" required value="<?= $key ?>" <?= $values['mode']===$key?'checked':'' ?>> <?= $label ?></label>
                <?php endforeach; ?>
            </fieldset>
            <button type="submit" class="button primary">Сохранить оформление</button>
            <output aria-live="polite"></output>
        </form>
    <?php elseif ($fields !== []): ?>
    <?php
    $labels = [
        'profile_name'=>'Имя','avatar'=>'Аватар','logo'=>'Логотип','icon'=>'Иконка сайта','display_name'=>'Отображаемое имя','contact_details'=>'Контактные данные','personal_timezone'=>'Личный часовой пояс',
        'crm_name'=>'Название CRM','project_name'=>'Название проекта','contact_email'=>'Контактный email',
        'system_timezone'=>'Системный часовой пояс','date_format'=>'Формат даты','time_format'=>'Формат времени',
        'registration_enabled'=>'Разрешить регистрацию и приглашения','registration_recipient'=>'ID получателя заявок (0 — из конфигурации)',
        'upload_mib'=>'Предел загрузки файла (МБ)','mail_enabled'=>'Канал email','mail_host'=>'SMTP-сервер',
        'mail_port'=>'SMTP-порт','mail_crypto'=>'Шифрование SMTP','mail_user'=>'Имя пользователя SMTP',
        'mail_from'=>'Адрес отправителя','mail_name'=>'Имя отправителя','webhook_enabled'=>'Доставка через HTTPS webhook',
        'payment_available'=>'Доступность платёжной конфигурации','payment_test'=>'Тестовый режим',
        'payment_merchant'=>'Идентификатор магазина Robokassa','recovery_limit'=>'Запросы восстановления на аккаунт за 15 минут',
    ];
    $options = ['system_timezone'=>$zones,'personal_timezone'=>$zones,'date_format'=>['d.m.Y','Y-m-d','d/m/Y'],
        'time_format'=>['H:i','g:i A'],'mail_crypto'=>['tls','ssl']];
    ?>
    <?php if ($section === 'registration'): ?><p>Самостоятельная регистрация <?= $registrationOpen ? 'открыта' : 'закрыта' ?>.</p><?php endif; ?>
    <?php if ($section === 'mail'): ?><p>Пароль SMTP управляется в защищённой конфигурации сервера.</p><?php endif; ?>
    <?php if ($section === 'integrations'): ?>
        <p>HTTPS webhook <?= env('notifications.webhookUrl') && env('notifications.webhookToken') ? 'настроен, доставка проверяется по журналу уведомлений' : 'ожидает настроек сервера' ?>.</p>
        <?php if ($externalStatus !== null): ?><p>Последняя попытка доставки <?= esc($externalStatus['outcome']) ?> · <?= esc($externalStatus['occurred_at']) ?> UTC</p><?php endif; ?>
        <p>Robokassa принимает тестовые заказы только в изолированной тестовой схеме с соответствующим именем в конфигурации.</p>
        <p>Секреты подписи <?= env('payments.robokassaPassword1') && env('payments.robokassaPassword2') ? 'заданы' : 'требуют настройки в окружении' ?>.</p>
    <?php endif; ?>
    <?php if ($section === 'profile'): ?>
        <dl class="details-grid settings-summary">
            <?php foreach (['profile_name', 'display_name', 'contact_details', 'personal_timezone', 'date_format', 'time_format'] as $field): ?>
                <div><dt><?= esc($labels[$field]) ?></dt><dd><?= esc($values[$field] === '' ? 'Не указано' : $example($field,(string) $values[$field])) ?></dd></div>
            <?php endforeach; ?>
        </dl>
    <?php endif; ?>
    <form action="<?= site_url('settings/'.$section) ?>" data-drawer-form="Редактировать настройки" method="post" enctype="multipart/form-data">
        <?= csrf_field() ?><input type="hidden" name="version" value="<?= esc((string) $version,'attr') ?>">
        <div class="form-grid">
        <?php foreach ($fields as $field): ?>
            <label><?= esc($labels[$field]) ?>
            <?php if (in_array($field,['avatar','logo','icon'],true)): ?>
                <input type="file" name="<?= esc($field,'attr') ?>" accept="image/png,image/jpeg">
            <?php elseif (is_bool($values[$field])): ?>
                <select name="<?= esc($field,'attr') ?>"><option value="1" <?= $values[$field] ? 'selected' : '' ?>>Включено</option>
                    <option value="0" <?= $values[$field] ? '' : 'selected' ?>>Отключено</option></select>
            <?php elseif (isset($options[$field])): ?>
                <select name="<?= esc($field,'attr') ?>">
                    <?php if ($values[$field] === ''): ?><option value="" selected disabled>Выберите значение</option><?php endif; ?>
                    <?php foreach ($options[$field] as $choice): ?><option value="<?= esc($choice,'attr') ?>" <?= $choice === $values[$field] ? 'selected' : '' ?>><?= esc($example($field,$choice)) ?></option><?php endforeach; ?>
                </select>
            <?php else: ?>
                <input name="<?= esc($field,'attr') ?>" value="<?= esc((string) $values[$field],'attr') ?>" maxlength="255">
            <?php endif; ?>
            </label>
        <?php endforeach; ?>
        </div><button class="button primary">Сохранить</button>
    </form>
    <?php endif; ?>
    <?php if ($section === 'mail'): ?>
        <?php if (env('system.testMailRecipient','') !== ''): ?>
        <form data-drawer-form="Тестовое письмо" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="test">
            <label>Разрешённый адрес проверки <input type="email" name="address" required></label><button class="button secondary">Проверить отправку</button>
        </form>
        <?php else: ?><p>Разрешённый адрес проверки задаётся на сервере.</p><?php endif; ?>
    <?php elseif ($section === 'account'): ?>
        <form data-drawer-form="Сменить пароль" method="post"><?= csrf_field() ?>
            <div class="form-grid">
                <label>Текущий пароль <input type="password" name="current" autocomplete="current-password" required></label>
                <label>Новый пароль <input type="password" name="next" autocomplete="new-password" required></label>
                <label>Повторите пароль <input type="password" name="confirmation" autocomplete="new-password" required></label>
            </div><button class="button primary">Сменить пароль и завершить другие сеансы</button>
        </form>
        <h3>Активные сеансы</h3>
        <?php foreach ($sessions as $row): ?>
            <p><strong><?= esc($display::device($row['user_agent'])) ?></strong> · <?= esc($row['ip_address'] ?? 'IP неизвестен') ?></p>
            <details><summary>Технические сведения</summary><p style="overflow-wrap:anywhere"><?= esc($row['user_agent'] ?? 'Нет данных') ?></p></details>
            <p>Начало сеанса <?= esc($display->time($row['created_at'])) ?></p>
            <p>Последняя активность <?= esc($display->time($row['last_seen_at'])) ?></p>
            <?php if ($row['is_current']): ?><p>Текущий сеанс</p>
            <?php else: ?>
                <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="revoke">
                    <input type="hidden" name="session" value="<?= (int) $row['id'] ?>"><button class="button secondary">Завершить сеанс</button>
                </form>
            <?php endif; ?>
        <?php endforeach; ?>
    <?php elseif ($section === 'audit'): ?>
        <?= view('system/audit',['audit'=>$audit,'display'=>$display]) ?>
    <?php elseif ($section === 'storage'): ?>
        <?= view('system/files',['files'=>$files,'display'=>$display]) ?>
    <?php elseif ($section === 'backups'): ?>
        <p>Во время создания копии CRM временно недоступна. Уже начатые операции завершаются перед копированием.</p>
        <form method="post"><?= csrf_field() ?><button class="button primary">Поставить копирование в очередь</button></form>
        <?php if ($backups === []): ?><p>Запросов резервирования пока нет.</p><?php endif; ?>
        <?php $states = ['queued'=>'В очереди','running'=>'Копирование','created'=>'Архив создан','verified'=>'SHA-256 проверен',
            'restored'=>'Пробное восстановление выполнено','restore_failed'=>'Ошибка восстановления','failed'=>'Ошибка копирования']; ?>
        <?php foreach ($backups as $row): ?>
            <details><summary>Копия №<?= (int) $row['id'] ?> · <?= esc($states[$row['status']]) ?> · <?= esc($row['requested_at']) ?> UTC</summary>
            <?php if ($row['artifact'] !== null): ?>
                <p><?= esc((string) $row['bytes']) ?> байт · схема <?= esc($row['schema_version']) ?> · версия <?= esc($row['app_version']) ?></p>
                <p>SHA-256 <?= esc($row['sha256']) ?></p>
                <?php if (env('system.backupDownloads','') === 'enabled'): ?>
                    <a href="<?= site_url('settings/backup/'.(int) $row['id']) ?>">Скачать зашифрованный архив</a>
                <?php endif; ?>
            <?php endif; ?></details>
        <?php endforeach; ?>
    <?php endif; ?>
    </section>
</div>
<?= $this->endSection() ?>

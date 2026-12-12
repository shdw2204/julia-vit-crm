<?php if ($invitation !== null || ($student['user_id'] === null && $student['status'] === 'active')): ?>
<section class="card">
    <h2>Приглашение ученика</h2>
    <?php $action = site_url('teacher/students/' . (int) $student['id'] . '/invitation/'); ?>
    <?php if ($invitation !== null): ?>
        <?php
        $status = $invitation['status'];
        $expired = $invitation['expires_at'] <= gmdate('Y-m-d H:i:s');
        $label = match ($status) {
            'revoked' => 'Отозвано', 'used' => 'Принято',
            default => $expired ? 'Срок истёк' : match ($invitation['delivery']) {
                'sent' => 'Отправлено', 'failed' => 'Доставка не подтверждена', default => 'Отправляется',
            },
        };
        ?>
        <p><?= esc($invitation['email']) ?> · <?= esc($label) ?></p>
        <?php if ($status === 'pending'): ?>
            <form method="post" action="<?= $action ?>revoke">
                <?= csrf_field() ?><button type="submit">Отозвать приглашение</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
    <?php if (! $registrationEnabled): ?>
        <p>Регистрация отключена в настройках CRM.</p>
    <?php elseif ($student['status'] === 'active' && $student['user_id'] === null): ?>
        <form data-drawer-form="Пригласить ученика" method="post" action="<?= $action ?>send">
            <?= csrf_field() ?>
            <label>Email ученика<input type="email" name="email" required maxlength="254"></label>
            <button type="submit">Отправить приглашение</button>
        </form>
        <?php if ($invitation !== null && $invitation['status'] !== 'used'): ?>
            <form data-drawer-form="Отправить приглашение повторно" method="post" action="<?= $action ?>resend">
                <?= csrf_field() ?><button type="submit">Отправить повторно</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php endif; ?>

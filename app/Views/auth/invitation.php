<?= $this->extend('auth/layout') ?>
<?= $this->section('authContent') ?>
<section class="auth-card">
    <h1>Принять приглашение</h1>
    <p>Задайте пароль для своего аккаунта ученика.</p>
    <?php if (isset($error)): ?><p class="alert" role="alert"><?= esc($error) ?></p><?php endif; ?>
    <form method="post" action="<?= site_url('auth/invitation/' . $token) ?>">
        <?= csrf_field() ?>
        <label>Пароль<input type="password" name="password" required minlength="10" maxlength="72" autocomplete="new-password"></label>
        <label>Повторите пароль<input type="password" name="confirm_password" required minlength="10" maxlength="72" autocomplete="new-password"></label>
        <button class="primary-button">Принять приглашение</button>
    </form>
</section>
<?= $this->endSection() ?>

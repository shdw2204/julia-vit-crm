<?= $this->extend('auth/layout') ?><?= $this->section('authContent') ?>
<section class="auth-card"><h1>Восстановление пароля</h1><p class="muted">Укажите email аккаунта.</p>
<form method="post" action="<?= site_url('auth/forgot-password') ?>"><?= csrf_field() ?>
<label>Email<input type="email" name="email" required></label><button class="primary-button">Отправить ссылку</button>
</form></section><?= $this->endSection() ?>

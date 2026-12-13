<?= $this->extend('auth/layout') ?><?= $this->section('authContent') ?>
<?php
$entered = static function (string $key): string {
    $value = service('request')->getPost($key);
    return is_string($value) ? $value : '';
};
?>
<section class="auth-card"><h1>Вход в CRM</h1>
<?php if (! empty($error)): ?><div class="alert"><?= esc($error) ?></div><?php endif; ?>
<form method="post" action="<?= site_url('auth/login') ?>"><?= csrf_field() ?>
<label>Email<input type="email" name="email" value="<?= esc($entered('email'), 'attr') ?>" required autocomplete="username"></label>
<label>Пароль<input type="password" name="password" required autocomplete="current-password"></label>
<button class="primary-button">Войти</button></form>
<p class="auth-links"><a href="<?= site_url('auth/forgot-password') ?>">Забыли пароль?</a> · <a href="<?= site_url('auth/register') ?>">Регистрация ученика</a></p>
</section><?= $this->endSection() ?>

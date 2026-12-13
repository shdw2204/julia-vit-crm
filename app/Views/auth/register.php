<?= $this->extend('auth/layout') ?><?= $this->section('authContent') ?>
<?php
$entered = static function (string $key): string {
    $value = service('request')->getPost($key);
    return is_string($value) ? $value : '';
};
?>
<section class="auth-card"><h1>Создать аккаунт ученика</h1>
<p class="muted">После подтверждения email заявка поступит преподавателю.</p>
<?php if (! empty($error)): ?><div class="alert"><?= esc($error) ?></div><?php endif; ?>
<?php if (isset($validation)): ?><div class="alert"><?= $validation->listErrors() ?></div><?php endif; ?>
<form method="post" action="<?= site_url('auth/register') ?>"><?= csrf_field() ?>
<label>ФИО<input name="full_name" required maxlength="255" value="<?= esc($entered('full_name'), 'attr') ?>"></label>
<label>Email<input type="email" name="email" value="<?= esc($entered('email'), 'attr') ?>" required maxlength="254"></label>
<label>Пароль<input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
<label>Повторите пароль<input type="password" name="confirm_password" required minlength="10" autocomplete="new-password"></label>
<button class="primary-button">Зарегистрироваться</button></form>
<p class="auth-links"><a href="<?= site_url('auth/login') ?>">Уже есть аккаунт? Войти</a></p></section><?= $this->endSection() ?>

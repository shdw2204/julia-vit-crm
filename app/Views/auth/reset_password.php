<?= $this->extend('auth/layout') ?><?= $this->section('authContent') ?>
<section class="auth-card"><h1>Новый пароль</h1>
<?php if (isset($error)): ?><div class="alert" role="alert"><?= esc($error) ?></div><?php endif; ?>
<?php if (isset($validation)): ?><div class="alert"><?= $validation->listErrors() ?></div><?php endif; ?>
<form method="post" action="<?= site_url('auth/reset-password/' . rawurlencode($token)) ?>"><?= csrf_field() ?>
<label>Новый пароль<input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
<label>Повторите пароль<input type="password" name="confirm_password" required minlength="10" autocomplete="new-password"></label>
<button class="primary-button">Сохранить пароль</button></form></section><?= $this->endSection() ?>

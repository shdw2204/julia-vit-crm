<?= $this->extend('auth/layout') ?><?= $this->section('authContent') ?>
<section class="auth-card"><h1>Подтверждение входа</h1><p class="muted">Введите шестизначный код из письма. Он действует 10 минут.</p>
<?php if (! empty($error)): ?><div class="alert"><?= esc($error) ?></div><?php endif; ?>
<form method="post" action="<?= site_url('auth/teacher-code') ?>"><?= csrf_field() ?>
<label>Код<input name="code" inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6" required autocomplete="one-time-code"></label>
<button class="primary-button">Подтвердить</button></form></section><?= $this->endSection() ?>

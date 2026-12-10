<?= $this->extend('auth/layout') ?><?= $this->section('authContent') ?>
<section class="auth-card"><h1><?= esc($title ?? 'Информация') ?></h1><p class="muted"><?= esc($message ?? '') ?></p>
<p class="auth-links"><a href="<?= site_url('auth/login') ?>">Перейти ко входу</a></p></section><?= $this->endSection() ?>

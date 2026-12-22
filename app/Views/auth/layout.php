<!doctype html>
<html lang="ru" data-palette="coffee"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Julia Vit CRM — авторизация</title><link rel="stylesheet" href="<?= base_url('assets/css/app.css') ?>"><link rel="stylesheet" href="<?= base_url('assets/css/workspace.css') ?>"><link rel="stylesheet" href="<?= base_url('assets/css/modules.css') ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/appearance.css') ?>"></head>
<body class="auth-body"><main class="auth-wrap">
<a class="auth-brand" href="<?= site_url('auth/login') ?>"><span class="brand-mark">JV</span><span><b>Julia Vit</b><small>CRM преподавателя</small></span></a>
<button type="button" class="icon-btn theme-toggle" data-theme-toggle aria-label="Тёмная тема" aria-pressed="false" hidden>◐</button>
<?= $this->renderSection('authContent') ?><p class="auth-foot">Защищённое рабочее пространство</p>
</main></body></html>

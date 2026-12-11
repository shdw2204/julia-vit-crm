<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<section class="panel">
    <h2>Проверьте параметры отчёта</h2>
    <p role="alert"><?= esc($message) ?></p>
    <a href="<?= site_url('teacher/analytics') ?>">К общей аналитике</a>
</section>
<?= $this->endSection() ?>

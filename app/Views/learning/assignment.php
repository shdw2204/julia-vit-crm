<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/progress.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php $path = "teacher/learning/program/$id"; ?>
<section class="panel progress-screen" data-drawer-page="Назначить учебный план" data-back="<?= esc(site_url('teacher/learning/plans'), 'attr') ?>">
    <h2><?= esc($published['title']) ?></h2>
    <p class="muted">Опубликованная версия <?= (int) $published['number'] ?></p>
    <?= view('learning/assignment_fields', compact('targets','path')) ?>
</section>
<?= $this->endSection() ?>

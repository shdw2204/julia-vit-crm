<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<section class="panel" data-drawer-page="Условия и расписание" data-back="<?= site_url('teacher/preparations/'.$id) ?>">
<h2>Условия и расписание</h2>
<form method="post" class="student-form" action="<?= site_url('teacher/preparations/'.$id.'/terms') ?>">
<?= csrf_field() ?>
<?= view('preparations/terms',$values) ?>
<button type="submit" class="button primary">Сохранить</button>
</form>
</section>
<?= $this->endSection() ?>

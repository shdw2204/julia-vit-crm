<?= $this->extend('layouts/main') ?><?= $this->section('content') ?>
<div data-drawer-page="<?= esc('Новая подготовка', 'attr') ?>" data-back="<?= esc(site_url('teacher/preparations'), 'attr') ?>">
<div class="page-head"><div><h2>Новая подготовка</h2><p class="muted">Выберите ученика, предмет, направление, год и формат.</p></div></div>
<?php if(!empty($errors)): ?><div class="notice error"><?php foreach($errors as $e): ?><div><?= esc($e) ?></div><?php endforeach; ?></div><?php endif; ?>
<?php if (session('error')): ?><p class="notice error" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>
<div data-drawer-picker>
<form class="filter-bar" method="get">
    <input type="search" name="q" value="<?= esc($q,'attr') ?>" aria-label="Поиск ученика" placeholder="Поиск по имени">
    <button class="button secondary">Найти ученика</button>
    <a href="<?= site_url('teacher/preparations/create') ?>">Сбросить</a>
</form>
<?= view('layouts/list_page',['pager'=>$picker,'path'=>'teacher/preparations/create','filters'=>['q'=>$q]]) ?>
<?php if (! $students): ?><p>Активных учеников по запросу нет.</p><?php endif; ?>
</div>
<form method="post" class="panel student-form"><?= csrf_field() ?>
<label>Ученик *<select name="student_id" required><option value="">Выберите ученика</option><?php foreach($students as $s): ?><option value="<?= (int)$s['id'] ?>" <?= old('student_id',$selectedStudent)==$s['id']?'selected':'' ?>><?= esc($s['full_name']) ?></option><?php endforeach; ?></select></label>
<div class="form-grid"><label>Предмет *<select name="subject_id" required><?php foreach($subjects as $s): ?><option value="<?= (int)$s['id'] ?>" <?= old('subject_id')==$s['id']?'selected':'' ?>><?= esc($s['name']) ?></option><?php endforeach; ?></select></label>
<label>Направление *<select name="direction_id" required><?php foreach($directions as $d): ?><option value="<?= (int)$d['id'] ?>" <?= old('direction_id')==$d['id']?'selected':'' ?>><?= esc($d['name']) ?></option><?php endforeach; ?></select></label>
<label>Год экзамена *<input type="number" name="exam_year" min="2000" max="2200" required value="<?= esc(old('exam_year',date('Y')+1)) ?>"></label>
<label>Формат *<select name="format" required><option value="individual" <?= old('format')==='individual'?'selected':'' ?>>Индивидуальный</option><option value="group" <?= old('format')==='group'?'selected':'' ?>>Групповой</option></select></label>
<label>Дата начала<input type="date" name="started_at" value="<?= esc(old('started_at')) ?>"></label></div>
<?= view('preparations/terms',['terms'=>[],'settings'=>[]]) ?>
<div class="form-actions"><a class="button secondary" href="<?= site_url('teacher/preparations') ?>">Отмена</a><button class="button primary">Создать подготовку</button></div></form></div>
<?= $this->endSection() ?>

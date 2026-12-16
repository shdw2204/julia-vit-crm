<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php $editing = !empty($student); $action = $editing ? site_url('teacher/students/'.$student['id'].'/edit') : site_url('teacher/students/create'); ?>
<div data-drawer-page="<?= esc($editing ? 'Редактировать ученика' : 'Новый ученик', 'attr') ?>" data-back="<?= esc(site_url($editing ? 'teacher/students/'.$student['id'] : 'teacher/students'), 'attr') ?>">
<div class="page-head"><div><h2><?= $editing?'Редактирование ученика':'Новый ученик' ?></h2><p class="muted">Персональные данные хранятся в карточке ученика, а не в профиле аккаунта.</p></div></div>
<?php if ($error = session()->getFlashdata('error')): ?><div class="notice error"><?= esc($error) ?></div><?php endif; ?>
<?php if (!empty($errors)): ?><div class="notice error"><?php foreach($errors as $error): ?><div><?= esc($error) ?></div><?php endforeach; ?></div><?php endif; ?>
<form method="post" action="<?= $action ?>" class="student-form"><?= csrf_field() ?>
<section class="panel"><h3>Основная информация</h3><div class="form-grid">
<label>ФИО *<input name="full_name" required maxlength="255" value="<?= esc(old('full_name',$student['full_name']??'')) ?>"></label>
<label>Дата рождения<input type="date" name="birth_date" value="<?= esc(old('birth_date',$student['birth_date']??'')) ?>"></label>
<label>Класс<select name="school_grade"><option value="">Не указан</option><?php for ($grade=1;$grade<=11;$grade++): ?><option value="<?= $grade ?>" <?= (string)old('school_grade',$student['school_grade']??'')===(string)$grade?'selected':'' ?>><?= $grade ?> класс</option><?php endfor; ?></select></label>
<label>Телефон ученика<input name="phone" maxlength="32" value="<?= esc(old('phone',$student['phone']??'')) ?>"></label>
</div><?php if($editing): ?><label class="stack-label">Причина изменения<input name="change_reason" maxlength="500" placeholder="Например, исправление номера телефона"></label><?php endif; ?></section>
<section class="panel"><div class="panel-head"><div><h3>Родители и представители</h3><p class="muted">Несколько контактов, один основной представитель. Контактам не создаются аккаунты.</p></div><button type="button" class="button secondary" data-add-contact>+ Контакт</button></div>
<div data-contact-list>
<?php $items = !empty($oldContacts) ? $oldContacts : ($contacts ?? []); if(empty($items)) $items=[[]]; foreach($items as $i=>$contact): ?>
<?= view('students/contact_fields', compact('i','contact')) ?><?php endforeach; ?>
</div>
<template data-contact-row><?= view('students/contact_fields', ['i'=>0, 'contact'=>[]]) ?></template>
</section>
<div class="form-actions"><a class="button secondary" href="<?= $editing?site_url('teacher/students/'.$student['id']):site_url('teacher/students') ?>">Отмена</a><button class="button primary">Сохранить карточку</button></div>
</form>

</div>
<?= $this->endSection() ?>


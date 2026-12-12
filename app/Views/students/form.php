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
<label>Телефон ученика<input name="phone" maxlength="32" value="<?= esc(old('phone',$student['phone']??'')) ?>"></label>
</div><?php if($editing): ?><label class="stack-label">Причина изменения<input name="change_reason" maxlength="500" placeholder="Например, исправление номера телефона"></label><?php endif; ?></section>
<section class="panel"><div class="panel-head"><div><h3>Родители и представители</h3><p class="muted">Несколько контактов, один основной представитель. Контактам не создаются аккаунты.</p></div><button type="button" class="button secondary" id="add-contact">+ Контакт</button></div>
<div id="contacts-list">
<?php $items = !empty($oldContacts) ? $oldContacts : ($contacts ?? []); if(empty($items)) $items=[[]]; foreach($items as $i=>$contact): ?>
<div class="contact-editor"><div class="contact-editor-head"><b>Контакт <span class="contact-number"><?= $i+1 ?></span></b><button type="button" class="text-button remove-contact">Удалить</button></div>
<div class="form-grid">
<label>ФИО<input name="contacts[<?= $i ?>][full_name]" maxlength="255" value="<?= esc($contact['full_name']??'') ?>"></label>
<label>Кем приходится<input name="contacts[<?= $i ?>][relationship]" maxlength="100" placeholder="Мама, папа, представитель" value="<?= esc($contact['relationship']??'') ?>"></label>
<label>Телефон<input name="contacts[<?= $i ?>][phone]" maxlength="32" value="<?= esc($contact['phone']??'') ?>"></label>
<label>Email<input type="email" name="contacts[<?= $i ?>][email]" maxlength="254" value="<?= esc($contact['email']??'') ?>"></label>
<label class="span-2">Комментарий<input name="contacts[<?= $i ?>][comment]" maxlength="500" value="<?= esc($contact['comment']??'') ?>"></label>
<label class="check-label"><input type="checkbox" name="contacts[<?= $i ?>][is_primary]" value="1" <?= !empty($contact['is_primary'])?'checked':'' ?>> Основной представитель</label>
</div></div><?php endforeach; ?>
</div></section>
<div class="form-actions"><a class="button secondary" href="<?= $editing?site_url('teacher/students/'.$student['id']):site_url('teacher/students') ?>">Отмена</a><button class="button primary">Сохранить карточку</button></div>
</form>
<script>
(() => {
 const list=document.getElementById('contacts-list');
 const add=document.getElementById('add-contact');
 const template=i=>`<div class="contact-editor"><div class="contact-editor-head"><b>Контакт <span class="contact-number">${i+1}</span></b><button type="button" class="text-button remove-contact">Удалить</button></div><div class="form-grid">
 <label>ФИО<input name="contacts[${i}][full_name]" maxlength="255"></label><label>Кем приходится<input name="contacts[${i}][relationship]" maxlength="100"></label>
 <label>Телефон<input name="contacts[${i}][phone]" maxlength="32"></label><label>Email<input type="email" name="contacts[${i}][email]" maxlength="254"></label>
 <label class="span-2">Комментарий<input name="contacts[${i}][comment]" maxlength="500"></label><label class="check-label"><input type="checkbox" name="contacts[${i}][is_primary]" value="1"> Основной представитель</label></div></div>`;
 const reindex=()=>[...list.querySelectorAll('.contact-editor')].forEach((el,i)=>{el.querySelector('.contact-number').textContent=i+1;el.querySelectorAll('[name]').forEach(input=>input.name=input.name.replace(/contacts\[\d+\]/,`contacts[${i}]`));});
 add.addEventListener('click',()=>list.insertAdjacentHTML('beforeend',template(list.querySelectorAll('.contact-editor').length)));
 list.addEventListener('click',e=>{if(e.target.classList.contains('remove-contact')){e.target.closest('.contact-editor').remove();reindex();}});
 list.addEventListener('change',e=>{if(e.target.matches('input[type=checkbox][name$="[is_primary]"]')&&e.target.checked){list.querySelectorAll('input[type=checkbox][name$="[is_primary]"]').forEach(el=>{if(el!==e.target)el.checked=false;});}});
})();
</script>
</div>
<?= $this->endSection() ?>

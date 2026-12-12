<div class="contact-editor"><div class="contact-editor-head"><b>Контакт <span class="contact-number"><?= $i+1 ?></span></b><button type="button" class="text-button remove-contact">Удалить</button></div>
<div class="form-grid">
<label>ФИО<input name="contacts[<?= $i ?>][full_name]" maxlength="255" value="<?= esc($contact['full_name']??'') ?>"></label>
<label>Кем приходится<input name="contacts[<?= $i ?>][relationship]" maxlength="100" placeholder="Мама, папа, представитель" value="<?= esc($contact['relationship']??'') ?>"></label>
<label>Телефон<input name="contacts[<?= $i ?>][phone]" maxlength="32" value="<?= esc($contact['phone']??'') ?>"></label>
<label>Email<input type="email" name="contacts[<?= $i ?>][email]" maxlength="254" value="<?= esc($contact['email']??'') ?>"></label>
<label class="span-2">Комментарий<input name="contacts[<?= $i ?>][comment]" maxlength="500" value="<?= esc($contact['comment']??'') ?>"></label>
<label class="check-label"><input type="checkbox" name="contacts[<?= $i ?>][is_primary]" value="1" <?= !empty($contact['is_primary'])?'checked':'' ?>> Основной представитель</label>
</div></div>

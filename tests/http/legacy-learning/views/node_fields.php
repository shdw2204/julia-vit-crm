<label>Название <input name="title" maxlength="180" required value="<?= esc($node['title'] ?? '','attr') ?>"></label>
<label>Порядковый номер <input name="position" type="number" min="1" max="65000" required value="<?= (int) ($node['position'] ?? 10) ?>"></label>
<label>Описание <textarea name="description" rows="2" maxlength="4000"><?= esc($node['description'] ?? '') ?></textarea></label>
<label>Учебная цель <textarea name="goal" rows="2" maxlength="1600"><?= esc($node['goal'] ?? '') ?></textarea></label>
<label>Ожидаемый результат <textarea name="expected" rows="2" maxlength="1600"><?= esc($node['expected'] ?? '') ?></textarea></label>
<label>Ориентировочная продолжительность в минутах <input name="duration_minutes" type="number" min="0" max="65000" required value="<?= (int) ($node['duration_minutes'] ?? 0) ?>"></label>
<label>Ссылка на материал <input name="material_url" type="url" maxlength="1000" value="<?= esc($node['material_url'] ?? '','attr') ?>"></label>
<label>Материалы <input name="files[]" type="file" multiple accept=".pdf,.png,.jpg,.jpeg,.txt"></label>
<label><input name="active" type="checkbox" value="1" <?= ($node['active'] ?? true) ? 'checked' : '' ?>> Активен</label>

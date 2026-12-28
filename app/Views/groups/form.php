<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php $path = 'teacher/groups' . ($group ? '/' . $group['id'] : ''); ?>
<div data-drawer-page="<?= esc($group ? 'Редактировать группу' : 'Создать группу', 'attr') ?>" data-back="<?= esc(site_url($path), 'attr') ?>">
<a class="small-link" href="<?= site_url($path) ?>">← <?= $group ? 'К группе' : 'Все группы' ?></a>
<form class="student-form editor" method="post" action="<?= site_url($path . ($group ? '/edit' : '/create')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="form_id" value="<?= esc($token,'attr') ?>">
    <?= $this->include('groups/messages') ?>
    <section class="panel">
        <h2>О группе</h2>
        <div class="form-grid">
            <label class="span-2">Название<input name="name" required maxlength="150" placeholder="Например, Математика · 11 класс" value="<?= esc(old('name',$group['name'] ?? '',false),'attr') ?>"></label>
            <?php if (! $group): ?>
                <fieldset class="span-2">
                    <legend>Ученики</legend>
                    <p class="muted">Отметьте участников сейчас или добавьте их позже. Подготовка оформится автоматически.</p>
                    <div style="max-height:14rem;overflow:auto">
                    <?php $checked = (array) old('students',[],false); foreach ($roster as $student): ?>
                        <label style="display:flex;flex-direction:row;align-items:center">
                            <input style="width:auto" type="checkbox" name="students[]" value="<?= (int)$student['id'] ?>"
                                <?= in_array((string)$student['id'],$checked,true) ? 'checked' : '' ?>>
                            <?= esc($student['full_name']) ?>
                        </label>
                    <?php endforeach; ?>
                    </div>
                </fieldset>
                <h3 class="span-2">Подготовка для всей группы</h3>
                <?php foreach (['subject_id'=>['Предмет',$subjects],'direction_id'=>['Направление',$directions]] as $key => [$title,$options]): ?>
                    <label><?= $title ?><select required name="<?= $key ?>">
                        <option value="">Выберите</option>
                        <?php foreach ($options as $option): ?><option value="<?= (int) $option['id'] ?>" <?= old($key) == $option['id'] ? 'selected' : '' ?>><?= esc($option['name']) ?></option><?php endforeach; ?>
                    </select></label>
                <?php endforeach; ?>
                <label>Год экзамена<input name="exam_year" type="number" min="2000" max="2200" required value="<?= esc(old('exam_year',date('Y') + (date('n') >= 7 ? 1 : 0)),'attr') ?>"></label>
            <?php else: ?>
                <p class="muted span-2"><?= esc($group['subject']) ?> · <?= esc($group['direction']) ?> · <?= (int) $group['exam_year'] ?></p>
            <?php endif; ?>
            <label>Лимит мест<input name="max_members" type="number" min="1" max="65535" step="1" placeholder="Без лимита" value="<?= esc(old('max_members',$group['max_members'] ?? ''),'attr') ?>"></label>
            <label>Статус<select name="status">
                <?php foreach ($states as $key => $title): ?>
                    <?php if ($group || in_array($key,['forming','active'],true)): ?>
                        <option value="<?= $key ?>" <?= old('status',$group['status'] ?? 'forming') === $key ? 'selected' : '' ?>><?= $title ?></option>
                    <?php endif; ?>
                <?php endforeach; ?>
            </select></label>
            <label>Цвет группы<input type="color" name="color" value="<?= esc(old('color',$group['color'] ?? '#8263c5'),'attr') ?>"></label>
        </div>
    </section>
    <div class="form-actions"><a class="button secondary" href="<?= site_url($path) ?>">Отмена</a><button type="submit" class="button primary"><?= $group ? 'Сохранить' : 'Создать группу' ?></button></div>
</form>
</div>
<?= $this->endSection() ?>

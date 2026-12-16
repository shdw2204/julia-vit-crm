<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php
$back = $plan ? 'teacher/learning/plan/'.$plan['id'] : 'teacher/learning/plans';
$title = $plan ? 'Добавить в учебный план' : ($source?'Дублировать учебный план':'Создать учебный план');
?>
<section class="panel" data-drawer-page="<?= $title ?>" data-back="<?= site_url($back) ?>" <?= !$plan ? 'data-open-created-plan' : '' ?>>
    <h2><?= $title ?></h2>
    <?php if (!$plan && !$choices): ?>
        <p>Для первого плана нужен ученик с активной подготовкой или группа с участниками.</p>
        <a class="button primary" href="<?= site_url('teacher/students') ?>">Открыть учеников</a>
        <a class="button secondary" href="<?= site_url('teacher/preparations/create') ?>">Добавить подготовку</a>
    <?php else: ?>
    <form method="post" class="student-form" enctype="multipart/form-data" action="<?= site_url($back.($plan ? '/structure' : '/new')) ?>">
        <?= csrf_field() ?>
        <label>Название<input required maxlength="180" name="title" value="<?= esc(old('title',$source ? mb_substr($source['title'],0,165).' (копия)' : '',false),'attr') ?>"></label>
        <?php if (!$plan): ?>
            <?php if ($source): ?><input type="hidden" name="source_assignment" value="<?= (int)$source['id'] ?>"><p class="muted">Копия создаётся неактивной, чтобы не было двух действующих планов. История, оценки и проведённые занятия остаются в исходном плане.</p><?php endif; ?>
            <input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(16)) ?>">
            <label>Ученик и подготовка или группа
                <select required name="target"><option value="">Выберите получателя</option>
                <?php foreach ($choices as $key=>$choice): ?>
                    <option value="<?= esc($key,'attr') ?>" <?= old('target',$prefill,false)===$key?'selected':'' ?>><?= esc($choice['label']) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label>Дата начала<input type="date" name="start_date"></label>
            <label>Целевая дата<input type="date" name="target_date"></label>
            <?php if (!$source): ?><p class="muted">Занятия из настроенного недельного расписания появятся в плане автоматически. Без расписания можно начать с пустого плана.</p><?php endif; ?>
        <?php else: ?>
            <input type="hidden" name="assignment_revision" value="<?= (int) $plan['revision'] ?>">
            <?php if ($plan['group_id']): ?><p>Структура обновится у всех участников этого группового плана.</p><?php endif; ?>
            <label>Где добавить<select name="parent_key"><option value="">Новый раздел</option>
                <?php foreach ($parents as $key=>$label): ?><option value="<?= esc($key,'attr') ?>" <?= old('target',$prefill,false)===$key?'selected':'' ?>><?= esc($label) ?></option><?php endforeach; ?>
            </select></label>
            <label>Содержание<textarea name="description" maxlength="4000"></textarea></label>
            <label>Длительность, мин<input type="number" required name="duration_minutes" min="0" max="65000" value="60"></label>
            <label>Ссылка на материал<input type="url" name="material_url" maxlength="1000"></label>
            <label>Материалы<input type="file" multiple name="files[]"></label>
        <?php endif; ?>
        <button type="submit" class="button primary"><?= $plan ? 'Добавить' : ($source?'Создать копию':'Создать план') ?></button>
    </form>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>


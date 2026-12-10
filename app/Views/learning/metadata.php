<?php use App\Libraries\Learning\LearningPrograms; ?>
<label>Название <input name="title" required maxlength="180" value="<?= esc($data['title'] ?? '', 'attr') ?>"></label>
<label>Описание <textarea name="description" rows="3" maxlength="6000"><?= esc($data['description'] ?? '') ?></textarea></label>
<label>Предмет и направление <select name="curriculum" required>
    <option value="">Выберите</option>
    <?php foreach ($choices as $choice): ?>
        <option value="<?= (int) $choice['subject_id'] ?>:<?= (int) $choice['direction_id'] ?>"
            <?= ($data['subject_id'] ?? null) == $choice['subject_id'] && ($data['direction_id'] ?? null) == $choice['direction_id'] ? 'selected' : '' ?>>
            <?= esc($choice['subject'] . ' · ' . $choice['direction']) ?>
        </option>
    <?php endforeach; ?>
</select></label>
<label>Целевой учебный год <input name="exam_year" type="number" min="2000" max="2200" required value="<?= esc((string) ($data['exam_year'] ?? ''),'attr') ?>"></label>
<label>Продолжительность в часах <input name="duration_hours" type="number" min="1" max="10000" required value="<?= esc((string) ($data['duration_hours'] ?? ''),'attr') ?>"></label>
<label>Сложность <select name="difficulty">
    <?php foreach (LearningPrograms::LEVELS as $key=>$label): ?>
        <option value="<?= esc($key,'attr') ?>" <?= ($data['difficulty'] ?? '') === $key ? 'selected' : '' ?>><?= esc($label) ?></option>
    <?php endforeach; ?>
</select></label>

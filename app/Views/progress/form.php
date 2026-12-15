<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/progress.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Calendar\Schedule;
use App\Libraries\Progress\ProgressScore;
$url = $result === null ? 'teacher/progress/create' : 'teacher/progress/result/' . (int) $result['id'] . '/edit';
$prepId = (string) old('preparation_id', $result['preparation_id'] ?? $prep, false);
$when = $result === null ? $at : Schedule::fromUtc($result['assessed_at'], $zone);
$field = static function (string $key, string $fallback): string {
    $value = old($key, $fallback, false);
    return is_scalar($value) ? (string) $value : '';
};
?>
<div data-drawer-page="<?= esc($result === null ? 'Новый результат' : 'Редактировать результат', 'attr') ?>" data-back="<?= esc(site_url('teacher/progress'), 'attr') ?>">
<section class="panel progress-screen">
    <h2><?= $result === null ? 'Новый результат' : 'Редактирование результата' ?></h2>
    <p><a href="<?= site_url($result === null ? 'teacher/progress' : 'teacher/progress/result/' . (int) $result['id']) ?>">Назад</a></p>
    <?php if ($error = session()->getFlashdata('error')): ?><p role="alert"><?= esc($error) ?></p><?php endif; ?>
    <form method="post" action="<?= site_url($url) ?>" class="progress-form">
        <?= csrf_field() ?>
        <input type="hidden" name="request_key" value="<?= esc($field('request_key', bin2hex(random_bytes(16))), 'attr') ?>">
        <input type="hidden" name="version" value="<?= $result === null ? 0 : (int) $result['version'] ?>">
        <?php if ($result === null): ?>
            <label>Подготовка <select name="preparation_id" required><option value="">Выберите</option>
                <?php foreach ($preparations as $row): ?>
                    <option value="<?= (int) $row['id'] ?>" <?= (string) $row['id'] === $prepId ? 'selected' : '' ?>>
                        <?= esc(implode(' · ',[$row['full_name'],$row['subject'],$row['direction'],$row['exam_year'],$row['format']==='group'?'Группа':'Индивидуально'])) ?>
                    </option>
                <?php endforeach; ?>
            </select></label>
        <?php else: ?>
            <p><?= esc($result['full_name']) ?> · подготовка №<?= (int) $result['preparation_id'] ?></p>
            <input type="hidden" name="preparation_id" value="<?= (int) $result['preparation_id'] ?>">
        <?php endif; ?>
        <label>Название проверки <input name="title" maxlength="180" required value="<?= esc($field('title', $result['title'] ?? ''), 'attr') ?>"></label>
        <label>Дата и время (<?= esc($zone->getName()) ?>)
            <input type="datetime-local" name="assessed_at" required value="<?= esc($field('assessed_at', $when->format('Y-m-d\TH:i')), 'attr') ?>">
        </label>
        <label>Номер подтверждённого занятия, если результат получен на занятии
            <input name="lesson_id" type="number" min="1" value="<?= esc($field('lesson_id', (string) ($result['lesson_id'] ?? ($lesson ?: ''))), 'attr') ?>">
        </label>
        <label>Шкала <select name="scale">
            <?php foreach (ProgressScore::SCALES as $key => $label): ?>
                <option value="<?= esc($key, 'attr') ?>" <?= $field('scale', $result['scale'] ?? 'points') === $key ? 'selected' : '' ?>><?= esc($label) ?></option>
            <?php endforeach; ?>
        </select></label>
        <label>Оценка <input name="score" inputmode="decimal" maxlength="10" required value="<?= esc($field('score', $result['score'] ?? ''), 'attr') ?>"></label>
        <label>Максимальный балл для шкалы «Баллы»
            <input name="max_score" inputmode="decimal" maxlength="10" value="<?= esc($field('max_score', $result['max_score'] ?? ''), 'attr') ?>">
        </label>
        <label>Комментарий <textarea name="comment" rows="3" maxlength="4000"><?= esc($field('comment', $result['comment'] ?? '')) ?></textarea></label>
        <label>Сильные стороны <textarea name="strengths" rows="3" maxlength="2000"><?= esc($field('strengths', $result['strengths'] ?? '')) ?></textarea></label>
        <label>Нужно доработать <textarea name="focus" rows="3" maxlength="2000"><?= esc($field('focus', $result['focus'] ?? '')) ?></textarea></label>
        <?php if ($result !== null): ?><label>Причина корректировки <input name="reason" maxlength="500" value="<?= esc($field('reason', ''), 'attr') ?>"></label><?php endif; ?>
        <button type="submit" class="button primary">Сохранить</button>
    </form>
</section>
</div>
<?= $this->endSection() ?>

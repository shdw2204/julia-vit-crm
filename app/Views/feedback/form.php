<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/progress.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Feedback\FeedbackRead;
use App\Libraries\Feedback\FeedbackService;
use App\Libraries\Progress\ProgressScore;
$base = "$role/feedback";
$path = $target === null ? "$base/create" : "$base/review/" . (int) $target['id'];
$previous = static function (string $key): string {
    $value = old($key,'',false);
    return is_string($value) ? $value : '';
};
?>
<div data-drawer-page="<?= esc($target === null ? 'Новая рекомендация' : 'Отзыв о занятии', 'attr') ?>" data-back="<?= esc(site_url($role.'/feedback'), 'attr') ?>">
<section class="panel progress-screen">
    <p><a href="<?= site_url($base) ?>">К обратной связи</a></p>
    <h2><?= $target === null ? 'Новая рекомендация' : 'Отзыв о занятии' ?></h2>
    <?php if ($error = session()->getFlashdata('error')): ?><p role="alert"><?= esc($error) ?></p><?php endif; ?>
    <?php if ($target !== null): ?>
        <p><?= esc($target['title']) ?><?= $teacher ? ' · ' . esc($target['full_name']) : '' ?></p>
        <?php if ($target['my_thread'] !== null): ?>
            <p><a href="<?= site_url("$base/" . (int) $target['my_thread']) ?>">Открыть сохранённый отзыв</a></p>
        <?php endif; ?>
    <?php endif; ?>
    <?php if (($target['my_thread'] ?? null) === null): ?>
        <form method="post" class="progress-form" action="<?= site_url($path) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(16)) ?>">
            <?php if ($target === null): ?>
                <label>Подготовка <select name="preparation_id" required><option value="">Выберите подготовку</option>
                    <?php foreach ($preparations as $p): ?>
                        <option value="<?= (int) $p['id'] ?>" <?= (int) ($previous('preparation_id') ?: $selected) === (int) $p['id'] ? 'selected' : '' ?>>
                            <?= esc($p['full_name'] . ' · ' . $p['subject']) ?> · №<?= (int) $p['id'] ?>
                        </option>
                    <?php endforeach; ?>
                </select></label>
                <label>Категория <select name="category">
                    <?php foreach (array_diff_key(FeedbackRead::CATEGORIES,['lesson'=>true]) as $key=>$label): ?>
                        <option value="<?= esc($key,'attr') ?>" <?= $previous('category') === $key ? 'selected' : '' ?>><?= esc($label) ?></option>
                    <?php endforeach; ?>
                </select></label>
            <?php else: ?>
                <label>Шкала <select name="scale">
                    <?php foreach (ProgressScore::SCALES as $key=>$label): ?>
                        <option value="<?= esc($key,'attr') ?>" <?= ($previous('scale') ?: 'five') === $key ? 'selected' : '' ?>><?= esc($label) ?></option>
                    <?php endforeach; ?>
                </select></label>
                <label>Оценка занятия <input name="score" inputmode="decimal" maxlength="10" required value="<?= esc($previous('score'),'attr') ?>"></label>
                <label>Максимальный балл для шкалы «Баллы» <input name="max_score" inputmode="decimal" maxlength="10" value="<?= esc($previous('max_score'),'attr') ?>"></label>
            <?php endif; ?>
            <label>Комментарий <textarea name="body" rows="4" maxlength="4000" required><?= esc($previous('body')) ?></textarea></label>
            <?php foreach (($target === null ? FeedbackService::RECOMMENDATION_FIELDS : FeedbackService::REVIEW_FIELDS) as $key=>$label): ?>
                <label><?= esc($label) ?> <textarea name="<?= esc($key,'attr') ?>" rows="2" maxlength="1500"><?= esc($previous($key)) ?></textarea></label>
            <?php endforeach; ?>
            <button type="submit" class="button primary">Отправить</button>
        </form>
    <?php endif; ?>
</section>
</div>
<?= $this->endSection() ?>

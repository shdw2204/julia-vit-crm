<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/progress.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Calendar\Schedule;
use App\Libraries\Progress\ProgressScore;
$labels = ['title'=>'Название', 'score'=>'Оценка', 'max_score'=>'Максимум', 'scale'=>'Шкала', 'assessed_at'=>'Дата результата',
    'lesson_id'=>'Занятие', 'group_id'=>'Группа', 'comment'=>'Комментарий', 'strengths'=>'Сильные стороны', 'focus'=>'Нужно доработать'];
$format = static function ($value, string $key) use ($zone): string {
    if ($value === null || $value === '') { return '—'; }
    return match ($key) {
        'scale' => ProgressScore::SCALES[$value],
        'score', 'max_score' => ProgressScore::label((string) $value),
        'assessed_at' => Schedule::fromUtc((string) $value, $zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime')),
        default => (string) $value,
    };
};
?>
<section class="panel progress-screen">
    <p><a href="<?= site_url($teacher ? 'teacher/progress/student/' . (int) $result['student_id'] : 'student/progress') ?>">К успеваемости</a></p>
    <?php if ($flash = session()->getFlashdata('success')): ?><p role="status"><?= esc($flash) ?></p><?php endif; ?>
    <h2><?= esc($result['title']) ?></h2>
    <p><?= esc($result['full_name']) ?> · <?= esc($format($result['assessed_at'], 'assessed_at')) ?> · <?= esc($zone->getName()) ?></p>
    <p><strong><?= esc($format($result['score'], 'score')) ?> из <?= esc($format($result['max_score'], 'max_score')) ?></strong>
        · <?= esc(number_format((float) $result['score'] * 100 / (float) $result['max_score'], 1, ',', '')) ?>%
        · <?= esc($format($result['scale'], 'scale')) ?></p>
    <?php if ($result['lesson_id'] !== null): ?>
        <p><a href="<?= site_url(($teacher ? 'teacher' : 'student') . '/calendar/' . (int) $result['lesson_id']) ?>">Занятие</a></p>
    <?php endif; ?>
    <?php foreach (['comment','strengths','focus'] as $key): ?>
        <?php if ($result[$key] !== ''): ?><h3><?= esc($labels[$key]) ?></h3><p class="progress-note"><?= esc($result[$key]) ?></p><?php endif; ?>
    <?php endforeach; ?>
    <?php if ($teacher): ?>
        <p><a data-drawer-link class="button secondary" href="<?= site_url('teacher/progress/result/' . (int) $result['id'] . '/edit') ?>">Редактировать</a></p>
        <h3>История изменений</h3>
        <?php foreach ($history as $revision): ?>
            <?php
            $after = json_decode($revision['after_state'], true, flags: JSON_THROW_ON_ERROR);
            $before = $revision['before_state'] === null ? null : json_decode($revision['before_state'], true, flags: JSON_THROW_ON_ERROR);
            ?>
            <article class="card">
                <h4><?= $before === null ? 'Создано' : 'Исправлено' ?> · версия <?= (int) $revision['version'] ?></h4>
                <p><?= esc(Schedule::fromUtc($revision['occurred_at'], $zone)->format(\App\Libraries\System\TeacherDisplay::pattern('seconds'))) ?>
                    · <?= esc($revision['actor_email']) ?></p>
                <?php if ($revision['reason'] !== null): ?><p class="progress-note"><?= esc($revision['reason']) ?></p><?php endif; ?>
                <dl>
                    <?php foreach ($labels as $key => $label): ?>
                        <?php if (($before[$key] ?? null) === ($after[$key] ?? null)) { continue; } ?>
                        <dt><?= esc($label) ?></dt>
                        <dd class="progress-note"><?= $before === null ? '' : esc($format($before[$key] ?? null, $key)) . ' → ' ?><?= esc($format($after[$key] ?? null, $key)) ?></dd>
                    <?php endforeach; ?>
                </dl>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>


<?php
use App\Libraries\Calendar\Schedule;
use App\Libraries\Homework\HomeworkService;
?>
<h2><?= esc($task['title']) ?></h2>
<p><?= esc(HomeworkService::STATES[$task['status']]) ?>
    · срок <?= esc(Schedule::fromUtc($task['due_at'], $zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?> · <?= esc($zone->getName()) ?></p>
<p style="white-space: pre-wrap; overflow-wrap: anywhere"><?= esc($task['description']) ?></p>
<?php if ($task['instructions'] !== ''): ?>
    <h3>Инструкции</h3>
    <p style="white-space: pre-wrap; overflow-wrap: anywhere"><?= esc($task['instructions']) ?></p>
<?php endif; ?>
<?php if (! empty($task['material_url']) && ($teacher || $task['status'] === 'published')): ?>
    <p><a class="button secondary" href="<?= esc($task['material_url'], 'attr') ?>" target="_blank" rel="noopener noreferrer">
        Открыть материал · <?= esc(parse_url($task['material_url'], PHP_URL_HOST)) ?> ↗
    </a></p>
<?php endif; ?>
<?php if ($task['lesson_id'] !== null): ?>
    <p><a href="<?= site_url(($teacher ? 'teacher' : 'student') . '/calendar/' . (int) $task['lesson_id']) ?>">Связанное занятие</a></p>
<?php endif; ?>


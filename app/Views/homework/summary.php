<?php
use App\Libraries\Calendar\Schedule;
use App\Libraries\Homework\HomeworkService;
?>
<h2><?= esc($task['title']) ?></h2>
<p><?= esc(HomeworkService::STATES[$task['status']]) ?>
    · срок <?= esc(Schedule::fromUtc($task['due_at'], $zone)->format('d.m.Y H:i')) ?> · <?= esc($zone->getName()) ?></p>
<p style="white-space: pre-wrap; overflow-wrap: anywhere"><?= esc($task['description']) ?></p>
<?php if ($task['instructions'] !== ''): ?>
    <h3>Инструкции</h3>
    <p style="white-space: pre-wrap; overflow-wrap: anywhere"><?= esc($task['instructions']) ?></p>
<?php endif; ?>
<?php if ($task['lesson_id'] !== null): ?>
    <p><a href="<?= site_url(($teacher ? 'teacher' : 'student') . '/calendar/' . (int) $task['lesson_id']) ?>">Связанное занятие</a></p>
<?php endif; ?>

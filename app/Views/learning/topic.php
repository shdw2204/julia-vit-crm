<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/progress.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Calendar\Schedule;
use App\Libraries\Learning\LearningAssignments;
use App\Libraries\Learning\LearningResources;
$base = "$role/learning/plan/" . (int) $plan['id'];
$path = "$base/topic/" . $node['node_key'];
$status = $node['status'] ?? 'pending';
?>
<div data-drawer-preview="<?= esc($node['title'],'attr') ?>">
<section class="panel progress-screen">
    <p><a href="<?= site_url($base) ?>">К плану «<?= esc($plan['title']) ?>»</a></p>
    <h2><?= esc($node['title']) ?></h2>
    <p><?= esc(LearningAssignments::STATES[$status]) ?> · <?= (int) $node['duration_minutes'] ?> мин.
        <?php if ($node['due_date'] !== null): ?> · срок <?= esc($node['due_date']) ?><?php endif; ?>
        <?php if ($node['started_at'] !== null): ?> · начало <?= esc(Schedule::fromUtc($node['started_at'],$zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?><?php endif; ?>
        <?php if ($node['completed_at'] !== null): ?> · завершение <?= esc(Schedule::fromUtc($node['completed_at'],$zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?><?php endif; ?>
    </p>
    <?php foreach (['description'=>'Описание','goal'=>'Цель','expected'=>'Ожидаемый результат',
        'teacher_comment'=>'Комментарий преподавателя','skip_reason'=>'Причина пропуска'] as $name=>$label): ?>
        <?php if (($node[$name] ?? '') !== ''): ?><h3><?= esc($label) ?></h3><p class="progress-note"><?= esc($node[$name]) ?></p><?php endif; ?>
    <?php endforeach; ?>
    <?php if ($files !== [] || $node['material_url'] !== null): ?>
        <h3>Материалы</h3>
        <ul>
            <?php if ($node['material_url'] !== null): ?><li><a href="<?= esc($node['material_url'],'attr') ?>" rel="noreferrer">Дополнительный материал</a></li><?php endif; ?>
            <?php foreach ($files as $file): ?>
                <li><a href="<?= site_url("$path/file/" . (int) $file['id']) ?>"><?= esc($file['display_name']) ?></a></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($success = session()->getFlashdata('success')): ?><p role="status"><?= esc($success) ?></p><?php endif; ?>
    <?php if ($error = session()->getFlashdata('error')): ?><p role="alert"><?= esc($error) ?></p><?php endif; ?>
</section>
<?php if ($teacher): ?>
    <section class="panel progress-screen">
        <h2>Изменить прохождение и сроки</h2>
        <form data-drawer-form="Изменить прогресс" method="post" class="progress-form" action="<?= site_url("$path/mark") ?>">
            <?= csrf_field() ?>
            <input name="revision" type="hidden" value="<?= (int) ($node['revision'] ?? 0) ?>">
            <input name="assignment_revision" type="hidden" value="<?= (int) $plan['revision'] ?>">
            <label>Статус <select name="status">
                <?php foreach (LearningAssignments::STATES as $key=>$label): ?>
                    <option value="<?= esc($key,'attr') ?>" <?= $status === $key ? 'selected' : '' ?>><?= esc($label) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>Приоритет <select name="priority">
                <option value="normal">Обычный</option><option value="high" <?= $node['priority'] === 'high' ? 'selected' : '' ?>>Высокий</option>
            </select></label>
            <label>Ориентировочный срок <input name="due_date" type="date" value="<?= esc($node['due_date'] ?? '','attr') ?>"></label>
            <label>Комментарий <textarea name="teacher_comment" maxlength="4000" rows="3"><?= esc($node['teacher_comment'] ?? '') ?></textarea></label>
            <label>Причина пропуска <input name="skip_reason" maxlength="500" value="<?= esc($node['skip_reason'] ?? '','attr') ?>"></label>
            <button type="submit" class="button primary">Сохранить прохождение</button>
        </form>
    </section>
<?php endif; ?>
<section class="panel progress-screen">
    <h2>Связанные занятия и задания</h2>
    <?php if ($links === []): ?><p>Связанных записей пока нет.</p><?php endif; ?>
    <ul><?php foreach ($links as $link): ?>
        <li><?= esc($link['type']) ?> · <a href="<?= site_url($link['path']) ?>"><?= esc($link['title']) ?></a></li>
    <?php endforeach; ?></ul>
    <?php if ($teacher): ?>
        <form data-drawer-form="Добавить связь" method="post" class="progress-form" action="<?= site_url("$path/link") ?>">
            <?= csrf_field() ?><input name="assignment_revision" type="hidden" value="<?= (int) $plan['revision'] ?>">
            <label>Учебная запись <select name="resource" required>
                <option value="">Выберите</option>
                <?php foreach ($choices as $kind=>$rows): ?>
                    <?php if ($rows === []) { continue; } ?>
                    <optgroup label="<?= esc(LearningResources::LABELS[$kind],'attr') ?>">
                        <?php foreach ($rows as $source): ?>
                            <option value="<?= esc($kind,'attr') ?>:<?= (int) $source['id'] ?>"><?= esc($source['title']) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select></label>
            <button type="submit" class="button secondary">Связать с темой</button>
        </form>
    <?php endif; ?>
</section>
<section class="panel progress-screen">
    <h2>История прохождения</h2>
    <?php if ($history === []): ?><p>Изменений пока нет.</p><?php endif; ?>
    <ul><?php foreach ($history as $event): ?>
        <?php $before = json_decode($event['before_state'] ?? 'null',true);
        $after = json_decode($event['after_state'],true);
        ?>
        <li><?= esc(Schedule::fromUtc($event['occurred_at'],$zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?>
            <?php if ($event['action'] === 'progress'): ?>
                · <?= esc(LearningAssignments::STATES[$before['status'] ?? 'pending'] . ' → ' . LearningAssignments::STATES[$after['status']]) ?>
                <?php if (($before['due_date'] ?? null) !== ($after['due_date'] ?? null)): ?>
                    · срок <?= esc($before['due_date'] ?? '—') ?> → <?= esc($after['due_date'] ?? '—') ?>
                <?php endif; ?>
                <?php if (($after['skip_reason'] ?? '') !== ''): ?> · <?= esc($after['skip_reason']) ?><?php endif; ?>
            <?php else: ?> · Добавлена связь<?php endif; ?>
        </li>
    <?php endforeach; ?></ul>
</section>
</div>
<?= $this->endSection() ?>


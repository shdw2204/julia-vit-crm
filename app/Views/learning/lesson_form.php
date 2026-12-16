<?php
use App\Libraries\Calendar\Schedule;
$path = 'teacher/learning/plan/' . (int) $plan['id'];
$label = $row === null ? 'Добавить занятие в план' : 'Редактировать строку занятия';
?>
<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<section class="panel" data-drawer-page="<?= esc($label, 'attr') ?>" data-back="<?= esc(site_url($path), 'attr') ?>">
    <h2><?= esc($label) ?></h2>
    <?php if ($row === null && $available === []): ?>
        <p>В календаре пока нет доступных занятий для этой подготовки.</p>
        <a class="button secondary" href="<?= site_url('teacher/calendar') ?>">Перейти к календарю</a>
    <?php endif; ?>
        <form method="post" class="student-form" action="<?= site_url($path . '/lessons/' . ($row === null ? 'add' : 'edit')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="assignment_revision" value="<?= (int) $plan['revision'] ?>">
            <?php if (!$row || !$row['starts_at']): ?>
                <label>Занятие из календаря
                    <select name="<?= $row ? 'calendar_id' : 'entry_id' ?>"><option value="">Запланировать без даты</option>
                        <?php foreach ($available as $entry): ?>
                            <option value="<?= (int) $entry['id'] ?>"><?= esc(Schedule::fromUtc($entry['starts_at'], $zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime')) . ' · ' . $entry['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
            <?php if ($row): ?>
                <input type="hidden" name="note_revision" value="<?= (int)$row['note_revision'] ?>">
                <input type="hidden" name="entry_id" value="<?= (int) $row['id'] ?>">
                <?php if ($row['starts_at']): ?><p><?= esc($row['title']) ?> · <?= esc(Schedule::fromUtc($row['starts_at'], $zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?></p><?php endif; ?>
                <label>№ занятия <input type="number" min="1" max="200" name="position" value="<?= (int) $row['position'] ?>" required></label>
            <?php endif; ?>
            <label>Тема
                <select name="node_key"><option value="">Без темы</option>
                    <?php foreach ($topics as $topic): ?>
                        <option value="<?= esc($topic['node_key'], 'attr') ?>" <?= ($row['node_key'] ?? '') === $topic['node_key'] ? 'selected' : '' ?>><?= esc($topic['title']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php if ($row !== null && $row['topic_minutes'] !== null): ?>
                <label><input type="checkbox" name="keep_automatic" value="1" <?= $row['automatically_planned'] ? 'checked' : '' ?>> Разрешить пересчёт этой строки</label>
            <?php endif; ?>
            <label>Внутренний комментарий<textarea name="teacher_comment" maxlength="500" rows="3"><?= esc($row['teacher_comment'] ?? '') ?></textarea></label>
            <p class="muted">Дата, время и статус берутся из календаря. Изменения в этой форме относятся только к учебному плану.</p>
            <button type="submit" class="button primary">Сохранить</button>
        </form>
</section>
<?= $this->endSection() ?>


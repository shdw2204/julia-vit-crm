<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/progress.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Calendar\Schedule;
use App\Libraries\Feedback\FeedbackRead;
use App\Libraries\Feedback\FeedbackService;
use App\Libraries\Progress\ProgressScore;
$base = "$role/feedback";
$url = "$base/" . (int) $thread['id'];
$local = static fn (string $time): string => Schedule::fromUtc($time,$zone)->format(\App\Libraries\System\TeacherDisplay::pattern('seconds'));
?>
<div class="thread-paper">
<section class="panel progress-screen">
    <p><a href="<?= site_url($base) ?>">К обратной связи</a></p>
    <h2><?= esc(FeedbackRead::CATEGORIES[$thread['category']]) ?></h2>
    <?php if ($teacher): ?><p><a href="<?= site_url($base) ?>?student=<?= (int) $thread['student_id'] ?>"><?= esc($thread['full_name']) ?> · история</a></p><?php endif; ?>
    <?php if ($thread['lesson_id'] !== null): ?>
        <p><a href="<?= site_url("$role/calendar/" . (int) $thread['lesson_id']) ?>"><?= esc($thread['lesson_title']) ?></a></p>
    <?php endif; ?>
    <p><?= $thread['waiting_for'] === null ? 'Обработано · ' . esc($local($thread['processed_at'])) : ($thread['waiting_for'] === $role ? 'Ожидает вашего ответа' : 'Ожидает ответа собеседника') ?>
        · <?= esc($zone->getName()) ?></p>
    <?php if ($success = session()->getFlashdata('success')): ?><p role="status"><?= esc($success) ?></p><?php endif; ?>
    <?php if ($error = session()->getFlashdata('error')): ?><p role="alert"><?= esc($error) ?></p><?php endif; ?>
    <?php if ($teacher && $thread['processed_at'] === null): ?>
        <form method="post" action="<?= site_url("$url/process") ?>">
            <?= csrf_field() ?><input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(16)) ?>">
            <button class="button secondary" type="submit">Отметить обработанным</button>
        </form>
    <?php endif; ?>
</section>
<section class="panel progress-screen">
    <h2>Обсуждение</h2>
    <?php foreach (array_slice($messages,0,50) as $message): ?>
        <?php $mid = (int) $message['id']; ?>
        <article class="card message<?= (int) $message['author_id'] === $user ? ' mine' : '' ?>" id="message-<?= $mid ?>">
            <h3><?= $message['author_role'] === 'teacher' ? 'Преподаватель' : esc($message['full_name']) ?></h3>
            <p class="muted"><?= esc($local($message['created_at'])) ?>
                <?= $message['edited_at'] === null ? '' : ' · изменено ' . esc($local($message['edited_at'])) ?></p>
            <p class="progress-note"><?= esc($message['body']) ?></p>
            <?php if ($message['details'] !== null): ?>
                <?php $details = json_decode($message['details'],true,flags:JSON_THROW_ON_ERROR); ?>
                <?php if (isset($details['score'])): ?>
                    <p>Оценка занятия · <?= esc(ProgressScore::label($details['score'])) ?> из <?= esc(ProgressScore::label($details['max_score'])) ?>
                        · <?= esc(ProgressScore::SCALES[$details['scale']]) ?></p>
                <?php endif; ?>
                <?php foreach (FeedbackService::REVIEW_FIELDS + FeedbackService::RECOMMENDATION_FIELDS as $key=>$label): ?>
                    <?php if (($details[$key] ?? '') !== ''): ?>
                        <p class="progress-note"><strong><?= esc($label) ?></strong> · <?= esc($details[$key]) ?></p>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php if (isset($revisions[$mid])): ?>
                <details><summary>История исправлений</summary>
                    <?php foreach ($revisions[$mid] as $revision): ?>
                        <?php $before = json_decode($revision['before_state'],true,flags:JSON_THROW_ON_ERROR);
                        $after = json_decode($revision['after_state'],true,flags:JSON_THROW_ON_ERROR); ?>
                        <p><?= esc($local($revision['occurred_at'])) ?> · версия <?= (int) $after['version'] ?></p>
                        <p class="progress-note"><?= esc($before['body']) ?> → <?= esc($after['body']) ?></p>
                    <?php endforeach; ?>
                </details>
            <?php endif; ?>
            <?php if ((int) $message['author_id'] === $user && $message['author_role'] === $role): ?>
                <details><summary>Исправить своё сообщение</summary>
                    <form data-drawer-form="Редактировать сообщение" method="post" class="progress-form" action="<?= site_url("$url/message/$mid/edit") ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(16)) ?>">
                        <input type="hidden" name="version" value="<?= (int) $message['version'] ?>">
                        <label>Текст сообщения <textarea name="body" rows="3" maxlength="4000" required><?= esc($message['body']) ?></textarea></label>
                        <button class="button secondary" type="submit">Сохранить исправление</button>
                    </form>
                </details>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    <?php if (count($messages) > 50): ?><p><a href="<?= site_url($url) ?>?after=<?= (int) $messages[49]['id'] ?>">Следующие сообщения</a></p><?php endif; ?>
    <form data-drawer-form="Написать ответ" method="post" class="progress-form" action="<?= site_url("$url/reply") ?>">
        <?= csrf_field() ?><input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(16)) ?>">
        <label>Ответ <textarea name="body" rows="3" maxlength="4000" required></textarea></label>
        <button class="button primary" type="submit">Ответить</button>
    </form>
</section>
</div>
<?= $this->endSection() ?>


<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/progress.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Calendar\Schedule;
use App\Libraries\Learning\LearningAssignments;
$path = "$role/learning/plan/" . (int) $plan['id'];
$percent = static fn (array $n): string => $n['total'] === 0 ? 'Пока нет данных' : number_format($n['done'] * 100 / $n['total'],1,',','') . '%';
$topicPath = static fn (array $node): string => site_url($path . '/topic/' . $node['node_key']);
$current = $upcoming = [];
$render = static function (string $parent = '') use (&$render,$tree,$topicPath,$service,$today,$percent,$zone,&$current,&$upcoming): void {
    if (empty($tree[$parent])) { return; }
    echo '<ul>';
    foreach ($tree[$parent] as $node):
        if (! $node['effective']) { continue; }
        $status = $node['status'] ?? 'pending';
        if ((int) $node['depth'] > 1) {
            if ($status === 'in_progress') { $current[] = $node; }
            if ($status === 'pending') { $upcoming[] = $node; }
        }
        ?>
        <li>
            <a href="<?= $topicPath($node) ?>"><?= esc($node['title']) ?></a> · <?= esc(LearningAssignments::STATES[$status]) ?>
            <?php if ($node['priority'] === 'high'): ?> · Высокий приоритет<?php endif; ?>
            <?php if ($node['due_date'] !== null): ?>
                · срок <?= esc($node['due_date']) ?>
                <?php if ($node['due_date'] < $today && in_array($status,['pending','in_progress'],true)): ?> · Просрочено<?php endif; ?>
            <?php endif; ?>
            <?php if ($node['completed_at'] !== null): ?>
                · завершено <?= esc(Schedule::fromUtc($node['completed_at'],$zone)->format('d.m.Y')) ?>
            <?php endif; ?>
            <?php if ((int) $node['depth'] === 1): ?>
                · <?= esc($percent($service->analytics($tree,$today,$node['node_key'],$zone))) ?> тем завершено
            <?php endif; ?>
            <?php $render($node['node_key']); ?>
        </li>
    <?php endforeach;
    echo '</ul>';
};
?>
<section class="panel progress-screen">
    <p><a href="<?= site_url($teacher ? 'teacher/learning/plans' : 'student/learning') ?>">К учебным планам</a></p>
    <h2><?= esc($plan['title']) ?></h2>
    <p><?= $teacher ? esc($plan['full_name']) . ' · ' : '' ?>версия <?= (int) $plan['number'] ?>
        <?= $plan['group_name'] === null ? '' : ' · ' . esc($plan['group_name']) ?></p>
    <p class="progress-note"><?= esc($plan['description']) ?></p>
    <p>Начало <?= esc($plan['start_date'] ?? '—') ?> · цель <?= esc($plan['target_date'] ?? '—') ?>
        <?= $plan['target_date'] !== null && $plan['target_date'] < $today && $stats['done'] < $stats['total'] ? ' · Отставание от плана' : '' ?>
        · <?= esc($zone->getName()) ?></p>
    <?php if ($success = session()->getFlashdata('success')): ?><p role="status"><?= esc($success) ?></p><?php endif; ?>
    <?php if ($error = session()->getFlashdata('error')): ?><p role="alert"><?= esc($error) ?></p><?php endif; ?>
    <?php if ($teacher): ?>
        <details><summary>Изменить даты программы</summary>
            <form data-drawer-form="Изменить сроки" method="post" class="progress-form" action="<?= site_url("$path/dates") ?>">
                <?= csrf_field() ?><input name="assignment_revision" type="hidden" value="<?= (int) $plan['revision'] ?>">
                <label>Начало <input name="start_date" type="date" value="<?= esc($plan['start_date'] ?? '','attr') ?>"></label>
                <label>Целевая дата <input name="target_date" type="date" value="<?= esc($plan['target_date'] ?? '','attr') ?>"></label>
                <button class="button secondary" type="submit">Сохранить сроки</button>
            </form>
        </details>
        <?php if ($next !== null && $plan['archived_at'] === null && (int) $next['number'] > (int) $plan['number']): ?>
            <details><summary>Обновить назначенный план до версии <?= (int) $next['number'] ?></summary>
                <p>История и прохождение прежних тем сохранятся. Новые темы появятся со статусом «Не начато».</p>
                <form data-drawer-form="Обновить версию плана" method="post" action="<?= site_url("$path/upgrade") ?>">
                    <?= csrf_field() ?><input name="assignment_revision" type="hidden" value="<?= (int) $plan['revision'] ?>">
                    <input name="target_version" type="hidden" value="<?= (int) $next['id'] ?>">
                    <button class="button primary" type="submit">Подтвердить обновление</button>
                </form>
            </details>
        <?php endif; ?>
    <?php endif; ?>
</section>
<section class="panel progress-screen">
    <h2>Прохождение</h2>
    <p><strong><?= esc($percent($stats)) ?></strong> · завершено <?= (int) $stats['done'] ?> из <?= (int) $stats['total'] ?>
        · в процессе <?= (int) $stats['in_progress'] ?> · пропущено <?= (int) $stats['skipped'] ?>
        · просрочено <?= (int) $stats['overdue'] ?> · завершено позже срока <?= (int) $stats['late_done'] ?></p>
    <?php if ($stats['total'] === 0): ?><p>Активных тем пока нет.</p><?php endif; ?>
    <?php $render(); ?>
    <?php if ($current !== []): ?>
        <p>Текущие темы
            <?php foreach ($current as $node): ?> · <a href="<?= $topicPath($node) ?>"><?= esc($node['title']) ?></a><?php endforeach; ?>
        </p>
    <?php endif; ?>
    <?php if ($upcoming !== []): ?>
        <p>Следующая тема · <a href="<?= $topicPath($upcoming[0]) ?>"><?= esc($upcoming[0]['title']) ?></a></p>
    <?php endif; ?>
</section>
<section class="panel progress-screen">
    <h2>Динамика прохождения</h2>
    <?php if ($rangeError !== null): ?><p role="alert"><?= esc($rangeError) ?></p><?php endif; ?>
    <form class="progress-filters" method="get" action="<?= site_url($path) ?>">
        <label>С <input type="date" name="from" value="<?= esc($period['from'],'attr') ?>"></label>
        <label>По <input type="date" name="through" value="<?= esc($period['through'],'attr') ?>"></label>
        <button type="submit" class="button secondary">Показать период</button>
    </form>
    <?php if ($dynamic === []): ?><p>За выбранный период завершений тем нет.</p><?php endif; ?>
    <ul><?php foreach ($dynamic as $day=>$count): ?><li><?= esc($day) ?> · завершений <?= (int) $count ?></li><?php endforeach; ?></ul>
</section>
<?php if ($teacher): ?>
    <section class="panel progress-screen" id="history">
        <h2>История плана</h2>
        <?php if ($events === []): ?><p>Изменений пока нет.</p><?php endif; ?>
        <ul><?php foreach ($events as $event): ?>
            <?php $after = json_decode($event['after_state'],true);
            $actions = ['assigned'=>'Назначена программа','upgrade'=>'Обновлена версия','progress'=>'Изменено прохождение',
                'dates'=>'Перенесены сроки','linked'=>'Добавлена учебная связь'];
            ?>
            <li><?= esc($actions[$event['action']] ?? $event['action']) ?> · <?= esc(Schedule::fromUtc($event['occurred_at'],$zone)->format('d.m.Y H:i')) ?>
                <?php if (! empty($after['title'])): ?> · <?= esc($after['title']) ?><?php endif; ?>
                <?php if (isset(LearningAssignments::STATES[$after['status'] ?? ''])): ?>
                    · <?= esc(LearningAssignments::STATES[$after['status']]) ?>
                <?php endif; ?>
                <?php if (! empty($after['teacher_comment'])): ?> · <?= esc($after['teacher_comment']) ?><?php endif; ?>
                <?php if (! empty($after['skip_reason'])): ?> · <?= esc($after['skip_reason']) ?><?php endif; ?>
            </li>
        <?php endforeach; ?></ul>
        <?php if ($older > 0): ?><p><a href="<?= site_url($path) ?>?before=<?= $older ?>#history">Ранее</a></p><?php endif; ?>
    </section>
<?php endif; ?>
<?= $this->endSection() ?>

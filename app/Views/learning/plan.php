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
$rows = $current = $upcoming = [];
$collect = static function (string $parent = '', string $section = '') use (&$collect, &$rows, &$current, &$upcoming, $tree): void {
    foreach ($tree[$parent] ?? [] as $node) {
        if (! $node['effective']) {
            continue;
        }
        $status = $node['status'] ?? 'pending';
        if ((int) $node['depth'] > 1) {
            if ($status === 'in_progress') { $current[] = $node; }
            if ($status === 'pending') { $upcoming[] = $node; }
        }
        $rows[] = $node + ['section_title'=>$section];
        $collect($node['node_key'], (int) $node['depth'] === 1 ? $node['title'] : $section);
    }
};
$collect();
?>
<section class="plan-context">
    <div class="plan-context-header">
        <div class="page-head">
            <div><h2><?= esc($plan['title']) ?></h2>
                <p class="muted"><?= $teacher ? esc($plan['full_name']) . ' · ' : '' ?>Версия <?= (int) $plan['number'] ?>
                    <?= $plan['group_name'] === null ? '' : ' · ' . esc($plan['group_name']) ?></p>
            </div>
            <?php if (count($otherPlans) > 1): ?>
                <label>Учебный план <select data-plan-switch>
                    <?php foreach ($otherPlans as $choice): ?><option value="<?= esc(site_url("$role/learning/plan/" . (int) $choice['id']), 'attr') ?>"
                        <?= (int) $choice['id'] === (int) $plan['id'] ? 'selected' : '' ?>><?= esc($choice['title']) ?></option><?php endforeach; ?>
                </select></label>
            <?php endif; ?>
        </div>
        <nav class="tabs" aria-label="Учебные планы">
            <a href="<?= site_url($teacher ? 'teacher/learning/plans' : 'student/learning') ?>">К учебным планам</a>
            <?php if ($teacher): ?>
                <a href="<?= site_url('teacher/learning') ?>">Программы и шаблоны</a>
                <?php if ($plan['archived_at'] === null): ?><a data-drawer-link href="<?= site_url('teacher/learning/program/' . (int) $plan['program_id'] . '/assign') ?>">Назначить эту программу</a><?php endif; ?>
            <?php endif; ?>
        </nav>
    </div>
    <dl class="plan-summary" aria-label="Сводка плана">
        <div><dt>Период обучения</dt><dd><?= esc($plan['start_date'] ?? '—') ?> — <?= esc($plan['target_date'] ?? '—') ?></dd>
            <dt>Занятий в таблице</dt><dd><?= count($lessonRows) ?></dd></div>
        <div><dt>Темы завершены</dt><dd><?= (int) $stats['done'] ?> из <?= (int) $stats['total'] ?> · <?= esc($percent($stats)) ?></dd>
            <?php if ($stats['total']): ?><progress aria-label="Прогресс тем" value="<?= (int) $stats['done'] ?>" max="<?= (int) $stats['total'] ?>"></progress><?php endif; ?></div>
        <div><dt>Остальные темы</dt>
            <dd>В процессе <?= (int) $stats['in_progress'] ?> · С просрочкой <?= (int) $stats['overdue'] ?> · Пропущено <?= (int) $stats['skipped'] ?></dd></div>
    </dl>
    <p class="plan-zone muted"><?= esc($zone->getName()) ?><?= $plan['target_date'] !== null && $plan['target_date'] < $today && $stats['done'] < $stats['total'] ? ' · Отставание от плана' : '' ?></p>
    <?php if ($success = session()->getFlashdata('success')): ?><p role="status"><?= esc($success) ?></p><?php endif; ?>
    <?php if ($error = session()->getFlashdata('error')): ?><p role="alert"><?= esc($error) ?></p><?php endif; ?>
</section>
<?= view('learning/lesson_table', compact('teacher','role','plan','path','lessonRows','rows','zone')) ?>
<?php if ($plan['description'] !== '' || $teacher): ?>
    <details class="plan-topics">
        <summary>Параметры учебного плана</summary>
        <?php if ($plan['description'] !== ''): ?><p><?= esc($plan['description']) ?></p><?php endif; ?>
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
    </details>
<?php endif; ?>

<details class="plan-topics" data-plan-topics><summary>Темы программы и прохождение</summary>
    <div class="plan-tools">
        <h2>Прохождение</h2>
        <label>Поиск <input type="search" data-plan-search placeholder="Тема или раздел"></label>
        <label>Статус <select data-plan-status><option value="">Все</option>
            <?php foreach (LearningAssignments::STATES as $key=>$label): ?><option value="<?= esc($key,'attr') ?>"><?= esc($label) ?></option><?php endforeach; ?>
        </select></label>
        <label>Порядок <select data-plan-sort><option value="">По программе</option><option value="due">По сроку</option><option value="name">По названию</option></select></label>
    </div>
    <div class="plan-table-scroll">
        <table aria-label="Темы учебного плана">
            <thead><tr><th>Тема</th><th>Раздел</th><th>Срок</th><th>Статус</th><th>Завершено</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $node): ?>
                <?php $status = $node['status'] ?? 'pending'; ?>
                <tr data-topic-row data-topic-name="<?= esc($node['title'],'attr') ?>" data-topic-status="<?= esc($status,'attr') ?>" data-topic-due="<?= esc($node['due_date'] ?? '','attr') ?>">
                    <th scope="row"><a data-drawer-link href="<?= $topicPath($node) ?>"><?= esc($node['title']) ?></a>
                        <?php if ($node['priority'] === 'high'): ?><small>Высокий приоритет</small><?php endif; ?>
                    </th>
                    <td><?= esc($node['section_title'] ?: '—') ?></td>
                    <td><?= esc($node['due_date'] ?? '—') ?>
                        <?php if ($node['due_date'] !== null && $node['due_date'] < $today && in_array($status,['pending','in_progress'],true)): ?><small>· Просрочено</small><?php endif; ?>
                    </td>
                    <td><span class="status-pill plan-<?= esc($status,'attr') ?>"><?= esc(LearningAssignments::STATES[$status]) ?></span></td>
                    <td><?= $node['completed_at'] === null ? '—' : esc(Schedule::fromUtc($node['completed_at'],$zone)->format('d.m.Y')) ?></td>
                </tr>
            <?php endforeach; ?>
            <tr data-plan-empty <?= $rows !== [] ? 'hidden' : '' ?>><td colspan="5">Темы по выбранным условиям не найдены.</td></tr>
            </tbody>
        </table>
    </div>
    <?php if ($current !== []): ?>
        <p>Текущие темы
            <?php foreach ($current as $node): ?> · <a href="<?= $topicPath($node) ?>"><?= esc($node['title']) ?></a><?php endforeach; ?>
        </p>
    <?php endif; ?>
    <?php if ($upcoming !== []): ?>
        <p>Следующая тема · <a href="<?= $topicPath($upcoming[0]) ?>"><?= esc($upcoming[0]['title']) ?></a></p>
    <?php endif; ?>
</details>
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
                'dates'=>'Перенесены сроки','linked'=>'Добавлена учебная связь','lesson_add'=>'Добавлено занятие','lesson_edit'=>'Изменена строка занятия','lesson_remove'=>'Занятия исключены из плана'];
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

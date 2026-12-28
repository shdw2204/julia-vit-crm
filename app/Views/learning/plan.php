<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/progress.css') ?>">
<?php if ($teacher): ?>
<link rel="stylesheet" href="<?= base_url('assets/css/teacher-plan.css') ?>">
<script defer src="<?= base_url('assets/js/plan-columns.js') ?>"></script>
<style>
[data-resize-plan] .column-grip {position:absolute;inset:0 0 0 auto;width:9px;cursor:col-resize;touch-action:none;user-select:none;z-index:3;display:grid;place-items:center}
[data-resize-plan] .column-grip::after {content:"";width:2px;height:55%;background:currentColor;opacity:.32;border-radius:4px}
[data-resize-plan] .column-grip:is(:focus-visible,:hover)::after {opacity:1}
</style>
<?php endif; ?>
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
<?php if ($teacher):
    $confirmed = count(array_filter($lessonRows, static fn (array $row): bool => $row['status'] === 'confirmed'));
    $total = count($lessonRows);
    $classShare = $total ? (int) round($confirmed * 100 / $total) : 0;
    $groups = count(array_filter($lessonRows, static fn (array $row): bool => $row['group_id'] !== null));
    $formatDate = static fn (?string $value, string $pattern = 'd.m.Y'): string => $value ? (new DateTimeImmutable($value))->format($pattern) : '—';
    $slots = [];
    foreach ($lessonRows as $lesson) {
        if (!$lesson['starts_at']) continue;
        $local = Schedule::fromUtc($lesson['starts_at'], $zone);
        $slots[$local->format('H:i')][(int) $local->format('N')] = true;
    }
    $schedule = [];
    $days = [1=>'Пн','Вт','Ср','Чт','Пт','Сб','Вс'];
    foreach ($slots as $time=>$weekdays) {
        $schedule[] = implode(', ', array_map(static fn ($day) => $day . ' ' . $time, array_intersect_key($days, $weekdays)));
    }
    $prepOptions = [];
    $prepNames = array_column($planSelectors['preparation'],'name','id');
    foreach ($otherPlans as $choice) {
        $prepOptions[(int) $choice['preparation_id']] ??= $choice;
    }
?>
<section class="reference-plan-context">
    <div class="reference-plan-selectors">
        <div class="reference-plan-select plan-object-select">
            <div class="plan-picker-field"><span>Ученик или группа</span><select data-plan-switch aria-label="Ученик или группа">
                <optgroup label="Ученики">
                    <?php foreach ($planSelectors['student'] as $choice): ?><option value="<?= site_url('teacher/learning/plans').'?student='.(int)$choice['id'] ?>" <?= $plan['group_id']===null && (int)$choice['id']===(int)$plan['student_id']?'selected':'' ?> data-detail="<?= !empty($choice['school_grade'])?(int)$choice['school_grade'].' класс':'' ?>"><?= esc($choice['name']) ?></option><?php endforeach; ?>
                </optgroup>
                <optgroup label="Группы">
                    <?php foreach ($planSelectors['group'] as $choice): ?><option value="<?= site_url('teacher/learning/plans').'?group='.(int)$choice['id'] ?>" <?= $plan['group_id']!==null && (int)$choice['id']===(int)$plan['group_id']?'selected':'' ?>><?= esc($choice['name']) ?></option><?php endforeach; ?>
                </optgroup>
            </select></div>
        </div>
        <div class="reference-plan-select plan-object-select">
            <div class="plan-picker-field"><span>Подготовка</span><select data-plan-switch aria-label="Подготовка">
                <?php foreach ($prepOptions as $prepId=>$choice): ?><option value="<?= site_url('teacher/learning/plans').'?preparation='.$prepId ?>" <?= (int)$plan['preparation_id']===$prepId?'selected':'' ?>><?= esc($prepNames[$prepId]??($choice['group_name']??$choice['title'])) ?></option><?php endforeach; ?>
            </select></div>
            <div class="inline-actions"><a data-drawer-link class="button secondary plan-context-action" href="<?= site_url('teacher/preparations/create').'?student_id='.(int)$plan['student_id'] ?>">Создать подготовку</a>
            <a class="button secondary plan-context-action" href="<?= site_url('teacher/preparations/'.(int)$plan['preparation_id']) ?>">Управление подготовкой</a></div>
        </div>
        <div class="reference-plan-select plan-object-select">
            <div class="plan-picker-field"><span>Учебный план</span><select data-plan-switch aria-label="Учебный план">
                <?php foreach ($otherPlans as $choice): if ((int)$choice['preparation_id']!==(int)$plan['preparation_id']) continue; ?><option value="<?= site_url("$role/learning/plan/".(int)$choice['id']) ?>" <?= (int)$choice['id']===(int)$plan['id']?'selected':'' ?> data-detail="<?= esc(($choice['start_date']??'—').' — '.($choice['target_date']??'—'),'attr') ?>"><?= esc($choice['title'].($choice['archived_at']?' · Архив':'')) ?></option><?php endforeach; ?>
            </select></div>
            <details class="action-menu"><summary class="button secondary plan-context-action">Действия</summary><div class="action-menu-items">
                <a class="button secondary" data-drawer-link href="<?= site_url('teacher/learning/plans/new') ?>?target=<?= esc($plan['group_id']?'group:'.(int)$plan['group_id']:'preparation:'.(int)$plan['preparation_id'],'attr') ?>">Создать план</a>
                <a class="button secondary" data-drawer-link href="<?= site_url('teacher/learning/plans/new') ?>?copy=<?= (int)$plan['id'] ?>">Дублировать структуру</a>
                <?php if ($plan['archived_at']===null): ?>
                    <a class="button secondary" data-drawer-link href="<?= site_url($path.'/structure') ?>">Редактировать структуру</a>
                    <a class="button secondary" data-drawer-link href="<?= site_url($path.'/generate') ?>?mode=recalculate">Пересчитать занятия</a>
                <?php endif; ?>
                <form data-confirm-plan-activity method="post" action="<?= site_url($path.'/activity') ?>"><?= csrf_field() ?><input type="hidden" name="active" value="<?= $plan['archived_at']===null?'0':'1' ?>"><button type="submit" class="button secondary"><?= $plan['archived_at']===null?'В архив':'Восстановить' ?><?= $plan['group_id']?' (вся группа)':'' ?></button></form>
                <a class="button secondary" href="<?= site_url('teacher/preparations/'.(int)$plan['preparation_id']) ?>">Открыть подготовку</a>
                <a class="button secondary" href="<?= site_url('teacher/learning/plans') ?>">Все учебные планы</a>
            </div></details>
        </div>
        <?php if ($plan['archived_at'] === null): ?>
            <a class="button secondary reference-plan-assign" data-drawer-link href="<?= site_url($path . '/generate') ?>"><?= view('layouts/icon', ['symbol'=>'calendar']) ?> Сгенерировать</a>
        <?php endif; ?>
    </div>
    <div class="reference-plan-overview" aria-label="Сводка плана">
        <article class="reference-plan-period">
            <dl>
                <div><dt>Период обучения</dt><dd><?= esc($formatDate($plan['start_date'], 'd.m.y')) ?> — <?= esc($formatDate($plan['target_date'], 'd.m.y')) ?></dd></div>
                <div><dt><a data-drawer-link href="<?= site_url('teacher/preparations/'.$plan['preparation_id'].'/terms') ?>">Дни и время</a></dt><dd title="<?= esc(implode(' · ', $schedule) . ' ' . $zone->getName(),'attr') ?>"><?= esc($schedule[0] ?? '—') ?><?= count($schedule)>1 ? ' +' . (count($schedule)-1) : '' ?></dd></div>
                <div><dt>Занятий в плане</dt><dd><?= $total ?></dd></div>
                <div><dt>Темы завершены</dt><dd><?= (int) $stats['done'] ?> из <?= (int) $stats['total'] ?> · <?= esc($percent($stats)) ?></dd></div>
            </dl>
        </article>
        <article>
            <h2>Прогресс выполнения <span><?= $classShare ?>%</span></h2>
            <progress aria-label="Проведено занятий" value="<?= $confirmed ?>" max="<?= max(1,$total) ?>"></progress>
            <p>Проведено <?= $confirmed ?> из <?= $total ?> · Осталось <?= $total - $confirmed ?></p>
        </article>
        <article>
            <h2>Структура плана</h2>
            <progress aria-label="Доля индивидуальных занятий" value="<?= $total - $groups ?>" max="<?= max(1,$total) ?>"></progress>
            <p>Индивидуальные — <?= $total - $groups ?> · Групповые — <?= $groups ?></p>
        </article>
    </div>
    <?php if ($success = session()->getFlashdata('success')): ?><p role="status"><?= esc($success) ?></p><?php endif; ?>
    <?php if ($error = session()->getFlashdata('error')): ?><p role="alert"><?= esc($error) ?></p><?php endif; ?>
</section>
<?php else: ?>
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
<?php endif; ?>
<?= view('learning/lesson_table', compact('teacher','role','plan','path','lessonRows','rows','zone')) ?>
<?php if ($plan['description'] !== '' || $teacher): ?>
    <details class="plan-topics">
        <summary>Параметры учебного плана</summary>
        <?php if ($teacher): ?><p>Часовой пояс <?= esc($zone->getName()) ?></p><?php endif; ?>
        <?php if ($plan['description'] !== ''): ?><p><?= esc($plan['description']) ?></p><?php endif; ?>
        <?php if ($teacher): ?>
            <details><summary>Изменить даты плана</summary>
                <form data-drawer-form="Изменить сроки" method="post" class="progress-form" action="<?= site_url("$path/dates") ?>">
                    <?= csrf_field() ?><input name="assignment_revision" type="hidden" value="<?= (int) $plan['revision'] ?>">
                    <label>Начало <input name="start_date" type="date" value="<?= esc($plan['start_date'] ?? '','attr') ?>"></label>
                    <label>Целевая дата <input name="target_date" type="date" value="<?= esc($plan['target_date'] ?? '','attr') ?>"></label>
                    <button class="button secondary" type="submit">Сохранить сроки</button>
                </form>
            </details>
        <?php endif; ?>
    </details>
<?php endif; ?>

<details class="plan-topics" data-plan-topics><summary>Темы плана и прохождение</summary>
<?php if ($teacher && !$plan['archived_at']): ?>
    <p><a class="button secondary" data-drawer-link href="<?= site_url("$path/structure") ?>">+ Раздел, тема или подтема</a></p>
<?php endif; ?>
    <div class="plan-tools">
        <h2>Прохождение</h2>
        <label>Поиск <input type="search" data-plan-search placeholder="Тема или раздел"></label>
        <label>Статус <select data-plan-status><option value="">Все</option>
            <?php foreach (LearningAssignments::STATES as $key=>$label): ?><option value="<?= esc($key,'attr') ?>"><?= esc($label) ?></option><?php endforeach; ?>
        </select></label>
        <label>Порядок <select data-plan-sort><option value="">По плану</option><option value="due">По сроку</option><option value="name">По названию</option></select></label>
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
                    <td><?= $node['completed_at'] === null ? '—' : esc(Schedule::fromUtc($node['completed_at'],$zone)->format(\App\Libraries\System\TeacherDisplay::pattern('date'))) ?></td>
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
            $actions = ['assigned'=>'Назначен учебный план','upgrade'=>'Обновлена версия','progress'=>'Изменено прохождение',
                'dates'=>'Перенесены сроки','linked'=>'Добавлена учебная связь','lesson_move'=>'Изменён порядок занятий','lesson_add'=>'Добавлено занятие','lesson_edit'=>'Изменена строка занятия','lesson_remove'=>'Занятия исключены из плана','lesson_generate'=>'План сгенерирован','lesson_recalculate'=>'План пересчитан'];
            ?>
            <li><?= esc($actions[$event['action']] ?? $event['action']) ?> · <?= esc(Schedule::fromUtc($event['occurred_at'],$zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?>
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



<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/progress.css') ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/analytics.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Analytics\Presentation;
use App\Libraries\Analytics\Scope;
use App\Libraries\Calendar\Schedule;
use App\Libraries\Feedback\FeedbackRead;
$params = $scope->params();
$href = static fn (string $path,array $query = []): string => esc(site_url($path) . ($query === [] ? '' : '?' . http_build_query($query)),'attr');
$current = static fn (string $path,array $extra = []): string => $href($path,$extra + $params);
?>
<section class="panel progress-screen">
    <div class="module-head">
    <h2><?= esc($heading) ?></h2>
    <nav class="analytics-links" aria-label="Отчёты">
        <a href="<?= $current('teacher/analytics') ?>">Общая панель</a>
        <a href="<?= $current('teacher/analytics/finance') ?>">Финансы</a>
        <a href="<?= $current('teacher/analytics/progress') ?>">Успеваемость</a>
        <a href="<?= $current($exportPath) ?>">Скачать CSV</a>
    </nav>
    </div>
    <p class="report-period">Период <?= esc($params['from']) ?> — <?= esc($params['through']) ?> · <?= esc($scope->zone->getName()) ?></p>
    <details class="filter-drawer"><summary>Изменить фильтры</summary>
    <form method="get" action="<?= site_url($path) ?>" class="progress-filters">
        <label>Период <select name="period">
            <?php foreach (['today'=>'Сегодня','week'=>'Неделя','month'=>'Месяц','quarter'=>'Квартал','year'=>'Год','custom'=>'Произвольный период'] as $key=>$label): ?>
                <option value="<?= esc($key,'attr') ?>" <?= $scope->period === $key ? 'selected' : '' ?>><?= esc($label) ?></option>
            <?php endforeach; ?>
        </select></label>
        <label>С <input type="date" name="from" value="<?= esc($params['from'],'attr') ?>"></label>
        <label>По <input type="date" name="through" value="<?= esc($params['through'],'attr') ?>"></label>
        <?php foreach (Scope::FILTERS as $field=>$label): ?>
            <?php if (isset($forced[$field])) { continue; } ?>
            <label><?= esc($label) ?> <select name="<?= esc($field,'attr') ?>"><option value="">Все</option>
                <?php foreach ($options[$field] as $id=>$option): ?>
                    <option value="<?= (int) $id ?>" <?= $scope->filters[$field] === (int) $id ? 'selected' : '' ?>><?= esc($option) ?></option>
                <?php endforeach; ?>
            </select></label>
        <?php endforeach; ?>
        <button type="submit" class="button primary">Применить</button>
    </form>
    </details>
    <details class="details-panel report-method">
        <summary>Как рассчитан отчёт</summary>
        <p class="muted">CSV включает сводки по всей выборке. Подробные списки ограничены 50 записями для оценок и оплат и 100 строками для остальных таблиц.</p>
        <p class="muted">Предыдущий период <?= esc($scope->previous->format('Y-m-d')) ?> — <?= esc($scope->start->modify('-1 day')->format('Y-m-d')) ?>.
            Сроки и остатки помечены как текущие показатели, где сравнение неприменимо.</p>
    </details>
    <nav class="analytics-links" aria-label="Подробные отчёты">
        <?php foreach (['student'=>'Ученику','preparation'=>'Подготовке','group'=>'Группе'] as $key=>$label): ?>
            <?php if ($scope->filters[$key]): ?>
                <a href="<?= $current("teacher/analytics/$key/" . $scope->filters[$key]) ?>">Отчёт по <?= esc(mb_strtolower($label)) ?></a>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if ($scope->filters['student']): ?><a href="<?= site_url('teacher/students/' . $scope->filters['student']) ?>">Карточка ученика</a><?php endif; ?>
        <?php if ($scope->filters['preparation']): ?><a href="<?= site_url('teacher/preparations/' . $scope->filters['preparation']) ?>">Карточка подготовки</a><?php endif; ?>
    </nav>
</section>
<?php
$destinations = ['Ученики'=>'teacher/students','Занятия'=>'teacher/calendar','Финансы'=>'teacher/analytics/finance',
    'Успеваемость'=>'teacher/analytics/progress','Домашние задания'=>'teacher/homework','Учебные планы'=>'teacher/learning/plans'];
?>
<div class="analytics-grid">
<?php foreach ($metrics as $name=>$rows): ?>
    <section class="panel progress-screen">
        <h2><a href="<?= str_contains($destinations[$name],'/analytics/') ? $current($destinations[$name])
            : $href($destinations[$name],array_intersect_key($params,array_flip(['student','preparation','group','from','through']))) ?>"><?= esc($name) ?></a></h2>
        <dl class="analytics-figures">
            <?php foreach ($rows as [$label,$value,$previous,$help]): ?>
                <div>
                    <dt><?= esc($label) ?></dt>
                    <dd><strong><?= esc((string) $value) ?></strong>
                        <?php if ($previous !== null): ?><small>Ранее <?= esc((string) $previous) ?></small><?php endif; ?>
                        <small class="muted"><?= esc($help) ?></small>
                    </dd>
                </div>
            <?php endforeach; ?>
        </dl>
    </section>
<?php endforeach; ?>
</div>
<section class="panel progress-screen">
    <h2>Динамика</h2>
    <?php foreach ($charts as [$label,$unit,$series,$legends,$formatter]): ?>
        <details class="analytics-chart" <?= $label === 'Поступления по месяцам' || count($charts) === 1 ? 'open' : '' ?>>
            <summary><?= esc($label) ?></summary>
            <?php
            $values = [];
            foreach ($legends as $key=>$legend) {
                $values = [...$values,...array_filter(array_column($series,$key),static fn ($x): bool => $x !== null)];
            }
            $magnitude = $unit === 'Рубли' ? static fn ($value): string => ltrim((string) $value,'-')
                : static fn ($value): float => abs((float) $value);
            $ceiling = $unit === '%' ? 100 : max([1,...array_map($magnitude,$values)]);
            ?>
            <?php if ($values === [] || !array_filter($values,static fn ($v): bool => $v != 0) && $unit !== '%'): ?>
                <p>За период нет значений для графика.</p>
            <?php else: ?>
                <figure>
                    <figcaption>Интервал · <?= esc($unit) ?> · <?= esc(implode(' / ',$legends)) ?></figcaption>
                    <ol class="progress-chart">
                        <?php foreach ($series as $row): ?>
                            <li>
                                <strong><?= esc($row['label']) ?></strong>
                                <?php foreach ($legends as $key=>$legend): ?>
                                    <div><?= esc($legend) ?>
                                        <?php if ($row[$key] !== null): ?>
                                            <meter min="0" max="<?= esc((string) $ceiling,'attr') ?>" value="<?= esc((string) $magnitude($row[$key]),'attr') ?>"
                                                aria-label="<?= esc($legend . ' ' . $row['label'],'attr') ?>"></meter>
                                            <?= esc($formatter($row[$key])) ?>
                                        <?php else: ?> · Нет данных<?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                </figure>
            <?php endif; ?>
        </details>
    <?php endforeach; ?>
</section>
<?php if (isset($reports['people'])): ?>
    <section class="panel progress-screen">
        <h2>Ученики и подготовки</h2>
        <?php if ($reports['people']['roster'] === []): ?><p>В выбранной выборке подготовок нет.</p><?php endif; ?>
        <ul><?php foreach ($reports['people']['roster'] as $row): ?>
            <?php
                $attendance = $reports['calendar']['individual'][$row['id']] ?? ['held'=>0,'present'=>0,'absent'=>0];
                $grades = $reports['progress']['learners'][$row['student_id']] ?? [];
                $homework = $reports['homework']['learners'][$row['student_id']] ?? [];
            ?>
            <li><a href="<?= $current('teacher/analytics/student/' . (int) $row['student_id'],['student'=>(int) $row['student_id']]) ?>"><?= esc($row['full_name']) ?></a>
                · <a href="<?= $current('teacher/analytics/preparation/' . (int) $row['id'],['preparation'=>(int) $row['id']]) ?>"><?= esc($row['subject'] . ' · ' . $row['direction']) ?> №<?= (int) $row['id'] ?></a>
                · проведено <?= (int) $attendance['held'] ?> · посещаемость <?= esc(Presentation::percent(Presentation::ratio($attendance['present'],(int) $attendance['present']+(int) $attendance['absent']))) ?>
                · среднее ученика <?= esc(Presentation::percent($grades['assessment'] ?? null)) ?>
                · сдано работ учеником <?= (int) ($homework['submitted'] ?? 0) ?> · принято <?= (int) ($homework['accepted'] ?? 0) ?></li>
        <?php endforeach; ?></ul>
        <?php if ($options['group'] !== []): ?>
            <h3>Группы</h3>
            <ul><?php foreach ($options['group'] as $id=>$name): ?>
                <li><a href="<?= $current('teacher/analytics/group/' . (int) $id,['group'=>(int) $id]) ?>"><?= esc($name) ?></a></li>
            <?php endforeach; ?></ul>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php if (isset($reports['finance'])): ?>
    <?= view('analytics/finance_detail',['finance'=>$reports['finance'],'current'=>$current,'href'=>$href,'section'=>$section]) ?>
<?php endif; ?>
<?php if (isset($reports['progress']) && $reports['progress']['items'] !== []): ?>
    <section class="panel progress-screen">
        <h2>Последние оценки в периоде</h2>
        <ul><?php foreach ($reports['progress']['items'] as $row): ?>
            <?php $target = $row['source'] === 'assessment' ? 'teacher/progress/result/' . (int) $row['source_id']
                : 'teacher/homework/' . (int) $row['assignment_id'] . '/work/' . (int) $row['recipient_id'] . '#attempt-' . (int) $row['source_id']; ?>
            <li><a href="<?= $href($target) ?>"><?= esc($row['title']) ?></a> · <?= esc($row['full_name']) ?> ·
                <?= esc(Presentation::percent($row['percentage'])) ?> · <?= esc(Schedule::fromUtc($row['happened_at'],$scope->zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?></li>
        <?php endforeach; ?></ul>
    </section>
<?php endif; ?>
<?php if (isset($reports['learning'])): ?>
    <section class="panel progress-screen">
        <h2>Индивидуальные учебные планы</h2>
        <?php if ($reports['learning']['plans'] === []): ?><p>Назначений нет.</p><?php endif; ?>
        <ul><?php foreach ($reports['learning']['plans'] as $row): ?>
            <li><a href="<?= $href('teacher/learning/plan/' . (int) $row['id']) ?>"><?= esc($row['title']) ?></a> · <?= esc($row['full_name']) ?>
                · <?= esc(Presentation::percent(Presentation::ratio($row['done'],$row['total']))) ?> · просрочено <?= (int) $row['overdue'] ?>
                <?php if ($row['target_date'] !== null): ?> · цель <?= esc($row['target_date']) ?><?php endif; ?></li>
        <?php endforeach; ?></ul>
    </section>
<?php endif; ?>
<?php if (isset($reports['feedback'])): ?>
    <section class="panel progress-screen">
        <h2>История обратной связи</h2>
        <?php if ($reports['feedback'] === []): ?><p>За период обсуждений нет.</p><?php endif; ?>
        <ul><?php foreach ($reports['feedback'] as $row): ?>
            <li><a href="<?= $href('teacher/feedback/' . (int) $row['id']) ?>"><?= esc(FeedbackRead::CATEGORIES[$row['category']]) ?></a>
                · <?= esc(Schedule::fromUtc($row['updated_at'],$scope->zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?>
                · <?= $row['processed_at'] === null ? 'Открыто' : 'Обработано' ?></li>
        <?php endforeach; ?></ul>
    </section>
<?php endif; ?>
<?= $this->endSection() ?>


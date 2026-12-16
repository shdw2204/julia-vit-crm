<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/progress.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Calendar\Schedule;
use App\Libraries\Progress\ProgressScore;
$base = $teacher ? ($student === null ? 'teacher/progress' : 'teacher/progress/student/' . $student) : 'student/progress';
$students = array_column($options['preparations'], 'full_name', 'student_id');
$percent = static fn ($value): string => number_format((float) $value, 1, ',', '') . '%';
?>
<section class="panel progress-screen">
    <div class="module-head">
    <h2><?= $teacher ? ($name === null ? 'Журнал успеваемости' : 'Успеваемость · ' . esc($name)) : 'Моя успеваемость' ?></h2>
    <?php if ($teacher): ?>
        <p><a data-drawer-link class="button primary" href="<?= esc(site_url('teacher/progress/create')
            . ($filters['preparation'] ? '?preparation=' . $filters['preparation'] : ''), 'attr') ?>">Добавить результат</a>
        <?php if ($student !== null): ?><a href="<?= site_url('teacher/progress') ?>">Общий журнал</a><?php endif; ?></p>
    <?php endif; ?>
    </div>
    <?php if ($error !== null): ?><p role="alert"><?= esc($error) ?></p><?php endif; ?>
    <details open class="filter-drawer"><summary>Фильтры</summary>
    <form class="progress-filters" method="get" action="<?= site_url($base) ?>">
        <?php if ($teacher && $student === null): ?>
            <label>Ученик <select name="student"><option value="">Все</option>
                <?php foreach ($students as $id => $label): ?>
                    <option value="<?= (int) $id ?>" <?= $filters['student'] === (int) $id ? 'selected' : '' ?>><?= esc($label) ?></option>
                <?php endforeach; ?>
            </select></label>
        <?php endif; ?>
        <label>Подготовка <select name="preparation"><option value="">Все</option>
            <?php foreach ($options['preparations'] as $row): ?>
                <option value="<?= (int) $row['id'] ?>" <?= $filters['preparation'] === (int) $row['id'] ? 'selected' : '' ?>>
                    <?= esc(implode(' · ',[$row['full_name'],$row['subject'],$row['direction'],$row['exam_year'],$row['format']==='group'?'Группа':'Индивидуально'])) ?>
                </option>
            <?php endforeach; ?>
        </select></label>
        <label>Группа <select name="group"><option value="">Все</option>
            <?php foreach ($options['groups'] as $row): ?>
                <option value="<?= (int) $row['id'] ?>" <?= $filters['group'] === (int) $row['id'] ? 'selected' : '' ?>><?= esc($row['name']) ?></option>
            <?php endforeach; ?>
        </select></label>
        <label>Занятие № <input type="number" min="1" name="lesson" value="<?= $filters['lesson'] ?: '' ?>"></label>
        <label>С <input type="date" name="from" value="<?= esc($filters['from'], 'attr') ?>"></label>
        <label>По <input type="date" name="through" value="<?= esc($filters['through'], 'attr') ?>"></label>
        <label>Поиск <input type="search" name="search" maxlength="100" value="<?= esc($filters['search'], 'attr') ?>"></label>
        <label>Сортировка <select name="sort">
            <?php foreach (['newest'=>'Сначала новые','oldest'=>'Сначала ранние','student'=>'По имени ученика'] as $key => $label): ?>
                <option value="<?= esc($key, 'attr') ?>" <?= $filters['sort'] === $key ? 'selected' : '' ?>><?= esc($label) ?></option>
            <?php endforeach; ?>
        </select></label>
        <button type="submit" class="button secondary">Применить</button>
    </form>
    </details>
    <p class="muted">Часовой пояс: <?= esc($zone->getName()) ?></p>
</section>
<?php if ($goalPrep): ?>
    <section class="panel"><h3>Результаты по шкалам</h3><?= view('progress/card_chart',['chart'=>$goalChart]) ?></section>
    <?= view('progress/goals',['teacher'=>$teacher,'goalPrep'=>$goalPrep,'goalHistory'=>$goalHistory,'goalZone'=>$zone]) ?>
<?php elseif (!$teacher && $options['preparations']): ?>
    <p class="muted">Выберите подготовку в фильтре, чтобы предложить или посмотреть целевые баллы.</p>
<?php endif; ?>
<section class="panel progress-screen">
    <h2>Динамика за период</h2>
    <div class="profile-grid">
        <?php foreach (['assessment' => 'Проверочные работы', 'homework' => 'Принятые домашние работы'] as $kind => $heading): ?>
            <?php
            $current = $trends['current'][$kind . '_average'];
            $previous = $trends['previous'][$kind . '_average'];
            $delta = $current !== null && $previous !== null ? round((float) $current - (float) $previous, 1) : null;
            ?>
            <article>
                <h3><?= esc($heading) ?></h3>
                <?php if ($kind === 'assessment'): ?>
                    <p>Проверочных работ: <strong><?= (int) $trends['current']['assessed'] ?></strong></p>
                <?php else: ?>
                    <p>Сдано: <strong><?= (int) $trends['current']['handed_in'] ?></strong> · принято: <strong><?= (int) $trends['current']['accepted'] ?></strong>
                        · принято с числовой шкалой: <strong><?= (int) $trends['current']['scored_homework'] ?></strong></p>
                    <p>В предыдущем периоде сдано <?= (int) $trends['previous']['handed_in'] ?>, принято <?= (int) $trends['previous']['accepted'] ?>.</p>
                <?php endif; ?>
                <?php if ($current === null): ?>
                    <p>Пока недостаточно числовых результатов для среднего.</p>
                <?php else: ?>
                    <p>Средний результат: <strong><?= esc($percent($current)) ?></strong></p>
                <?php endif; ?>
                <?php if ($delta === null): ?>
                    <p class="muted">Недостаточно данных для сравнения с предыдущим периодом (<?= esc($previousLabel) ?>).</p>
                <?php else: ?>
                    <p>Предыдущий период (<?= esc($previousLabel) ?>): <?= esc($percent($previous)) ?>.
                        <?= $delta === 0.0 ? 'Без изменения' : ($delta > 0 ? 'Выше' : 'Ниже') . ' на ' . number_format(abs($delta), 1, ',', '') . ' п. п.' ?></p>
                <?php endif; ?>
                <?php if (count($charts[$kind]) < 2): ?>
                    <p class="muted">Для графика нужны хотя бы два числовых результата.</p>
                <?php else: ?>
                    <figure>
                        <figcaption>Последние результаты в порядке получения, %</figcaption>
                        <ol class="progress-chart">
                            <?php foreach ($charts[$kind] as $point): ?>
                                <li><span><?= esc(Schedule::fromUtc($point['happened_at'], $zone)->format('d.m H:i')) ?> · <?= esc($point['title']) ?></span>
                                    <meter min="0" max="100" value="<?= esc((string) $point['percentage'], 'attr') ?>"
                                           aria-label="<?= esc($point['title'], 'attr') ?>"></meter>
                                    <span><?= esc($percent($point['percentage'])) ?></span></li>
                            <?php endforeach; ?>
                        </ol>
                    </figure>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
</section>
<section class="panel progress-screen">
    <h2>История результатов</h2>
    <?php if ($rows === []): ?><p>За выбранный период результатов нет.</p><?php endif; ?>
    <?php foreach ($rows as $row): ?>
        <?php $link = $row['source'] === 'assessment'
            ? ($teacher ? 'teacher' : 'student') . '/progress/result/' . (int) $row['source_id']
            : ($teacher ? 'teacher/homework/' . (int) $row['assignment_id'] . '/work/' : 'student/homework/') . (int) $row['recipient_id'] . '#attempt-' . (int) $row['source_id']; ?>
        <article class="card">
            <h3><a href="<?= site_url($link) ?>"><?= esc($row['title']) ?></a></h3>
            <p>
                <?= esc(Schedule::fromUtc($row['happened_at'], $zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?>
                · <?= $row['source'] === 'assessment' ? 'Проверочная работа' : 'Домашняя работа' ?>
                <?php if ($teacher && $student === null): ?>
                    · <a href="<?= site_url('teacher/progress/student/' . (int) $row['student_id']) ?>"><?= esc($row['full_name']) ?></a>
                <?php endif; ?>
                <?php if ($row['subject'] !== null): ?>· <?= esc($row['subject']) ?><?php endif; ?>
                <?php if ($row['group_name'] !== null): ?>· <?= esc($row['group_name']) ?><?php endif; ?>
            </p>
            <?php if ($row['percentage'] !== null): ?>
                <p>Оценка: <strong><?= esc(ProgressScore::label((string) $row['raw_grade'])) ?> из <?= esc(ProgressScore::label($row['max_score'])) ?></strong>
                    · <?= esc($percent($row['percentage'])) ?> · <?= esc(ProgressScore::SCALES[$row['scale']]) ?></p>
            <?php elseif ($row['raw_grade'] !== null): ?>
                <p>Оценка: <?= esc($row['raw_grade']) ?> · без числовой шкалы</p>
            <?php endif; ?>
            <?php foreach (['comment'=>'Комментарий','strengths'=>'Сильные стороны','focus'=>'Нужно доработать'] as $field => $label): ?>
                <?php if ($row[$field] !== ''): ?><p class="progress-note"><strong><?= esc($label) ?></strong> · <?= esc($row[$field]) ?></p><?php endif; ?>
            <?php endforeach; ?>
        </article>
    <?php endforeach; ?>
    <?php foreach ([$filters['page'] - 1 => 'Предыдущая страница', $filters['page'] + 1 => 'Следующая страница'] as $page => $label): ?>
        <?php if ($page > 0 && ($page < $filters['page'] || $hasNext)): ?>
            <a href="<?= esc(site_url($base) . '?' . http_build_query(array_replace($filters, ['page' => $page])), 'attr') ?>"><?= esc($label) ?></a>
        <?php endif; ?>
    <?php endforeach; ?>
</section>
<?= $this->endSection() ?>


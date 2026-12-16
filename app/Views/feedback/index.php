<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/progress.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Calendar\Schedule;
use App\Libraries\Feedback\FeedbackRead;
$base = "$role/feedback";
$url = static fn (string $path, array $query = []): string => esc(site_url($path) . ($query === [] ? '' : '?' . http_build_query($query)), 'attr');
?>
<?php if ($teacher && isset($reportRows)): ?>
    <?= view('feedback/report_list',compact('reportRows','reportSort','reportPage','report','filters','students','preparations','zone')) ?>
    <details class="feedback-history" <?= $filters['lesson'] || $filters['category'] || $filters['search'] || $filters['origin'] || $filters['status'] ? 'open' : '' ?>><summary>Отзывы, рекомендации и обсуждения</summary>
<?php endif; ?>
<section class="feedback-tools">
    <?php if ($error !== null): ?><p role="alert"><?= esc($error) ?></p><?php endif; ?>
    <form method="get" action="<?= site_url($base) ?>" class="thread-tools">
        <?php if ($teacher): ?>
            <label><select aria-label="Ученик" data-submit-select name="student"><option value="">Ученик</option>
                <?php foreach ($students as $id=>$name): ?>
                    <option value="<?= (int) $id ?>" <?= $filters['student'] === (int) $id ? 'selected' : '' ?>><?= esc($name) ?></option>
                <?php endforeach; ?>
            </select></label>
        <?php endif; ?>
        <label><select aria-label="Подготовка" data-submit-select name="preparation"><option value="">Подготовка</option>
            <?php foreach ($preparations as $p): ?>
                <option value="<?= (int) $p['id'] ?>" <?= $filters['preparation'] === (int) $p['id'] ? 'selected' : '' ?>>
                    <?= esc($p['subject'] . ($teacher ? ' · ' . $p['full_name'] : '')) ?> · №<?= (int) $p['id'] ?>
                </option>
            <?php endforeach; ?>
        </select></label>
        <details class="thread-extra"><summary>Фильтры</summary>
            <div class="progress-filters">
        <label>Группа <select name="group"><option value="">Все</option>
            <?php foreach ($groups as $g): ?>
                <option value="<?= (int) $g['id'] ?>" <?= $filters['group'] === (int) $g['id'] ? 'selected' : '' ?>><?= esc($g['name']) ?></option>
            <?php endforeach; ?>
        </select></label>
        <?php foreach ([
            'category'=>['Категория',FeedbackRead::CATEGORIES],
            'origin'=>['Автор первого сообщения',['teacher'=>'Преподаватель','student'=>'Ученик']],
            'status'=>['Статус',['waiting'=>'Ожидает моего ответа','processed'=>'Обработано']],
        ] as $key=>[$label,$choices]): ?>
            <label><?= esc($label) ?> <select name="<?= esc($key,'attr') ?>"><option value="">Все</option>
                <?php foreach ($choices as $val=>$name): ?>
                    <option value="<?= esc($val,'attr') ?>" <?= $filters[$key] === $val ? 'selected' : '' ?>><?= esc($name) ?></option>
                <?php endforeach; ?>
            </select></label>
        <?php endforeach; ?>
        <?php if ($filters['lesson'] > 0): ?><input type="hidden" name="lesson" value="<?= $filters['lesson'] ?>"><?php endif; ?>
        <label>С <input type="date" name="from" value="<?= esc($filters['from'],'attr') ?>"></label>
        <label>По <input type="date" name="through" value="<?= esc($filters['through'],'attr') ?>"></label>
        <label>Поиск <input type="search" name="search" maxlength="100" value="<?= esc($filters['search'],'attr') ?>"></label>
        <button type="submit" class="button secondary">Применить</button>
            </div>
        </details>
        <noscript><button>Применить</button></noscript>
    </form>
    <select aria-label="Порядок на странице" data-order-threads>
        <option value="recent">По обновлению</option>
        <option value="az">По ФИО · А–Я</option><option value="za">По ФИО · Я–А</option>
    </select>
    <?php if ($teacher): ?>
        <a data-drawer-link class="button primary" href="<?= $url("$base/create", array_filter(array_intersect_key($filters, array_flip(['student','preparation'])))) ?>">＋ Создать рекомендацию</a>
    <?php endif; ?>
</section>
<?php if ($lessons !== []): ?>
    <section class="panel progress-screen">
        <h2><?= $filters['lesson'] ? 'Отзывы о занятии' : 'Последние проведённые занятия' ?></h2>
        <ul><?php foreach ($lessons as $lesson): ?>
            <li><?= esc($lesson['title']) ?> · <?= esc(Schedule::fromUtc($lesson['ends_at'],$zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?>
                <?php if ($teacher): ?> · <?= esc($lesson['full_name']) ?><?php endif; ?>
                <?php if ($lesson['my_thread'] !== null): ?>
                    · <a href="<?= $url("$base/" . (int) $lesson['my_thread']) ?>">Мой отзыв</a>
                <?php else: ?>
                    · <a data-drawer-link href="<?= $url("$base/review/" . (int) $lesson['id']) ?>">Оставить отзыв</a>
                <?php endif; ?>
            </li>
        <?php endforeach; ?></ul>
    </section>
<?php endif; ?>
<section class="thread-list">
    <div class="table-card">
        <table aria-label="История обсуждений">
            <thead><tr><th>Ученик</th><th>Подготовка</th><th>Статус</th><th>Создан</th><th>Действия</th></tr></thead>
            <tbody data-threads>
            <?php foreach (array_slice($rows,0,40) as $index=>$row): ?>
                <tr data-index="<?= $index ?>" data-name="<?= esc($row['full_name'],'attr') ?>">
                    <td><b><?= esc($row['full_name']) ?></b><br>
                        <a href="<?= $url("$base/" . (int)$row['id']) ?>"><?= esc(FeedbackRead::CATEGORIES[$row['category']]) ?><?= $row['lesson_title'] === null ? '' : ' · '.esc($row['lesson_title']) ?></a></td>
                    <td><?= esc($row['subject']) ?></td>
                    <td><?= $row['waiting_for'] === null ? 'Обработано' : ($row['waiting_for'] === $role ? 'Ожидает вашего ответа' : 'Ожидает ответа собеседника') ?>
                        <small><?= esc(Schedule::fromUtc($row['updated_at'],$zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?></small></td>
                    <td><?= esc(Schedule::fromUtc($row['created_at'],$zone)->format(\App\Libraries\System\TeacherDisplay::pattern('date'))) ?></td>
                    <td><details><summary>Предпросмотр</summary><p class="progress-note"><?= esc($row['preview'] ?? '') ?></p></details>
                        <a class="button secondary" href="<?= $url("$base/" . (int)$row['id']) ?>">Открыть</a></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="5">По выбранным условиям обсуждений нет.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <nav class="tabs" aria-label="Обсуждения">
        <a href="<?= $url($base) ?>">Все</a>
        <a href="<?= $url($base, ['status'=>'waiting']) ?>">Ожидают моего ответа</a>
        <a href="<?= $url($base, ['status'=>'processed']) ?>">Обработанные</a>
    </nav>
    <small>Часовой пояс <?= esc($zone->getName()) ?></small>
    <?php if (count($rows) > 40): ?>
        <p><a href="<?= $url($base,array_replace($filters,['before'=>(int) $rows[39]['id']])) ?>">Более ранние обсуждения</a></p>
    <?php endif; ?>
</section>
<?php if ($related !== []): ?>
    <section class="panel progress-screen">
        <h2>Комментарии в учебных работах</h2>
        <ul><?php foreach ($related as $row): ?>
            <?php $link = $row['source'] === 'progress' ? "$role/progress/result/" . (int) $row['id']
                : ($teacher ? 'teacher/homework/' . (int) $row['assignment_id'] . '/work/' : 'student/homework/')
                    . (int) $row['recipient_id'] . '#attempt-' . (int) $row['id']; ?>
            <li><a href="<?= $url($link) ?>"><?= esc($row['title']) ?></a>
                · <?= $row['source'] === 'homework' ? 'Проверка домашней работы' : 'Результат проверки знаний' ?>
                · <?= esc(Schedule::fromUtc($row['happened'],$zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?></li>
        <?php endforeach; ?></ul>
    </section>
<?php endif; ?>
<?php if ($teacher && isset($reportRows)): ?></details><?php endif; ?>
<?= $this->endSection() ?>



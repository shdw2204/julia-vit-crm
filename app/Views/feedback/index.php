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
<section class="panel progress-screen">
    <h2><?= $teacher ? 'Центр обратной связи' : 'Моя обратная связь' ?></h2>
    <?php if ($teacher): ?>
        <p><a data-drawer-link class="button primary" href="<?= $url("$base/create", array_filter(array_intersect_key($filters, array_flip(['student','preparation'])))) ?>">Создать рекомендацию</a></p>
    <?php endif; ?>
    <nav class="tabs" aria-label="Обсуждения">
        <a href="<?= $url($base) ?>">Все</a>
        <a href="<?= $url($base, ['status'=>'waiting']) ?>">Ожидают моего ответа</a>
        <a href="<?= $url($base, ['status'=>'processed']) ?>">Обработанные</a>
    </nav>
    <?php if ($error !== null): ?><p role="alert"><?= esc($error) ?></p><?php endif; ?>
    <details open class="filter-drawer"><summary>Фильтры</summary>
    <form method="get" class="progress-filters" action="<?= site_url($base) ?>">
        <?php if ($teacher): ?>
            <label>Ученик <select name="student"><option value="">Все</option>
                <?php foreach ($students as $id=>$name): ?>
                    <option value="<?= (int) $id ?>" <?= $filters['student'] === (int) $id ? 'selected' : '' ?>><?= esc($name) ?></option>
                <?php endforeach; ?>
            </select></label>
        <?php endif; ?>
        <label>Подготовка <select name="preparation"><option value="">Все</option>
            <?php foreach ($preparations as $p): ?>
                <option value="<?= (int) $p['id'] ?>" <?= $filters['preparation'] === (int) $p['id'] ? 'selected' : '' ?>>
                    <?= esc($p['subject'] . ($teacher ? ' · ' . $p['full_name'] : '')) ?> · №<?= (int) $p['id'] ?>
                </option>
            <?php endforeach; ?>
        </select></label>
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
    </form>
    </details>
    <p class="muted">Часовой пояс: <?= esc($zone->getName()) ?></p>
</section>
<?php if ($lessons !== []): ?>
    <section class="panel progress-screen">
        <h2><?= $filters['lesson'] ? 'Отзывы о занятии' : 'Последние проведённые занятия' ?></h2>
        <ul><?php foreach ($lessons as $lesson): ?>
            <li><?= esc($lesson['title']) ?> · <?= esc(Schedule::fromUtc($lesson['ends_at'],$zone)->format('d.m.Y H:i')) ?>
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
<section class="panel progress-screen">
    <h2>История обсуждений</h2>
    <?php if ($rows === []): ?><p>По выбранным условиям обсуждений нет.</p><?php endif; ?>
    <?php foreach (array_slice($rows,0,40) as $row): ?>
        <article class="card thread-row">
            <h3><a href="<?= $url("$base/" . (int) $row['id']) ?>"><?= esc(FeedbackRead::CATEGORIES[$row['category']]) ?>
                <?= $row['lesson_title'] === null ? '' : ' · ' . esc($row['lesson_title']) ?></a></h3>
            <p><?= esc($row['subject']) ?><?= $teacher ? ' · ' . esc($row['full_name']) : '' ?>
                · <?= esc(Schedule::fromUtc($row['updated_at'],$zone)->format('d.m.Y H:i')) ?>
                · <?= $row['waiting_for'] === null ? 'Обработано' : ($row['waiting_for'] === $role ? 'Ожидает вашего ответа' : 'Ожидает ответа собеседника') ?></p>
            <p class="progress-note"><?= esc($row['preview'] ?? '') ?></p>
        </article>
    <?php endforeach; ?>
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
                · <?= esc(Schedule::fromUtc($row['happened'],$zone)->format('d.m.Y H:i')) ?></li>
        <?php endforeach; ?></ul>
    </section>
<?php endif; ?>
<?= $this->endSection() ?>

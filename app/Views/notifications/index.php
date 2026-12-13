<?php $displayFormat = (new \App\Libraries\System\Settings(db_connect()))->display((int) session('user_id')); ?>
<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Notifications\NotificationStore;
$teacher = session('user_role') === 'teacher';
$next = count($notifications) > 0 ? end($notifications)['id'] : null;
?>
<section class="card">
    <div class="module-head">
    <h2><?= $teacher ? 'Уведомления преподавателя' : 'Мои уведомления' ?></h2>
    <p><a href="<?= site_url('notifications/settings') ?>">Настройки уведомлений</a></p>
    </div>
    <form class="progress-filters" method="get" action="<?= site_url('notifications') ?>">
        <label>Категория
            <select name="category">
                <option value="">Все категории</option>
                <?php foreach (NotificationStore::CATEGORIES as $key => $label): ?>
                    <option value="<?= esc($key, 'attr') ?>" <?= $category === $key ? 'selected' : '' ?>><?= esc($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Показывать
            <select name="filter">
                <option value="">Вся история</option>
                <option value="unread" <?= $filter === 'unread' ? 'selected' : '' ?>>Непрочитанные</option>
                <option value="hidden" <?= $filter === 'hidden' ? 'selected' : '' ?>>Скрытые</option>
            </select>
        </label>
        <button type="submit">Применить</button>
    </form>
    <?php if ($filter !== 'hidden'): ?>
        <form method="post" action="<?= site_url('notifications/read-all') ?>">
            <?= csrf_field() ?>
            <button type="submit">Отметить все прочитанными</button>
        </form>
    <?php endif; ?>
    <?php if ($notifications === []): ?><p class="module-empty">Здесь пока нет уведомлений.</p><?php endif; ?>
    <?php foreach ($notifications as $row): ?>
        <?php
        $link = NotificationStore::link($row, $teacher);
        $statuses = ['sent' => 'доставлено', 'pending' => 'ожидает отправки', 'sending' => 'отправляется',
            'cancelled' => 'отменено', 'failed' => 'ошибка', 'uncertain' => 'результат неизвестен'];
        $date = (new DateTimeImmutable($row['created_at'], new DateTimeZone('UTC')))->setTimezone($zone);
        ?>
        <article class="card notification-row<?= $row['read_at'] === null ? ' unread' : '' ?>">
            <h3><?= esc($row['title']) ?></h3>
            <p><?= esc(NotificationStore::CATEGORIES[$row['category']]) ?> ·
                <time datetime="<?= esc($date->format(DATE_ATOM), 'attr') ?>"><?= esc($date->format($displayFormat['date_format'].' '.$displayFormat['time_format'])) ?></time>
                <?= $row['read_at'] === null ? ' · Не прочитано' : '' ?>
            </p>
            <p><?= esc($row['message']) ?></p>
            <?php foreach (array_diff_key($deliveryStates[$row['id']] ?? [], ['internal' => true]) as $channel => $status): ?>
                <small><?= esc(NotificationStore::CHANNELS[$channel] . ' — ' . $statuses[$status]) ?></small>
            <?php endforeach; ?>

            <div class="inline-actions">
            <?php if ($link !== null): ?><p><a href="<?= site_url($link) ?>">Открыть в CRM</a></p><?php endif; ?>
            <?php $actions = $row['hidden_at'] !== null ? ['restore' => 'Вернуть'] :
                (($row['read_at'] === null ? ['read' => 'Прочитано'] : []) + ['hide' => 'Скрыть']); ?>
            <?php foreach ($actions as $action => $label): ?>
                <form method="post" action="<?= site_url('notifications/' . (int) $row['id'] . '/' . $action) ?>">
                    <?= csrf_field() ?><button type="submit"><?= esc($label) ?></button>
                </form>
            <?php endforeach; ?>
            </div>
        </article>
    <?php endforeach; ?>
    <?php if ($hasNext && $next !== null): ?>
        <a href="<?= esc(site_url('notifications') . '?' . http_build_query(['category' => $category, 'filter' => $filter, 'before' => $next]), 'attr') ?>">Более ранние</a>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>

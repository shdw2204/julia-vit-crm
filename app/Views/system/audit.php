<?php
$displayFormat = (new \App\Libraries\System\Settings(db_connect()))->display((int) session('user_id'));
$timestampFormat = $displayFormat['date_format'].' '.$displayFormat['time_format'];
?>
<details class="filter-drawer"><summary>Фильтры журнала</summary>
<form method="get" class="form-grid">
    <label>Источник файла
        <select name="source">
            <option value="">Все источники</option>
            <?php foreach (['homework'=>'Домашние задания','learning'=>'Учебные материалы','avatar'=>'Фото профиля'] as $value=>$label): ?>
                <option value="<?= $value ?>" <?= ($audit['filters']['source'] ?? '') === $value ? 'selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php foreach (['from'=>'От (UTC)','through'=>'По (UTC)','category'=>'Категория','action'=>'Действие','actor_id'=>'Инициатор','object_id'=>'Объект','q'=>'Поиск'] as $key=>$label): ?>
        <label><?= esc($label) ?><input name="<?= esc($key,'attr') ?>" type="<?= in_array($key,['from','through'],true) ? 'date' : 'text' ?>" value="<?= esc(is_string($audit['filters'][$key] ?? null) ? $audit['filters'][$key] : '','attr') ?>"></label>
    <?php endforeach; ?>
    <button class="button secondary">Найти</button>
</form>
</details>
<p><a href="<?= site_url('settings/audit.csv').'?'.esc(http_build_query($audit['filters']),'attr') ?>">CSV · до 1000 записей</a></p>
<?php if ($audit['rows'] === []): ?><p>Записей нет.</p><?php endif; ?>
<?php foreach ($audit['rows'] as $row): ?>
    <details class="activity"><summary><?= esc((new DateTimeImmutable($row['at'],new DateTimeZone('UTC')))->format($timestampFormat)) ?> UTC · <?= esc($row['category']) ?> · <?= esc($row['action']) ?></summary>
        <p>Запись <?= (int) $row['id'] ?> · объект <?= esc((string) $row['object_id']) ?> · инициатор <?= esc((string) ($row['actor_id'] ?? 'система')) ?></p>
        <?php if ($row['before_state'] !== null): ?><p>Было · <?= esc($row['before_state']) ?></p><?php endif; ?>
        <?php if ($row['after_state'] !== null): ?><p>Стало · <?= esc($row['after_state']) ?></p><?php endif; ?>
    </details>
<?php endforeach; ?>
<?php foreach ([$audit['page']>1 ? $audit['page']-1 : 0,$audit['more'] && $audit['page']<250 ? $audit['page']+1 : 0] as $page): ?>
    <?php if ($page): ?><a class="button secondary" href="?<?= esc(http_build_query(['page'=>$page]+$audit['filters']),'attr') ?>">Страница <?= $page ?></a><?php endif; ?>
<?php endforeach; ?>

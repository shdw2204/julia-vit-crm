<?php
$labels = \App\Libraries\System\EventNames::LABELS;
$categories = array_intersect_key($labels,array_flip(['security','notifications','finance','settings','calendar','progress','homework','students','accounts','feedback','learning','files','integration','registration','backup','groups','preparations']));
$actionOptions = [];
foreach ($labels as $key=>$name) {
    if (!str_contains($key,'.')) continue;
    [$source,$action] = explode('.',$key,2);
    $actionOptions[$action] = isset($actionOptions[$action]) ? ($labels[$action] ?? $actionOptions[$action]) : $name;
}
asort($actionOptions);
$details = static function ($json) use ($labels,$display) {
    $parts = [];
    foreach (json_decode($json,true) ?? [] as $k=>$v) {
        if (!is_scalar($v) || $v === '' || in_array($k,['avatar','logo','icon'],true)) continue;
        if (!isset($labels[$k])) continue;
        if ($k==='byte_count') $v = $display::size((int)$v);
        if (in_array($k,['status','result','source','charge_decision','attendance'],true)) $v = $labels[$v] ?? 'Нет сведений';
        if (in_array($k,['date_format','time_format'],true)) {
            $allowed = $k === 'date_format' ? ['d.m.Y','Y-m-d','d/m/Y'] : ['H:i','g:i A'];
            $v = in_array($v,$allowed,true) ? (new DateTimeImmutable('2026-12-15 14:30'))->format($v) : 'Неизвестный исторический формат';
        }
        if (in_array($k,['amount_cents','retained_cents'],true)) $v = str_replace(' ₽','',\App\Libraries\Finance\Money::label((string)$v));
        if ($k==='starts_at' && is_string($v) && preg_match('/^\d{4}-/', $v)) $v = $display->time($v);
        if ($k==='preparation') $v = strtr($v,['individual'=>'Индивидуально','group'=>'Группа']);
        $parts[] = ($labels[$k] ?? 'Значение').' · '.$v;
    }
    return implode(' / ',$parts) ?: 'Нет дополнительных сведений';
};
?>
<details class="filter-drawer"><summary>Фильтры журнала</summary>
<form method="get" class="form-grid">
    <?php foreach (['category'=>$categories,'action'=>$actionOptions] as $key=>$choices): ?>
        <label><?= $key==='category'?'Категория':'Действие' ?>
        <select name="<?= $key ?>"><option value="">Все</option>
        <?php foreach ($choices as $code=>$label): ?><option value="<?= esc($code,'attr') ?>" <?= ($audit['filters'][$key] ?? '')===$code?'selected':'' ?>><?= esc($label) ?></option><?php endforeach; ?>
        </select></label>
    <?php endforeach; ?>
    <label>Источник события
        <select name="source">
            <option value="">Все источники</option>
            <?php foreach (['homework'=>'Домашние задания','learning'=>'Учебные материалы','avatar'=>'Фото профиля'] as $value=>$label): ?>
                <option value="<?= $value ?>" <?= ($audit['filters']['source'] ?? '') === $value ? 'selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php foreach (['from'=>'От','through'=>'По','actor_id'=>'Инициатор','object_id'=>'Объект','q'=>'Поиск'] as $key=>$label): ?>
        <label><?= esc($label) ?><input name="<?= esc($key,'attr') ?>" type="<?= in_array($key,['from','through'],true) ? 'date' : 'text' ?>" value="<?= esc(is_string($audit['filters'][$key] ?? null) ? $audit['filters'][$key] : '','attr') ?>"></label>
    <?php endforeach; ?>
    <button class="button secondary">Найти</button>
</form>
</details>
<p><a href="<?= site_url('settings/audit.csv').'?'.esc(http_build_query($audit['filters']),'attr') ?>">CSV · до 1000 записей</a></p>
<?php if ($audit['rows'] === []): ?><p>Записей нет.</p><?php endif; ?>
<?php foreach ($audit['rows'] as $row): ?>
    <details class="activity"><summary><?= esc($display->time($row['at'])) ?> · <?= esc($labels[$row['category']] ?? 'Неизвестная категория') ?> · <?= esc(\App\Libraries\System\EventNames::action($row['category'],$row['action'])) ?></summary>
        <p><?= esc($row['actor_id'] === null ? 'Система' : ((int)$row['actor_id']===(int)session('user_id')?'Вы':'Пользователь')) ?></p>
        <?php if ($row['before_state'] !== null): ?><p>Было · <?= esc($details($row['before_state'])) ?></p><?php endif; ?>
        <?php if ($row['after_state'] !== null): ?><p>Стало · <?= esc($details($row['after_state'])) ?></p><?php endif; ?>
        <?php $states = array_merge(json_decode($row['before_state'] ?? '{}',true) ?? [],json_decode($row['after_state'] ?? '{}',true) ?? []); ?>
        <?php if ($row['object_id'] !== null && !array_filter(array_intersect_key($states,array_flip(['title','historic_name','current_name','student','object_name'])))): ?>
            <p class="muted">Название связанного объекта не сохранено или недоступно.</p>
        <?php endif; ?>
        <?php if ($row['object_id'] === null): ?><p class="muted">Связанный объект не указан.</p><?php endif; ?>
        <details><summary>Технические сведения</summary>
            <p>Запись <?= (int)$row['id'] ?> · объект <?= $row['object_id'] === null ? '—' : (int)$row['object_id'] ?> · инициатор <?= $row['actor_id'] === null ? '—' : (int)$row['actor_id'] ?> · <?= esc($row['category'].'.'.$row['action']) ?> · <?= esc($row['at']) ?> UTC</p>
        </details>
    </details>
<?php endforeach; ?>
<?php foreach ([$audit['page']>1 ? $audit['page']-1 : 0,$audit['more'] && $audit['page']<250 ? $audit['page']+1 : 0] as $page): ?>
    <?php if ($page): ?><a class="button secondary" href="?<?= esc(http_build_query(['page'=>$page]+$audit['filters']),'attr') ?>">Страница <?= $page ?></a><?php endif; ?>
<?php endforeach; ?>


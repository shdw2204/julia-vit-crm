<?php
$labels = ['security'=>'Безопасность','notifications'=>'Уведомления','finance'=>'Финансы','settings'=>'Настройки','calendar'=>'Календарь','progress'=>'Успеваемость','homework'=>'Домашние задания','students'=>'Ученики','accounts'=>'Аккаунты','feedback'=>'Обратная связь','learning'=>'Учебный план','files'=>'Файлы','assessment_changed'=>'Запись оценки','signed_in'=>'Вход в аккаунт','session_revoked'=>'Сеанс завершён','revoke_session'=>'Завершение сеанса ученика','debit'=>'Списание','return'=>'Возврат','created'=>'Создание','updated'=>'Изменение','profile'=>'Изменение профиля','profile_changed'=>'Изменение профиля ученика','published'=>'Публикация','sent'=>'Отправка','cancelled'=>'Отмена','status'=>'Статус','starts_at'=>'Начало','amount_cents'=>'Сумма, ₽','lessons'=>'Занятия','score'=>'Оценка','max_score'=>'Максимум','reason'=>'Причина','student'=>'Ученик','author'=>'Автор','preparation'=>'Подготовка','version'=>'Версия','profile_name'=>'Имя','display_name'=>'Отображаемое имя','personal_timezone'=>'Часовой пояс','result'=>'Результат'];
$actions = ['security.signed_in'=>'Вход в аккаунт','security.session_revoked'=>'Сеанс завершён','accounts.block'=>'Аккаунт заблокирован','accounts.unblock'=>'Аккаунт разблокирован','accounts.revoke_session'=>'Сеанс ученика завершён','progress.assessment_changed'=>'Оценка изменена','homework.created'=>'Домашнее задание создано','homework.published'=>'Домашнее задание опубликовано','files.uploaded'=>'Файл загружен','files.downloaded'=>'Файл скачан','feedback.created'=>'Обратная связь создана','feedback.replied'=>'Добавлен ответ','feedback.processed'=>'Обратная связь обработана','calendar.cancelled'=>'Занятие отменено','calendar.charge_decision'=>'Принято решение о списании'];
$categories = array_intersect_key($labels,array_flip(['security','notifications','finance','settings','calendar','progress','homework','students','accounts','feedback','learning','files']));
$actionOptions = array_intersect_key($labels,array_flip(['created','updated','published','sent','profile','profile_changed','debit','return']));
foreach ($actions as $code=>$name) $actionOptions[explode('.',$code)[1]] ??= $name;
$details = static function ($json) use ($labels,$display) {
    $parts = [];
    foreach (json_decode($json,true) ?? [] as $k=>$v) {
        if (!is_scalar($v) || $v === '' || in_array($k,['avatar','logo','icon'],true)) continue;
        if ($k==='amount_cents') $v = number_format($v/100,2,',',' ');
        if ($k==='starts_at' && is_string($v) && preg_match('/^\d{4}-/', $v)) $v = $display->time($v);
        if ($k==='preparation') $v = strtr($v,['individual'=>'Индивидуально','group'=>'Группа']);
        $parts[] = ($labels[$k] ?? 'Значение').' · '.$v;
    }
    return implode(' / ',$parts) ?: 'Нет дополнительных сведений';
};
$displayFormat = (new \App\Libraries\System\Settings(db_connect()))->display((int) session('user_id'));
$timestampFormat = $displayFormat['date_format'].' '.$displayFormat['time_format'];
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
    <details class="activity"><summary><?= esc($display->time($row['at'])) ?> · <?= esc($labels[$row['category']] ?? 'Система') ?> · <?= esc($actions[$row['category'].'.'.$row['action']] ?? $labels[$row['action']] ?? 'Операция') ?></summary>
        <p><?= esc($row['actor_id'] === null ? 'Система' : ((int)$row['actor_id']===(int)session('user_id')?'Вы':'Пользователь')) ?></p>
        <?php if ($row['before_state'] !== null): ?><p>Было · <?= esc($details($row['before_state'])) ?></p><?php endif; ?>
        <?php if ($row['after_state'] !== null): ?><p>Стало · <?= esc($details($row['after_state'])) ?></p><?php endif; ?>
        <details><summary>Технические сведения</summary>
            <p>Запись <?= (int)$row['id'] ?> · объект <?= (int)$row['object_id'] ?> · инициатор <?= (int)$row['actor_id'] ?> · <?= esc($row['category'].'.'.$row['action']) ?> · <?= esc($row['at']) ?> UTC</p>
        </details>
    </details>
<?php endforeach; ?>
<?php foreach ([$audit['page']>1 ? $audit['page']-1 : 0,$audit['more'] && $audit['page']<250 ? $audit['page']+1 : 0] as $page): ?>
    <?php if ($page): ?><a class="button secondary" href="?<?= esc(http_build_query(['page'=>$page]+$audit['filters']),'attr') ?>">Страница <?= $page ?></a><?php endif; ?>
<?php endforeach; ?>

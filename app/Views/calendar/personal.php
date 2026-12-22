<?php
use App\Libraries\Calendar\PersonalRule;
use App\Libraries\Calendar\CalendarService;
use App\Libraries\Calendar\Schedule;

$edit=isset($event);
$tz=$edit ? CalendarService::editZone($event,$zone) : $zone;
$options=json_decode($event['personal_options'] ?? '{}',true);
$rule=json_decode($series['personal_options'] ?? '{}',true);
$retry=old('personal_editor','',false)==='1';
$get=static fn($name,$default='')=>$retry ? old($name,$default,false) : $default;
$checked=static fn($name,$default=false)=>($retry ? old($name,'',false)==='1' : $default) ? 'checked' : '';
$all=$checked('all_day',!empty($event['all_day']));
$repeat=$get('personal_repeat',($series['repeat_every'] ?? 1)==2?'biweekly':($series['frequency'] ?? 'once'));
$finish=$get('finish',!empty($series['until_date'])?'date':'forever');
$single=isset($series) && $get('scope','one')==='one';
$action=$edit ? $event['id'].'/move' : 'create';
?>
<form method="post" class="panel student-form calendar-form personal-form" data-personal action="<?= site_url('teacher/calendar/'.$action) ?>" <?= !$edit && !$retry?'hidden':'' ?>>
    <?= csrf_field() ?>
    <?php if (!$edit): ?><input type="hidden" name="personal_request" value="<?= esc($get('personal_request',bin2hex(random_bytes(16))),'attr') ?>"><?php endif; ?>
    <input type="hidden" name="personal_editor" value="1">
    <label>Название <input name="personal_title" required maxlength="150" value="<?= esc($get('personal_title',$event['title'] ?? ''),'attr') ?>"></label>
    <small><?= esc($tz->getName()) ?></small>
    <label class="calendar-check"><input type="checkbox" name="all_day" value="1" <?= $all ?>> Весь день</label>
    <?php foreach (['starts_at'=>'Начало','ends_at'=>'Окончание'] as $field=>$label):
        $time=$edit?Schedule::fromUtc($event[$field],$tz):$now->setTimezone($tz);
        if ($field==='ends_at') {
            if (!$edit) $time=$time->modify('+1 hour');
            elseif ($event['all_day']) $time=$time->modify('-1 day');
        }
        if (isset($prefill[$field]) && empty($event['all_day'])) {
            $time=(new DateTimeImmutable($prefill[$field],$zone))->setTimezone($tz);
        }
    ?>
    <div class="personal-pair">
        <label><?= $label ?> <input required type="date" name="<?= $field ?>_date" value="<?= esc($get($field.'_date',$time->format('Y-m-d')),'attr') ?>"></label>
        <label data-clock <?= $all?'hidden':'' ?>>Время <input type="time" required <?= $all?'disabled':'' ?> name="<?= $field ?>_time" value="<?= esc($get($field.'_time',$time->format('H:i')),'attr') ?>"></label>
    </div>
    <?php endforeach; ?>
    <?php if (isset($series)): ?>
    <input type="hidden" name="expected_series" value="<?= (int)$latestId ?>">
    <label>Применить к
        <select name="scope">
            <?php foreach (['one'=>'Только это событие','following'=>'Это и последующие события','unfinished'=>'Вся серия будущих событий'] as $key=>$name): ?>
            <option value="<?= $key ?>" <?= $get('scope','one')===$key?'selected':'' ?>><?= $name ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php endif; ?>
    <label>Повторение
        <select name="personal_repeat" <?= $single?'disabled':'' ?>>
            <?php foreach (PersonalRule::TYPES as $key=>$name): if (isset($series) && $key==='once') continue; ?>
            <option value="<?= $key ?>" <?= $repeat===$key?'selected':'' ?>><?= $name ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <fieldset data-days <?= $repeat==='weekdays'?'':'hidden' ?> <?= $single?'disabled':'' ?>>
        <legend>Дни недели</legend>
        <div class="personal-choices">
        <?php foreach ([1=>'Пн','Вт','Ср','Чт','Пт','Сб','Вс'] as $i=>$day): ?>
            <label class="calendar-check"><input type="checkbox" name="day_<?= $i ?>" value="1" <?= $checked('day_'.$i,in_array($i,$rule['days'] ?? [],true)) ?>><?= $day ?></label>
        <?php endforeach; ?>
        </div>
    </fieldset>
    <fieldset data-finish <?= $repeat==='once'?'hidden disabled':($single?'disabled':'') ?>>
        <legend>Окончание повторений</legend>
        <select name="finish" aria-label="Окончание повторений">
        <?php foreach (['forever'=>'Без ограничения срока','date'=>'В указанную дату','count'=>'После заданного количества'] as $key=>$name): ?>
            <option value="<?= $key ?>" <?= $finish===$key?'selected':'' ?>><?= $name ?></option>
        <?php endforeach; ?>
        </select>
        <label data-limit="date" <?= $finish==='date'?'':'hidden' ?>>По дату включительно <input type="date" name="until_date" value="<?= esc($get('until_date',$series['until_date'] ?? ''),'attr') ?>"></label>
        <label data-limit="count" <?= $finish==='count'?'':'hidden' ?>>Всего событий <input type="number" name="times" min="1" max="100000" value="<?= esc($get('times','5'),'attr') ?>"></label>
    </fieldset>
    <label>Цвет события <input type="color" name="color" value="<?= esc($get('color',$options['color'] ?? '#976141'),'attr') ?>"></label>
    <fieldset><legend>Напоминания</legend>
        <small>Без отметок — без напоминания</small>
        <div class="personal-choices">
        <?php foreach (PersonalRule::ALERTS as $n=>$label): ?>
            <label class="calendar-check"><input type="checkbox" name="alert_<?= $n ?>" value="1" <?= $checked('alert_'.$n,in_array($n,$options['alerts'] ?? [],true)) ?>>За <?= $label ?></label>
        <?php endforeach; ?>
        </div>
    </fieldset>
    <label>Комментарий <textarea name="comment" rows="2" maxlength="4000"><?= esc($get('comment',$options['comment'] ?? '')) ?></textarea></label>
    <label class="calendar-check"><input type="checkbox" name="blocking" value="1" <?= $checked('blocking',empty($event['informational'])) ?>>Блокировать время для занятий</label>
    <div class="form-actions">
        <button type="submit" class="button primary">Сохранить дело</button>
        <?php if ($edit): ?><button type="submit" formnovalidate class="button secondary" name="operation" value="delete">Удалить</button><?php endif; ?>
    </div>
</form>

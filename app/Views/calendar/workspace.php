<?php
use App\Libraries\Calendar\CalendarService;
use App\Libraries\Calendar\Schedule;

$settings = (new \App\Libraries\System\Settings(db_connect()))->display((int) session('user_id'));
$path = 'teacher/calendar';
$filters = array_filter(['hide_personal'=>(int)$hidePersonal,'status'=>$status, 'group'=>$groupId, 'student'=>$studentId, 'target'=>$selectedTargets]);
$url = static fn ($date, string $view): string => site_url($path) . '?' . http_build_query([
    'week'=>$date->format('Y-m-d'), 'view'=>$view,
] + $filters);
$months = [1=>'Январь','Февраль','Март','Апрель','Май','Июнь','Июль','Август','Сентябрь','Октябрь','Ноябрь','Декабрь'];
$periodMonths = [1=>'января','февраля','марта','апреля','мая','июня','июля','августа','сентября','октября','ноября','декабря'];
$last = $to->modify('-1 day');
$period = match ($mode) {
    'day' => $from->format('d.m.Y'),
    'month' => $months[(int) $month->format('n')] . ' ' . $month->format('Y'),
    default => $from->format('m.Y') === $last->format('m.Y')
        ? $from->format('j') . ' – ' . $last->format('j') . ' ' . $periodMonths[(int) $last->format('n')] . ' ' . $last->format('Y')
        : $from->format('d.m') . ' – ' . $last->format('d.m.Y'),
};
$previous = match ($mode) {
    'day' => $selected->modify('-1 day'),
    'month' => $month->modify('-1 month'),
    default => $selected->modify('-7 days'),
};
$following = match ($mode) {
    'day' => $selected->modify('+1 day'),
    'month' => $month->modify('+1 month'),
    default => $selected->modify('+7 days'),
};
$days = [];
for ($day = $from; $day < $to; $day = $day->modify('+1 day')) {
    $dates = ['date'=>$day, 'timed'=>[], 'allDay'=>[]];
    $tomorrow = $day->modify('+1 day');
    $used = [];
    foreach ($entries as $entry) {
        $start = Schedule::fromUtc($entry['starts_at'], $zone);
        $end = Schedule::fromUtc($entry['ends_at'], $zone);
        if ($entry['type']==='personal' && $entry['all_day']) {
            $source=CalendarService::editZone($entry,$zone);
            $start=Schedule::date($start->setTimezone($source)->format('Y-m-d'),$zone);
            $end=Schedule::date($end->setTimezone($source)->format('Y-m-d'),$zone);
        }
        if ($start >= $tomorrow || $end <= $day) {
            continue;
        }
        $minutes = static fn ($time): int => (int) $time->format('G') * 60 + (int) $time->format('i');
        $top = $start < $day ? 0 : $minutes($start);
        $bottom = $end >= $tomorrow ? 1440 : max($top + 1, $minutes($end));
        $item = compact('entry','start','end','top','bottom');
        if ($entry['all_day']) {
            $dates['allDay'][] = $item;
            continue;
        }
        $lane = 0;
        while (($used[$lane] ?? 0) > $top) {
            ++$lane;
        }
        $used[$lane] = $bottom;
        $dates['timed'][] = $item + ['lane'=>$lane];
    }
    $dates['lanes'] = max(1, count($used));
    $days[] = $dates;
}
$dayNames = [1=>'пн', 'вт', 'ср', 'чт', 'пт', 'сб', 'вс'];
$create = static fn ($start, $end): string => site_url($path . '/create') . '?' . http_build_query([
    'starts_at'=>$start, 'ends_at'=>$end,
]);
$event = static function (array $item, bool $timed, int $lanes = 1, bool $monthDrag = false) use ($path, $settings): void {
    ['entry'=>$entry, 'start'=>$start, 'end'=>$end, 'top'=>$top, 'bottom'=>$bottom] = $item;
    $kind = $entry['type'] === 'lesson' ? ($entry['group_id'] ? 'group' : 'individual') : 'block';
    $personal=$entry['type']==='personal';
    $color=json_decode($entry['personal_options'] ?? '{}',true)['color'] ?? '#976141';
    $style=$personal && preg_match('/^#[a-f0-9]{6}$/iD',$color) ? '--personal-color:'.$color.';' : '';
    if ($kind !== 'block') {
        $palette = ['#19786c','#8b50bf','#cf6517','#2563bb','#bc416a','#577b20','#087eab','#ad4a32','#7058cc','#9a7415','#ad368e'];
        $id = (int)($entry['group_id'] ?? $entry['color_student_id'] ?? 0);
        $accent = $entry['group_color'] ?? '';
        if (!preg_match('/^#[a-f0-9]{6}$/iD',$accent)) $accent = $palette[$id % count($palette)];
        $style = 'border-inline-start:5px solid '.$accent.'!important;';
    }
    $editable = ($timed || $monthDrag) && (($personal && !$entry['all_day']) || ($entry['type'] === 'lesson' && $entry['series_id'] === null))
        && $entry['status'] === 'scheduled';
    $caption = $timed && isset($entry['caption']) ? $entry['caption'] : $entry['title'];
    $label = $start->format($settings['time_format']) . '–' . $end->format($settings['time_format']);
    if ($personal) {
        $caption=($entry['series_id']?'↻ ':'').'Личное · '.$caption;
        if ($start->format('Y-m-d')!==$end->format('Y-m-d')) {
            $label=$start->format('d.m H:i').' – '.$end->format('d.m H:i');
        }
    }
    ?>
    <a <?= $personal?'data-personal-event':'' ?> data-drawer-link aria-label="<?= esc($entry['title'],'attr') ?>" title="<?= esc($entry['title'],'attr') ?>" class="calendar-item schedule-event schedule-<?= $kind ?> calendar-<?= esc($entry['status'],'attr') ?>"
        href="<?= site_url($path . '/' . (int) $entry['id']) ?>"
        <?php if ($timed): ?>
        style="<?= esc($style,'attr') ?>--event-top:<?= $top ?>;--event-length:<?= $bottom - $top ?>;--event-lane:<?= (int) ($item['lane'] ?? 0) ?>;--event-lanes:<?= $lanes ?>"
        <?php elseif ($style !== ''): ?>style="<?= esc($style,'attr') ?>"<?php endif; ?>
        <?php if ($editable): ?>draggable="true" data-event-minutes="<?= max(1, (int) (($end->getTimestamp() - $start->getTimestamp()) / 60)) ?>" data-event-start="<?= $start->format('Y-m-d\TH:i') ?>"<?php endif; ?>
    >
        <?php if ($timed && ($entry['student_name'] || $entry['group_name'])): ?><span class="schedule-recipient"><?= esc($entry['student_name'] ?? $entry['group_name']) ?></span><?php endif; ?>
        <?php if ($caption !== ''): ?><strong><?= esc($caption) ?></strong><?php endif; ?>
        <small><?= $entry['all_day'] ? 'Весь день' : esc($label) ?></small>
        <?php if ($editable && $timed): ?><span class="schedule-resize" draggable="true" data-event-resize title="Изменить окончание"></span><?php endif; ?>
        <?php if ($entry['status'] !== 'scheduled'): ?><small><?= esc(CalendarService::STATUSES[$entry['status']]) ?></small><?php endif; ?>
    </a>
    <?php
};
?>
<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/calendar.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php foreach (['success','error'] as $kind): ?>
    <?php if ($message = session()->getFlashdata($kind)): ?><p class="notice <?= $kind ?>" role="<?= $kind === 'error' ? 'alert' : 'status' ?>"><?= esc($message) ?></p><?php endif; ?>
<?php endforeach; ?>
<section class="schedule-workspace">
    <div class="reference-schedule-toolbar">
        <form id="calendar-filters" method="get" action="<?= site_url($path) ?>" data-calendar-filters>
            <input type="hidden" name="view" value="<?= esc($mode,'attr') ?>">
            <input type="hidden" name="week" value="<?= esc($selected->format('Y-m-d'),'attr') ?>">
            <?php if ($studentId && $groupId): ?>
                <input type="hidden" name="student" value="<?= $studentId ?>">
                <input type="hidden" name="group" value="<?= $groupId ?>">
            <?php endif; ?>
            <?php if ($hidePersonal): ?><input type="hidden" name="hide_personal" value="1"><?php endif; ?>
            <input type="hidden" name="target[]" value="">
            <select name="target[]" multiple aria-label="Ученики, группы и личное" data-picker-placeholder="Все события">
                <?php if ($studentId && $groupId): ?><option value="combined" selected>Ученик и группа</option><?php endif; ?>
                <optgroup label="Ученики">
                    <?php foreach ($students as $student): $value = 'student:'.(int)$student['id']; ?><option value="<?= esc($value,'attr') ?>" <?= in_array($value,$selectedTargets,true) ? 'selected' : '' ?> data-detail="<?= !empty($student['school_grade'])?(int)$student['school_grade'].' класс':'' ?>"><?= esc($student['full_name']) ?></option><?php endforeach; ?>
                </optgroup>
                <optgroup label="Группы">
                    <?php foreach ($groups as $group): $value = 'group:'.(int)$group['id']; ?><option value="<?= esc($value,'attr') ?>" <?= in_array($value,$selectedTargets,true) ? 'selected' : '' ?>><?= esc($group['name']) ?></option><?php endforeach; ?>
                </optgroup>
                <optgroup label="Личное"><option value="personal" <?= in_array('personal',$selectedTargets,true) ? 'selected' : '' ?>>Личные события и отпуска</option></optgroup>
            </select>
        </form>
        <nav class="schedule-period" aria-label="Период календаря">
            <a class="button secondary" href="<?= esc($url($previous, $mode),'attr') ?>" aria-label="Предыдущий период">‹</a>
            <details class="schedule-date">
                <summary><h2><?= esc($period) ?></h2></summary>
                <form method="get" action="<?= site_url($path) ?>">
                    <input type="hidden" name="view" value="<?= esc($mode,'attr') ?>">
                    <?php foreach ($filters as $field=>$value): foreach ((array)$value as $item): ?><input type="hidden" name="<?= esc($field . (is_array($value) ? '[]' : ''),'attr') ?>" value="<?= esc((string) $item,'attr') ?>"><?php endforeach; endforeach; ?>
                    <label>Дата <input type="date" name="week" value="<?= esc($selected->format('Y-m-d'),'attr') ?>"></label>
                    <button class="button secondary" type="submit">Перейти</button>
                    <a class="button secondary" href="<?= esc($url($now, $mode),'attr') ?>">Сегодня</a>
                </form>
            </details>
            <a class="button secondary" href="<?= esc($url($following, $mode),'attr') ?>" aria-label="Следующий период">›</a>
        </nav>
        <div class="schedule-actions">
            <a data-drawer-link class="button secondary schedule-create" href="<?= site_url($path . '/create') ?>" aria-label="+ Занятие" title="Добавить занятие">+</a>
            <nav class="schedule-modes" aria-label="Режим календаря">
                <?php foreach (['day'=>'День','week'=>'Неделя','month'=>'Месяц','agenda'=>'Список'] as $key=>$label): ?>
                    <a class="button secondary" <?= $mode === $key ? 'aria-current="page"' : '' ?> href="<?= esc($url($selected, $key),'attr') ?>"><?= $label ?></a>
                <?php endforeach; ?>
            </nav>
            <select name="status" form="calendar-filters" aria-label="Статус занятия">
                <option value="">Все статусы</option>
                <?php foreach (CalendarService::STATUSES as $key=>$label): ?><option value="<?= esc($key,'attr') ?>" <?= $status === $key ? 'selected' : '' ?>><?= esc($label) ?></option><?php endforeach; ?>
            </select>
            <button type="submit" form="calendar-filters" class="button secondary schedule-apply">Показать</button>
            <details class="schedule-options">
                <summary class="button secondary" aria-label="Настройки календаря" title="Настройки календаря">⚙</summary>
                <div>
                    <a href="<?= esc(site_url($path).'?'.http_build_query(['week'=>$selected->format('Y-m-d'),'view'=>$mode,'hide_personal'=>(int)!$hidePersonal]+$filters),'attr') ?>"><?= $hidePersonal?'Показать личные дела':'Скрыть личные дела' ?></a>
                    <a data-drawer-link href="<?= site_url($path . '/create') ?>?type=block">Отпуск или событие</a>
                    <a href="<?= site_url($path . '/settings') ?>">Рабочие часы и серии</a>
                    <a href="<?= site_url($path . '/history') ?>">История</a>
                    <small><?= esc($zone->getName()) ?></small>
                    <?php if ($mode === 'week'): ?>
                        <div class="view-options" hidden><button type="button" aria-pressed="true" data-mode="week">Сетка</button><button type="button" aria-pressed="false" data-mode="agenda">Список на неделю</button></div>
                    <?php endif; ?>
                </div>
            </details>
        </div>
    </div>
    <?php if ($mode === 'month'): ?>
        <div class="month-viewport" tabindex="0" aria-label="Расписание на месяц">
            <div class="month-grid schedule-month">
                <div class="month-heading"><?php foreach ($dayNames as $label): ?><span><?= esc($label) ?></span><?php endforeach; ?></div>
                <div class="month-dates" style="--weeks:<?= intdiv(count($days), 7) ?>">
                <?php foreach ($days as $data): ?>
                    <?php
                    $day = $data['date'];
                    $date = $day->format('Y-m-d');
                    $classes = ($day->format('m') !== $month->format('m') ? 'month-other ' : '')
                        . ($date === $now->format('Y-m-d') ? 'schedule-today' : '');
                    ?>
                    <section class="<?= $classes ?>" data-month-date="<?= $date ?>" aria-label="<?= $day->format('d.m.Y') ?>">
                        <h3>
                            <a href="<?= esc($url($day,'day'),'attr') ?>"><?= $day->format('j') ?></a>
                            <a data-drawer-link class="month-create" href="<?= esc($create($date . 'T09:00', $date . 'T09:30'),'attr') ?>"
                               aria-label="Добавить занятие <?= $day->format('d.m.Y') ?>">+</a>
                        </h3>
                        <div class="month-events"><?php foreach ([...$data['allDay'], ...$data['timed']] as $item) { $event($item, false, 1, true); } ?></div>
                        <a data-drawer-link class="month-empty" tabindex="-1" aria-hidden="true"
                           href="<?= esc($create($date . 'T09:00', $date . 'T09:30'),'attr') ?>"></a>
                    </section>
                <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php elseif ($mode === 'agenda'): ?>
        <div class="schedule-list schedule-agenda">
            <?php foreach ($days as $data): ?>
                <?php $day = $data['date']; ?>
                <section class="<?= $day->format('Y-m-d') === $now->format('Y-m-d') ? 'schedule-today' : '' ?>">
                    <h3><a href="<?= esc($url($day,'day'),'attr') ?>"><?= $dayNames[(int) $day->format('N')] ?> <?= $day->format('d.m') ?></a></h3>
                    <?php foreach ([...$data['allDay'], ...$data['timed']] as $item) { $event($item, false); } ?>
                    <?php if (!$data['allDay'] && !$data['timed']): ?><p class="muted">Свободно</p><?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <div class="calendar-scroll" data-calendar-scroll tabindex="0" aria-label="Расписание">
            <div class="calendar-week schedule-grid" style="--schedule-days:<?= count($days) ?>">
                <div class="schedule-head"><span></span>
                    <?php foreach ($days as $data): ?>
                        <?php $today = $data['date']->format('Y-m-d') === $now->format('Y-m-d'); ?>
                        <section class="<?= $today ? 'schedule-today' : '' ?>">
                            <h3><?= $dayNames[(int) $data['date']->format('N')] ?> <?= $data['date']->format('d.m') ?></h3>
                            <?php foreach ($data['allDay'] as $item) { $event($item, false); } ?>
                        </section>
                    <?php endforeach; ?>
                </div>
                <div class="schedule-body">
                    <div class="schedule-scale" aria-hidden="true">
                        <?php for ($hour = 0; $hour < 24; $hour++): ?><span><?= sprintf('%02d:00', $hour) ?></span><?php endfor; ?>
                    </div>
                    <?php foreach ($days as $data): ?>
                        <?php $day = $data['date']; ?>
                        <section class="schedule-day" aria-label="<?= $day->format('d.m.Y') ?>">
                            <h3><?= $dayNames[(int) $day->format('N')] ?> <?= $day->format('d.m') ?></h3>
                            <div class="schedule-slots">
                                <?php for ($slot = 0; $slot < 48; $slot++): ?>
                                    <?php
                                    $start = $day->format('Y-m-d') . 'T' . sprintf('%02d:%02d', intdiv($slot,2), $slot % 2 * 30);
                                    $slotEnd = $slot === 47 ? $day->modify('+1 day')->format('Y-m-d') . 'T00:00'
                                        : $day->format('Y-m-d') . 'T' . sprintf('%02d:%02d', intdiv($slot + 1,2), ($slot + 1) % 2 * 30);
                                    try {
                                        $fromSlot = Schedule::localDateTime($start, $zone);
                                        $toSlot = Schedule::localDateTime($slotEnd, $zone);
                                        $outside = $hours && !Schedule::coveredByWorkingHours($fromSlot->getTimestamp(), $toSlot->getTimestamp(), $hours);
                                    } catch (DomainException) {
                                        ?><span class="schedule-slot schedule-outside"></span><?php
                                        continue;
                                    }
                                    ?>
                                    <a class="schedule-slot <?= $outside ? 'schedule-outside' : '' ?>" data-drawer-link data-calendar-start="<?= esc($start,'attr') ?>" <?= $slot === 14 ? 'tabindex="0"' : 'tabindex="-1"' ?>
                                        aria-label="Создать занятие <?= str_replace('T',' ', $start) ?>"
                                        href="<?= esc($create($start, $slotEnd),'attr') ?>"></a>
                                <?php endfor; ?>
                            </div>
                            <?php if ($day->format('Y-m-d') === $now->format('Y-m-d')): ?>
                                <span class="schedule-now" style="--event-top:<?= (int) $now->format('G') * 60 + (int) $now->format('i') ?>" aria-hidden="true"></span>
                            <?php endif; ?>
                            <?php foreach ($data['timed'] as $item) { $event($item, true, $data['lanes']); } ?>
                            <?php if (!$data['timed']): ?><p class="schedule-empty muted">Свободно</p><?php endif; ?>
                        </section>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>

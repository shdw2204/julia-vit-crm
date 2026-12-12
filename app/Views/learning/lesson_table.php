<?php
use App\Libraries\Calendar\CalendarService;
use App\Libraries\Calendar\Schedule;
$topics = array_column($rows, null, 'node_key');
$editable = $teacher && $plan['archived_at'] === null;
$removeForm = 'plan-lesson-remove';
?>
<section class="lesson-sheet" data-lesson-sheet>
    <div class="lesson-sheet-tools" aria-label="Панель занятий">
        <?php if ($editable): ?>
            <a data-drawer-link class="button primary" href="<?= site_url($path . '/lessons/add') ?>">+ Занятие</a>
            <button class="button secondary" type="button" data-edit-selected hidden>Редактировать строку</button>
            <?php if ($lessonRows !== []): ?>
                <form id="<?= $removeForm ?>" data-drawer-form="Исключить выбранные занятия" method="post" action="<?= site_url($path . '/lessons/remove') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="assignment_revision" value="<?= (int) $plan['revision'] ?>">
                    <p>Выбранные занятия будут исключены из учебного плана. Расписание, история и списания сохранятся.</p>
                    <button class="button secondary" type="submit">Исключить</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
        <label>Поиск <input type="search" data-lesson-search placeholder="Тема или комментарий"></label>
        <label>Статус <select data-lesson-filter><option value="">Все</option>
            <?php foreach (array_diff_key(CalendarService::STATUSES, ['superseded'=>true]) as $key=>$label): ?>
                <option value="<?= esc($key, 'attr') ?>"><?= esc($label) ?></option>
            <?php endforeach; ?>
        </select></label>
        <label>Сортировка <select data-lesson-sort><option value="position">По плану</option><option value="date">По дате</option></select></label>
    </div>
    <?php if ($editable && $lessonRows !== []): ?>
        <label class="sheet-select-all"><input type="checkbox" data-lesson-select-all> Выбрать видимые строки</label>
    <?php endif; ?>
    <div class="plan-table-scroll lesson-sheet-scroll" tabindex="0" aria-label="Прокрутка таблицы занятий">
        <table aria-label="Занятия учебного плана">
            <thead><tr>
                <?php foreach (['№ занятия','Дата','Время','Тип','Раздел','Тема','Комментарий','Статус'] as $label): ?>
                    <th scope="col"><?= esc($label) ?></th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($lessonRows as $entry): ?>
                <?php
                $start = Schedule::fromUtc($entry['starts_at'], $zone);
                $end = Schedule::fromUtc($entry['ends_at'], $zone);
                $topic = $topics[$entry['node_key'] ?? ''] ?? null;
                ?>
                <tr data-lesson-row data-position="<?= (int) $entry['position'] ?>" data-date="<?= esc($entry['starts_at'],'attr') ?>" data-status="<?= esc($entry['status'],'attr') ?>">
                    <th scope="row">
                        <?php if ($editable): ?><input form="<?= $removeForm ?>" type="checkbox" name="lessons[]" value="<?= (int) $entry['id'] ?>" aria-label="Выбрать занятие <?= (int) $entry['position'] ?>"><?php endif; ?>
                        <?= (int) $entry['position'] ?>
                    </th>
                    <td><?= esc($start->format('d.m.Y')) ?></td>
                    <td><a data-drawer-link href="<?= site_url("$role/calendar/" . (int) $entry['id']) ?>"><?= esc($start->format('H:i') . '–' . $end->format('H:i')) ?></a></td>
                    <td><?= $entry['group_id'] === null ? 'Индивидуальное' : 'Групповое' ?></td>
                    <td><?= esc(($topic['section_title'] ?? '') ?: '—') ?></td>
                    <td>
                        <?php if ($topic !== null): ?><a data-drawer-link href="<?= site_url($path . '/topic/' . $topic['node_key']) ?>"><?= esc($topic['title']) ?></a>
                        <?php else: ?><?= esc($entry['title'] ?? '—') ?><?php endif; ?>
                        <?php if ($editable): ?><small><a data-row-edit data-drawer-link href="<?= site_url($path . '/lessons/' . (int) $entry['id'] . '/edit') ?>">Изменить строку</a></small><?php endif; ?>
                    </td>
                    <td><?= esc(($entry['teacher_comment'] ?? '') ?: '—') ?></td>
                    <td><span class="status-pill status-<?= esc($entry['status'],'attr') ?>"><?= esc(CalendarService::STATUSES[$entry['status']]) ?></span></td>
                </tr>
            <?php endforeach; ?>
            <tr data-lesson-empty <?= $lessonRows !== [] ? 'hidden' : '' ?>><td colspan="8"><?= $lessonRows === [] ? 'Занятия в план пока не добавлены.' : 'Нет занятий по выбранным условиям.' ?></td></tr>
            </tbody>
        </table>
    </div>
</section>

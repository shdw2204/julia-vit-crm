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
            <a data-drawer-link class="button secondary sheet-add" aria-label="+ Занятие" title="Добавить занятие" href="<?= site_url($path . '/lessons/add') ?>">+</a>
            <button class="button secondary sheet-edit" type="button" aria-label="Редактировать строку" title="Редактировать строку" data-edit-selected hidden>✎</button>
            <?php if ($lessonRows !== []): ?>
                <form id="<?= $removeForm ?>" data-drawer-form="Исключить выбранные занятия" method="post" action="<?= site_url($path . '/lessons/remove') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="assignment_revision" value="<?= (int) $plan['revision'] ?>">
                    <p>Выбранные занятия будут исключены из учебного плана. Расписание, история и списания сохранятся.</p>
                    <button class="button secondary" type="submit">Исключить</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
        <label class="sheet-search"><span class="sheet-field-label">Поиск</span><input type="search" data-lesson-search placeholder="Поиск по таблице"></label>
        <div class="sheet-filters"><label>Статус <select data-lesson-filter><option value="">Все</option>
            <?php foreach (array_diff_key(CalendarService::STATUSES, ['superseded'=>true]) as $key=>$label): ?>
                <option value="<?= esc($key, 'attr') ?>"><?= esc($label) ?></option>
            <?php endforeach; ?>
        </select></label>
        <label>Сортировка <select data-lesson-sort><option value="position">По плану</option><option value="date">По дате</option></select></label></div>
        <?php if ($teacher): ?><a class="button secondary sheet-export" href="<?= site_url($path . '/export') ?>" download>↓ Экспорт</a><?php endif; ?>
    </div>
    <div class="plan-table-scroll lesson-sheet-scroll" tabindex="0" aria-label="Прокрутка таблицы занятий">
        <table aria-label="Занятия учебного плана">
            <colgroup><col class="sheet-col-number"><col class="sheet-col-date"><col class="sheet-col-time"><col class="sheet-col-type"><col class="sheet-col-section"><col class="sheet-col-topic"><col class="sheet-col-comment"><col class="sheet-col-status"></colgroup>
            <thead><tr>
                <th scope="col"><?php if ($editable && $lessonRows !== []): ?><input type="checkbox" data-lesson-select-all aria-label="Выбрать видимые строки"><?php endif; ?>№ занятия</th>
                <?php foreach (['Дата','Время','Тип','Раздел','Тема','Комментарий','Статус'] as $label): ?>
                    <th scope="col"><?= esc($label) ?></th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($lessonRows as $entry): ?>
                <?php
                $start = Schedule::fromUtc($entry['starts_at'], $zone);
                $end = Schedule::fromUtc($entry['ends_at'], $zone);
                $topic = $topics[$entry['node_key'] ?? ''] ?? null;
                $allocated = json_decode($entry['topic_minutes'] ?? 'null',true) ?? [];
                ?>
                <tr data-lesson-row data-position="<?= (int) $entry['position'] ?>" data-date="<?= esc($entry['starts_at'],'attr') ?>" data-status="<?= esc($entry['status'],'attr') ?>">
                    <th scope="row">
                        <?php if ($editable): ?><input form="<?= $removeForm ?>" type="checkbox" name="lessons[]" value="<?= (int) $entry['id'] ?>" aria-label="Выбрать занятие <?= (int) $entry['position'] ?>"><?php endif; ?>
                        <?= (int) $entry['position'] ?>
                    </th>
                    <td><a data-drawer-link href="<?= site_url("$role/calendar/" . (int) $entry['id']) ?>" title="Открыть дату занятия"><?= esc($start->format('d.m.Y')) ?></a></td>
                    <td><a data-drawer-link href="<?= site_url("$role/calendar/" . (int) $entry['id']) ?>"><?= esc($start->format('H:i') . '–' . $end->format('H:i')) ?></a></td>
                    <td><?= $entry['group_id'] === null ? 'Индивидуальное' : 'Групповое' ?></td>
                    <td><?= esc(($topic['section_title'] ?? '') ?: '—') ?></td>
                    <td>
                        <?php if ($allocated !== []): ?>
                            <?php foreach ($allocated as $part): ?>
                                <?php if ($partTopic = $topics[$part['node']] ?? null): ?>
                                    <a class="sheet-topic" data-drawer-link href="<?= site_url($path . '/topic/' . $partTopic['node_key']) ?>"><?= esc($partTopic['title']) ?> · <?= (int) $part['minutes'] ?> мин</a>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php elseif ($topic !== null): ?><a data-drawer-link href="<?= site_url($path . '/topic/' . $topic['node_key']) ?>"><?= esc($topic['title']) ?></a>
                        <?php else: ?><?= esc($entry['title'] ?? '—') ?><?php endif; ?>

                    </td>
                    <td>
                        <?php if ($editable): ?>
                            <details class="sheet-comment">
                                <summary aria-label="Редактировать комментарий к занятию <?= (int) $entry['position'] ?>"><?= esc($entry['teacher_comment'] ?: '—') ?></summary>
                                <form data-plan-inline method="post" action="<?= site_url($path . '/lessons/edit') ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="entry_id" value="<?= (int) $entry['id'] ?>">
                                    <input type="hidden" name="assignment_revision" value="<?= (int) $plan['revision'] ?>">
                                    <input type="hidden" name="position" value="<?= (int) $entry['position'] ?>">
                                    <input type="hidden" name="node_key" value="<?= esc($topic['node_key'] ?? '', 'attr') ?>">
                                    <label>Комментарий <textarea name="teacher_comment" maxlength="500" rows="2"><?= esc($entry['teacher_comment']) ?></textarea></label>
                                    <button class="button secondary" type="submit">Сохранить</button>
                                    <p role="alert" hidden></p>
                                </form>
                            </details>
                            <a class="sheet-comment-mobile" data-drawer-link href="<?= site_url($path . '/lessons/' . (int) $entry['id'] . '/edit') ?>"><?= esc($entry['teacher_comment'] ?: '—') ?></a>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                    <td>
                        <?php if ($editable): ?><a data-drawer-link href="<?= site_url("$role/calendar/" . (int) $entry['id']) ?>" title="Открыть действия занятия"><?php endif; ?>
                        <span class="status-pill status-<?= esc($entry['status'],'attr') ?>"><?= esc(CalendarService::STATUSES[$entry['status']]) ?></span>
                        <?php if ($editable): ?>
                            </a>
                            <a class="sheet-row-edit" data-row-edit data-drawer-link href="<?= site_url($path . '/lessons/' . (int) $entry['id'] . '/edit') ?>"
                                aria-label="Изменить строку <?= (int) $entry['position'] ?>" title="Изменить строку">⋮⋮</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <tr data-lesson-empty <?= $lessonRows !== [] ? 'hidden' : '' ?>><td colspan="8"><?= $lessonRows === [] ? 'Занятия в план пока не добавлены.' : 'Нет занятий по выбранным условиям.' ?></td></tr>
            </tbody>
        </table>
    </div>
</section>

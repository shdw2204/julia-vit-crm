<?php
use App\Libraries\Calendar\CalendarService;
use App\Libraries\Calendar\Schedule;
$topics = array_column($rows, null, 'node_key');
$editable = $teacher && $plan['archived_at'] === null;
$removeForm = 'plan-lesson-remove';
$sheetSelect = static function (string $facet, bool $inHeader): void {
    $status = $facet === 'status';
    $label = $status ? 'Статус занятия' : 'Порядок занятий';
    ?>
    <<?= $inHeader ? 'span class="sheet-header-select"' : 'label' ?> title="<?= $label ?>">
        <?php if ($inHeader): ?>
            <?= view('layouts/icon', ['symbol'=>$status ? 'filter' : 'sort']) ?>
        <?php else: ?><?= $status ? 'Статус' : 'Сортировка' ?><?php endif; ?>
        <?php if ($status): ?>
            <select data-lesson-filter aria-label="<?= $label ?>">
                <option value="">Все</option><option value="pending">Без даты</option>
                <?php foreach (array_diff_key(CalendarService::STATUSES, ['superseded'=>true]) as $key=>$option): ?>
                    <option value="<?= esc($key,'attr') ?>"><?= esc($option) ?></option>
                <?php endforeach; ?>
            </select>
        <?php else: ?>
            <select data-lesson-sort aria-label="<?= $label ?>">
                <option value="position">По плану</option>
                <option value="date">По дате</option>
            </select>
        <?php endif; ?>
    </<?= $inHeader ? 'span' : 'label' ?>>
    <?php
};
?>
<section class="lesson-sheet<?= $teacher ? ' teacher-plan-sheet' : '' ?>" data-lesson-sheet>
    <div class="lesson-sheet-tools" aria-label="Панель занятий">
        <?php if ($editable): ?>
            <?php if ($lessonRows !== []): ?>
                <div class="sheet-remove">
                    <form id="<?= $removeForm ?>" data-drawer-form="Исключить выбранные занятия" method="post" action="<?= site_url($path . '/lessons/remove') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="assignment_revision" value="<?= (int) $plan['revision'] ?>">
                        <p>Выбранные занятия будут исключены из учебного плана. Расписание, история и списания сохранятся.</p>
                        <button class="button secondary" type="submit">Исключить</button>
                    </form>
                </div>
            <?php endif; ?>
            <button class="button secondary sheet-edit" type="button" aria-label="Редактировать строку" title="Редактировать строку" data-edit-selected hidden><?= view('layouts/icon', ['symbol'=>'edit']) ?></button>
            <a data-drawer-link class="button secondary sheet-add" aria-label="+ Занятие" title="Добавить занятие" href="<?= site_url($path . '/lessons/add') ?>">+</a>
        <?php endif; ?>
        <label class="sheet-search"><span class="sheet-field-label">Поиск</span><input type="search" data-lesson-search placeholder="Поиск по таблице"></label>
        <?php if (!$teacher): ?>
            <div class="sheet-filters"><?php $sheetSelect('status', false); $sheetSelect('date', false); ?></div>
        <?php endif; ?>
        <?php if ($teacher): ?>
            <a class="button secondary sheet-export" href="<?= site_url($path . '/export') ?>" download><?= view('layouts/icon', ['symbol'=>'download']) ?>Экспорт</a>
        <?php endif; ?>
    </div>
    <div class="plan-table-scroll lesson-sheet-scroll" tabindex="0" aria-label="Прокрутка таблицы занятий">
        <table <?php if ($teacher): ?>data-resize-plan="<?= (int)session('user_id') ?>-<?= (int)$plan['id'] ?>"<?php endif; ?> aria-label="Занятия учебного плана">
            <colgroup><col class="sheet-col-number"><col class="sheet-col-date"><col class="sheet-col-time"><col class="sheet-col-type"><col class="sheet-col-section"><col class="sheet-col-topic"><col class="sheet-col-comment"><col class="sheet-col-status"></colgroup>
            <thead><tr>
                <th scope="col" aria-label="№ занятия">
                    <?php if ($editable && $lessonRows !== []): ?><input type="checkbox" data-lesson-select-all aria-label="Выбрать видимые строки"><?php endif; ?>
                    <?= $teacher ? '<span>№<span class="sheet-field-label"> занятия</span></span>' : '№ занятия' ?>
                </th>
                <?php foreach (['Дата','Время','Тип','Раздел','Тема','Комментарий','Статус'] as $label): ?>
                    <th scope="col" aria-label="<?= esc($label,'attr') ?>">
                        <span class="sheet-header-cell">
                            <span><?= esc($label) ?></span>
                            <?php if ($teacher && $label === 'Дата'): $sheetSelect('date', true); endif; ?>
                            <?php if ($teacher && in_array($label, ['Тип','Раздел'], true)): ?>
                                <span class="sheet-header-select" title="Фильтр · <?= $label ?>">
                                    <?= view('layouts/icon', ['symbol'=>'filter']) ?>
                                    <select data-sheet-column="<?= $label === 'Тип' ? 3 : 4 ?>" aria-label="Фильтр · <?= $label ?>">
                                        <option value="">Все</option>
                                    </select>
                                </span>
                            <?php endif; ?>
                            <?php if ($teacher && $label === 'Статус'): $sheetSelect('status', true); endif; ?>
                        </span>
                    </th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($lessonRows as $entry): ?>
                <?php
                $movable = $editable && $entry['starts_at'] !== null && in_array($entry['status'], ['scheduled','conflict'], true);
                $pending = $entry['starts_at'] === null;
                $start = $pending ? null : Schedule::fromUtc($entry['starts_at'], $zone);
                $end = $pending ? null : Schedule::fromUtc($entry['ends_at'], $zone);
                $topic = $topics[$entry['node_key'] ?? ''] ?? null;
                $allocated = json_decode($entry['topic_minutes'] ?? 'null',true) ?? [];
                ?>
                <tr data-lesson-row data-position="<?= (int) $entry['position'] ?>" data-date="<?= esc($entry['starts_at'] ?? '9999','attr') ?>" data-status="<?= esc($entry['status'],'attr') ?>">
                    <th scope="row">
                        <?php if ($editable): ?><input form="<?= $removeForm ?>" type="checkbox" name="lessons[]" value="<?= (int) $entry['id'] ?>" aria-label="Выбрать занятие <?= (int) $entry['position'] ?>"><?php endif; ?>
                        <?= (int) $entry['position'] ?>
                    </th>
                    <?php if ($pending): ?>
                        <td><?php if ($editable): ?><a data-drawer-link href="<?= site_url($path.'/lessons/'.$entry['id'].'/edit') ?>">Привязать</a><?php else: ?>—<?php endif; ?></td><td>—</td>
                    <?php else: ?>
                    <td><a class="sheet-slot-link" <?php if ($movable): ?>data-slot="date" data-local="<?= $start->format('Y-m-d\TH:i') ?>"<?php endif; ?> data-drawer-link href="<?= site_url("$role/calendar/" . (int) $entry['id']) ?>" title="Открыть дату занятия">
                        <?= esc($start->format(\App\Libraries\System\TeacherDisplay::pattern('date'))) ?><?= $teacher ? view('layouts/icon', ['symbol'=>'calendar']) : '' ?>
                    </a></td>
                    <td><a class="sheet-slot-link" <?php if ($movable): ?>data-slot="time" data-local="<?= $start->format('Y-m-d\TH:i') ?>"<?php endif; ?> data-drawer-link href="<?= site_url("$role/calendar/" . (int) $entry['id']) ?>" title="<?= esc($start->format(\App\Libraries\System\TeacherDisplay::pattern('time')) . '–' . $end->format(\App\Libraries\System\TeacherDisplay::pattern('time')),'attr') ?>">
                        <?= esc($teacher ? $start->format(\App\Libraries\System\TeacherDisplay::pattern('time')) : $start->format(\App\Libraries\System\TeacherDisplay::pattern('time')) . '–' . $end->format(\App\Libraries\System\TeacherDisplay::pattern('time'))) ?><?= $teacher ? view('layouts/icon', ['symbol'=>'clock']) : '' ?>
                    </a></td>
                    <?php endif; ?>
                    <td><?= $entry['group_id'] === null ? 'Индивидуальное' : 'Групповое' ?></td>
                    <td><?php if ($editable): ?><a class="sheet-slot-link" data-drawer-link href="<?= site_url($path . '/lessons/' . (int) $entry['id'] . '/edit') ?>"><?php endif; ?>
                        <?= esc(($topic['section_title'] ?? '') ?: 'Без раздела') ?>
                        <?php if ($editable): ?><?= view('layouts/icon', ['symbol'=>'chevron']) ?></a><?php endif; ?></td>
                    <td>
                        <?php if ($editable): ?>
                            <details class="topic-cell">
                                <summary aria-label="Редактировать тему занятия <?= (int)$entry['position'] ?>"><?= esc($entry['free_topic'] ?: (!$allocated && !$topic ? ($entry['title'] ?: 'Без темы') : 'Изменить тему')) ?></summary>
                                <form data-plan-inline method="post" action="<?= site_url($path.'/lessons/edit') ?>">
                                    <?= csrf_field() ?>
                                    <?php foreach (['entry_id'=>$entry['id'],'assignment_revision'=>$plan['revision'],'note_revision'=>$entry['note_revision'],
                                        'position'=>$entry['position'],'node_key'=>$entry['node_key'],'keep_automatic'=>$entry['automatically_planned'],
                                        'teacher_comment'=>$entry['teacher_comment']] as $name=>$value): ?>
                                        <input type="hidden" name="<?= $name ?>" value="<?= esc((string)$value,'attr') ?>">
                                    <?php endforeach; ?>
                                    <label>Тема<textarea name="free_topic" maxlength="150"><?= esc($entry['free_topic']) ?></textarea></label>
                                    <button type="submit" class="button secondary">Сохранить</button>
                                    <button type="button" class="button secondary" data-cell-cancel>Отмена</button>
                                    <p role="alert" hidden></p>
                                </form>
                            </details>
                        <?php elseif ($entry['free_topic'] !== ''): ?><?= esc($entry['free_topic']) ?><?php endif; ?>
                        <?php if ($allocated !== []): ?>
                            <?php foreach ($allocated as $part): ?>
                                <?php if ($partTopic = $topics[$part['node']] ?? null): ?>
                                    <a class="sheet-topic" data-drawer-link href="<?= site_url($path . '/topic/' . $partTopic['node_key']) ?>"><?= esc($partTopic['title']) ?> · <?= (int) $part['minutes'] ?> мин</a>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php elseif ($topic !== null): ?><a data-drawer-link href="<?= site_url($path . '/topic/' . $topic['node_key']) ?>"><?= esc($topic['title']) ?></a>
                        <?php elseif (!$editable && !$entry['free_topic']): ?><?= esc($entry['title'] ?? '—') ?><?php endif; ?>

                    </td>
                    <td>
                        <?php if ($editable): ?>
                            <details class="sheet-comment">
                                <summary aria-label="Редактировать комментарий к занятию <?= (int) $entry['position'] ?>"><span><?= esc($entry["teacher_comment"]) ?></span></summary>
                                <form data-plan-inline method="post" action="<?= site_url($path . '/lessons/edit') ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="entry_id" value="<?= (int) $entry['id'] ?>">
                                    <input type="hidden" name="assignment_revision" value="<?= (int) $plan['revision'] ?>">
                                    <input type="hidden" name="note_revision" value="<?= (int)$entry['note_revision'] ?>">
                                    <input type="hidden" name="position" value="<?= (int) $entry['position'] ?>">
                                    <input type="hidden" name="node_key" value="<?= esc($topic['node_key'] ?? '', 'attr') ?>">
                                    <input type="hidden" name="keep_automatic" value="<?= (int) $entry['automatically_planned'] ?>">
                                    <button type="button" class="button secondary" data-cell-cancel>Отмена</button>
                                    <label>Комментарий <textarea name="teacher_comment" maxlength="500" rows="2"><?= esc($entry['teacher_comment']) ?></textarea></label>
                                    <button class="button secondary" type="submit">Сохранить</button>
                                    <p role="alert" hidden></p>
                                </form>
                            </details>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                    <td>
                        <?php if ($editable): ?><a <?php if ($movable): ?>data-slot="status" data-conduct="<?= (int)($entry['status']==='scheduled' && $end->getTimestamp()<=time()) ?>"<?php endif; ?> data-drawer-link href="<?= site_url($pending ? $path.'/lessons/'.$entry['id'].'/edit' : "$role/calendar/" . (int) $entry['id']) ?>" title="Открыть действия занятия"><?php endif; ?>
                        <span class="status-pill status-<?= esc($entry['status'],'attr') ?>" title="<?= esc((CalendarService::STATUSES[$entry['status']] ?? 'Без даты'),'attr') ?>"><?= esc($teacher && $entry['status'] === 'confirmed' ? 'Проведено' : (CalendarService::STATUSES[$entry['status']] ?? 'Без даты')) ?></span>
                        <?php if ($editable): ?>
                                <?= view('layouts/icon', ['symbol'=>'chevron']) ?>
                            </a>
                            <a class="sheet-row-edit" draggable="true" data-row-edit data-drawer-link href="<?= site_url($path . '/lessons/' . (int) $entry['id'] . '/edit') ?>"
                                aria-label="Изменить строку <?= (int) $entry['position'] ?>" title="Перетащите или нажмите для изменения"><?= view('layouts/icon', ['symbol'=>'grip']) ?></a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <tr data-lesson-empty <?= $lessonRows !== [] ? 'hidden' : '' ?>><td colspan="8"><?= $lessonRows === [] ? 'Занятия в план пока не добавлены.' : 'Нет занятий по выбранным условиям.' ?></td></tr>
            </tbody>
        </table>
    </div>
</section>


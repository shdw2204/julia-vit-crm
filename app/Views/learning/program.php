<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/progress.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
use App\Libraries\Calendar\Schedule;
use App\Libraries\Learning\LearningPrograms;
$path = 'teacher/learning/program/' . (int) $program['id'];
$editable = $program['archived_at'] === null && $version['published_at'] === null;
$labels = [1=>'Раздел',2=>'Тема',3=>'Подтема'];
$names = array_column($nodes,'title','node_key');
$revisionFields = static function () use ($version): void { ?>
    <input type="hidden" name="version_id" value="<?= (int) $version['id'] ?>">
    <input type="hidden" name="revision" value="<?= (int) $version['revision'] ?>">
<?php };
?>
<?php
// The service returns siblings in saved order. Keep children alongside their parent.
$children = [];
foreach ($nodes as $item) {
    $children[$item['parent_key'] ?? ''][] = $item;
}
$tree = [];
foreach ($children[''] ?? [] as $section) {
    $tree[] = [$section, $section['node_key']];
    foreach ($children[$section['node_key']] ?? [] as $topic) {
        $tree[] = [$topic, $section['node_key']];
        foreach ($children[$topic['node_key']] ?? [] as $subtopic) {
            $tree[] = [$subtopic, $section['node_key']];
        }
    }
}
?>
<div class="program-path">
    <a href="<?= site_url('teacher/learning') ?>">← Библиотека</a>
    <a href="<?= site_url('teacher/learning/plans') ?>?program=<?= (int) $program['id'] ?>">Назначения этой программы ↗</a>
</div>
<div class="program-summary">
    <div><h2><?= esc($version['title']) ?></h2>
        <small>Версия <?= (int) $version['number'] ?> · <?= $editable ? 'Черновик' : ($program['archived_at'] !== null ? 'Архив' : 'Опубликована') ?></small>
    </div>
    <div><strong><?= esc(LearningPrograms::LEVELS[$version['difficulty']]) ?></strong><small>Сложность · <?= (int) $version['duration_hours'] ?> ч.</small></div>
    <div><strong>Структура программы</strong><small>Разделов · <?= count($children[''] ?? []) ?>　 Тем · <?= count(array_filter($nodes,static fn($n)=>(int)$n['depth']===2)) ?>　 Подтем · <?= count(array_filter($nodes,static fn($n)=>(int)$n['depth']===3)) ?></small></div>
</div>
<?php if ($version['description'] !== ''): ?><p class="progress-note"><?= esc($version['description']) ?></p><?php endif; ?>
<?php if ($success = session()->getFlashdata('success')): ?><p role="status"><?= esc($success) ?></p><?php endif; ?>
<?php if ($error = session()->getFlashdata('error')): ?><p role="alert"><?= esc($error) ?></p><?php endif; ?>
<button type="button" class="program-menu-button" aria-expanded="false" aria-controls="program-actions">Действия с программой ▾</button>
<div class="program-actions" id="program-actions">
    <?php if ($editable): ?>
        <details><summary>Редактировать программу</summary>
            <form data-drawer-form="Редактировать программу" method="post" class="progress-form" action="<?= site_url("$path/metadata") ?>">
                <?= csrf_field() ?><?php $revisionFields(); ?>
                <?= view('learning/metadata',['data'=>$version,'choices'=>$choices]) ?>
                <button class="button secondary" type="submit">Сохранить программу</button>
            </form>
        </details>
        <form method="post" action="<?= site_url("$path/publish") ?>">
            <?= csrf_field() ?><?php $revisionFields(); ?>
            <button type="submit" class="button primary">Опубликовать версию <?= (int) $version['number'] ?></button>
        </form>
    <?php elseif ($program['archived_at'] === null): ?>
        <form data-drawer-form="Черновик следующей версии" method="post" action="<?= site_url("$path/draft") ?>">
            <?= csrf_field() ?><?php $revisionFields(); ?><button type="submit" class="button primary">Черновик следующей версии</button>
        </form>
    <?php endif; ?>
    <form data-drawer-form="Создать копию программы" method="post" action="<?= site_url("$path/copy") ?>">
        <?= csrf_field() ?><input name="request_key" type="hidden" value="<?= bin2hex(random_bytes(16)) ?>">
        <button type="submit" class="button secondary">Создать копию</button>
    </form>
    <?php if ($program['archived_at'] === null): ?>
        <details><summary>Архивирование</summary>
            <p>Новые назначения станут недоступны. Ученики сохранят доступ к уже назначенным планам.</p>
            <form method="post" action="<?= site_url("$path/archive") ?>">
                <?= csrf_field() ?><button type="submit" class="button secondary">Подтвердить архивирование</button>
            </form>
        </details>
    <?php endif; ?>
</div>
<div class="program-desk" data-program-desk>
    <nav class="program-index" aria-label="Разделы программы">
        <h3>Разделы программы</h3>
        <select data-part-picker aria-label="Раздел программы">
            <option value="">Все разделы</option>
            <?php foreach ($children[''] ?? [] as $section): ?>
                <option value="<?= esc($section['node_key'],'attr') ?>"><?= esc($section['title']) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="button" data-part="" aria-pressed="true">Все разделы <small><?= count($nodes) ?></small></button>
        <?php foreach ($children[''] ?? [] as $section): ?>
            <button type="button" data-part="<?= esc($section['node_key'],'attr') ?>" aria-pressed="false"><?= esc($section['title']) ?><small><?= count($children[$section['node_key']] ?? []) ?></small></button>
        <?php endforeach; ?>
    </nav>
    <div>
        <div class="program-tools">
            <?php if ($editable): ?>
            <div data-add-node>
        <form data-drawer-form="Добавить элемент" data-drawer-trigger="+ Добавить" method="post" class="progress-form" enctype="multipart/form-data" action="<?= site_url("$path/node") ?>">
            <?= csrf_field() ?><?php $revisionFields(); ?>
            <label>Место в программе <select name="parent_key">
                <option value="">Новый раздел</option>
                <?php foreach ($nodes as $node): ?>
                    <?php if ((int) $node['depth'] < 3): ?>
                        <option value="<?= esc($node['node_key'],'attr') ?>"><?= esc($labels[(int) $node['depth']] . ' «' . $node['title'] . '»') ?></option>
                    <?php endif; ?>
                <?php endforeach; ?>
            </select></label>
            <?= view('learning/node_fields',['node'=>[]]) ?>
            <button class="button primary" type="submit">Добавить элемент</button>
        </form>

            </div>
            <?php endif; ?>
            <button type="button" data-fold>Свернуть темы</button>
            <input type="search" data-find-node aria-label="Поиск по структуре" placeholder="Поиск по таблице">
            <select data-activity aria-label="Активность"><option value="">Все статусы</option><option value="1">Активные</option><option value="0">Неактивные</option></select>
            <button type="button" data-export>Экспорт CSV</button>
        </div>
        <div class="program-scroll">
            <table aria-label="Структура программы">
            <thead><tr><th><input type="checkbox" data-mark-all aria-label="Выбрать видимые строки"></th>
            <th><button type="button" data-sort="position" title="Порядок внутри раздела">№ ↕</button></th>
            <th><button type="button" data-sort="title">Тема / подтема ↕</button></th>
            <th>Учебная цель</th><th>Мин.</th><th>Материалы</th><th>Статус</th><th>Действия</th></tr></thead>
            <tbody>
            <?php foreach ($tree as [$node,$rootKey]): ?>
            <?php $key = $node['node_key']; $level = (int) $node['depth']; ?>
            <tr data-node="<?= esc($key,'attr') ?>" data-level="<?= $level ?>" data-parent="<?= esc($node['parent_key'] ?? '','attr') ?>"
                data-root="<?= esc($rootKey,'attr') ?>" data-active="<?= (int) $node['active'] ?>">
                <td><input type="checkbox" data-mark aria-label="Выбрать <?= esc($node['title'],'attr') ?>"></td>
                <td><span data-value="position"><?= (int) $node['position'] ?></span></td>
                <td><div class="node-name">
                    <?php if (!empty($children[$key])): ?><button type="button" data-toggle-node aria-expanded="true" aria-label="Вложенные темы">▾</button><?php endif; ?>
                    <span data-value="title"><?= esc($node['title']) ?></span>
                </div></td>
                <td><span data-value="goal"><?= esc($node['goal']) ?></span></td>
                <td><span data-value="duration_minutes"><?= (int) $node['duration_minutes'] ?></span></td>
                <td>
                    <?php if ($node['material_url']): ?><a href="<?= esc($node['material_url'],'attr') ?>" target="_blank" rel="noopener noreferrer">Ссылка ↗</a><?php endif; ?>
                    <?php foreach ($files[$key] ?? [] as $file): ?>
                        <a href="<?= site_url("$path/file/" . (int) $file['id']) ?>"><?= esc($file['display_name']) ?></a>
                    <?php endforeach; ?>
                    <?php if (!$node['material_url'] && empty($files[$key])): ?>—<?php endif; ?>
                </td>
                <td><span class="node-status"><?= $node['active'] ? 'Активен' : 'Неактивен' ?></span></td>
                <td>
                <?php if ($node['description'] || $node['expected']): ?>
                    <details><summary>Содержание</summary><p><?= esc($node['description']) ?></p><p><?= esc($node['expected']) ?></p></details>
                <?php endif; ?>
                <?php if ($editable): ?>
                    <button type="button" data-grip draggable="true" title="Перетащите в пределах одного уровня" aria-label="Переместить строку">⠿</button>
                <details><summary>Редактировать элемент</summary>
                    <form data-drawer-form="Редактировать элемент" data-drawer-trigger="Изменить" method="post" class="progress-form" enctype="multipart/form-data" action="<?= site_url("$path/node") ?>">
                        <?= csrf_field() ?><?php $revisionFields(); ?>
                        <input type="hidden" name="node_key" value="<?= esc($node['node_key'],'attr') ?>">
                        <?= view('learning/node_fields',['node'=>$node]) ?>
                        <button class="button secondary" type="submit">Сохранить элемент</button>
                    </form>
                </details>
            <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody></table>
        </div>
        <p class="module-empty" data-no-nodes <?= $nodes ? 'hidden' : '' ?>>Разделов и тем пока нет.</p>
    </div>
</div>
<?php if ($published !== null && $program['archived_at'] === null): ?>
    <details class="panel program-more">
        <summary>Назначить опубликованную версию <?= (int) $published['number'] ?></summary>
        <?= view('learning/assignment_fields', compact('targets','path')) ?>
    </details>
<?php endif; ?>
<details class="panel program-more"><summary>История программы</summary>
    <?php $actions = ['created'=>'Создана','copied'=>'Создана копия','archived'=>'Архивирована','new_version'=>'Создан новый черновик',
        'published'=>'Опубликована','metadata'=>'Обновлены данные программы','structure'=>'Изменена структура']; ?>
    <ul><?php foreach ($history as $event): ?>
        <li><?= esc($actions[$event['action']] ?? $event['action']) ?> · <?= esc(Schedule::fromUtc($event['occurred_at'],$zone)->format('d.m.Y H:i')) ?></li>
    <?php endforeach; ?></ul>
</details>
<?= $this->endSection() ?>

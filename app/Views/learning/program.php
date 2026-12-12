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
<section class="panel progress-screen">
    <p><a href="<?= site_url('teacher/learning') ?>">Библиотека</a> ·
        <a href="<?= site_url('teacher/learning/plans') ?>?program=<?= (int) $program['id'] ?>">Назначения этой программы</a></p>
    <h2><?= esc($version['title']) ?></h2>
    <p>Версия <?= (int) $version['number'] ?> · <?= $editable ? 'Черновик' : ($program['archived_at'] !== null ? 'Архив' : 'Опубликована') ?>
        · <?= esc(LearningPrograms::LEVELS[$version['difficulty']]) ?> · <?= (int) $version['duration_hours'] ?> ч.</p>
    <p class="progress-note"><?= esc($version['description']) ?></p>
    <?php if ($success = session()->getFlashdata('success')): ?><p role="status"><?= esc($success) ?></p><?php endif; ?>
    <?php if ($error = session()->getFlashdata('error')): ?><p role="alert"><?= esc($error) ?></p><?php endif; ?>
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
</section>
<section class="panel progress-screen">
    <h2>Структура программы</h2>
    <?php if ($nodes === []): ?><p>Разделов и тем пока нет.</p><?php endif; ?>
    <?php foreach ($nodes as $node): ?>
        <article class="card">
            <h3><?= esc($labels[(int) $node['depth']] . ' · ' . $node['title']) ?></h3>
            <p>Порядок <?= (int) $node['position'] ?><?= $node['parent_key'] === null ? '' : ' · ' . esc($names[$node['parent_key']]) ?>
                <?= $node['active'] ? '' : ' · Неактивен' ?></p>
            <?php foreach ($files[$node['node_key']] ?? [] as $file): ?>
                <p><a href="<?= site_url("$path/file/" . (int) $file['id']) ?>"><?= esc($file['display_name']) ?></a></p>
            <?php endforeach; ?>
            <?php if ($editable): ?>
                <details><summary>Редактировать элемент</summary>
                    <form data-drawer-form="Редактировать раздел" method="post" class="progress-form" enctype="multipart/form-data" action="<?= site_url("$path/node") ?>">
                        <?= csrf_field() ?><?php $revisionFields(); ?>
                        <input type="hidden" name="node_key" value="<?= esc($node['node_key'],'attr') ?>">
                        <?= view('learning/node_fields',['node'=>$node]) ?>
                        <button class="button secondary" type="submit">Сохранить элемент</button>
                    </form>
                </details>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    <?php if ($editable): ?>
        <h3>Добавить раздел, тему или подтему</h3>
        <form data-drawer-form="Добавить раздел" method="post" class="progress-form" enctype="multipart/form-data" action="<?= site_url("$path/node") ?>">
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
    <?php endif; ?>
</section>
<?php if ($published !== null && $program['archived_at'] === null): ?>
    <section class="panel progress-screen">
        <h2>Назначить опубликованную версию <?= (int) $published['number'] ?></h2>
        <?php $students = array_column($targets['preparations'],'full_name','student_id'); ?>
        <?php if ($students === []): ?><p>Нет подходящих активных подготовок.</p><?php endif; ?>
        <?php foreach (['student'=>'Ученику','preparation'=>'Подготовке','group'=>'Группе'] as $kind=>$label): ?>
            <details><summary><?= esc($label) ?></summary>
                <form data-drawer-form="Назначить план" method="post" class="progress-form" action="<?= site_url("$path/assign") ?>">
                    <?= csrf_field() ?><input type="hidden" name="target_type" value="<?= esc($kind,'attr') ?>">
                    <label>Получатель <select name="<?= esc($kind,'attr') ?>_id" required>
                        <option value="">Выберите</option>
                        <?php if ($kind === 'student'): ?>
                            <?php foreach ($students as $id=>$name): ?><option value="<?= (int) $id ?>"><?= esc($name) ?></option><?php endforeach; ?>
                        <?php else: ?>
                            <?php foreach ($targets[$kind === 'group' ? 'groups' : 'preparations'] as $item): ?>
                                <option value="<?= (int) $item['id'] ?>"><?= esc($item['name'] ?? ($item['full_name'] . ' · №' . $item['id'])) ?></option>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </select></label>
                    <label>Дата начала <input type="date" name="start_date"></label>
                    <label>Целевая дата завершения <input type="date" name="target_date"></label>
                    <button class="button secondary" type="submit">Назначить</button>
                </form>
            </details>
        <?php endforeach; ?>
    </section>
<?php endif; ?>
<section class="panel progress-screen">
    <h2>История программы</h2>
    <?php $actions = ['created'=>'Создана','copied'=>'Создана копия','archived'=>'Архивирована','new_version'=>'Создан новый черновик',
        'published'=>'Опубликована','metadata'=>'Обновлены данные программы','structure'=>'Изменена структура']; ?>
    <ul><?php foreach ($history as $event): ?>
        <li><?= esc($actions[$event['action']] ?? $event['action']) ?> · <?= esc(Schedule::fromUtc($event['occurred_at'],$zone)->format('d.m.Y H:i')) ?></li>
    <?php endforeach; ?></ul>
</section>
<?= $this->endSection() ?>

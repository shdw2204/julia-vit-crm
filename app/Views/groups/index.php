<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?= $this->include('groups/messages') ?>
<div class="page-head">
    <h2>Учебные группы</h2>
    <a data-drawer-link class="button primary" href="<?= site_url('teacher/groups/create') ?>">+ Создать группу</a>
</div>
<form class="filter-bar" method="get">
    <input type="search" name="q" aria-label="Поиск групп" placeholder="Группа, предмет или направление" value="<?= esc($q, 'attr') ?>">
    <select name="status" aria-label="Статус группы">
        <option value="">Все статусы</option>
        <?php foreach ($states as $key => $label): ?>
            <option value="<?= $key ?>" <?= $key === $status ? 'selected' : '' ?>><?= esc($label) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="button secondary">Найти</button>
    <?php if ($q !== '' || $status !== ''): ?><a href="<?= site_url('teacher/groups') ?>">Сбросить</a><?php endif; ?>
</form>
<div class="group-grid">
    <?php foreach ($groups as $group): ?>
        <a class="panel group-tile" href="<?= site_url('teacher/groups/' . $group['id']) ?>">
            <div class="page-head">
                <span class="group-icon" style="--group-color:<?= esc($group['color'] ?: '#8369bf','attr') ?>"><?= view('layouts/icon', ['symbol'=>'groups']) ?></span>
                <span class="status-pill status-<?= esc($group['status']) ?>"><?= $states[$group['status']] ?></span>
            </div>
            <h3><?= esc($group['name']) ?></h3>
            <p class="muted"><?= esc($group['subject']) ?> · <?= esc($group['direction']) ?> · <?= (int) $group['exam_year'] ?></p>
            <div class="capacity"><span>Участники</span><strong><?= (int) $group['enrolled'] ?><?= $group['max_members'] ? ' из ' . (int) $group['max_members'] : '' ?></strong></div>
            <?php if ($group['max_members']): ?><progress aria-label="Заполнение группы" max="<?= (int) $group['max_members'] ?>" value="<?= (int) $group['enrolled'] ?>"></progress><?php endif; ?>
        </a>
    <?php endforeach; ?>
</div>
<?php if (! $groups): ?>
    <section class="panel empty-state">
        <h3><?= $q !== '' || $status !== '' || $pager->number > 1 ? 'Группы не найдены' : 'Создайте первую группу' ?></h3>
        <p>Учеников можно добавить после создания группы.</p>
    </section>
<?php endif; ?>
<?= view('layouts/list_page', ['pager'=>$pager,'path'=>'teacher/groups','filters'=>compact('q','status')]) ?>
<?= $this->endSection() ?>

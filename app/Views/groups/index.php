<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?= $this->include('groups/messages') ?>
<div class="page-head">
    <h2>Учебные группы</h2>
    <a data-drawer-link class="button primary" href="<?= site_url('teacher/groups/create') ?>">+ Создать группу</a>
</div>
<nav class="tabs directory-tabs" aria-label="Статус групп">
<?php foreach (['current'=>'Текущие','archived'=>'Архив'] as $key=>$name): ?><a <?= $status===$key?'aria-current="page"':'' ?> href="<?= esc(site_url('teacher/groups').'?'.http_build_query(['status'=>$key,'q'=>$q,'sort'=>$sort,'subject'=>$subject,'direction'=>$direction]),'attr') ?>"><?= $name ?> · <?= (int)($counts[$key]??0) ?></a><?php endforeach; ?>
</nav>
<form class="filter-bar" method="get">
    <input type="search" name="q" aria-label="Поиск групп" placeholder="Группа, предмет или направление" value="<?= esc($q, 'attr') ?>">
    <select name="status" aria-label="Статус группы">
        <option value="">Все статусы</option><option value="current" <?= $status==='current'?'selected':'' ?>>Не в архиве</option>
        <?php foreach ($states as $key => $label): ?>
            <option value="<?= $key ?>" <?= $key === $status ? 'selected' : '' ?>><?= esc($label) ?></option>
        <?php endforeach; ?>
    </select>
    <?php foreach (['subject'=>'Предмет','direction'=>'Направление'] as $key=>$name): ?>
<select name="<?= $key ?>" aria-label="<?= $name ?>"><option value="">Все · <?= $name ?></option><?php foreach (array_column($pairs,$key,$key.'_id') as $id=>$caption): ?><option value="<?= (int)$id ?>" <?= (int)$id===$$key?'selected':'' ?>><?= esc($caption) ?></option><?php endforeach; ?></select><?php endforeach; ?>
<select name="sort" aria-label="Порядок групп"><option value="asc" <?= $sort==='asc'?'selected':'' ?>>А–Я</option><option value="desc" <?= $sort==='desc'?'selected':'' ?>>Я–А</option></select>
<button class="button secondary">Найти</button>
    <?php if ($q !== '' || $status !== ''): ?><a href="<?= site_url('teacher/groups') ?>">Сбросить</a><?php endif; ?>
</form>
<div class="group-grid">
    <?php foreach ($groups as $group): ?>
        <article class="panel group-tile" data-object-row>
            <div class="page-head">
                <span class="group-icon" style="--group-color:<?= esc($group['color'] ?: '#8369bf','attr') ?>"><?= view('layouts/icon', ['symbol'=>'groups']) ?></span>
                <span class="status-pill status-<?= esc($group['status']) ?>"><?= $states[$group['status']] ?></span>
            </div>
            <h3><a data-object-primary href="<?= site_url('teacher/groups/' . $group['id']) ?>"><?= esc($group['name']) ?></a></h3>
            <p class="muted"><?= esc($group['subject']) ?> · <?= esc($group['direction']) ?> · <?= (int) $group['exam_year'] ?></p>
            <?php if (!empty($group['school_grades'])): ?><small>Классы участников: <?= esc($group['school_grades']) ?></small><?php endif; ?><div class="capacity"><span>Участники</span><strong><?= (int) $group['enrolled'] ?><?= $group['max_members'] ? ' из ' . (int) $group['max_members'] : '' ?></strong></div>
            <?php if ($group['max_members']): ?><progress aria-label="Заполнение группы" max="<?= (int) $group['max_members'] ?>" value="<?= (int) $group['enrolled'] ?>"></progress><?php endif; ?>
            <a data-drawer-link class="button secondary" href="<?= site_url('teacher/groups/' . $group['id'].'/edit') ?>">Изменить статус</a>
        </article>
    <?php endforeach; ?>
</div>
<?php if (! $groups): ?>
    <section class="panel empty-state">
        <h3><?= $q !== '' || $status !== '' || $pager->number > 1 ? 'Группы не найдены' : 'Создайте первую группу' ?></h3>
        <p>Учеников можно добавить после создания группы.</p>
    </section>
<?php endif; ?>
<?= view('layouts/list_page', ['pager'=>$pager,'path'=>'teacher/groups','filters'=>compact('q','status','sort','subject','direction')]) ?>
<?= $this->endSection() ?>


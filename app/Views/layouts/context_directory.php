<?php $people = $path === 'teacher/students'; ?>
<nav aria-label="<?= esc($label,'attr') ?>" class="roster">
    <form method="get" action="<?= site_url($path) ?>">
        <input type="search" name="q" aria-label="Поиск по списку" placeholder="<?= $people ? 'Поиск по ученикам' : 'Поиск по группам' ?>">
        <a data-drawer-link class="button primary" href="<?= site_url($path.'/create') ?>">＋ Добавить</a>
        <div class="roster-filters">
            <?php foreach (['subject'=>'Все предметы','direction'=>'Все направления'] as $key=>$caption): ?>
                <select data-facet="<?= $key ?>" aria-label="<?= $caption ?>"><option value=""><?= $caption ?></option></select>
            <?php endforeach; ?>
            <button type="button" class="button secondary" data-flip aria-label="Изменить порядок списка"><?= view('layouts/icon',['symbol'=>'sort']) ?></button>
        </div>
    </form>
    <?php if ($people): ?>
        <div class="roster-tabs">
            <a href="<?= site_url($path) ?>?status=active">Активные</a>
            <a href="<?= site_url($path) ?>?status=archived">Архив</a>
        </div>
    <?php endif; ?>
    <ul>
        <?php foreach ($items as $item): ?>
            <li data-object-row data-pairs="<?= esc(json_encode($item['pairs'] ?? [[$item['subject'] ?? '',$item['direction'] ?? '']],JSON_UNESCAPED_UNICODE),'attr') ?>"
                <?= $current === (int)$item['id'] ? 'aria-current="page"' : '' ?>>
                <span class="roster-face"><?= $people ? esc(mb_strtoupper(mb_substr($item['name'],0,1))) : view('layouts/icon',['symbol'=>'groups']) ?></span>
                <div><a data-object-primary href="<?= site_url($path.'/'.(int)$item['id']) ?>"><?= esc($item['name']) ?></a>
                <small><?= $people ? esc(implode(' · ', $item['pairs'][0] ?? [])) : 'Участников · '.(int)$item['enrolled'] ?></small></div>
            </li>
        <?php endforeach; ?>
    </ul>
    <a class="small-link" href="<?= site_url($path) ?>?list=1">Открыть весь список</a>
</nav>

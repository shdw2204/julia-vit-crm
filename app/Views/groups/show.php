<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php
$path = 'teacher/groups/' . (int) $group['id'];
$zone = \App\Libraries\UserTimeZone::forUser(db_connect(), (int) session('user_id'));
$local = static fn ($value) => \App\Libraries\Calendar\Schedule::fromUtc($value,$zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'));
$open = in_array($group['status'], ['forming','active'], true);
$full = $group['max_members'] !== null && $group['enrolled'] >= $group['max_members'];
?>
<?= $this->include('groups/messages') ?>


<div class="reference-directory">
    <aside class="card reference-directory-nav">
        <?= view('layouts/context_directory', ['items'=>$directory,'current'=>(int) $group['id'],
            'label'=>'Группы','path'=>'teacher/groups','counts'=>$directoryCounts,'directoryStatus'=>$group['status']==='archived'?'archived':'current']) ?>
    </aside>
    <div class="reference-directory-content">
<section class="record-head">
    <div><div class="record-face"><?= view('layouts/icon',['symbol'=>'groups']) ?></div>
        <small>Участников · <?= (int)$group['enrolled'] ?></small></div>
    <div class="record-data">
        <div class="record-title">
            <h2><?= esc($group['name']) ?></h2>
            <input type="search" data-find-member placeholder="Поиск по ученикам" aria-label="Поиск в составе на странице">
            <a class="button primary" data-drawer-link href="<?= site_url('teacher/preparations/create') ?>">＋ Добавить подготовку</a>
            <a data-drawer-link class="button secondary record-edit" aria-label="Редактировать" title="Редактировать" href="<?= site_url($path.'/edit') ?>"><?= view('layouts/icon',['symbol'=>'edit']) ?></a>
        </div>
        <div class="record-split">
            <div><b><?= esc($group['subject']) ?> · <?= esc($group['direction']) ?> · <?= (int)$group['exam_year'] ?></b>
                <p><?= esc($states[$group['status']]) ?></p><small>Преподаватель · <?= esc($group['teacher']) ?></small></div>
            <div><b>Ученики</b><div class="member-chips">
                <?php foreach ($members as $member): if ($member['status'] !== 'active') continue; ?>
                    <a href="<?= site_url('teacher/students/'.(int)$member['student_id']) ?>"><?= esc($member['full_name']) ?></a>
                <?php endforeach; ?>
            </div></div>
        </div>
    </div>
</section>
<section class="panel">
    <div class="page-head"><h3>Успехи группы</h3><a class="button secondary" href="<?= site_url('teacher/progress').'?group='.(int)$group['id'] ?>">Журнал результатов</a></div>
    <?= view('progress/card_chart',['chart'=>$chart,'groupChart'=>true]) ?>
    <?= view('finance/card_metrics',compact('finance','income','receiptOptions')+[
        'financeNote'=>'Баланс и доступные занятия текущего состава. Доход — списания и возвраты по занятиям именно этой группы.',
    ]) ?>
</section>
<details class="group-management" <?= $q !== '' || $pick->number>1 || $pager->number>1 || $targetPage->number>1 ? 'open':'' ?>><summary>Состав, история участия и действия</summary>
<div class="group-links">
    <nav class="tabs" aria-label="Связанные разделы">
        <a href="<?= site_url('teacher/analytics/group/' . $group['id']) ?>">Аналитика</a>
        <a href="<?= site_url('teacher/calendar') ?>?group=<?= (int) $group['id'] ?>">Расписание</a>
        <a href="<?= site_url('teacher/learning/plans') ?>?group=<?= (int) $group['id'] ?>">Учебные планы</a>
    </nav>
</div>
<div class="group-detail">
<section class="panel">
    <h2>Состав · <?= (int) $group['enrolled'] ?><?= $group['max_members'] ? ' из ' . (int) $group['max_members'] : '' ?></h2>
    <?php if (! $members): ?><p class="muted">Участников пока нет.</p><?php endif; ?>
    <?php foreach ($members as $member): ?>
        <?php $memberPath = $path . '/members/' . $member['id']; ?>
        <article class="member-row">
            <h3><a href="<?= site_url('teacher/students/' . $member['student_id']) ?>"><?= esc($member['full_name']) ?></a></h3>
            <p class="muted"><?= $local($member['joined_at']) ?> — <?= $member['left_at'] ? $local($member['left_at']) : 'по настоящее время' ?></p>
            <a href="<?= site_url('teacher/preparations/' . $member['preparation_id']) ?>">Подготовка №<?= (int) $member['preparation_id'] ?></a>
            <?php if ($member['status'] === 'active'): ?>
                <small class="muted"> · <?= (int)($balances[$member['preparation_id']]['lessons'] ?? 0) ?> зан. · Баланс <?= esc(\App\Libraries\Finance\Money::label($balances[$member['preparation_id']]['cents'] ?? 0)) ?></small>
                <details><summary>Изменить участие</summary>
                    <?php if ($destinations && $member['card_status'] === 'active' && $member['prep_status'] === 'active'): ?>
                        <form data-drawer-form="Перевести ученика" class="inline-actions" method="post" action="<?= site_url($memberPath . '/move') ?>">
                            <?= csrf_field() ?>
                            <select required name="target_group_id" aria-label="Новая группа">
                                <option value="">Выберите группу</option>
                                <?php foreach ($destinations as $target): ?>
                                    <option value="<?= (int) $target['id'] ?>"><?= esc($target['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button class="button secondary">Перевести</button>
                        </form>
                        <small>При переводе баланс остаётся на подготовке ученика.</small>
                    <?php endif; ?>
                    <form method="post" action="<?= site_url($memberPath . '/end') ?>">
                        <?= csrf_field() ?><button class="button danger">Завершить участие</button>
                    </form>
                </details>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    <?= view('layouts/list_page', ['pager'=>$pager,'path'=>$path,'pageKey'=>'page','filters'=>['q'=>$q,'dest'=>$targetPage->number]]) ?>
    <?php if ($targetPage->hasNext() || $targetPage->number > 1): ?>
        <h3>Группы для перевода</h3>
        <?= view('layouts/list_page', ['pager'=>$targetPage,'path'=>$path,'pageKey'=>'dest','filters'=>['page'=>$pager->number]]) ?>
    <?php endif; ?>
</section>
<details class="panel details-panel" <?= $q !== '' || $pick->number > 1 ? 'open' : '' ?>>
    <summary>Добавить ученика</summary>
    <?php if (! $open || $full): ?>
        <p><?= $full ? 'Свободных мест нет.' : 'Чтобы добавить ученика, откройте набор или возобновите занятия.' ?></p>
    <?php else: ?>
        <p class="muted">Подходят активные групповые подготовки по тому же предмету, направлению и году.</p>
        <form class="inline-actions" method="get">
            <input type="search" name="q" value="<?= esc($q,'attr') ?>" aria-label="Найти ученика" placeholder="Имя ученика">
            <button class="button secondary">Найти</button>
        </form>
        <?php foreach ($candidates as $candidate): ?>
            <form data-drawer-form="Добавить в группу" data-drawer-trigger="Добавить <?= esc($candidate['full_name'], 'attr') ?>" class="candidate" method="post" action="<?= site_url($path . '/members') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="preparation_id" value="<?= (int) $candidate['id'] ?>">
                <span><?= esc($candidate['full_name']) ?></span><button class="button primary">Добавить</button>
            </form>
        <?php endforeach; ?>
        <?php if (! $candidates): ?><p>Подходящих подготовок не найдено.</p><?php endif; ?>
        <?= view('layouts/list_page', ['pager'=>$pick,'path'=>$path,'pageKey'=>'pick','filters'=>['q'=>$q]]) ?>
        <a data-drawer-link class="small-link" href="<?= site_url('teacher/preparations/create') ?>">+ Новая подготовка</a>
    <?php endif; ?>
</details>
</div>
</details>
</div>
</div>
<?= $this->endSection() ?>


<?= $this->extend('layouts/main') ?><?= $this->section('content') ?>
<?php if(!empty($success)): ?><div class="notice success"><?= esc($success) ?></div><?php endif; ?><?php if(!empty($error)): ?><div class="notice error"><?= esc($error) ?></div><?php endif; ?>
<div class="page-head"><div><a class="small-link" href="<?= site_url('teacher/preparations') ?>">← Все подготовки</a><h2><?= esc($preparation['full_name']) ?> · <?= esc($preparation['subject_name']) ?></h2><p class="muted"><?= esc($preparation['direction_name']) ?> · <?= (int)$preparation['exam_year'] ?> · <?= $preparation['format']==='individual'?'Индивидуально':'Групповая' ?></p></div>
<div class="head-actions"><nav class="related-pages" aria-label="Связанные разделы"><a class="button secondary" href="<?= site_url('teacher/groups') ?>">Все группы</a><a class="button secondary" href="<?= site_url('teacher/analytics/preparation/' . (int) $preparation['id']) ?>">Аналитика</a><a class="button secondary" href="<?= site_url('teacher/learning/plans') ?>?preparation=<?= (int) $preparation['id'] ?>">Учебные планы</a><a class="button secondary" href="<?= site_url('teacher/feedback') ?>?preparation=<?= (int) $preparation['id'] ?>">Обратная связь</a><a class="button secondary" href="<?= site_url('teacher/progress/student/' . (int) $preparation['student_id']) ?>?preparation=<?= (int) $preparation['id'] ?>">Успеваемость</a><a class="button secondary" href="<?= site_url('teacher/students/'.$preparation['student_id']) ?>">Карточка ученика</a></nav><form data-drawer-form="Изменить статус" method="post" action="<?= site_url('teacher/preparations/'.$preparation['id'].'/status') ?>"><?= csrf_field() ?><select name="status" aria-label="Статус подготовки"><?php foreach(['active'=>'Активная','paused'=>'Приостановлена','completed'=>'Завершена','archived'=>'Архивная'] as $k=>$v): ?><option value="<?= $k ?>" <?= $preparation['status']===$k?'selected':'' ?>><?= $v ?></option><?php endforeach; ?></select><button class="button secondary">Изменить статус</button></form></div></div>
<section class="panel"><div class="panel-head"><h3>Параметры подготовки ученика</h3><a data-drawer-link class="button secondary" href="<?= site_url('teacher/preparations/'.$preparation['id'].'/terms') ?>">Условия и расписание</a><span class="status-pill"><?= esc($preparation['status']) ?></span></div><div class="details-grid">
<div><dt>Ученик</dt><dd><?= esc($preparation['full_name']) ?></dd></div><div><dt>Предмет</dt><dd><?= esc($preparation['subject_name']) ?></dd></div><div><dt>Направление</dt><dd><?= esc($preparation['direction_name']) ?></dd></div><div><dt>Год экзамена</dt><dd><?= (int)$preparation['exam_year'] ?></dd></div><div><dt>Формат</dt><dd><?= $preparation['format']==='individual'?'Индивидуальный':'Групповой' ?></dd></div><div><dt>Дата начала</dt><dd><?= esc($preparation['started_at']??'Не указана') ?></dd></div><div><dt>Остаток</dt><dd><?= (int)($balance['lessons'] ?? 0) ?> зан. · <?= esc(\App\Libraries\Finance\Money::label($balance['cents'] ?? 0)) ?></dd></div></div></section>
<section class="panel"><?= view('finance/card_metrics',[
    'finance'=>$balance,'income'=>$income,'receiptOptions'=>$receiptOptions,'selectedPreparation'=>(int)$preparation['id']
]) ?></section>

<?= view('progress/goals',['teacher'=>true,'goalPrep'=>$preparation,'goalHistory'=>$goalHistory,'goalZone'=>$goalZone]) ?>

<?php if($preparation['format']==='group'): ?>
<section class="panel"><div class="panel-head"><div><h3>Общие группы потока</h3><p class="muted">Группа общая для нескольких учеников с одинаковым предметом, направлением и годом экзамена.</p></div></div>
<form data-drawer-form="Создать группу" method="post" action="<?= site_url('teacher/preparations/'.$preparation['id'].'/groups') ?>" class="inline-create"><?= csrf_field() ?><input name="name" required maxlength="150" placeholder="Название группы"><input type="color" name="color" value="#6476D9" aria-label="Цвет"><input type="number" name="max_members" min="1" placeholder="Лимит (необязательно)"><button class="button primary">Создать группу</button></form>
<?php if ($pick->number > 1 || $pick->hasNext()): ?>
<h4>Выбор ученика</h4>
<?= view('layouts/list_page',['pager'=>$pick,'path'=>'teacher/preparations/'.(int)$preparation['id'],
    'pageKey'=>'pick','filters'=>['groups'=>$groupPage->number,'members'=>$memberPage->number,'pick'=>$pick->number,'dest'=>$dest->number]]) ?>
<?php endif; ?>
<?php if(empty($groups)): ?><p class="muted">Групп для этого предмета, направления и года пока нет.</p><?php endif; ?>
<?php foreach($groups as $g): ?><div class="group-card"><div class="group-card-head"><span class="subject-dot" style="background:<?= esc($g['color']??'#777777') ?>"></span><a href="<?= site_url('teacher/groups/'.$g['id']) ?>"><b><?= esc($g['name']) ?></b></a> <a href="<?= site_url('teacher/analytics/group/' . (int) $g['id']) ?>">Аналитика группы</a><span class="status-pill"><?= esc($g['status']) ?></span><span class="muted"><?= (int)$g['members_count'] ?><?= $g['max_members']?' / '.(int)$g['max_members']:'' ?> ваших участников</span></div>
<?php if(in_array($g['status'],['forming','active'],true)&&$preparation['status']==='active'&&!empty($eligiblePreparations)): ?><form data-drawer-form="Добавить ученика" method="post" action="<?= site_url('teacher/preparations/'.$preparation['id'].'/groups/'.$g['id'].'/members') ?>" class="inline-create"><?= csrf_field() ?><select name="preparation_id" required><?php foreach($eligiblePreparations as $ep): ?><option value="<?= (int)$ep['preparation_id'] ?>"><?= esc($ep['full_name']) ?></option><?php endforeach; ?></select><button class="button secondary">Добавить ученика</button></form><?php endif; ?></div><?php endforeach; ?>
<?= view('layouts/list_page', ['pager' => $groupPage, 'path' => 'teacher/preparations/' . (int) $preparation['id'],
    'pageKey' => 'groups', 'filters' => ['members' => $memberPage->number]]) ?>
</section>
<details class="panel details-panel" <?= $memberPage->number > 1 || $dest->number > 1 ? 'open' : '' ?>><summary>История участия учеников</summary><?php if(empty($members)): ?><p class="muted">Участников пока нет.</p><?php endif; ?>
<?php if ($dest->number > 1 || $dest->hasNext()): ?>
<h4>Выбор группы для перевода</h4>
<?= view('layouts/list_page',['pager'=>$dest,'path'=>'teacher/preparations/'.(int)$preparation['id'],
    'pageKey'=>'dest','filters'=>['groups'=>$groupPage->number,'members'=>$memberPage->number,'pick'=>$pick->number,'dest'=>$dest->number]]) ?>
<?php endif; ?>
<?php foreach($members as $m): ?><div class="membership-row"><div><b><?= esc($m['full_name']) ?></b><small><?= esc($m['group_name']) ?> · <?= esc($m['joined_at']) ?><?= $m['left_at']?' — '.$m['left_at']:'' ?></small></div><span class="status-pill"><?= esc($m['status']) ?></span>
<?php if($m['status']==='active'&&array_diff(array_column($availableGroups,'id'),[$m['group_id']])): ?><form data-drawer-form="Перевести ученика" method="post" action="<?= site_url('teacher/preparations/'.$preparation['id'].'/members/'.$m['id'].'/move') ?>" class="inline-create"><?= csrf_field() ?><select name="target_group_id"><?php foreach($availableGroups as $g): ?><?php if($g['id']!=$m['group_id']): ?><option value="<?= (int)$g['id'] ?>"><?= esc($g['name']) ?></option><?php endif; ?><?php endforeach; ?></select><button class="button secondary">Перевести</button></form><?php endif; ?>
<?php if($m['status']==='active'): ?><form method="post" action="<?= site_url('teacher/preparations/'.$preparation['id'].'/members/'.$m['id'].'/end') ?>"><?= csrf_field() ?><button class="text-button">Завершить участие</button></form><?php endif; ?></div><?php endforeach; ?>
<?= view('layouts/list_page', ['pager' => $memberPage, 'path' => 'teacher/preparations/' . (int) $preparation['id'],
    'pageKey' => 'members', 'filters' => ['groups' => $groupPage->number]]) ?>
<p class="muted">У каждого ученика остаётся собственная подготовка и индивидуальная история. Перевод между группами сохраняет запись участия и не меняет финансовый баланс. Между разными подготовками баланс автоматически не переносится.</p></details>
<?php else: ?><section class="panel"><h3>Индивидуальный формат</h3><p class="muted">Чтобы записать ученика в группу, создайте отдельную групповую подготовку. Текущий баланс останется на индивидуальной подготовке.</p>
<div class="inline-actions">
    <a data-drawer-link class="button primary" href="<?= site_url('teacher/groups/create') ?>">Создать группу</a>
    <a data-drawer-link class="button secondary" href="<?= site_url('teacher/preparations/create') ?>?student_id=<?= (int) $preparation['student_id'] ?>">Новая подготовка</a>
</div></section><?php endif; ?>
<?= $this->endSection() ?>



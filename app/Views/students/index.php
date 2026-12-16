<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php if (!empty($success)): ?><div class="notice success"><?= esc($success) ?></div><?php endif; ?>
<?php if (!empty($error)): ?><div class="notice error"><?= esc($error) ?></div><?php endif; ?>
<div class="page-head"><div><h2>Карточки учеников</h2><p class="muted">Ученик может существовать в CRM без аккаунта.</p></div><a data-drawer-link class="button primary" href="<?= site_url('teacher/students/create') ?>">+ Добавить ученика</a></div>
<nav class="tabs directory-tabs" aria-label="Статус учеников">
<?php foreach (['active'=>'Активные','archived'=>'Архив'] as $key=>$name): ?><a <?= $status===$key?'aria-current="page"':'' ?> href="<?= esc(site_url('teacher/students').'?'.http_build_query(['status'=>$key,'q'=>$query,'sort'=>$sort,'subject'=>$subject,'direction'=>$direction]),'attr') ?>"><?= $name ?> · <?= (int)($counts[$key]??0) ?></a><?php endforeach; ?>
</nav>
<form class="filter-bar" method="get" action="<?= site_url('teacher/students') ?>">
<input aria-label="Поиск учеников" type="search" name="q" value="<?= esc($query) ?>" placeholder="Поиск по ФИО, телефону или email">
<select aria-label="Статус ученика" name="status"><option value="active" <?= $status==='active'?'selected':'' ?>>Активные</option><option value="archived" <?= $status==='archived'?'selected':'' ?>>Архивные</option><option value="all" <?= $status==='all'?'selected':'' ?>>Все</option></select>
<?php foreach (['subject'=>'Предмет','direction'=>'Направление'] as $key=>$name): ?>
<select name="<?= $key ?>" aria-label="<?= $name ?>"><option value="">Все · <?= $name ?></option>
<?php foreach (array_column($pairs,$key,$key.'_id') as $id=>$caption): ?><option value="<?= (int)$id ?>" <?= $id===$$key?'selected':'' ?>><?= esc($caption) ?></option><?php endforeach; ?>
</select><?php endforeach; ?>
<select name="sort" aria-label="Порядок учеников"><option value="asc" <?= $sort==='asc'?'selected':'' ?>>А–Я</option><option value="desc" <?= $sort==='desc'?'selected':'' ?>>Я–А</option></select>
<button class="button secondary">Найти</button></form>
<div class="table-card"><table><thead><tr><th>Ученик</th><th>Телефон</th><th>Email аккаунта</th><th>Подготовки</th><th>Статус</th><th></th></tr></thead><tbody>
<?php if (empty($students)): ?><tr><td colspan="6" class="empty-cell">Ученики не найдены.</td></tr><?php endif; ?>
<?php foreach ($students as $student): ?><tr data-object-row>
<td><span class="avatar monogram" aria-hidden="true"><?= esc(mb_strtoupper(mb_substr($student['full_name'],0,1))) ?></span><a class="student-name" data-object-primary href="<?= site_url('teacher/students/'.$student['id']) ?>"><?= esc($student['full_name']) ?></a><small class="muted"><?= !empty($student['school_grade'])?(int)$student['school_grade'].' класс · ':'' ?><?= esc(implode(' · ',$studentPairs[$student['id']]??[])) ?></small></td>
<td><?= esc($student['phone'] ?? '—') ?></td><td><?= esc($student['email'] ?? 'Нет аккаунта') ?></td><td><?= (int)$student['preparations_count'] ?></td>
<td><span class="status-pill status-<?= esc($student['status']) ?>"><?= $student['status']==='active'?'Активен':'В архиве' ?></span></td>
<td><div class="inline-actions"><a class="button secondary" href="<?= site_url('teacher/students/'.$student['id']) ?>">Открыть</a>
<?php if ($student['status']==='active'): ?><form data-drawer-form="Архивировать ученика" method="post" action="<?= site_url('teacher/students/'.$student['id'].'/archive') ?>"><?= csrf_field() ?><input name="reason" required aria-label="Причина архивации" placeholder="Причина архивации"><button class="button secondary" type="submit">В архив</button></form>
<?php else: ?><form method="post" action="<?= site_url('teacher/students/'.$student['id'].'/restore') ?>"><?= csrf_field() ?><button type="submit" class="button secondary">Восстановить</button></form><?php endif; ?></div></td></tr><?php endforeach; ?>
</tbody></table></div>
<?= view('layouts/list_page', ['pager' => $pager, 'path' => 'teacher/students', 'filters' => ['q' => $query, 'status' => $status,'sort'=>$sort,'subject'=>$subject,'direction'=>$direction]]) ?>
<?= $this->endSection() ?>


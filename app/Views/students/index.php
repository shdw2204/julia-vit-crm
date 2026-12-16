<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php if (!empty($success)): ?><div class="notice success"><?= esc($success) ?></div><?php endif; ?>
<?php if (!empty($error)): ?><div class="notice error"><?= esc($error) ?></div><?php endif; ?>
<div class="page-head"><div><h2>Карточки учеников</h2><p class="muted">Ученик может существовать в CRM без аккаунта.</p></div><a data-drawer-link class="button primary" href="<?= site_url('teacher/students/create') ?>">+ Добавить ученика</a></div>
<form class="filter-bar" method="get" action="<?= site_url('teacher/students') ?>">
<input aria-label="Поиск учеников" type="search" name="q" value="<?= esc($query) ?>" placeholder="Поиск по ФИО, телефону или email">
<select aria-label="Статус ученика" name="status"><option value="active" <?= $status==='active'?'selected':'' ?>>Активные</option><option value="archived" <?= $status==='archived'?'selected':'' ?>>Архивные</option><option value="all" <?= $status==='all'?'selected':'' ?>>Все</option></select>
<button class="button secondary">Найти</button></form>
<div class="table-card"><table><thead><tr><th>Ученик</th><th>Телефон</th><th>Email аккаунта</th><th>Подготовки</th><th>Статус</th><th></th></tr></thead><tbody>
<?php if (empty($students)): ?><tr><td colspan="6" class="empty-cell">Ученики не найдены.</td></tr><?php endif; ?>
<?php foreach ($students as $student): ?><tr data-object-row>
<td><span class="avatar monogram" aria-hidden="true"><?= esc(mb_strtoupper(mb_substr($student['full_name'],0,1))) ?></span><a class="student-name" data-object-primary href="<?= site_url('teacher/students/'.$student['id']) ?>"><?= esc($student['full_name']) ?></a><small class="muted">#<?= (int)$student['id'] ?></small></td>
<td><?= esc($student['phone'] ?? '—') ?></td><td><?= esc($student['email'] ?? 'Нет аккаунта') ?></td><td><?= (int)$student['preparations_count'] ?></td>
<td><span class="status-pill status-<?= esc($student['status']) ?>"><?= $student['status']==='active'?'Активен':'В архиве' ?></span></td>
<td><a class="small-link" href="<?= site_url('teacher/students/'.$student['id']) ?>">Открыть →</a></td></tr><?php endforeach; ?>
</tbody></table></div>
<?= view('layouts/list_page', ['pager' => $pager, 'path' => 'teacher/students', 'filters' => ['q' => $query, 'status' => $status]]) ?>
<?= $this->endSection() ?>

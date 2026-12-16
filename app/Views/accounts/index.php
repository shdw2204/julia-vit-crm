<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php $display = new \App\Libraries\System\TeacherDisplay((int)session('user_id')); ?>
<?php if (!empty($success)): ?><div class="notice success"><?= esc($success) ?></div><?php endif; ?>
<?php if (!empty($error)): ?><div class="notice error"><?= esc($error) ?></div><?php endif; ?>
<nav class="tabs" aria-label="Управление аккаунтами">
    <a href="#requests">Заявки</a><a href="#accounts">Все аккаунты</a>
</nav>
<section id="requests" class="section-heading"><div><h2>Заявки на регистрацию</h2><p class="muted">Одобрить можно только после подтверждения email.</p></div></section>
<div class="table-card"><table><thead><tr><th>Ученик</th><th>Email</th><th>Email подтверждён</th><th>Дата заявки</th><th>Действия</th></tr></thead><tbody>
<?php if (empty($pending)): ?><tr><td colspan="5" class="empty-cell">Новых заявок нет.</td></tr><?php endif; ?>
<?php foreach ($pending as $item): ?><tr>
<td><?= esc($item['full_name'] ?? '—') ?></td><td><?= esc($item['email']) ?></td><td><?= $item['email_verified_at'] ? 'Да' : 'Нет' ?></td><td><?= esc($display->time($item['created_at'])) ?></td><td class="actions">
<?php if ($item['email_verified_at']): ?><form method="post" action="<?= site_url('teacher/accounts/'.$item['id'].'/approve') ?>"><?= csrf_field() ?><button class="small-button positive">Одобрить</button></form><?php endif; ?>
<form data-drawer-form="Отклонить заявку" method="post" action="<?= site_url('teacher/accounts/'.$item['id'].'/reject') ?>" onsubmit="return confirm('Отклонить заявку?')"><?= csrf_field() ?><input class="reason-input" name="reason" placeholder="Причина (обязательно)" required maxlength="1000"><button class="small-button danger">Отклонить</button></form>
</td></tr><?php endforeach; ?>
</tbody></table></div>
<?= view('layouts/list_page', ['pager' => $pendingPage, 'path' => 'teacher/accounts',
    'pageKey' => 'pending', 'filters' => ['page' => $accountPage->number]]) ?>
<section id="accounts" class="section-heading"><div><h2>Аккаунты учеников</h2></div></section>
<div class="table-card"><table><thead><tr><th>Ученик</th><th>Email</th><th>Статус</th><th>Последний вход</th><th>Управление</th></tr></thead><tbody>
<?php if (empty($accounts)): ?><tr><td colspan="5" class="empty-cell">Аккаунтов пока нет.</td></tr><?php endif; ?>
<?php foreach ($accounts as $item): ?><tr>
<td><?= esc($item['full_name'] ?? '—') ?></td><td><?= esc($item['email']) ?></td><td><span class="status-pill status-<?= esc($item['status']) ?>"><?= esc(['active'=>'Активен','blocked'=>'Заблокирован','archived'=>'В архиве','pending'=>'На проверке','rejected'=>'Отклонён'][$item['status']] ?? $item['status']) ?></span></td><td><?= esc($item['last_login_at'] ?? '—') ?></td>
<td class="actions"><a class="small-link" href="<?= site_url('teacher/accounts/'.$item['id'].'/sessions') ?>">Сеансы</a>
<?php if ($item['status']==='active'): ?><form data-drawer-form="Заблокировать аккаунт" method="post" action="<?= site_url('teacher/accounts/'.$item['id'].'/block') ?>" onsubmit="return confirm('Заблокировать аккаунт?')"><?= csrf_field() ?><input class="reason-input" name="reason" placeholder="Причина блокировки" required maxlength="1000"><button class="small-button danger">Заблокировать</button></form>
<?php elseif ($item['status']==='blocked'): ?><form method="post" action="<?= site_url('teacher/accounts/'.$item['id'].'/unblock') ?>"><?= csrf_field() ?><button class="small-button positive">Разблокировать</button></form><?php endif; ?>
</td></tr><?php endforeach; ?>
</tbody></table></div>
<?= view('layouts/list_page', ['pager' => $accountPage, 'path' => 'teacher/accounts',
    'filters' => ['pending' => $pendingPage->number]]) ?>
<?= $this->endSection() ?>

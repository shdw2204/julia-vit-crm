<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php $display = new \App\Libraries\System\TeacherDisplay((int)session('user_id')); ?>
<p><a class="small-link" href="<?= site_url('teacher/accounts') ?>">← К аккаунтам</a></p>
<section class="section-heading"><div><h2>Сеансы ученика</h2><p class="muted"><?= esc($target['email']) ?></p></div></section>
<?php if (!empty($success)): ?><div class="notice success"><?= esc($success) ?></div><?php endif; ?>
<?php if (!empty($error)): ?><div class="notice error"><?= esc($error) ?></div><?php endif; ?>
<div class="table-card"><table><thead><tr><th>Создан</th><th>Последняя активность</th><th>IP</th><th>Браузер / устройство</th><th>Истекает</th><th>Действие</th></tr></thead><tbody>
<?php foreach ($sessions as $item): ?><tr><td><?= esc($display->time($item['created_at'])) ?></td><td><?= esc($display->time($item['last_seen_at'])) ?></td><td><?= esc($item['ip_address'] ?? '—') ?></td><td><?= esc($display::device($item['user_agent'])) ?><details><summary>Сведения</summary><p style="overflow-wrap:anywhere"><?= esc($item['user_agent'] ?? 'Нет данных') ?></p></details></td><td><?= esc($display->time($item['expires_at'])) ?></td><td>
<?php if (empty($item['revoked_at']) && strtotime($item['expires_at']) > time()): ?><form method="post" action="<?= site_url('teacher/accounts/'.$target['id'].'/sessions/'.$item['id'].'/revoke') ?>"><?= csrf_field() ?><button class="small-button danger">Завершить</button></form><?php else: ?><span class="muted">Завершён</span><?php endif; ?>
</td></tr><?php endforeach; ?>
<?php if (empty($sessions)): ?><tr><td colspan="6" class="empty-cell">Сеансов пока нет.</td></tr><?php endif; ?>
</tbody></table></div>
<?= $this->endSection() ?>

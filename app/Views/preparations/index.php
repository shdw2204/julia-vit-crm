<?= $this->extend('layouts/main') ?><?= $this->section('content') ?>
<?php if(!empty($success)): ?><div class="notice success"><?= esc($success) ?></div><?php endif; ?><?php if(!empty($error)): ?><div class="notice error"><?= esc($error) ?></div><?php endif; ?>
<div class="page-head"><div><h2>Подготовки учеников</h2><p class="muted">Отдельный учебный процесс для ученика, предмета и года.</p></div><a class="button primary" href="<?= site_url('teacher/preparations/create') ?>">+ Новая подготовка</a></div>
<div class="table-card"><table><thead><tr><th>Ученик</th><th>Предмет</th><th>Направление</th><th>Год</th><th>Формат</th><th>Статус</th><th></th></tr></thead><tbody>
<?php if(empty($preparations)): ?><tr><td colspan="7" class="empty-cell">Подготовок пока нет.</td></tr><?php endif; ?>
<?php foreach($preparations as $p): ?><tr><td><?= esc($p['full_name']) ?></td><td><?= esc($p['subject_name']) ?></td><td><?= esc($p['direction_name']) ?></td><td><?= (int)$p['exam_year'] ?></td><td><?= $p['format']==='individual'?'Индивидуально':'Группа' ?></td><td><span class="status-pill"><?= esc($p['status']) ?></span></td><td><a class="small-link" href="<?= site_url('teacher/preparations/'.$p['id']) ?>">Открыть →</a></td></tr><?php endforeach; ?>
</tbody></table></div><?= view('layouts/list_page', ['pager' => $pager, 'path' => 'teacher/preparations']) ?>
<?= $this->endSection() ?>
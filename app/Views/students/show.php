<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php if(!empty($success)): ?><div class="notice success"><?= esc($success) ?></div><?php endif; ?>
<?php if(!empty($error)): ?><div class="notice error"><?= esc($error) ?></div><?php endif; ?>

<div class="reference-directory">
    <aside class="card reference-directory-nav">
        <?= view('layouts/context_directory', ['items'=>$directory,'current'=>(int) $student['id'],
            'label'=>'Ученики','path'=>'teacher/students','counts'=>$directoryCounts,'directoryStatus'=>$student['status']]) ?>
    </aside>
    <div class="reference-directory-content">
<section class="record-head">
    <div class="record-face"><?= esc(mb_strtoupper(mb_substr($student['full_name'],0,2))) ?></div>
    <div class="record-data">
        <div class="record-title"><h2><?= esc($student['full_name']) ?></h2>
        <?php if ($student['status']==='active'): ?>
            <a data-drawer-link class="button primary" href="<?= site_url('teacher/preparations/create') ?>?student_id=<?= (int)$student['id'] ?>">+ Добавить подготовку</a>
        <?php endif; ?>
        <div class="head-actions"><?php if ($student['status']==='active'): ?><a data-drawer-link class="button secondary record-edit" aria-label="Редактировать" title="Редактировать" href="<?= site_url('teacher/students/'.$student['id'].'/edit') ?>"><?= view('layouts/icon',['symbol'=>'edit']) ?></a>
<details class="action-menu"><summary>Действия с карточкой</summary><div class="action-menu-items"><a class="button secondary" href="<?= site_url('teacher/analytics/student/' . (int) $student['id']) ?>">Аналитика</a><a class="button secondary" href="<?= site_url('teacher/learning/plans') ?>?student=<?= (int) $student['id'] ?>">Учебные планы</a><a class="button secondary" href="<?= site_url('teacher/feedback') ?>?student=<?= (int) $student['id'] ?>">История обратной связи</a><a class="button secondary" href="<?= site_url('teacher/progress/student/' . (int) $student['id']) ?>">Успеваемость</a>
<form data-drawer-form="Архивировать ученика" method="post" action="<?= site_url('teacher/students/'.$student['id'].'/archive') ?>" class="inline-form" onsubmit="return confirm('Архивировать ученика?')"><?= csrf_field() ?><input name="reason" required placeholder="Причина архивации" aria-label="Причина архивации"><button class="button danger">Архивировать</button></form></div></details>
<?php else: ?><details class="action-menu"><summary>Действия с карточкой</summary><div class="action-menu-items"><a class="button secondary" href="<?= site_url('teacher/analytics/student/' . (int) $student['id']) ?>">Аналитика</a><a class="button secondary" href="<?= site_url('teacher/learning/plans') ?>?student=<?= (int) $student['id'] ?>">Учебные планы</a><a class="button secondary" href="<?= site_url('teacher/feedback') ?>?student=<?= (int) $student['id'] ?>">История обратной связи</a><a class="button secondary" href="<?= site_url('teacher/progress/student/' . (int) $student['id']) ?>">Успеваемость</a>
<form method="post" action="<?= site_url('teacher/students/'.$student['id'].'/restore') ?>"><?= csrf_field() ?><button class="button primary">Восстановить карточку</button></form></div></details><?php endif; ?>
</div></div>
        <div class="record-split">
            <div><b>Контакты</b><p><?= esc($student['email'] ?? 'Нет аккаунта') ?></p><?= esc($student['phone'] ?? '') ?></div>
            <div><b>Группы ученика</b>
                <?php foreach ($studentGroups as $group): ?><a href="<?= site_url('teacher/groups/'.(int)$group['id']) ?>"><?= esc($group['name']) ?></a><?php endforeach; ?>
                <?php if (!$studentGroups): ?><p>Ученик не состоит в группах</p><?php endif; ?>
            </div>
        </div>
    </div>
</section>
<?php if ($summary): ?><?= $this->include('students/overview') ?><?php endif; ?>
<a href="<?= site_url('teacher/students') ?>?list=1">← Все ученики</a>
<?= $this->include('students/invitation') ?>
<div class="profile-grid"><section class="panel"><div class="panel-head"><h3>Основная информация</h3><span class="status-pill status-<?= esc($student['status']) ?>"><?= $student['status']==='active'?'Активен':'В архиве' ?></span></div>
<dl class="details-grid"><div><dt>ФИО</dt><dd><?= esc($student['full_name']) ?></dd></div><div><dt>Дата рождения</dt><dd><?= esc($student['birth_date']??'—') ?></dd></div><div><dt>Класс</dt><dd><?= !empty($student['school_grade'])?(int)$student['school_grade']:'Не указан' ?></dd></div><div><dt>Телефон</dt><dd><?= esc($student['phone']??'—') ?></dd></div><div><dt>Email аккаунта</dt><dd><?= esc($student['email']??'Не создан') ?></dd></div><div><dt>Статус аккаунта</dt><dd><?= esc($student['account_status']??'—') ?></dd></div><div><dt>Создана карточка</dt><dd><?= esc($student['created_at']) ?></dd></div></dl></section>
<section class="panel"><div class="panel-head"><h3>Родители и представители</h3><?php if($student['status']==='active'): ?><a data-drawer-link class="small-link" href="<?= site_url('teacher/students/'.$student['id'].'/edit') ?>">Изменить</a><?php endif; ?></div>
<?php if(empty($contacts)): ?><p class="muted">Контакты пока не добавлены.</p><?php endif; ?>
<?php foreach($contacts as $contact): ?><div class="contact-row"><div><b><?= esc($contact['full_name']) ?></b><?php if($contact['is_primary']): ?><span class="primary-tag">Основной</span><?php endif; ?><small><?= esc($contact['relationship']??'Представитель') ?></small></div><div><?= esc($contact['phone']??'—') ?><small><?= esc($contact['email']??'') ?></small></div></div><?php endforeach; ?></section></div>
<section class="panel"><div class="panel-head"><div><h3>Подготовки</h3><p class="muted">ЕГЭ и ОГЭ, предмет, год и формат обучения.</p></div></div>
<?php if(empty($preparations)): ?><p class="muted">Подготовки пока не созданы.</p><?php endif; ?>
<?php foreach($preparations as $p): ?><div class="preparation-row"><span class="subject-dot" style="background:<?= esc($p['subject_color']??'#777777') ?>"></span><div class="preparation-main"><a href="<?= site_url('teacher/preparations/'.$p['id']) ?>"><b><?= esc($p['subject_name']) ?> · <?= esc($p['direction_name']) ?></b></a><small><?= (int)$p['exam_year'] ?> год · <?= $p['format']==='individual'?'Индивидуально':'Группа'.(!empty($p['group_name'])?' · <a href="'.site_url('teacher/groups/'.(int)$p['group_id']).'">'.esc($p['group_name']).'</a>':' · Не назначена') ?></small></div><span class="status-pill"><?= esc($p['status']) ?></span></div><?php endforeach; ?>
<?= view('layouts/list_page', ['pager' => $prepPage, 'path' => 'teacher/students/' . (int) $student['id'],
    'pageKey' => 'preparations', 'filters' => ['notes' => $notePage->number, 'history'=>$historyPage->number]]) ?>
<p class="muted"><a class="small-link" href="<?= site_url('teacher/preparations') ?>">Управлять подготовками →</a></p></section>
<div class="profile-grid"><section class="panel"><div class="panel-head"><h3>Внутренние заметки</h3></div>
<?php if($student['status']==='active'): ?><form data-drawer-form="Добавить заметку" method="post" action="<?= site_url('teacher/students/'.$student['id'].'/notes') ?>" class="note-form"><?= csrf_field() ?><input name="title" maxlength="255" placeholder="Заголовок (необязательно)"><textarea name="content" required rows="3" placeholder="Заметка преподавателя"></textarea><label class="check-label"><input type="checkbox" name="is_pinned" value="1"> Закрепить заметку</label><button class="button primary">Добавить заметку</button></form><?php endif; ?>
<?php foreach($notes as $note): ?><article class="note-item"><?php if($note['is_pinned']): ?><span class="primary-tag">Закреплена</span><?php endif; ?><h4><?= esc($note['title']??'Заметка') ?></h4><p><?= nl2br(esc($note['content'])) ?></p><small class="muted"><?= esc($note['updated_at']) ?></small>
<?php if($student['status']==='active'): ?><details><summary>Редактировать</summary><form data-drawer-form="Редактировать заметку" method="post" action="<?= site_url('teacher/students/'.$student['id'].'/notes/'.$note['id'].'/edit') ?>" class="note-form"><?= csrf_field() ?><input name="title" value="<?= esc($note['title']??'') ?>" maxlength="255"><textarea name="content" required rows="3"><?= esc($note['content']) ?></textarea><label class="check-label"><input type="checkbox" name="is_pinned" value="1" <?= $note['is_pinned']?'checked':'' ?>> Закрепить</label><button class="button secondary">Сохранить</button></form></details><form method="post" action="<?= site_url('teacher/students/'.$student['id'].'/notes/'.$note['id'].'/archive') ?>"><?= csrf_field() ?><button class="text-button">В архив</button></form><?php endif; ?></article><?php endforeach; ?>
<?= view('layouts/list_page', ['pager' => $notePage, 'path' => 'teacher/students/' . (int) $student['id'],
    'pageKey' => 'notes', 'filters' => ['preparations' => $prepPage->number, 'history'=>$historyPage->number]]) ?>
</section><details class="panel details-panel" <?= $historyPage->number > 1 ? 'open' : '' ?>><summary>История изменений</summary>
<?php if(empty($history)): ?><p class="muted">История пока пуста.</p><?php endif; ?>
<?php foreach ($history as $item): ?>
    <?php $states = ['до'=>json_decode($item['old_values'],true),'после'=>json_decode($item['new_values'],true)]; ?>
    <div class="history-item">
        <b><?= esc($item['change_reason'] ?? 'Изменение данных') ?></b>
        <small><?= esc($item['created_at']) ?> UTC · <?= esc($item['changed_by_email']) ?></small>
        <details>
            <summary>Показать изменения</summary>
            <?php foreach ($states as $when=>$state): ?>
                <?php if (isset($state['contacts']) && is_array($state['contacts'])): ?>
                    <h4>Представители · <?= $when ?></h4>
                    <?php if (! $state['contacts']): ?><p>Нет представителей</p><?php endif; ?>
                    <?php foreach ($state['contacts'] as $contact): ?>
                        <p><?= esc($contact['full_name'] ?? '') ?>
                            <?php if (! empty($contact['is_primary'])): ?><span class="primary-tag">Основной</span><?php endif; ?>
                        </p>
                        <?php foreach (['relationship','phone','email','comment'] as $key): ?>
                            <?php if (($contact[$key] ?? '') !== ''): ?><small><?= esc($contact[$key]) ?></small><?php endif; ?>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php endforeach; ?>
            <details><summary>Все данные записи</summary>
                <pre><?= esc(json_encode($states,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)) ?></pre>
            </details>
        </details>
    </div>
<?php endforeach; ?>
<?= view('layouts/list_page', ['pager'=>$historyPage, 'path'=>'teacher/students/'.(int)$student['id'],
    'pageKey'=>'history','filters'=>['notes'=>$notePage->number, 'preparations'=>$prepPage->number]]) ?>
</details></div>
</div>
</div>
<?= $this->endSection() ?>


<?php $id=(int)$item['id']; $path='teacher/feedback/reports/'.$id; $contextFields=static function()use($reportQuery){foreach($reportQuery as $key=>$value): ?><input type="hidden" name="context[<?= esc($key,'attr') ?>]" value="<?= esc((string)$value,'attr') ?>"><?php endforeach;}; ?>
<div class="report-actions">
    <?php if (empty($preview)): ?><a class="button secondary" title="Открыть" aria-label="Открыть" href="<?= esc(site_url('teacher/feedback').'?'.http_build_query($reportQuery+['report'=>$id]),'attr') ?>">◉</a><?php endif; ?>
    <a class="button secondary" title="Скачать PDF" aria-label="Скачать PDF" href="<?= site_url($path.'/print') ?>">↓</a>
    <form method="post" action="<?= site_url($path.'/duplicate') ?>"><?= csrf_field() ?><?php $contextFields(); ?><input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(16)) ?>"><button class="button secondary" title="Дублировать" aria-label="Дублировать" type="submit">⧉</button></form>
    <a data-drawer-link class="button secondary" title="Редактировать настройки" aria-label="Редактировать настройки" href="<?= site_url($path.'/edit') ?>">✎</a>
    <form data-confirm-report-delete method="post" action="<?= site_url($path.'/delete') ?>"><?= csrf_field() ?><?php $contextFields(); ?><input type="hidden" name="confirm" value="1"><button class="button secondary" title="Удалить" aria-label="Удалить" type="submit">×</button></form>
</div>

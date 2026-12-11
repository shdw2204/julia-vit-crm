<form method="get" class="form-grid">
    <label>Имя файла <input name="q" value="<?= esc($files['q'],'attr') ?>"></label>
    <label>Тип <select name="source"><option value="">Все</option><option value="homework" <?= $files['source']==='homework' ? 'selected' : '' ?>>Домашние задания</option><option value="learning" <?= $files['source']==='learning' ? 'selected' : '' ?>>Учебные планы</option></select></label>
    <button class="button secondary">Найти</button>
</form>
<?php if ($files['rows'] === []): ?><p>Доступных файлов нет.</p><?php endif; ?>
<?php foreach ($files['rows'] as $row): ?>
    <details><summary><?= esc($row['display_name']) ?> · <?= (int) $row['byte_count'] ?> байт</summary>
        <p><?= esc($row['mime_type']) ?> · Загружен <?= esc($row['uploaded_at'] ?? 'дата неизвестна') ?> · SHA-256 <?= esc($row['sha256'] ?? 'ещё не зафиксирован') ?></p>
        <a href="<?= site_url($row['path']) ?>"><?= $row['source']==='homework' ? 'Скачать' : 'Открыть связанный объект' ?></a>
        <a href="<?= site_url('settings/audit').'?'.esc(http_build_query(['category'=>'files','object_id'=>$row['id'],'source'=>$row['source']]),'attr') ?>">История файла</a>
    </details>
<?php endforeach; ?>
<?php foreach ([$files['page']>1 ? $files['page']-1 : 0,$files['more'] && $files['page']<250 ? $files['page']+1 : 0] as $page): ?>
    <?php if ($page): ?><a href="?<?= esc(http_build_query(['q'=>$files['q'],'source'=>$files['source'],'page'=>$page]),'attr') ?>">Страница <?= $page ?></a><?php endif; ?>
<?php endforeach; ?>

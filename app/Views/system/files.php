<form method="get" class="form-grid file-filters" style="align-items:end">
    <label>Имя файла <input name="q" value="<?= esc($files['q'],'attr') ?>"></label>
    <label>Тип <select name="source"><option value="">Все</option><option value="homework" <?= $files['source']==='homework' ? 'selected' : '' ?>>Домашние задания</option><option value="learning" <?= $files['source']==='learning' ? 'selected' : '' ?>>Учебные планы</option></select></label>
    <button class="button secondary">Найти</button>
</form>
<div class="table-card">
<table aria-label="Доступные файлы">
    <thead><tr><th>Файл</th><th>Размер</th><th>Загружен</th><th>Действия</th></tr></thead>
    <tbody>
    <?php if ($files['rows'] === []): ?><tr><td colspan="4">Доступных файлов нет.</td></tr><?php endif; ?>
    <?php foreach ($files['rows'] as $row): ?>
        <tr>
            <td><strong><?= esc($row['display_name']) ?></strong>
                <details><summary>Сведения</summary><p><?= esc($row['mime_type']) ?></p>
                    <small>SHA-256 <?= esc($row['sha256'] ?? 'ещё не зафиксирован') ?></small>
                </details>
            </td>
            <td><?= esc($display::size((int)$row['byte_count'])) ?></td>
            <td><?= esc($display->time($row['uploaded_at'])) ?></td>
            <td>
                <a href="<?= site_url($row['path']) ?>"><?= $row['source']==='homework' ? 'Скачать' : 'Открыть связанный объект' ?></a>
                <a href="<?= site_url('settings/audit').'?'.esc(http_build_query(['category'=>'files','object_id'=>$row['id'],'source'=>$row['source']]),'attr') ?>">История файла</a>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php foreach ([$files['page']>1 ? $files['page']-1 : 0,$files['more'] && $files['page']<250 ? $files['page']+1 : 0] as $page): ?>
    <?php if ($page): ?><a href="?<?= esc(http_build_query(['q'=>$files['q'],'source'=>$files['source'],'page'=>$page]),'attr') ?>">Страница <?= $page ?></a><?php endif; ?>
<?php endforeach; ?>

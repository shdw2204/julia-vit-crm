<?php
$pageKey = $pageKey ?? 'page';
$filters = $filters ?? [];
$link = static fn (int $number): string => esc(site_url($path) . '?' . http_build_query(
    [$pageKey => $number] + $filters
), 'attr');
?>
<?php if ($pager->number > 1 || $pager->hasNext()): ?>
    <nav class="calendar-actions" aria-label="Страницы списка">
        <?php if ($pager->number > 2): ?><a href="<?= $link(1) ?>">Первая</a><?php endif; ?>
        <?php if ($pager->number > 1): ?><a href="<?= $link($pager->number - 1) ?>" rel="prev">Предыдущая</a><?php endif; ?>
        <span aria-current="page">Страница <?= $pager->number ?></span>
        <?php if ($pager->hasNext()): ?><a href="<?= $link($pager->number + 1) ?>" rel="next">Следующая</a><?php endif; ?>
    </nav>
<?php endif; ?>

<nav aria-label="<?= esc($label,'attr') ?>">
    <h3><?= esc($label) ?></h3>
    <form method="get" action="<?= site_url($path) ?>" class="directory-search">
        <label>Поиск по списку <input type="search" name="q" placeholder="Введите имя или название"></label>
        <button type="submit" class="button secondary">Найти</button>
    </form>
    <ul>
        <?php foreach ($items as $item): ?>
            <li><a href="<?= site_url($path . '/' . (int) $item['id']) ?>" <?= $current === (int) $item['id'] ? 'aria-current="page"' : '' ?>>
                <?= esc($item['name']) ?>
            </a></li>
        <?php endforeach; ?>
    </ul>
    <a class="small-link" href="<?= site_url($path) ?>">Открыть весь список</a>
</nav>

<?php if (session('success')): ?><div class="notice success" role="status"><?= esc(session('success')) ?></div><?php endif; ?>
<?php if (session('error')): ?><div class="notice error" role="alert"><?= esc(session('error')) ?></div><?php endif; ?>
<nav class="finance-nav" aria-label="Финансовый раздел">
    <?php foreach (['overview'=>'Доходы','journal'=>'История операций'] + $tabs as $slug => $label): ?>
        <?php if ($slug==='payments'): ?><details <?= in_array($tab ?? '', ['overview','journal'],true) ? '' : 'open' ?>><summary>Другие операции</summary><?php endif; ?>
        <a class="button secondary" href="<?= site_url('teacher/finance/' . $slug) ?>" <?= ($tab ?? '') === $slug ? 'aria-current="page"' : '' ?>>
            <?= esc($label) ?>
        </a>
    <?php endforeach; ?>
    </details>
</nav>

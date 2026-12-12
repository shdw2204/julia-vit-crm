<?php if (session('error')): ?><div class="notice error" role="alert"><?= esc(session('error')) ?></div><?php endif; ?>
<?php if (session('success')): ?><div class="notice success" role="status"><?= esc(session('success')) ?></div><?php endif; ?>

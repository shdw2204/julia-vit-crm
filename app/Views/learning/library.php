<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/progress.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<section class="panel progress-screen">
    <div class="module-head">
    <h2>Учебные программы</h2>
    <p><a href="<?= site_url('teacher/learning/plans') ?>">Назначения и прохождение</a></p>
<section class="panel progress-screen" data-editor="Создать программу">
    <h2>Создать программу</h2>
    <form method="post" class="progress-form" action="<?= site_url('teacher/learning/create') ?>">
        <?= csrf_field() ?><input name="request_key" type="hidden" value="<?= bin2hex(random_bytes(16)) ?>">
        <?= view('learning/metadata',['data'=>[],'choices'=>$choices]) ?>
        <button class="button primary" type="submit">Создать черновик</button>
    </form>
</section>
    </div>
    <?php if ($error = session()->getFlashdata('error')): ?><p role="alert"><?= esc($error) ?></p><?php endif; ?>
    <?php if ($rows === []): ?><p class="module-empty">На этой странице нет программ.</p><?php endif; ?>
    <div class="library-grid">
    <?php foreach ($rows as $row): ?>
        <article class="card">
            <?= view('layouts/icon',['symbol'=>'learning']) ?>
            <h3><a href="<?= site_url('teacher/learning/program/' . (int) $row['id']) ?>"><?= esc($row['title']) ?></a></h3>
            <p><?= esc($row['subject'] . ' · ' . $row['direction']) ?> · версия <?= (int) $row['number'] ?>
                · <?= $row['archived_at'] !== null ? 'Архив' : ($row['published_at'] === null ? 'Черновик' : 'Опубликована') ?></p>
            <?php if ($row['archived_at'] === null && $row['published_at'] !== null): ?>
                <a data-drawer-link class="small-link" href="<?= site_url('teacher/learning/program/' . (int) $row['id'] . '/assign') ?>">Назначить план</a>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    </div>
    <?= view('layouts/list_page', ['pager' => $pager, 'path' => 'teacher/learning']) ?>
</section>

<?= $this->endSection() ?>

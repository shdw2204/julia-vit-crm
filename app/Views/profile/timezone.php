<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php if (session('success')): ?><p class="notice success" role="status"><?= esc(session('success')) ?></p><?php endif; ?>
<?php if (session('error')): ?><p class="notice error" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>
<?php
$timezoneField = static function (string $active) use ($zones): void {
    ?>
    <label>Часовой пояс
        <select name="timezone" required>
            <?php foreach (array_unique([$active, ...$zones]) as $zone): ?>
                <option value="<?= esc($zone, 'attr') ?>" <?= $zone === $active ? 'selected' : '' ?>><?= esc($zone) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php
};
?>
<section class="panel">
    <h2>Личные настройки</h2>
    <p>В этом поясе отображаются расписание и время финансовых операций.</p>
    <form data-drawer-form="Изменить часовой пояс" class="student-form" method="post" action="<?= site_url('profile/timezone') ?>">
        <?= csrf_field() ?>
        <?php $timezoneField($personal); ?>
        <button class="button primary" type="submit">Сохранить личную настройку</button>
    </form>
</section>
<?php if ($finance !== null): ?>
    <section class="panel">
        <h2>Общие настройки CRM</h2>
        <p>Зона определяет текущую дату учёта, сроки пакетов и дату ежедневной сверки. Смена зоны применяется к последующим расчётам.</p>
        <form data-drawer-form="Изменить финансовый часовой пояс" class="student-form" method="post" action="<?= site_url('teacher/settings/finance-timezone') ?>">
            <?= csrf_field() ?>
            <?php $timezoneField($finance); ?>
            <button class="button primary" type="submit">Сохранить настройку CRM</button>
        </form>
    </section>
<?php endif; ?>
<?= $this->endSection() ?>

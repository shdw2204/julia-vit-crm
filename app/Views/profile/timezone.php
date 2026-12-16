<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php if (session('user_role')==='teacher'): ?>
<div class="settings-layout"><?= view('system/settings_nav',['section'=>'timezone']) ?><div class="settings-content">
<?php endif; ?>
<?php if (session('success')): ?><p class="notice success" role="status"><?= esc(session('success')) ?></p><?php endif; ?>
<?php if (session('error')): ?><p class="notice error" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>
<?php
$cities = ['Europe/Moscow'=>'Москва','Europe/Volgograd'=>'Волгоград','Europe/Kaliningrad'=>'Калининград','Europe/Samara'=>'Самара',
    'Asia/Yekaterinburg'=>'Екатеринбург','Asia/Omsk'=>'Омск','Asia/Novosibirsk'=>'Новосибирск','Asia/Krasnoyarsk'=>'Красноярск',
    'Asia/Irkutsk'=>'Иркутск','Asia/Yakutsk'=>'Якутск','Asia/Vladivostok'=>'Владивосток','Asia/Magadan'=>'Магадан',
    'Asia/Kamchatka'=>'Петропавловск-Камчатский','Europe/Saratov'=>'Саратов','Europe/Ulyanovsk'=>'Ульяновск',
    'Europe/Astrakhan'=>'Астрахань','Asia/Tomsk'=>'Томск','Asia/Barnaul'=>'Барнаул','Asia/Sakhalin'=>'Сахалин',
    'Europe/Minsk'=>'Минск','Asia/Almaty'=>'Алматы','Asia/Tashkent'=>'Ташкент','Europe/Berlin'=>'Берлин',
    'Europe/Paris'=>'Париж','Europe/London'=>'Лондон','America/New_York'=>'Нью-Йорк','Asia/Tbilisi'=>'Тбилиси'];
$now = new DateTimeImmutable();
$options = [];
foreach (array_unique([...array_intersect(array_keys($cities),$zones),...$zones]) as $id) {
    $offset = (new DateTimeZone($id))->getOffset($now);
    $hours = intdiv(abs($offset),3600);
    $mins = intdiv(abs($offset)%3600,60);
    $options[$id] = ($cities[$id] ?? str_replace('_',' ',basename($id))).' (UTC'.($offset<0?'-':'+').$hours.($mins?sprintf(':%02d',$mins):'').')';
}
$timezoneField = static function (string $active) use ($options): void {
    ?>
    <label>Поиск города или зоны<input type="search" data-zone-search placeholder="Москва или Europe/Moscow"></label>
    <label>Часовой пояс
        <select name="timezone" required>
            <?php foreach (array_keys($options) as $zone): ?>
                <option value="<?= esc($zone, 'attr') ?>" <?= $zone === $active ? 'selected' : '' ?>><?= esc($options[$zone]." · ".$zone) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php
};
?>
<section class="panel">
    <h2>Личные настройки</h2><strong><?= esc($options[$personal] ?? $personal) ?></strong>
    <p>В этом поясе отображаются расписание и время финансовых операций.</p>
    <form data-drawer-form="Изменить часовой пояс" class="student-form" method="post" action="<?= site_url('profile/timezone') ?>">
        <?= csrf_field() ?>
        <?php $timezoneField($personal); ?>
        <button class="button primary" type="submit">Сохранить личную настройку</button>
    </form>
</section>
<?php if ($finance !== null): ?>
    <section class="panel">
        <h2>Общие настройки CRM</h2><strong><?= esc($options[$finance] ?? $finance) ?></strong>
        <p>Зона определяет текущую дату учёта, сроки пакетов и дату ежедневной сверки. Смена зоны применяется к последующим расчётам.</p>
        <form data-drawer-form="Изменить финансовый часовой пояс" class="student-form" method="post" action="<?= site_url('teacher/settings/finance-timezone') ?>">
            <?= csrf_field() ?>
            <?php $timezoneField($finance); ?>
            <button class="button primary" type="submit">Сохранить настройку CRM</button>
        </form>
    </section>
<?php endif; ?>
<?php if (session('user_role')==='teacher'): ?></div></div><?php endif; ?>
<?= $this->endSection() ?>

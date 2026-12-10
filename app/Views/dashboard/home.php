<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<section class="welcome-card">
    <div>
        <p class="eyebrow">Добро пожаловать</p>
        <h2>Рабочая основа CRM создана</h2>
        <p class="muted">Здесь будет единое пространство для учеников, расписания, финансов и учебного процесса.</p>
    </div>
    <div class="welcome-symbol" aria-hidden="true">JV</div>
</section>

<section class="section-heading">
    <div>
        <h2>Структура CRM</h2>
        <p class="muted">Модули появятся поэтапно после подключения авторизации и базы данных.</p>
    </div>
</section>

<div class="module-grid">
    <?php foreach ([
        ['Ученики', 'Карточки, контакты, подготовки'],
        ['Календарь', 'Занятия, группы, личные события'],
        ['Финансы', 'Оплаты, пакеты и списания'],
        ['Учебные планы', 'Темы, прогресс и версии'],
        ['Домашние задания', 'Назначения, попытки и проверка'],
        ['Успеваемость', 'Пробники, результаты и цели'],
    ] as [$title, $description]): ?>
        <article class="module-card">
            <span class="module-indicator"></span>
            <h3><?= esc($title) ?></h3>
            <p><?= esc($description) ?></p>
            <?php if ($title === 'Календарь' && session('user_role') === 'teacher'): ?>
                <a class="small-link" href="<?= site_url('teacher/calendar') ?>">Открыть календарь →</a>
            <?php elseif ($title === 'Финансы' && session('user_role') === 'teacher'): ?>
                <a class="small-link" href="<?= site_url('teacher/finance') ?>">Открыть финансы →</a>
            <?php elseif ($title === 'Финансы' && session('user_role') === 'student'): ?>
                <a class="small-link" href="<?= site_url('student/finance') ?>">Мои занятия и пакеты →</a>
            <?php else: ?>
                <span class="coming-soon">Запланировано</span>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
</div>
<?= $this->endSection() ?>

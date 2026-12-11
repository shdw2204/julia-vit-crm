<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php
$teacher = session('user_role') === 'teacher';
$modules = $teacher ? [
    ['Ученики','Карточки, контакты и подготовки','teacher/students'],
    ['Календарь','Занятия и расписание','teacher/calendar'],
    ['Финансы','Оплаты, пакеты и списания','teacher/finance'],
    ['Учебные планы','Программы и назначения','teacher/learning'],
    ['Домашние задания','Назначения и проверка','teacher/homework'],
    ['Успеваемость','Оценки и динамика','teacher/progress'],
    ['Обратная связь','Отзывы и рекомендации','teacher/feedback'],
    ['Аналитика','Учебные и финансовые отчёты','teacher/analytics'],
] : [
    ['Мой календарь','Расписание занятий','student/calendar'],
    ['Мои занятия и пакеты','Остатки и история занятий','student/finance'],
    ['Мой учебный план','Темы, сроки и материалы','student/learning'],
    ['Домашние задания','Задания и отправка работ','student/homework'],
    ['Успеваемость','Оценки и комментарии','student/progress'],
    ['Обратная связь','Отзывы и рекомендации','student/feedback'],
    ['Уведомления','Сообщения и ссылки на занятия','notifications'],
];
?>
<section class="section-heading"><h2><?= $teacher ? 'Разделы CRM' : 'Мой кабинет' ?></h2></section>
<div class="module-grid">
    <?php foreach ($modules as [$title,$description,$path]): ?>
        <article class="module-card">
            <h3><a href="<?= site_url($path) ?>"><?= esc($title) ?></a></h3>
            <p><?= esc($description) ?></p>
        </article>
    <?php endforeach; ?>
</div>
<?= $this->endSection() ?>

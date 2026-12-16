<?php
require __DIR__ . '/form_helpers.php';
$noticeLabels = [
    'remaining' => 'Осталось занятий', 'expiry' => 'Срок пакета истёк', 'freeze' => 'Пакет заморожен',
    'thaw' => 'Пакет разморожен', 'extension' => 'Срок пакета продлён',
];
?>
<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/finance.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<p class="muted">Сроки пакетов по часовому поясу CRM <?= esc($financeZone->getName()) ?></p>

<?php if ($studentId === null): ?>
    <div class="notice">После привязки карточки ученика здесь появятся ваши подготовки и пакеты.</div>
<?php else: ?>
    <nav class="tabs" aria-label="Мои финансы">
        <a href="#balance">Остатки</a><a href="#packages">Пакеты</a><a href="#notices">Уведомления</a><a href="#journal">История</a>
    </nav>
    <?php if ($testCheckout): ?><p><a class="button primary" href="<?= site_url('student/finance/checkout') ?>">Тестовая оплата Robokassa</a></p><?php endif; ?>
    <section id="balance" class="panel finance-panel">
        <h2>Доступные занятия по подготовкам</h2>
        <?php if ($preparations === []): ?><p>Подготовок пока нет.</p><?php endif; ?>
        <?php foreach ($preparations as $prep): ?>
            <p class="balance-line"><?= esc($prep['subject'] . ' · ' . $prep['direction'] . ' · ' . $prep['exam_year']) ?>
                · <strong><?= $balances[(int) $prep['id']] ?? 0 ?> зан.</strong> · Баланс <?= esc(\App\Libraries\Finance\Money::label($moneyBalances[(int)$prep['id']] ?? 0)) ?></p>
        <?php endforeach; ?>
        <?= view('layouts/list_page', ['pager' => $prepPage, 'path' => 'student/finance', 'pageKey' => 'preparations',
            'filters' => array_filter(['page' => $pager->number, 'before' => $journalBefore])]) ?>
    </section>
    <h2 id="packages">Пакеты занятий</h2>
    <?php require __DIR__ . '/packages.php'; ?>
    <?= view('layouts/list_page', ['pager' => $pager, 'path' => 'student/finance',
        'filters' => array_filter(['before' => $journalBefore, 'preparations' => $prepPage->number])]) ?>
    <section id="notices" class="panel finance-panel">
        <h2>Уведомления о пакетах</h2>
        <?php if ($notifications === []): ?><p>Уведомлений пока нет.</p><?php endif; ?>
        <?php foreach ($notifications as $notice): ?>
            <article class="finance-notice">
                <span><?= esc($noticeLabels[$notice['kind']]) ?><?= $notice['remaining'] === null ? '' : ' · ' . (int) $notice['remaining'] ?>
                    · <?= esc($notice['effective_on']) ?> · пакет №<?= (int) $notice['package_id'] ?></span>
                <?php if ($notice['read_at'] === null): ?>
                    <form method="post" action="<?= site_url('student/finance/notifications/' . (int) $notice['id'] . '/read') ?>">
                        <?= csrf_field() ?>
                        <button class="button secondary" type="submit">Прочитано</button>
                    </form>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </section>
    <h2 id="journal">История занятий и изменений пакетов</h2>
    <?php $financialTeacher = false; $journalPath = 'student/finance'; require __DIR__ . '/journal.php'; ?>
<?php endif; ?>

<?= $this->endSection() ?>


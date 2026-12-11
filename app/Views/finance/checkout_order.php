<?php
use App\Libraries\Finance\Money;
use App\Libraries\Finance\Robokassa;

$terms = json_decode($order['terms'], true, flags: JSON_THROW_ON_ERROR);
?>
<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<section class="panel finance-panel">
    <h2>Тестовый заказ №<?= (int) $order['id'] ?></h2>
    <p><?= esc($terms['name']) ?> · <?= (int) $terms['lesson_count'] ?> зан. · <?= esc(Money::label($order['amount_cents'])) ?></p>
    <?php if ($order['paid_at'] !== null): ?>
        <p>Оплата подтверждена в тестовом режиме.</p>
    <?php elseif ($form !== null): ?>
        <p>Заказ ожидает подтверждения от Robokassa.</p>
        <form method="post" action="<?= esc(Robokassa::URL, 'attr') ?>">
            <?php foreach ($form as $name => $value): ?>
                <input type="hidden" name="<?= esc($name, 'attr') ?>" value="<?= esc($value, 'attr') ?>">
            <?php endforeach; ?>
            <button type="submit" class="button primary">Перейти к тестовой оплате</button>
        </form>
    <?php else: ?>
        <p>Заказ ожидает подтверждения. Тестовая оплата сейчас недоступна.</p>
    <?php endif; ?>
    <p><a href="<?= site_url('student/finance/checkout') ?>">К тестовым заказам</a></p>
</section>
<?= $this->endSection() ?>

<?php use App\Libraries\Finance\Money; ?>
<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<?php if ($error = session('error')): ?><p class="notice error" role="alert"><?= esc($error) ?></p><?php endif; ?>
<?php if ($success = session('success')): ?><p class="notice success" role="status"><?= esc($success) ?></p><?php endif; ?>
<p><a href="<?= site_url('student/finance') ?>">Мои занятия и пакеты</a></p>
<section class="panel finance-panel">
    <h2>Тестовая оплата Robokassa</h2>
    <?php if ($enabled): ?>
        <p>Платёж проходит в тестовом режиме. Деньги не списываются.</p>
        <?php if ($options === []): ?><p>На этой странице нет доступных тарифов.</p><?php endif; ?>
        <?php foreach ($options as $option): ?>
            <article class="card checkout-offer">
                <div>
                    <h3><?= esc($option['name']) ?></h3>
                    <p class="muted"><?= esc($option['subject'] . ' · ' . $option['direction'] . ' · ' . $option['exam_year']) ?></p>
                    <p><strong><?= esc(Money::label($option['price_cents'])) ?></strong> · <?= (int) $option['lesson_count'] ?> зан.</p>
                </div>
                <form data-drawer-form="Оформить тестовую оплату" method="post" action="<?= site_url('student/finance/checkout') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="preparation" value="<?= (int) $option['preparation_id'] ?>">
                    <input type="hidden" name="tariff" value="<?= (int) $option['tariff_id'] ?>">
                    <input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(16)) ?>">
                    <p><?= esc($option['name']) ?> · <?= (int) $option['lesson_count'] ?> зан. · <?= esc(Money::label($option['price_cents'])) ?></p>
                    <button class="button primary" type="submit">Оформить тестовый заказ</button>
                </form>
            </article>
        <?php endforeach; ?>
        <?= view('layouts/list_page', ['pager' => $optionsPage, 'pageKey' => 'offers', 'path' => 'student/finance/checkout', 'filters' => ['orders' => $historyPage->number]]) ?>
    <?php else: ?>
        <p>Новые тестовые заказы недоступны.</p>
    <?php endif; ?>
</section>
<section class="panel finance-panel">
    <h2>Мои тестовые заказы</h2>
    <?php if ($orders === []): ?><p>На этой странице нет заказов.</p><?php endif; ?>
    <?php foreach ($orders as $order): ?>
        <?php $terms = json_decode($order['terms'], true, flags: JSON_THROW_ON_ERROR); ?>
        <p><a href="<?= site_url('student/finance/checkout/' . (int) $order['id']) ?>">№<?= (int) $order['id'] ?></a>
            · <?= esc($terms['name']) ?> · <?= esc(Money::label($order['amount_cents'])) ?>
            · <?= $order['paid_at'] === null ? 'Ожидает подтверждения' : 'Оплачено в тестовом режиме' ?></p>
    <?php endforeach; ?>
    <?= view('layouts/list_page', ['pager' => $historyPage, 'pageKey' => 'orders', 'path' => 'student/finance/checkout', 'filters' => ['offers' => $optionsPage->number]]) ?>
</section>
<?= $this->endSection() ?>

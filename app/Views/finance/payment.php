<?php
use App\Libraries\Finance\Money;

require __DIR__ . '/form_helpers.php';
$id = (int) $payment['id'];
$back = 'payment/' . $id;
?>
<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/finance.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?= $this->include('finance/navigation') ?>
<section class="panel finance-panel">
<?php if ($info = $payment['receipt'] ?? null): ?>
<p>Количество занятий · <?= (int)$info['quantity'] ?> · <?= esc($info['comment']) ?></p>
<?php endif; ?>
    <h2><?= str_starts_with($payment['reference'] ?? '', 'RK-TEST:') ? 'Тестовая оплата Robokassa' : 'Robokassa' ?> · <?= esc($payment['received_on']) ?></h2>
    <p><?= esc($student['full_name'] ?? 'Ученик при поступлении не указан') ?></p>
    <?php if ($payment['reference'] !== null): ?><p>Номер платежа <?= esc($payment['reference']) ?></p><?php endif; ?>
    <p>Первоначальная сумма <strong><?= esc(Money::label($payment['amount_cents'])) ?></strong></p>
    <?php if ($payment['confirmed_at'] === null): ?>
        <?php $openForm('confirm', $back, $id); ?>
        <button type="submit" class="button primary">Подтвердить поступление</button></form>
        <details>
            <summary>Удалить черновик</summary>
            <?php $openForm('delete_draft', $back, $id); $reasonField(); ?>
            <button type="submit" class="button secondary">Удалить</button></form>
        </details>
    <?php else: ?>
        <p>Получено с учётом корректировок <strong><?= esc(Money::label($balance['received'])) ?></strong></p>
        <p>Нераспределённый остаток <strong><?= esc(Money::label($balance['received'] - $balance['allocated'])) ?></strong></p>
        <?php if ($balance['received'] > $balance['allocated']): ?>
            <h3>Распределить оплату</h3>
            <?php $openForm('allocate', $back, $id); $prepField($prepOptions); ?>
            <label>Сумма в рублях <input name="amount" inputmode="decimal" required></label>
            <?php $reasonField(); ?>
            <button type="submit" class="button primary">Распределить</button></form>
        <?php endif; ?>
        <details>
            <summary>Скорректировать фактически полученную сумму</summary>
            <?php $openForm('correct_receipt', $back, $id); ?>
            <label>Новая итоговая сумма в рублях <input name="amount" inputmode="decimal" required></label>
            <?php $reasonField(); ?>
            <button type="submit" class="button secondary">Записать корректировку</button></form>
        </details>
    <?php endif; ?>
</section>
<section class="panel finance-panel">
    <h2>Распределения оплаты</h2>
    <?php if ($allocations === []): ?><p>Распределений пока нет.</p><?php endif; ?>
    <?php foreach ($allocations as $allocation): ?>
        <article class="finance-notice">
            <div><strong>№<?= (int) $allocation['id'] ?> · <?= esc($allocation['full_name'] . ' · ' . $allocation['subject']) ?></strong>
            <br>Распределено <?= esc(Money::label($allocation['amount_cents'])) ?>
            · <?= $allocation['reversed'] ? 'Распределение отменено' : 'В пакетах ' . esc(Money::label($allocation['used'])) ?></div>
            <?php if (! $allocation['reversed'] && (int) $allocation['used'] === 0): ?>
                <details><summary>Отменить распределение</summary>
                    <?php $openForm('reverse_allocation', $back, (int) $allocation['id']); $reasonField(); ?>
                    <button type="submit" class="button secondary">Вернуть в остаток оплаты</button></form>
                </details>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    <?= view('layouts/list_page', ['pager' => $pager, 'path' => 'teacher/finance/' . $back]) ?>
</section>
<?= $this->endSection() ?>

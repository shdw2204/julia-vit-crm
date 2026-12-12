<?php
use App\Libraries\Finance\Money;

require __DIR__ . '/form_helpers.php';
?>
<?= $this->extend('layouts/main') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/finance.css') ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?= $this->include('finance/navigation') ?>
<p class="muted">Часовой пояс дат финансового учёта <?= esc($financeZone->getName()) ?></p>

<?php if ($tab === 'overview'): ?>
    <dl class="plan-summary" aria-label="Финансовая сводка">
        <?php foreach ([
            'Получено средств' => Money::label($totals['received']),
            'Заработано за занятия' => Money::label($totals['earned']),
            'Остаток занятий' => $totals['remaining_lessons'],
            'Из них заморожено' => $totals['frozen_lessons'],
            'Стоимость оставшихся занятий' => Money::label($totals['remaining_cents']),
            'Стоимость истёкших занятий' => Money::label($totals['expired_cents']),
        ] as $label => $value): ?>
            <div><dt><?= esc($label) ?></dt><dd><?= esc((string) $value) ?></dd></div>
        <?php endforeach; ?>
    </dl>
    <?php if (min($totals['received'],$totals['earned']) >= 0 && max($totals['received'],$totals['earned']) > 0): ?>
        <section class="panel cash-chart">
            <h2>Поступления и проведённые занятия</h2>
            <?php foreach (['received'=>'Получено','earned'=>'Заработано'] as $key=>$label): ?>
                <label><?= $label ?> · <?= esc(Money::label($totals[$key])) ?>
                    <progress value="<?= (int) $totals[$key] ?>" max="<?= (int) max($totals['received'],$totals['earned']) ?>"></progress>
                </label>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
    <details class="panel finance-panel details-panel">
        <summary>Проверка целостности</summary>
        <?php if ($check === null): ?>
            <p>Результаты сверки пока отсутствуют.</p>
        <?php else: ?>
            <p><?= esc(\App\Libraries\Calendar\Schedule::fromUtc($check['checked_at'], $zone)->format('d.m.Y H:i')) ?></p>
            <p>Показана ограниченная выборка. Для полной сверки обратитесь к оператору CRM.</p>
            <?php if ($check['issues'] === []): ?>
                <p>В этой выборке нет отображаемых записей о расхождениях.</p>
            <?php else: ?>
                <pre><?= esc(json_encode($check['issues'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) ?></pre>
            <?php endif; ?>
        <?php endif; ?>
    </details>
<?php elseif (in_array($tab, ['payments', 'unallocated'], true)): ?>
    <?php if ($tab === 'payments'): ?>
        <p class="muted">Здесь регистрируют поступления вручную. Тестовые оплаты Robokassa подтверждает платёжная система.</p>
        <details class="panel finance-panel" open>
            <summary>Зарегистрировать поступление</summary>
            <?php $openForm('draft', $tab); ?>
            <div class="form-grid">
                <label class="span-2">Ученик
                    <select name="student_id" required><option value="">Выберите ученика</option>
                        <?php foreach ($students as $student): ?>
                            <option value="<?= (int) $student['id'] ?>"><?= esc($student['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Сумма в рублях <input name="amount" inputmode="decimal" required></label>
                <label>Дата поступления <input type="date" name="received_on" max="<?= esc($today, 'attr') ?>" value="<?= esc($today, 'attr') ?>" required></label>
            </div>
            <button type="submit" class="button primary">Создать черновик</button></form>
        </details>
    <?php endif; ?>
    <?php $more = count($payments) > 50; if ($more) { array_pop($payments); } ?>
    <div class="table-card finance-table">
        <table>
            <thead><tr><th>Оплата</th><th>Дата</th><th>Ученик</th><th>Сумма</th><th>Остаток</th></tr></thead>
            <tbody>
            <?php foreach ($payments as $payment): ?>
                <tr>
                    <td><a href="<?= site_url('teacher/finance/payment/' . (int) $payment['id']) ?>">№<?= (int) $payment['id'] ?></a>
                        <?= $payment['confirmed_at'] === null ? ' · Черновик' : '' ?>
                    </td>
                    <td><?= esc($payment['received_on']) ?></td>
                    <td><?= esc($payment['full_name'] ?? 'Не указан') ?></td>
                    <td><?= esc(Money::label($payment['net_received'] ?? $payment['amount_cents'])) ?></td>
                    <td><?= $payment['net_received'] === null ? '—' : esc(Money::label((int) $payment['net_received'] - (int) $payment['allocated'])) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($payments === []): ?><tr><td colspan="5">Оплат пока нет.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($more): ?><a href="<?= site_url('teacher/finance/' . $tab) ?>?before=<?= (int) end($payments)['id'] ?>">Более ранние оплаты</a><?php endif; ?>

<?php elseif (in_array($tab, ['packages', 'expired'], true)): ?>
    <?php if ($tab === 'packages'): ?>
        <details class="panel finance-panel" open>
            <summary>Создать пакет</summary>
            <?php $openForm('buy', $tab); $prepField($prepOptions, $credits); ?>
            <label>Тариф
                <select name="tariff_id"><option value="">Ввести условия вручную</option>
                    <?php foreach ($tariffs as $tariff): ?>
                        <?php if (! $tariff['superseded']): ?>
                            <option value="<?= (int) $tariff['id'] ?>"><?= esc($tariff['name'] . ' · ' . Money::label($tariff['price_cents'])) ?></option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php $termsFields(false); ?>
            <label>Номера распределений через запятую <input name="funding_ids" maxlength="4000" placeholder="По умолчанию — из средств подготовки по дате оплаты"></label>
            <?php $reasonField(); ?>
            <button type="submit" class="button primary">Купить за распределённые средства</button></form>
        </details>
    <?php endif; ?>
    <?php require __DIR__ . '/packages.php'; ?>
    <?= view('layouts/list_page', ['pager' => $pager, 'path' => 'teacher/finance/' . $tab]) ?>

<?php elseif ($tab === 'tariffs'): ?>
    <section class="panel finance-panel">
        <h2>Тарифы и версии</h2>
        <?php $openForm('tariff', $tab); ?>
        <label>Действующий тариф для изменения
            <select name="previous_id"><option value="">Создать новый тариф</option>
                <?php foreach ($currentTariffs as $tariff): ?>
                    <option value="<?= (int) $tariff['id'] ?>"><?= esc($tariff['name']) ?> · №<?= (int) $tariff['id'] ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php $termsFields(true); $reasonField(); ?>
        <button type="submit" class="button primary">Сохранить версию тарифа</button></form>
    </section>
    <div class="table-card finance-table">
        <table aria-label="Версии тарифов">
            <thead><tr><th>Тариф</th><th>Стоимость</th><th>Занятия</th><th>Срок</th><th>Статус</th></tr></thead>
            <tbody>
            <?php foreach ($tariffs as $tariff): ?>
                <tr>
                    <td><strong><?= esc($tariff['name']) ?></strong><br><small>№<?= (int) $tariff['id'] ?></small></td>
                    <td><?= esc(Money::label($tariff['price_cents'])) ?></td>
                    <td><?= (int) $tariff['lesson_count'] ?></td>
                    <td><?= (int) $tariff['validity_days'] ?> дн.</td>
                    <td><span class="status-pill"><?= $tariff['superseded'] ? 'Историческая версия' : 'Действует' ?></span></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($tariffs === []): ?><tr><td colspan="5">Тарифов пока нет.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>

    <?= view('layouts/list_page', ['pager' => $pager, 'path' => 'teacher/finance/tariffs']) ?>

<?php else: ?>
    <?php if ($tab === 'corrections'): ?>
        <section class="panel finance-panel">
            <h2>Решения календаря, ожидающие списания</h2>
            <?php $waitingMore = count($waiting) > 50; if ($waitingMore) { array_pop($waiting); } ?>
            <?php if ($waiting === []): ?><p>Все доступные решения обработаны.</p><?php endif; ?>
            <?php foreach ($waiting as $row): ?>
                <div class="finance-notice">
                    <a href="<?= site_url('teacher/calendar/' . (int) $row['entry_id']) ?>"><?= esc($row['full_name'] . ' · ' . $row['title']) ?></a>
                    · подготовка №<?= (int) $row['preparation_id'] ?>
                    <?php $openForm('post_debit', $tab, (int) $row['id']); ?>
                    <button class="button secondary" type="submit">Провести списание</button></form>
                </div>
            <?php endforeach; ?>
            <?php if ($waitingMore): ?><a href="<?= site_url('teacher/finance/corrections') ?>?after=<?= (int) end($waiting)['id'] ?>">Следующие решения</a><?php endif; ?>
        </section>
    <?php endif; ?>
    <?php $journalPath = 'teacher/finance/' . $tab; $financialTeacher = true; require __DIR__ . '/journal.php'; ?>
<?php endif; ?>
<?= $this->endSection() ?>

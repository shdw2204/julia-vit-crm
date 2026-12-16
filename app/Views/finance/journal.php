<?php
use App\Libraries\Calendar\Schedule;
use App\Libraries\Finance\Money;
$more = count($events) > 50;
if ($more) {
    array_pop($events);
}
?>
<div class="table-card finance-table">
    <table>
        <thead><tr><th>Операция</th><th>Время (<?= esc($zone->getName()) ?>)</th><th>Сумма и занятия</th><th>Связи</th><th>Основание</th></tr></thead>
        <tbody>
        <?php foreach ($events as $event): ?>
            <tr>
                <td>№<?= (int) $event['id'] ?> · <?= esc($eventsLabels[$event['kind']]) ?>
                    <?php if ($financialTeacher): ?><br><?= esc($event['actor_email'] ?? 'Системная задача') ?><?php endif; ?>
                </td>
                <td><?= esc(Schedule::fromUtc($event['occurred_at'], $zone)->format(\App\Libraries\System\TeacherDisplay::pattern('datetime'))) ?>
                    <br><small>Дата учёта <?= esc($event['effective_on']) ?></small>
                </td>
                <td><?= esc(Money::label($event['amount_cents'])) ?><br><?= (int) $event['lesson_count'] ?> зан.
                    <?php $rateInfo = json_decode($event['details'] ?? '{}',true); ?>
                    <?php if (($rateInfo['rate'] ?? 100) === 50): ?>
                        <br><small>50% от <?= esc(Money::label($rateInfo['slot_cents'])) ?> · <?php if (array_key_exists('retained_cents',$rateInfo)): ?><?= $event['kind']==='return'?'Отмена сохранения остатка':'Сохранено на балансе' ?> <?= esc(Money::label(abs($rateInfo['retained_cents']))) ?>
                        <?php else: ?><?= $event['kind']==='return'?'Отмена прежней скидки':'Прежняя скидка' ?> <?= esc(Money::label(abs($rateInfo['waived_cents'] ?? 0))) ?><?php endif; ?></small>
                    <?php endif; ?>
                    <?php if ($event['kind'] === 'package_created' && !empty($rateInfo['retained_funding'])): ?>
                        <br><small>Из сохранённых средств: <?= esc(Money::label(array_sum(array_column($rateInfo['retained_funding'],'amount_cents')))) ?></small>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ($event['preparation_id'] !== null): ?>Подготовка №<?= (int) $event['preparation_id'] ?><br><?php endif; ?>
                    <?php if ($event['package_id'] !== null): ?>Пакет №<?= (int) $event['package_id'] ?><br><?php endif; ?>
                    <?php if ($financialTeacher && $event['payment_id'] !== null): ?>
                        <a href="<?= site_url('teacher/finance/payment/' . (int) $event['payment_id']) ?>">Оплата №<?= (int) $event['payment_id'] ?></a><br>
                    <?php endif; ?>
                    <?php if ($event['entry_id'] !== null): ?>
                        <?php if ($financialTeacher): ?><a href="<?= site_url('teacher/calendar/' . (int) $event['entry_id']) ?>">Занятие №<?= (int) $event['entry_id'] ?></a>
                        <?php else: ?>Занятие №<?= (int) $event['entry_id'] ?><?php endif; ?><br>
                    <?php endif; ?>
                    <?php if ($event['reverses_id'] !== null): ?>Исходная операция №<?= (int) $event['reverses_id'] ?><?php endif; ?>
                </td>
                <td><?= esc($event['reason']) ?>
                    <?php if ($financialTeacher && $event['details'] !== null): ?>
                        <details><summary>Детали</summary><pre><?= esc(json_encode(json_decode($event['details'], true), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) ?></pre></details>
                    <?php elseif (! $financialTeacher && $event['details'] !== null && in_array($event['kind'], ['extension', 'thaw'], true)): ?>
                        <?php $details = json_decode($event['details'], true); ?>
                        <br>Дней: <?= (int) ($details['days'] ?? 0) ?>
                    <?php endif; ?>
                    <?php if ($financialTeacher && $event['refundable']): ?>
                        <details><summary>Вернуть в исходный пакет</summary>
                            <?php $openForm('refund', $tab, (int) $event['id']); $reasonField(); ?>
                            <button type="submit" class="button secondary">Провести возврат</button></form>
                        </details>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if ($events === []): ?><tr><td colspan="5">Операций пока нет.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>
<?php if ($more): ?><a href="<?= site_url($journalPath) ?>?before=<?= (int) end($events)['id'] ?><?= ! $financialTeacher && isset($pager) ? '&amp;page=' . $pager->number . '&amp;preparations=' . $prepPage->number : '' ?>">Более ранние операции</a><?php endif; ?>


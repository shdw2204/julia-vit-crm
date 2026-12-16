<?php use App\Libraries\Finance\Money; ?>
<div class="table-card finance-table">
    <table>
        <thead><tr><th>Пакет</th><th>Статус</th><th>Условия покупки</th><th>Остаток</th><th>Срок действия</th><?php if (isset($tab)): ?><th>Действия</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($packages as $package): ?>
            <tr id="finance-package-<?= (int) $package['id'] ?>">
                <td>№<?= (int) $package['id'] ?> · <?= esc($package['name']) ?><br>
                    <?= esc($package['full_name'] . ' · ' . $package['subject']) ?> · подготовка №<?= (int) $package['preparation_id'] ?>
                </td>
                <td><?= esc($states[$package['state']]) ?></td>
                <td><?= esc(Money::label($package['price_cents'])) ?> · <?= (int) $package['lesson_count'] ?> зан. · <?= (int) $package['validity_days'] ?> дн.</td>
                <td>
                    <?php if ($package['state'] === 'voided'): ?>—
                    <?php else: ?><?= (int) $package['unused_lessons'] ?> зан. · <?= esc(Money::label($package['unused_cents'])) ?>
                        <?php if ($package['state']==='expired'): ?><br><small>Доступный денежный остаток <?= esc(Money::label($package['retained_cents'])) ?></small><?php elseif ((int)$package['retained_cents'] > 0): ?><br><small>Сохранено <?= esc(Money::label($package['retained_cents'])) ?></small><?php endif; ?>
                    <?php endif; ?>
                </td>
                <td>
                    <?= $package['display_expiry'] === null ? 'С первого списания' : 'По ' . esc($package['display_expiry']) ?>
                    <?php if ($package['state'] === 'frozen'): ?>
                        <br>Заморожен с <?= esc($package['frozen_since']) ?>
                        <?= $package['scheduled_end_before'] === null ? ' · бессрочно' : ' · возобновление ' . esc($package['scheduled_end_before']) ?>
                    <?php endif; ?>
                </td>
                <?php if (isset($tab)): ?>
                    <td>
                        <?php if ($package['state'] !== 'voided'): ?>
                            <details><summary>Управление</summary>
                                <?php if ($package['state'] === 'frozen'): ?>
                                    <?php $openForm('thaw', $tab, (int) $package['id']); $reasonField(); ?>
                                    <button class="button secondary" type="submit">Разморозить</button></form>
                                <?php elseif ($package['state'] !== 'expired'): ?>
                                    <?php $openForm('freeze', $tab, (int) $package['id']); ?>
                                    <label>Последний день заморозки <input type="date" name="until" min="<?= esc($today, 'attr') ?>"></label>
                                    <?php $reasonField(); ?>
                                    <button class="button secondary" type="submit">Заморозить</button></form>
                                <?php endif; ?>
                                <?php $openForm('extend', $tab, (int) $package['id']); ?>
                                <label>Дней продления <input name="days" type="number" min="1" step="1" required></label>
                                <?php $reasonField(); ?>
                                <button class="button secondary" type="submit">Продлить</button></form>
                                <?php if ($package['state'] !== 'frozen' && (int) $package['unused_lessons'] === (int) $package['lesson_count']): ?>
                                    <?php $openForm('void_package', $tab, (int) $package['id']); $reasonField(); ?>
                                    <button class="button secondary" type="submit">Аннулировать пакет</button></form>
                                <?php endif; ?>
                            </details>
                        <?php endif; ?>
                    </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        <?php if ($packages === []): ?><tr><td colspan="<?= isset($tab) ? 6 : 5 ?>">Пакетов в этом разделе пока нет.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>


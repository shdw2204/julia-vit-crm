<?php
use App\Libraries\Finance\Money;
require __DIR__ . '/form_helpers.php';
?>
    <div class="receipt-action">
            <?php $openForm('receive', $receiptBack ?? 'overview'); ?>
            <div class="form-grid" data-receipt-rates="<?= esc(json_encode($receiptOptions[0]['rates'] ?? []),'attr') ?>">
                <input type="hidden" name="gross"><input type="hidden" name="net"><input type="hidden" name="matched">
                <label class="span-2">Подготовка
                    <select name="preparation_id" required><option value="">Выберите подготовку</option>
                    <?php foreach ($receiptOptions as $opt): ?>
                        <option data-unit="<?= (int)$opt['unit_cents'] ?>" data-count="<?= (int)$opt['package_count'] ?>"
                            data-package="<?= esc((string)$opt['package_cents'],'attr') ?>" data-credit="<?= (int)$opt['retained_cents'] ?>"
                            value="<?= (int)$opt['id'] ?>" <?= count($receiptOptions)===1 || (int)($selectedPreparation ?? 0)===(int)$opt['id'] ? 'selected' : '' ?>><?= esc(implode(' · ',array_filter([$opt['full_name'],$opt['subject'],$opt['direction'],$opt['exam_year'],
                            $opt['format']==='group'?'Группа':'Индивидуально',
                            (int)$opt['retained_cents']>0?'Остаток к зачёту '.Money::label($opt['retained_cents']):'']))) ?></option>
                    <?php endforeach; ?>
                    </select>
                </label>
                <p class="muted">Сохранённые средства этой подготовки уменьшают сумму нового платежа за пакет.</p>
                <?php if (!$receiptOptions): ?><p>Для добавления платежа укажите стоимость в подготовке.</p><?php endif; ?>
                <label>Количество занятий<input name="quantity" type="number" min="1" max="10000" required></label>
                <output class="span-2" aria-live="polite"></output>
                <label hidden>Срок действия пакета, дней<input disabled type="number" min="1" max="36500" name="validity_days"></label>
                <label class="span-2">Комментарий<textarea name="comment" maxlength="500"></textarea></label>
            </div>
            <button type="submit" class="button primary" data-receive>Подтвердить получение и зачислить занятия</button>
            <button type="submit" formnovalidate formaction="<?= site_url('teacher/finance/action/draft') ?>" class="button secondary">Создать черновик</button></form>
    </div>

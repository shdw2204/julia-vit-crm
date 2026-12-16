<?php
use App\Libraries\Finance\Money;
require __DIR__ . '/form_helpers.php';
?>
    <div class="receipt-action">
            <?php $openForm('draft', $receiptBack ?? 'overview'); ?>
            <div class="form-grid">
                <label class="span-2">Подготовка
                    <select name="preparation_id" required><option value="">Выберите подготовку</option>
                    <?php foreach ($receiptOptions as $opt): ?>
                        <option value="<?= (int)$opt['id'] ?>" <?= (int)($selectedPreparation ?? 0)===(int)$opt['id'] ? 'selected' : '' ?>><?= esc(implode(' · ',array_filter([$opt['full_name'],$opt['subject'],$opt['direction'],$opt['exam_year'],
                            $opt['format']==='group'?'Группа':'Индивидуально',
                            (int)$opt['retained_cents']>0?'Остаток к зачёту '.Money::label($opt['retained_cents']):'']))) ?></option>
                    <?php endforeach; ?>
                    </select>
                </label>
                <p class="muted">Сохранённые средства этой подготовки уменьшают сумму нового платежа за пакет.</p>
                <?php if (!$receiptOptions): ?><p>Для добавления платежа укажите стоимость в подготовке.</p><?php endif; ?>
                <label>Количество занятий<input name="quantity" type="number" min="1" max="10000" required></label>
                <label class="span-2">Комментарий<textarea name="comment" maxlength="500"></textarea></label>
            </div>
            <button type="submit" class="button primary">Создать черновик</button></form>
    </div>

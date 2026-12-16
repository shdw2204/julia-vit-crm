<?php use App\Libraries\Finance\Money; ?>
<section class="card-finance">
    <div class="card-finance-head"><h3><?= esc($financeCaption ?? 'Баланс и доход') ?></h3>
        <?php if (!empty($receiptOptions)): ?>
            <?= view('finance/receipt_form', ['receiptOptions'=>$receiptOptions,'selectedPreparation'=>$selectedPreparation ?? 0]) ?>
        <?php endif; ?>
    </div>
    <div class="card-finance-grid">
        <?php foreach ([
            'Денежный баланс'=>Money::label($finance['cents'] ?? 0),
            'Доступно занятий'=>(int)($finance['lessons'] ?? 0),
            'Сохранённый остаток'=>Money::label($finance['retained_cents'] ?? 0),
            'Доход за всё время'=>Money::label($income['total'] ?? 0),
            'Доход за месяц'=>Money::label($income['month_sum'] ?? 0),
        ] as $caption=>$value): ?>
            <div class="summary-tile"><span><?= esc($caption) ?></span><strong><?= esc((string)$value) ?></strong></div>
        <?php endforeach; ?>
    </div>
    <p class="muted"><?= esc($financeNote ?? 'Сохранённые средства входят в денежный баланс. Доход — проведённые списания с учётом возвратов.') ?></p>
</section>

<?php
use App\Libraries\Finance\Money;
$points = $trend['points'];
$values = array_merge([0],array_column($points,'received'),array_column($points,'earned'));
$high = max($values);
$range = max(1,$high-min($values));
?>
<section class="income">
    <form class="income-range" method="get">
        <h2>Доходы</h2>
        <label>Дата начала<input type="date" name="from" value="<?= esc($trend['from'],'attr') ?>"></label>
        <label>Дата окончания<input type="date" name="through" value="<?= esc($trend['through'],'attr') ?>"></label>
        <button class="button secondary">Применить</button>
        <?php foreach (['week'=>'Неделя','month'=>'Месяц','quarter'=>'3 месяца','year'=>'Год','all'=>'Все время'] as $key=>$name): ?>
            <button type="submit" class="button <?= $trend['period']===$key ? 'primary':'secondary' ?>" name="period" value="<?= $key ?>"><?= $name ?></button>
        <?php endforeach; ?>
    </form>
    <div class="income-values">
        <?php foreach (['earned'=>['Заработано за период','Стоимость проведённых занятий за выбранный период'],'received'=>['Получено за период','Сумма платежей учеников за выбранный период']] as $key=>$labels): ?>
            <div class="summary-tile"><?= $labels[0] ?><strong><?= esc(Money::label(array_sum(array_column($points,$key)))) ?></strong><?= $labels[1] ?></div>
        <?php endforeach; ?>
    </div>
</section>
<section class="income">
    <form method="get" class="income-range">
        <h2>Динамика доходов</h2>
        <?php if (!$trend['from']): ?><input type="hidden" name="period" value="all"><?php endif; ?>
        <input type="hidden" name="from" value="<?= esc($trend['from'],'attr') ?>">
        <input type="hidden" name="through" value="<?= esc($trend['through'],'attr') ?>">
        <label>Группировка<select name="bucket" data-submit-select>
            <?php foreach (['day'=>'По дням','week'=>'По неделям','month'=>'По месяцам'] as $key=>$caption): ?>
                <option value="<?= $key ?>" <?= $trend['bucket']===$key?'selected':'' ?>><?= $caption ?></option>
            <?php endforeach; ?>
        </select></label><noscript><button>Применить</button></noscript>
    </form>
    <div class="trend-key">🟢 Заработано　 🔵 Получено</div>
    <svg viewBox="0 0 1450 180" role="img" aria-label="Динамика доходов в рублях">
        <?php foreach (['earned'=>'#71db83','received'=>'#397fed'] as $key=>$color):
            $line = []; $i=0;
            foreach ($points as $date=>$point):
                $x = 40+1370*$i++/max(1,count($points)-1);
                $y = 12+132*($high-$point[$key])/$range;
                $line[] = "$x,$y"; ?>
                <circle cx="<?= $x ?>" cy="<?= $y ?>" r="3.5" fill="<?= $color ?>"><title><?= esc($date.' · '.Money::label($point[$key])) ?></title></circle>
            <?php endforeach; ?>
            <polyline fill="none" stroke="<?= $color ?>" stroke-width="2" points="<?= implode(' ',$line) ?>"/>
        <?php endforeach; ?>
        <text x="40" y="172"><?= esc((string)array_key_first($points)) ?></text>
        <text x="1410" text-anchor="end" y="172"><?= esc((string)array_key_last($points)) ?></text>
    </svg>
</section>
<h2>Расчёты с учениками</h2>

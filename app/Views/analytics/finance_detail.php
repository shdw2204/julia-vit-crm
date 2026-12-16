<?php use App\Libraries\Finance\Money; ?>
<section class="panel progress-screen">
    <h2>Платежи, распределения и остатки</h2>
    <p><a href="<?= $href('teacher/finance/payments') ?>">К платежам</a> ·
        <a href="<?= $href('teacher/finance/journal') ?>">К финансовому журналу</a></p>
    <?php if (!$finance['cash']): ?>
        <p>Платёж может покрывать несколько подготовок. Для фильтров по подготовке, группе, предмету и направлению показаны распределения и списания.</p>
    <?php endif; ?>
    <?php if ($finance['byStudent'] !== []): ?>
        <h3>Поступления по ученикам</h3>
        <ul><?php foreach ($finance['byStudent'] as $row): ?>
            <li><?= $row['student_id'] === null ? esc($row['full_name']) :
                '<a href="' . $current('teacher/analytics/student/' . (int) $row['student_id'],['student'=>(int) $row['student_id']]) . '">' . esc($row['full_name']) . '</a>' ?>
                · <?= esc(Money::label($row['received'])) ?> · корректировки <?= esc(Money::label($row['corrections'])) ?></li>
        <?php endforeach; ?></ul>
    <?php endif; ?>
    <?php if ($finance['byPrep'] !== []): ?>
        <h3>Движение по подготовкам за период</h3>
        <ul><?php foreach ($finance['byPrep'] as $row): ?>
            <li><a href="<?= $current('teacher/analytics/preparation/' . (int) $row['id'],['preparation'=>(int) $row['id']]) ?>"><?= esc($row['full_name'] . ' · ' . $row['subject']) ?></a>
                · распределено <?= esc(Money::label($row['allocated'])) ?> · использовано <?= (int) $row['used'] ?> занятий · <?= esc(Money::label($row['earned'])) ?></li>
        <?php endforeach; ?></ul>
    <?php endif; ?>
    <?php if ($finance['balances'] !== []): ?>
        <h3>Текущие остатки по подготовкам</h3>
        <ul><?php foreach ($finance['balances'] as $row): ?>
            <li><?= esc($row['full_name'] . ' · ' . $row['subject']) ?> · свободные средства <?= esc(Money::label($row['unspent'])) ?>
                · занятий <?= (int) $row['available_lessons'] ?> · денежный остаток <?= esc(Money::label($row['available_cents'])) ?>
                · истекло <?= esc(Money::label($row['expired_cents'])) ?></li>
        <?php endforeach; ?></ul>
    <?php endif; ?>
    <?php if ($finance['payments'] !== []): ?>
        <h3>Платежи выбранного ученика</h3>
        <ul><?php foreach ($finance['payments'] as $row): ?>
            <li><a href="<?= $href('teacher/finance/payment/' . (int) $row['id']) ?>">Платёж №<?= (int) $row['id'] ?></a> · <?= esc($row['received_on']) ?>
                · оборот за период <?= esc(Money::label($row['received'])) ?></li>
        <?php endforeach; ?></ul>
    <?php endif; ?>
</section>


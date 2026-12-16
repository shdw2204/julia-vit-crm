<?php
$series = $chart['series'] ?? [];
$number = static fn ($number) => rtrim(rtrim(number_format((float)$number,2,',',''),'0'),',');
?>
<div class="card-chart">
    <?php if (!$series): ?><p class="muted chart-empty">Нет результатов для построения графика.</p><?php endif; ?>
    <?php if (!empty($chart['limited'])): ?><p class="muted">Последние полные дни с результатами (до 5000 записей). Полная история в журнале.</p><?php endif; ?>
    <?php foreach ($series as $line):
        $points = $line['points'];
        $first = strtotime($points[0]['date'].' UTC');
        $last = strtotime($points[count($points)-1]['date'].' UTC');
        $x = static fn($point) => $last === $first ? 275 : 60 + 430*(strtotime($point['date'].' UTC')-$first)/($last-$first);
        $y = static fn($point) => 158 - 130*$point['value']/$line['maximum'];
        $coords = array_map(static fn($point)=>round($x($point),2).','.round($y($point),2),$points);
    ?>
        <figure>
            <figcaption><?= esc($line['scale']) ?> · максимум <?= esc($number($line['maximum'])) ?></figcaption>
            <svg viewBox="0 0 520 200" role="img" aria-label="График: <?= esc($line['scale'],'attr') ?>">
                <?php for ($step=0;$step<=4;$step++): $height=158-$step*32.5; ?>
                    <line x1="60" y1="<?= $height ?>" x2="490" y2="<?= $height ?>" class="chart-grid"/>
                    <text x="50" y="<?= $height+4 ?>" text-anchor="end"><?= esc($number($line['maximum']*$step/4)) ?></text>
                <?php endfor; ?>
                <?php if (count($points)>1): ?><polyline points="<?= esc(implode(' ',$coords),'attr') ?>" fill="none" stroke="currentColor" stroke-width="2.5"/><?php endif; ?>
                <?php foreach ($points as $point): ?>
                    <circle tabindex="0" cx="<?= round($x($point),2) ?>" cy="<?= round($y($point),2) ?>" r="4.5" fill="currentColor">
                        <title><?= esc($point['date'].' · '.$point['title'].' · '.$number($point['value'])) ?></title>
                    </circle>
                <?php endforeach; ?>
                <text x="60" y="185"><?= esc(date('d.m.Y',$first)) ?></text>
                <?php if ($last!==$first): ?><text x="490" y="185" text-anchor="end"><?= esc(date('d.m.Y',$last)) ?></text><?php endif; ?>
            </svg>
            <p class="chart-legend"><span></span><?= !empty($groupChart) ? 'Средний результат участников с оценками' : 'Фактические результаты' ?></p>
        </figure>
    <?php endforeach; ?>
</div>

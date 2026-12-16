<?php use App\Libraries\Feedback\ReportDocument; ?>
<article class="report-document" aria-label="Отчёт об обучении">
<?php foreach (ReportDocument::blocks($report) as $block): switch ($block['type']):
    case 'title': ?><h1><?= esc($block['text']) ?></h1><?php break;
    case 'heading': ?><h2><?= esc($block['text']) ?></h2><?php break;
    case 'paragraph': ?><p><?= nl2br(esc($block['text'])) ?></p><?php break;
    case 'progress': ?><p><?= esc($block['text']) ?></p><progress value="<?= $block['value'] ?>" max="100"></progress><?php break;
    case 'metrics': ?><div class="card-finance-grid"><?php foreach ($block['items'] as $label=>$value): ?><div class="summary-tile"><span><?= esc($label) ?></span><strong><?= esc((string)$value) ?></strong></div><?php endforeach; ?></div><?php break;
    case 'chart': ?><?= view('progress/card_chart',['chart'=>$block['chart']]) ?><?php break;
    case 'table': ?><table><thead><tr><?php foreach ($block['headers'] as $label): ?><th><?= esc($label) ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach ($block['rows'] as $row): ?><tr><?php foreach ($row as $value): ?><td><?= esc($value) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table><?php break;
endswitch; endforeach; ?>
</article>

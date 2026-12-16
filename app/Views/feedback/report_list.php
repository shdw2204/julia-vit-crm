<?php
use App\Libraries\Calendar\Schedule;
$reportQuery=array_filter(['student'=>$filters['student'],'preparation'=>$filters['preparation'],'report_sort'=>$reportSort,'report_page'=>$reportPage]);
$next=count($reportRows)>30;
$reportRows=array_slice($reportRows,0,30);
?>
<section class="panel report-list">
    <form method="get" action="<?= site_url('teacher/feedback') ?>" class="filter-bar">
        <select name="student" aria-label="Ученик отчёта"><option value="">Все ученики</option><?php foreach ($students as $id=>$name): ?><option value="<?= (int)$id ?>" <?= $filters['student']===(int)$id?'selected':'' ?>><?= esc($name) ?></option><?php endforeach; ?></select>
        <select name="preparation" aria-label="Подготовка отчёта"><option value="">Все подготовки</option><?php foreach ($preparations as $p): if ($filters['student'] && $filters['student']!==(int)$p['student_id']) continue; ?><option value="<?= (int)$p['id'] ?>" <?= $filters['preparation']===(int)$p['id']?'selected':'' ?>><?= esc($p['full_name'].' · '.$p['subject']) ?></option><?php endforeach; ?></select>
        <select name="report_sort" aria-label="Сортировка отчётов"><?php foreach (['recent'=>'Новые первыми','oldest'=>'Старые первыми','name'=>'По ФИО'] as $key=>$name): ?><option value="<?= $key ?>" <?= $reportSort===$key?'selected':'' ?>><?= $name ?></option><?php endforeach; ?></select>
        <button class="button secondary">Показать</button>
        <a data-drawer-link class="button primary" href="<?= esc(site_url('teacher/feedback/reports/create').'?'.http_build_query(array_intersect_key($reportQuery,array_flip(['student','preparation']))),'attr') ?>">＋ Добавить отчёт</a>
    </form>
    <div class="table-card"><table><thead><tr><th>Ученик / отчёт</th><th>Подготовка</th><th>Период</th><th>Создан</th><th>Действия</th></tr></thead><tbody>
        <?php foreach ($reportRows as $item): ?><tr data-object-row>
            <td><a data-object-primary href="<?= esc(site_url('teacher/feedback').'?'.http_build_query($reportQuery+['report'=>(int)$item['id']]),'attr') ?>"><strong><?= esc($item['full_name']) ?></strong><small><?= esc($item['title']) ?></small></a></td>
            <td><?= esc($item['subject'].' · '.$item['direction']) ?></td>
            <td><?= esc($item['period_from'].' — '.$item['period_through']) ?> <small><?= (new DateTimeImmutable($item['period_from']))->diff(new DateTimeImmutable($item['period_through']))->days+1 ?> дн.</small></td>
            <td><?= esc(Schedule::fromUtc($item['created_at'],$zone)->format('d.m.Y H:i')) ?></td>
            <td><?= view('feedback/report_actions',compact('item','reportQuery')) ?></td>
        </tr><?php endforeach; ?>
        <?php if (!$reportRows): ?><tr><td colspan="5">Сохранённых отчётов пока нет.</td></tr><?php endif; ?>
    </tbody></table></div>
    <?php if ($reportPage>1 || $next): ?><nav class="tabs"><?php foreach ([$reportPage-1=>'Назад',$reportPage+1=>'Далее'] as $n=>$label): if ($n<1 || ($n>$reportPage && !$next)) continue; ?><a href="<?= esc(site_url('teacher/feedback').'?'.http_build_query(array_replace($reportQuery,['report_page'=>$n])),'attr') ?>"><?= $label ?></a><?php endforeach; ?></nav><?php endif; ?>
</section>
<?php if ($report): ?>
<section class="report-preview">
    <div class="page-head"><div><h2>Предпросмотр</h2><small>Сохранён <?= esc(Schedule::fromUtc($report['updated_at'],$zone)->format('d.m.Y H:i')) ?></small></div>
        <?= view('feedback/report_actions',['item'=>$report,'reportQuery'=>$reportQuery,'preview'=>true]) ?>
        <a class="button secondary" href="<?= esc(site_url('teacher/feedback').'?'.http_build_query($reportQuery),'attr') ?>">Закрыть</a>
    </div>
    <?= view('feedback/report_document',compact('report')) ?>
</section>
<?php endif; ?>

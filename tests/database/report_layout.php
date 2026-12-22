<?php
declare(strict_types=1);

use App\Libraries\Feedback\ReportPdf;

define('APPPATH', dirname(__DIR__, 2).'/app/');
require APPPATH.'Libraries/Feedback/ReportPdf.php';

$rows = [];
for ($i = 1; $i <= 120; ++$i) {
    $rows[] = [(new DateTimeImmutable('2030-01-01'))->modify("+$i days")->format('d.m.Y'),
        $i % 2 ? 'Индивидуальное' : 'Групповое', 'Химия', sprintf('Практика %03d', $i)];
}
$pdf = (new ReportPdf())->render([
    ['type'=>'title','text'=>'Проверка длинного отчёта'],
    ['type'=>'paragraph','text'=>'Синтетические данные для проверки переноса таблицы и графика.'],
    ['type'=>'chart','chart'=>['series'=>[[
        'scale'=>'Тестовая шкала', 'maximum'=>100, 'goals'=>['minimum'=>60,'desired'=>85],
        'points'=>[['date'=>'2030-01-01','value'=>54],['date'=>'2030-02-01','value'=>78],
                   ['date'=>'2030-03-01','value'=>71],['date'=>'2030-04-01','value'=>87]],
    ]]]],
    ['type'=>'heading','text'=>'Занятия'],
    ['type'=>'table','headers'=>['Дата','Тип','Раздел','Тема'],'rows'=>$rows],
]);
if (substr_count($pdf,'/Type /Page /Parent') < 5 || !str_contains($pdf,'/F1 12.00 Tf')) {
    throw new RuntimeException('Unexpected PDF pagination or body size');
}
file_put_contents($argv[1], $pdf);

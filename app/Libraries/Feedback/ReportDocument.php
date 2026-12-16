<?php

declare(strict_types=1);

namespace App\Libraries\Feedback;

use App\Libraries\Finance\Money;

final class ReportDocument
{
    /** A single presentation model for the HTML preview and downloadable PDF. */
    public static function blocks(array $report): array
    {
        $snapshot=json_decode($report['snapshot'],true,flags:JSON_THROW_ON_ERROR);
        $settings=json_decode($report['settings'],true,flags:JSON_THROW_ON_ERROR);
        $person=$snapshot['person'];
        $blocks=[
            ['type'=>'title','text'=>$report['title']],
            ['type'=>'paragraph','text'=>$person['full_name'].(!empty($person['school_grade'])?' · '.(int)$person['school_grade'].' класс':'').' · '.$person['subject'].' · '.$person['direction'].' · '.$person['exam_year']],
            ['type'=>'paragraph','text'=>$report['period_from'].' — '.$report['period_through'].' · '.$snapshot['zone']],
        ];
        $heading=static fn($name)=>['type'=>'heading','text'=>$name];
        $text=static fn($value)=>['type'=>'paragraph','text'=>$value];
        $tone=match($settings['tone']) {
            'warm'=>'Подведём итоги обучения за выбранный период.',
            'strict'=>'Итоги работы за указанный период.',
            default=>'Сводка обучения за выбранный период.',
        };
        $blocks[]=$heading('Обратная связь преподавателя');
        $blocks[]=$text($tone);
        foreach (['level'=>'Уровень','dynamic'=>'Динамика','homework'=>'Домашняя работа'] as $key=>$label) {
            if ($settings[$key]!=='') $blocks[]=$text($label.': '.LearningReports::OPTIONS[$key][$settings[$key]].'.');
        }
        foreach (LearningReports::NOTES as $key=>$label) {
            if ($settings[$key]!=='') { $blocks[]=$heading($label); $blocks[]=$text($settings[$key]); }
        }
        if (isset($snapshot['lessons'])) {
            $blocks[]=$heading('Учебный план и посещаемость');
            if (!$snapshot['plans']) $blocks[]=$text('Нет действующего учебного плана.');
            foreach ($snapshot['plans'] as $plan) {
                $blocks[]=['type'=>'progress','text'=>$plan['title'].' — проведено '.(int)$plan['done'].' из '.(int)$plan['total'].' (весь план)',
                    'value'=>$plan['total']?100*(int)$plan['done']/(int)$plan['total']:0];
            }
            $rows=$snapshot['lessons'];
            $counts=array_count_values(array_column($rows,'status'));
            $attend=array_count_values(array_values(array_filter(array_column($rows,'attendance'),'is_string')));
            $blocks[]=['type'=>'metrics','items'=>[
                'Всего за период'=>count($rows),'Проведено'=>$counts['confirmed']??0,'Запланировано'=>$counts['scheduled']??0,
                'Отменено'=>$counts['cancelled']??0,'Посещено'=>$attend['present']??0,
                'Пропущено'=>$attend['absent']??0,'Уважительная причина'=>$attend['excused']??0,
            ]];
            foreach (['confirmed'=>'Проведено за период','scheduled'=>'Запланировано за период','cancelled'=>'Отменено за период','conflict'=>'Конфликт расписания'] as $status=>$label) {
                $items=[];
                foreach ($rows as $row) if ($row['status']===$status) {
                    $items[]=[$row['date'],$row['type'],implode(' · ',$row['section'])?:'—',implode(' · ',$row['topic'])?:'—'];
                }
                if ($items) { $blocks[]=$heading($label);$blocks[]=['type'=>'table','headers'=>['Дата','Тип','Раздел','Тема'],'rows'=>$items]; }
            }
        }
        if (isset($snapshot['chart'])) {
            $blocks[]=$heading('Результаты ученика');
            $blocks[]=['type'=>'chart','chart'=>$snapshot['chart']];
            foreach ($snapshot['chart']['series'] ?? [] as $series) {
                $points=$series['points'];if (!$points) continue;$first=$points[0]['value'];$last=$points[count($points)-1]['value'];
                if (count($points)>1) $blocks[]=$text($series['scale'].' (макс. '.$series['maximum'].'): первый результат '.$first.', последний '.$last.'.');
            }
            if (isset($snapshot['homework'])) {
                $blocks[]=$text('Домашние задания за период: сдано '.(int)$snapshot['homework']['handed_in'].', принято '.(int)$snapshot['homework']['accepted'].'.');
            }
        }
        if (isset($snapshot['finance'])) {
            $f=$snapshot['finance'];
            $blocks[]=$heading('Оплаты и баланс');
            $blocks[]=['type'=>'metrics','items'=>[
                'Распределено на подготовку за период'=>Money::label($f['allocated']),
                'Денежный баланс'=>Money::label($f['cents']),'Доступно занятий'=>(int)$f['lessons'],'Сохранённый остаток'=>Money::label($f['retained_cents']),
            ]];
            $blocks[]=$text('Баланс на момент формирования отчёта. Сохранённый остаток входит в денежный баланс. Финансовая зона: '.($f['zone']??'—').'.');
        }
        return $blocks;
    }
}


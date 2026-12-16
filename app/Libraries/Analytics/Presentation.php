<?php

declare(strict_types=1);

namespace App\Libraries\Analytics;

use App\Libraries\Finance\Money;

final class Presentation
{
    public static function percent(int|string|null $value): string
    {
        return $value === null ? 'Нет данных' : number_format((float) $value,1,',','') . '%';
    }

    public static function ratio(int|string $part, int|string $total): ?string
    {
        return (int) $total === 0 ? null : (string) ((int) $part * 100 / (int) $total);
    }

    public static function metrics(array $reports): array
    {
        $items = [];
        if (isset($reports['people'])) {
            $p = $reports['people']['counts'];
            $items['Ученики'] = [
                ['Всего',$p['students'],null,'Карточки преподавателя или ученики его подготовок.'],
                ['Активные',$p['active_students'],null,'Текущий статус активен.'],
                ['Архивные',$p['archived_students'],null,'Текущий статус архивный.'],
                ['Новые',$p['newcomers'],null,'Дата создания карточки внутри периода.'],
                ['Активные подготовки',$p['preparations'],null,'Текущий статус подготовки активен.'],
                ['Завершённые подготовки',$p['completed'],null,'Статус «Завершена» и дата окончания внутри периода.'],
            ];
        }
        if (isset($reports['calendar'])) {
            $calendar = $reports['calendar'];
            foreach (['scheduled'=>['Запланировано','Дата начала в периоде, текущий статус запланирован.'],
                'held'=>['Проведено','Уникальные подтверждённые занятия по дате начала.'],
                'cancelled'=>['Отменено','Текущая отмена, дата начала в периоде.'],
                'moved'=>['Перенесено','Уникальные занятия с переносом или заменой в журнале за период.'],
                'absent'=>['Пропуски','Отметки «Неявка» на проведённых занятиях.'],
                'excused'=>['Уважительный пропуск','Отдельные отметки без включения в посещаемость.']] as $key=>[$label,$help]) {
                $items['Занятия'][] = [$label,$calendar['current'][$key],$calendar['previous'][$key],$help];
            }
            $items['Занятия'][] = ['Часы преподавания',number_format($calendar['current']['seconds']/3600,2,',',''),
                number_format($calendar['previous']['seconds']/3600,2,',',''),'Продолжительность проведённых занятий, один раз на занятие.'];
            $attendance = static fn (array $r): string => self::percent(self::ratio($r['present'],(int) $r['present']+(int) $r['absent']));
            $items['Занятия'][] = ['Посещаемость',$attendance($calendar['current']),$attendance($calendar['previous']),
                'Присутствия ÷ (присутствия + неявки). Неотмеченные и уважительные пропуски исключены.'];
        }
        if (isset($reports['finance'])) {
            $finance = $reports['finance'];
            foreach ([
                'gross'=>['Подтверждённые поступления','Записи о подтверждении поступлений по учётной дате.'],
                'corrections'=>['Корректировки поступлений','Знаковая сумма событий корректировки в периоде.'],
                'received'=>['Поступления с корректировками','Подтверждённые поступления плюс корректировки за период.'],
                'allocated'=>['Распределено с отменами','Распределения минус отмены распределений.'],
                'reversed'=>['Отмены распределений','Знаковая сумма операций отмены распределений.'],
                'earned'=>['Стоимость использованных занятий','Списания за занятия минус возвраты занятий.'],
                'returned'=>['Возвраты занятий','Знаковая стоимость корректирующих возвратов в пакеты.'],
            ] as $key=>[$label,$help]) {
                $allowed = $finance['cash'] || !in_array($key,['gross','corrections','received'],true);
                $items['Финансы'][] = [$label,$allowed ? Money::label($finance['current'][$key]) : 'Не атрибутируется',
                    $allowed ? Money::label($finance['previous'][$key]) : null,$help];
            }
            $items['Финансы'][] = ['Использовано занятий',$finance['current']['used'],$finance['previous']['used'],'Знаковая сумма целых списаний и возвратов.'];
            $items['Финансы'][] = ['Аннулировано пакетов',$finance['current']['voided'],$finance['previous']['voided'],'Отдельные события аннулирования пакетов.'];
            foreach (['available_cents'=>['Денежный остаток пакетов','Денежный остаток пакетов: свободные слоты и сохранённые средства после списания 50%.'],
                'expired_cents'=>['Стоимость истёкших занятий','Стоимость свободных слотов просроченных пакетов.'],
                'unspent'=>['Свободные средства на подготовках','Действующие распределения минус финансирование неаннулированных пакетов.']] as $key=>[$label,$help]) {
                $items['Финансы'][] = [$label,Money::label($finance['stock'][$key]),null,$help];
            }
            $items['Финансы'][] = ['Оставшиеся занятия',$finance['stock']['available_lessons'],null,'Количество свободных неистёкших слотов на сегодня.'];
            $items['Финансы'][] = ['Просроченные пакеты',$finance['stock']['expired_packages'],null,'Истёкшие неаннулированные пакеты на учётную дату.'];
        }
        if (isset($reports['progress'])) {
            $scores = $reports['progress'];
            $items['Успеваемость'] = [
                ['Проверочные работы',$scores['current']['assessed'],$scores['previous']['assessed'],'Оценки проверочных по дате результата.'],
                ['Средняя успеваемость',self::percent($scores['current']['assessment_average']),self::percent($scores['previous']['assessment_average']),
                    'Среднее процентов проверочных. Балл каждой оценки делится на максимум.'],
                ['Средний результат домашних',self::percent($scores['current']['homework_average']),self::percent($scores['previous']['homework_average']),
                    'Среднее числовых оценок принятых попыток. Текстовые оценки исключены.'],
            ];
        }
        if (isset($reports['homework'])) {
            $home = $reports['homework'];
            foreach (['assigned'=>['Назначено','Уникальные назначения по дате публикации.'],
                'submitted'=>['Отправлено','Уникальные назначения с отправкой в периоде.'],
                'attempts'=>['Попыток','Все отправки, включая повторные.'],
                'reviewed'=>['Проверено','Уникальные работы с проверкой в периоде.'],
                'accepted'=>['Принято','Уникальные работы с принятой попыткой в периоде.'],
                'returned'=>['Возвращено','Уникальные работы с возвращённой попыткой в периоде.']] as $key=>[$label,$help]) {
                $items['Домашние задания'][] = [$label,$home['current'][$key],$home['previous'][$key],$help];
            }
            $accept = static fn (array $r): string => self::percent(self::ratio($r['accepted'],$r['reviewed']));
            $review = static fn (array $r): string => $r['review_seconds'] === null ? 'Нет данных' : number_format((float) $r['review_seconds']/3600,2,',','') . ' ч.';
            $items['Домашние задания'][] = ['Доля принятых работ',$accept($home['current']),$accept($home['previous']),'Принятые уникальные работы ÷ проверенные уникальные.'];
            $items['Домашние задания'][] = ['Среднее время проверки',$review($home['current']),$review($home['previous']),'Средняя разница проверки и сдачи по корректным парам дат попыток.'];
            $items['Домашние задания'][] = ['На проверке',$home['stock']['waiting'],null,'Опубликованные работы со статусом «Отправлено» сейчас.'];
            $items['Домашние задания'][] = ['Просрочено',$home['stock']['late'],null,'Открытые работы, требующие ответа ученика, после срока.'];
        }
        if (isset($reports['learning'])) {
            $plan = $reports['learning']['planStats'];
            $items['Учебные планы'] = [
                ['Назначенные программы',$plan['plans'],null,'Все индивидуальные экземпляры в выборке.'],
                ['Завершённые программы',$plan['completed'],null,'Есть активные темы и все завершены.'],
                ['Прохождение планов',self::percent(self::ratio($plan['done'],$plan['total'])),null,'Завершённые активные темы ÷ все активные темы и подтемы.'],
                ['Завершено тем',$plan['done'],null,'Текущие статусы активных тем. Структурные разделы исключены.'],
                ['Темы в работе',$plan['working'],null,'Активные темы со статусом «В процессе».'],
                ['Пропущено тем',$plan['skipped'],null,'Активные темы со статусом «Пропущено».'],
                ['Просроченные темы',$plan['overdue'],null,'Не начатые или открытые темы после локального срока.'],
                ['Планы с отставанием',$plan['behind'],null,'Целевая дата прошла, остаются незавершённые темы.'],
                ['Завершения за период',$reports['learning']['changes']['current_count'],$reports['learning']['changes']['previous_count'],
                    'Переходы по журналу в «Завершено», включая повторное прохождение.'],
            ];
        }
        return $items;
    }

    public static function charts(array $reports): array
    {
        $charts = [];
        if (isset($reports['finance'])) {
            $f = $reports['finance'];
            $charts[] = [$f['cash'] ? 'Поступления по месяцам' : 'Распределения по месяцам','Рубли', $f['series'],
                $f['cash'] ? ['cash'=>'Поступления с корректировками'] : ['allocated'=>'Распределения с отменами'],Money::label(...)];
        }
        if (isset($reports['calendar'])) {
            $charts[] = ['Проведённые занятия','Занятия',$reports['calendar']['series'],['held'=>'Проведено'],strval(...)];
            $attendance = array_map(static function (array $row): array {
                return $row + ['attendance'=>self::ratio($row['present'],(int) $row['present']+(int) $row['absent'])];
            },$reports['calendar']['series']);
            $charts[] = ['Посещаемость','%', $attendance,['attendance'=>'Доля присутствий'],self::percent(...)];
        }
        if (isset($reports['progress'])) {
            $charts[] = ['Динамика оценок','%', $reports['progress']['series'],
                ['assessment'=>'Проверочные','homework'=>'Принятые домашние работы'],self::percent(...)];
        }
        if (isset($reports['homework'])) {
            $charts[] = ['Динамика домашних работ','Уникальные работы',$reports['homework']['series'],['submitted'=>'Сдано','accepted'=>'Принято'],strval(...)];
        }
        if (isset($reports['learning'])) {
            $charts[] = ['Динамика прохождения тем','Завершения',$reports['learning']['series'],['completed'=>'Завершения тем'],strval(...)];
        }
        return $charts;
    }

    public static function cell(mixed $value): string
    {
        $text = (string) $value;
        if (preg_match('/^[\x00-\x20\p{Z}\x{FEFF}]*[=+@-]|^[\x00-\x1f]/u',$text)
            && ! preg_match('/^-?[0-9]+(?:[.,][0-9]+)?$/D',$text)) {
            return "'" . $text;
        }
        return $text;
    }

    public static function writeCsv(array $rows): string
    {
        $stream = fopen('php://temp','w+b');
        fwrite($stream,"\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($stream,array_map(self::cell(...),$row),';','"','',"\r\n");
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        return $csv;
    }
}


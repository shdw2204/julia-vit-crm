<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Analytics\AcademicReport;
use App\Libraries\Analytics\FinanceReport;
use App\Libraries\Analytics\Presentation;
use App\Libraries\Analytics\Scope;
use App\Libraries\UserTimeZone;
use CodeIgniter\Exceptions\PageNotFoundException;
use DomainException;
use CodeIgniter\Database\BaseConnection;
use RuntimeException;
use Throwable;

final class Analytics extends BaseController
{
    private const TITLES = ['overview'=>'Общая аналитика','student'=>'Аналитика ученика','preparation'=>'Аналитика подготовки',
        'group'=>'Аналитика группы','finance'=>'Финансовая аналитика','progress'=>'Аналитика успеваемости'];

    public function show(string $section = 'overview', int $id = 0)
    {
        return $this->renderReport($section,$id,false);
    }

    public function export(string $section = 'overview', int $id = 0)
    {
        return $this->renderReport($section,$id,true);
    }

    private function renderReport(string $section, int $id, bool $export)
    {
        if (session('user_role') !== 'teacher' || !isset(self::TITLES[$section])) {
            throw PageNotFoundException::forPageNotFound();
        }
        $teacher = (int) session('user_id');
        $db = db_connect();
        if (! $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY') || ! $db->transBegin()) {
            throw new RuntimeException('Cannot start a read-only analytics snapshot.');
        }
        try {
            $response = $this->snapshot($db,$teacher,$section,$id,$export);
            if (! $db->transStatus() || ! $db->transCommit()) {
                throw new RuntimeException('Cannot finish the analytics snapshot.');
            }
            return $response;
        } catch (Throwable $error) {
            $db->transRollback();
            $db->resetTransStatus();
            throw $error;
        }
    }

    private function snapshot(BaseConnection $db, int $teacher, string $section, int $id, bool $export)
    {
        $zone = UserTimeZone::forUser($db,$teacher);
        $forced = in_array($section,['student','preparation','group'],true) ? [$section=>$id] : [];
        try {
            $scope = new Scope($db,$teacher,$zone,$this->request->getGet(),$forced);
        } catch (DomainException $error) {
            return $this->response->setStatusCode(400)->setBody(view('analytics/error',['message'=>$error->getMessage()]));
        }
        $academic = new AcademicReport($scope);
        $reports = match ($section) {
            'finance'=>['finance'=>(new FinanceReport($scope))->build()],
            'progress'=>['progress'=>$academic->progress(),'homework'=>$academic->homework()],
            default=>[
                'people'=>$academic->people(),'calendar'=>$academic->calendar(),'finance'=>(new FinanceReport($scope))->build(),
                'progress'=>$academic->progress(),'homework'=>$academic->homework(),'learning'=>$academic->learning(),
            ],
        };
        if ($section === 'student' || $scope->filters['student']) {
            $reports['feedback'] = $academic->feedback();
        }
        $metrics = Presentation::metrics($reports);
        $charts = Presentation::charts($reports);
        $path = 'teacher/analytics' . ($section === 'overview' ? '' : "/$section") . ($id > 0 ? "/$id" : '');
        $heading = self::TITLES[$section];
        if ($forced !== []) {
            $row = match ($section) {
                'student'=>$db->table('students')->select('full_name AS title')->where('id',$id)->get()->getRowArray(),
                'preparation'=>$db->query('SELECT CONCAT(s.full_name," · ",sub.name) AS title FROM preparations p
                    JOIN students s ON s.id=p.student_id JOIN subjects sub ON sub.id=p.subject_id WHERE p.id=? AND p.created_by=?',
                    [$id,$teacher])->getRowArray(),
                'group'=>$db->table('student_groups')->select('name AS title')->where('id',$id)->get()->getRowArray(),
            };
            $heading .= ' · ' . ($row['title'] ?? '');
        }
        if ($export) {
            return $this->csv($section,$heading,$scope,$metrics,$charts,$reports);
        }
        $options = $this->options($scope);
        $exportPath = $section === 'overview' ? 'teacher/analytics/export' : $path . '/export';
        return $this->response->setHeader('Cache-Control','private, no-store')->setBody(
            view('analytics/report',compact('path','exportPath','heading','scope','metrics','charts','reports','options','forced','section')));
    }

    private function options(Scope $scope): array
    {
        $db = $scope->db;
        $teacher = $scope->teacher;
        $pupils = $db->query('SELECT s.id,s.full_name FROM students s WHERE s.created_by=? OR EXISTS
           (SELECT 1 FROM preparations p WHERE p.student_id=s.id AND p.created_by=?) ORDER BY s.full_name,s.id',
           [$teacher,$teacher])->getResultArray();
        $preps = $db->query("SELECT p.id,CONCAT(s.full_name,' · ',sub.name,' · ',d.name,' ',p.exam_year) AS title,
            p.subject_id,sub.name AS subject,p.direction_id,d.name AS direction FROM preparations p
            JOIN students s ON s.id=p.student_id JOIN subjects sub ON sub.id=p.subject_id JOIN directions d ON d.id=p.direction_id
            WHERE p.created_by=? ORDER BY s.full_name,p.id",[$teacher])->getResultArray();
        $groups = $db->query('SELECT g.id,g.name FROM student_groups g WHERE EXISTS (SELECT 1 FROM group_memberships m
            JOIN preparations p ON p.id=m.preparation_id WHERE m.group_id=g.id AND p.created_by=?) ORDER BY g.name,g.id',
            [$teacher])->getResultArray();
        return ['student'=>array_column($pupils,'full_name','id'),'preparation'=>array_column($preps,'title','id'),
            'subject'=>array_column($preps,'subject','subject_id'),'direction'=>array_column($preps,'direction','direction_id'),
            'group'=>array_column($groups,'name','id')];
    }

    private function csv(string $section, string $heading, Scope $scope, array $metrics, array $charts, array $reports)
    {
        $params = $scope->params();
        $rows = [[$heading,$params['from'],$params['through'],$scope->zone->getName()],
            ['Раздел','Показатель','Период','Предыдущий период','Метод расчёта']];
        foreach ($metrics as $title=>$items) {
            foreach ($items as $item) {
                $rows[] = [$title,...$item];
            }
        }
        foreach ($charts as [$title,$unit,$series,$labels,$formatter]) {
            $rows[] = [];
            $rows[] = [$title,'Интервал',...array_values($labels)];
            foreach ($series as $row) {
                $rows[] = [$unit,$row['label'],...array_map(static fn ($key) => $row[$key] === null ? '' : $formatter($row[$key]),array_keys($labels))];
            }
        }
        if (isset($reports['finance'])) {
            $rows[] = ['Подготовка','Ученик','Предмет','Распределено, коп.','Списано за вычетом возвратов, коп.','Занятий'];
            foreach ($reports['finance']['byPrep'] as $row) {
                $rows[] = [$row['id'],$row['full_name'],$row['subject'],$row['allocated'],$row['earned'],$row['used']];
            }
            $rows[] = ['Ученик','Поступления, коп.','Корректировки, коп.'];
            foreach ($reports['finance']['byStudent'] as $row) {
                $rows[] = [$row['full_name'],$row['received'],$row['corrections']];
            }
            $rows[] = ['Подготовка','Ученик','Предмет','Свободные средства, коп.','Осталось занятий','Стоимость остатка, коп.','Истёкшая стоимость, коп.'];
            foreach ($reports['finance']['balances'] as $row) {
                $rows[] = [$row['id'],$row['full_name'],$row['subject'],$row['unspent'],$row['available_lessons'],$row['available_cents'],$row['expired_cents']];
            }
            if ($reports['finance']['payments'] !== []) {
                $rows[] = ['Платёж','Дата поступления','Номер платежа','Поступления в периоде, коп.'];
                foreach ($reports['finance']['payments'] as $row) {
                    $rows[] = [$row['id'],$row['received_on'],$row['reference'],$row['received']];
                }
            }
        }
        if (isset($reports['progress'])) {
            $rows[] = ['Ученик','Работа','Источник','Дата UTC','Процент'];
            foreach ($reports['progress']['items'] as $row) {
                $rows[] = [$row['full_name'],$row['title'],$row['source'],$row['happened_at'],$row['percentage']];
            }
        }
        if (isset($reports['people'])) {
            $rows[] = ['Подготовка','Ученик','Предмет','Направление','Проведено','Присутствий','Неявок','Средний результат ученика, %','Сдано учеником','Принято работ'];
            foreach ($reports['people']['roster'] as $row) {
                $stats = $reports['calendar']['individual'][$row['id']] ?? ['held'=>0,'present'=>0,'absent'=>0];
                $grades = $reports['progress']['learners'][$row['student_id']] ?? [];
                $homework = $reports['homework']['learners'][$row['student_id']] ?? [];
                $rows[] = [$row['id'],$row['full_name'],$row['subject'],$row['direction'],$stats['held'],$stats['present'],$stats['absent'],
                    $grades['assessment'] ?? null,$homework['submitted'] ?? 0,$homework['accepted'] ?? 0];
            }
        }
        if (isset($reports['learning'])) {
            $rows[] = ['Назначение','Ученик','Программа','Завершено тем','Всего тем','Просрочено'];
            foreach ($reports['learning']['plans'] as $row) {
                $rows[] = [$row['id'],$row['full_name'],$row['title'],$row['done'],$row['total'],$row['overdue']];
            }
        }
        return $this->response->setContentType('text/csv','UTF-8')
            ->setHeader('Content-Disposition',"attachment; filename=analytics-$section.csv")
            ->setHeader('X-Content-Type-Options','nosniff')->setHeader('Cache-Control','private, no-store')
            ->setBody(Presentation::writeCsv($rows));
    }
}

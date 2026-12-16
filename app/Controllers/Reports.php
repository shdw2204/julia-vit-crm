<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Feedback\LearningReports;
use App\Libraries\UserTimeZone;
use CodeIgniter\Exceptions\PageNotFoundException;
use DateTimeImmutable;
use DomainException;

final class Reports extends BaseController
{
    private function service(): LearningReports
    {
        if (session('user_role')!=='teacher') throw PageNotFoundException::forPageNotFound();
        $db=db_connect();
        $teacher=(int)session('user_id');
        return new LearningReports($db,$teacher,UserTimeZone::forUser($db,$teacher));
    }

    public function form(?int $id=null): string
    {
        $service=$this->service();
        $report=$id===null?null:$service->get($id);
        $preparations=$service->preparations();
        $prep=(int)filter_var($this->request->getGet('preparation'),FILTER_VALIDATE_INT);
        $student=(int)filter_var($this->request->getGet('student'),FILTER_VALIDATE_INT);
        if (!$prep && $student) {
            $available=array_values(array_filter($preparations,fn($p)=>(int)$p['student_id']===$student));
            if (count($available)===1) $prep=(int)$available[0]['id'];
        }
        $zone=UserTimeZone::forUser(db_connect(),(int)session('user_id'));
        $today=new DateTimeImmutable('today',$zone);
        return view('feedback/report_form',compact('report','preparations','prep','student','today'));
    }

    public function save(?int $id=null)
    {
        try {
            $saved=$this->service()->save($id,$this->request->getPost());
            return redirect()->to(site_url('teacher/feedback').'?report='.$saved,303)->with('success','Отчёт сохранён.');
        } catch (DomainException $failure) {
            return redirect()->to(site_url('teacher/feedback/reports/'.($id===null?'create':$id.'/edit')),303)
                ->withInput()->with('error',$failure->getMessage());
        }
    }

    private function returnUrl(?int $report=null): string
    {
        $raw=$this->request->getPost('context');
        $filters=[];
        if (is_array($raw)) {
            foreach (['student','preparation','report_page'] as $name) {
                $value=filter_var($raw[$name]??null,FILTER_VALIDATE_INT);
                if ($value>0) $filters[$name]=$value;
            }
            if (in_array($raw['report_sort']??null,['recent','oldest','name'],true)) $filters['report_sort']=$raw['report_sort'];
        }
        if ($report!==null) $filters['report']=$report;
        return site_url('teacher/feedback').($filters?'?'.http_build_query($filters):'');
    }

    public function duplicate(int $id)
    {
        $key=$this->request->getPost('request_key');
        if (!is_string($key)) throw PageNotFoundException::forPageNotFound();
        try {
            $saved=$this->service()->duplicate($id,$key);
            return redirect()->to($this->returnUrl($saved),303)->with('success','Создана копия отчёта.');
        } catch (DomainException $e) {
            return redirect()->to(site_url('teacher/feedback'),303)->with('error',$e->getMessage());
        }
    }

    public function delete(int $id)
    {
        if ($this->request->getPost('confirm')!=='1') return redirect()->to(site_url('teacher/feedback'),303)->with('error','Подтвердите удаление.');
        $this->service()->delete($id);
        return redirect()->to($this->returnUrl(),303)->with('success','Отчёт удалён.');
    }

    public function print(int $id)
    {
        $report=$this->service()->get($id);
        $pdf=(new \App\Libraries\Feedback\ReportPdf())->render(\App\Libraries\Feedback\ReportDocument::blocks($report));
        return $this->response->setHeader('Cache-Control','private, no-store')
            ->setHeader('Content-Type','application/pdf')
            ->setHeader('Content-Disposition','attachment; filename="learning-report.pdf"')
            ->setBody($pdf);
    }
}

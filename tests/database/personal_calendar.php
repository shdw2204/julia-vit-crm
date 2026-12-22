<?php
// Loaded only by calendar_smoke.php in the synthetic calendar database.
use App\Libraries\Calendar\CalendarService;
use App\Libraries\Notifications\NotificationEvents;
use App\Libraries\Notifications\NotificationStore;

$counts=static fn()=>array_map(fn($t)=>$db->table($t)->countAllResults(),
    ['finance_ledger','finance_slots','calendar_participants','learning_plan_lessons']);
$beforePersonal=$counts();
$personal=['type'=>'personal','personal_editor'=>'1','title'=>'Личный визит','color'=>'#187634','comment'=>'Запись',
    'starts_at'=>'2028-01-03T11:00','ends_at'=>'2028-01-03T11:23','alert_900'=>'1','alert_3600'=>'1'];
foreach (['10','11'] as $clock) {
    rejects(fn()=>$calendar->create(['starts_at'=>'2027-02-01T'.$clock.':30','ends_at'=>'2027-02-01T'.$clock.':55']+$personal,1),
        'Пересечение','blocking personal event checks group and individual calendar');
}
$pc=new CalendarService($db,new DateTimeZone('UTC'),new DateTimeImmutable('2028-01-01T00:00Z'));
$visit=$pc->create($personal,1);
$events=new NotificationEvents(new NotificationStore($db));
$notify=static fn()=>$db->table('notification_inbox')->where(['object_type'=>'personal','object_id'=>$visit])->get()->getResultArray();
$instant=strtotime('2028-01-03 11:00 UTC');
foreach ([3600,3600,900,900] as $seconds) $events->reminders($instant-$seconds);
check(count($notify())===2 && array_unique(array_map('intval',array_column($notify(),'user_id')))===[1],
    'only owner gets both selected reminders exactly once');
$pc->editPersonal($visit,['starts_at'=>'2028-01-04T11:00','ends_at'=>'2028-01-04T12:17']+$personal,1);
check($pc->entry($visit)['ends_at']==='2028-01-04 12:17:00','personal move preserves arbitrary new duration');
$pc->editPersonal($visit,['operation'=>'delete'],1);
$events->reminders($instant+86400-900);
check(count($notify())===2,'deleted personal event sends no further reminder');
$seriesInput=['frequency'=>'daily','finish'=>'count','times'=>'4','personal_mode'=>'informational']+$personal;
$pc->create($seriesInput,1);
$visits=static fn()=>$db->table('calendar_entries')->where(['type'=>'personal','title'=>'Личный визит','status'=>'scheduled'])
    ->orderBy('starts_at')->get()->getResultArray();
$list=$visits();
check(count($list)===4 && $list[3]['starts_at']==='2028-01-06 11:00:00','count includes initial occurrence');
$pc->editPersonal((int)$list[0]['id'],['ends_at'=>'2028-01-03T11:31']+$seriesInput,1);
$pc->editPersonal((int)$list[1]['id'],['expected_series'=>(string)$list[1]['series_id'],'scope'=>'following',
    'starts_at'=>'2028-01-04T11:30','ends_at'=>'2028-01-04T12:00','times'=>'2']+$seriesInput,1);
$list=$visits();
check(count($list)===3 && $list[0]['ends_at']==='2028-01-03 11:31:00' && $list[2]['starts_at']==='2028-01-05 11:30:00',
    'one exception survives series split');
$pc->editPersonal((int)$list[2]['id'],['operation'=>'delete','scope'=>'following'],1);
$pc->extend();
check(count($visits())===2,'removed tail never regenerates');
$pc->editPersonal((int)$list[0]['id'],['operation'=>'delete','scope'=>'unfinished'],1);
check(!$visits(),'stop all future personal versions');
foreach (['monthly'=>['01-31','02-29','03-31'],'biweekly'=>['01-31','02-14','02-28'],'weekdays'=>['01-31','02-02','02-07']] as $freq=>$expected) {
    $pc->create(['frequency'=>$freq,'day_1'=>'1','day_3'=>'1','times'=>'3','title'=>$freq,
        'starts_at'=>'2028-01-31T00:00','ends_at'=>'2028-02-01T00:00','all_day'=>'1']+$seriesInput,1);
    $days=$db->table('calendar_entries')->where('title',$freq)->orderBy('starts_at')->get()->getResultArray();
    check(array_map(fn($e)=>substr($e['starts_at'],5,5),$days)===$expected && $days[0]['ends_at']==='2028-02-02 00:00:00',
        'multi-day inclusive personal recurrence '.$freq);
}
$weekly=['title'=>'Бессрочно','frequency'=>'weekly','finish'=>'forever','personal_request'=>str_repeat('a',32)]+$seriesInput;
$pc->create($weekly,1);
rejects(fn()=>$pc->create($weekly,1),'уже сохранено','replayed personal drawer cannot duplicate a series');
$dates=static fn()=>array_column($db->table('calendar_entries')->where(['title'=>'Бессрочно','status'=>'scheduled'])
    ->orderBy('starts_at')->get()->getResultArray(),'starts_at');
$pc->extend();
check(count($dates())===13,'weekly personal events use 90-day horizon');
$next=new CalendarService($db,new DateTimeZone('Asia/Tokyo'),new DateTimeImmutable('2028-01-08T00:00Z'));
$next->extend();
$next->extend();
check(count($dates())===14 && $dates()[13]==='2028-04-03 11:00:00','only next personal slot generated in original zone');
$weeklyList=$db->table('calendar_entries')->where(['title'=>'Бессрочно','status'=>'scheduled'])
    ->orderBy('starts_at')->get()->getResultArray();
$pc->editPersonal((int)$weeklyList[1]['id'],['expected_series'=>(string)$weeklyList[1]['series_id'],
    'scope'=>'unfinished','starts_at'=>'2028-01-10T12:00','ends_at'=>'2028-01-10T12:35',
    'frequency'=>'weekly','finish'=>'date','until_date'=>'2028-01-17','title'=>'Бессрочно']+$seriesInput,1);
check($dates()===['2028-01-03 12:00:00','2028-01-10 12:00:00','2028-01-17 12:00:00'],
    'all future series edits retain earlier future slots with inclusive end date');
check($counts()===$beforePersonal,'no financial, attendance or learning-plan records from personal operations');

require __DIR__.'/personal_weekdays.php';

<?php
use App\Libraries\Finance\{FinanceRead,Payments};
// Included by finance_smoke.php after the existing migrated synthetic fixture.
if (!preg_match('/^crm_ci_[a-f0-9]{10}_finance$/D', $argv[1]) || $config['hostname'] !== '127.0.0.1'
    || $config['username'].'_finance' !== $argv[1]) {
    throw new RuntimeException('Residual safety tests require the isolated CI finance database.');
}
$now = '2027-08-06 15:00:00';
$makePreparation = static function (int $id) use ($db): void {
    $db->table('users')->insert(['id'=>$id,'email'=>"residual-$id@example.test",'password_hash'=>'fixture','role'=>'student','status'=>'active']);
    $db->table('students')->insert(['id'=>$id,'user_id'=>$id,'full_name'=>"Residual fixture $id",'created_by'=>1]);
    $db->table('preparations')->insert(['id'=>$id,'student_id'=>$id,'subject_id'=>1,'direction_id'=>1,'exam_year'=>2027,'format'=>'individual','created_by'=>1]);
};
$fundPackage = static function (int $prep, string $at) use ($exec,$allocate,$purchase,$why): int {
    $payment = $exec($at,'draft',['amount'=>'3000','received_on'=>substr($at,0,10),'student_id'=>(string)$prep]);
    $exec($at,'confirm',['id'=>(string)$payment]);
    return $purchase($at,$prep,'3000','2','90',(string)$allocate($at,$payment,$prep,'3000'));
};
$halfLesson = static function (int $prep,string $day) use ($lesson,$decide): void {
    [$id,[$participant]] = $lesson($day,'preparation:'.$prep,'14');
    $decide($day.' 15:00:00',$id,$participant,'pending','half');
};
$balance = static fn(int $prep,string $at): int => (int)(new FinanceRead($store($at),1))->preparationBalances([$prep])[$prep]['cents'];
$snapshot = static function () use ($db): array {
    $result = [];
    foreach (['finance_payments','finance_allocations','finance_packages','finance_slots','finance_funding','finance_residual_funding','finance_ledger','finance_requests','robokassa_test_orders','system_events'] as $table) {
        $result[$table] = $db->query("CHECKSUM TABLE $table")->getRowArray()['Checksum'];
    }
    return $result;
};
$makePreparation(10);
$source = $fundPackage(10,$now);
$halfLesson(10,'2027-08-07');
$now = '2027-08-07 15:00:00';
verified($balance(10,$now)===225000,'callback fixture has one free lesson and 75000 retained cents');
foreach (['payments.robokassaTestDatabase'=>$argv[1],'payments.robokassaPassword1'=>'synthetic-one','payments.robokassaPassword2'=>'synthetic-two'] as $key=>$value) {
    $_ENV[$key] = $value;
}
$db->table('system_preferences')->replace(['scope_id'=>0,'version'=>1,'values_json'=>json_encode(['payment_available'=>true,'payment_test'=>true,'payment_merchant'=>'SyntheticMerchant'])]);
$tariff = $exec($now,'tariff',['name'=>'Callback package','amount'=>'1500','lesson_count'=>'1','validity_days'=>'90']+$why);
$robo = new \App\Libraries\Finance\Robokassa($store($now));
$orderId = $robo->create(10,10,$tariff,bin2hex(random_bytes(16)));
$order = $robo->order(10,$orderId);
$sum = '1500.00'; $nonce = $order['nonce'];
$fields = ['OutSum'=>$sum,'InvId'=>(string)$orderId,'Shp_crm'=>$nonce,
    'SignatureValue'=>hash('sha256',"$sum:$orderId:synthetic-two:Shp_crm=$nonce")];
$proof = $robo->verify($fields);
verified($proof !== null && $robo->verify(array_replace($fields,['SignatureValue'=>str_repeat('0',64)]))===null,'signed callback verified and invalid signature refused');
$before = $snapshot();
$db->query("CREATE TRIGGER test_callback_rollback BEFORE UPDATE ON robokassa_test_orders FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic late callback failure'");
try {
    rejected(fn()=>$robo->settle($proof),'late callback error aborts settlement',RuntimeException::class);
} finally {
    $db->query('DROP TRIGGER test_callback_rollback');
}
verified($snapshot()===$before && $balance(10,$now)===225000,'callback failure rolls back payment, allocation, package, residual funding, journal and order');
$robo->settle($proof);
$paid = $robo->order(10,$orderId);
$transfer = $db->table('finance_residual_funding')->where('package_id',$paid['package_id'])->get()->getResultArray();
$funding = $db->table('finance_funding')->where('package_id',$paid['package_id'])->get()->getResultArray();
verified($paid['paid_at']!==null && count($transfer)===1 && (int)$transfer[0]['source_package_id']===$source
    && (int)$transfer[0]['amount_cents']===75000 && count($funding)===1 && (int)$funding[0]['amount_cents']===75000
    && (int)$store($now)->row('finance_payments',(int)$paid['payment_id'])['amount_cents']===150000
    && (new Payments($store($now)))->paymentBalance((int)$paid['payment_id'])['allocated']===150000
    && $balance(10,$now)===300000,'callback consumes retained money first, exact full receipt, excess remains on same preparation');
$before = $snapshot();
$robo->settle($robo->verify($fields));
verified($snapshot()===$before,'repeated signed callback changes no financial row');

$race = static function (int $prep, string $at, string $amount, array $sources) use ($db,$argv,$why,$snapshot,$balance,$store): void {
    $payload = ['preparation_id'=>(string)$prep,'amount'=>$amount,'lesson_count'=>'1','validity_days'=>'90','name'=>'Concurrent purchase','funding_ids'=>'']+$why;
    $keys = [bin2hex(random_bytes(16)),bin2hex(random_bytes(16))];
    $children = [];
    $beforeBalance = $balance($prep,$at);
    // Hold the real shared write lock until both independent PHP processes have connected.
    $db->transBegin();
    $db->query('SELECT id FROM calendar_write_lock WHERE id=1 FOR UPDATE');
    try {
        foreach ($keys as $key) {
            $process = proc_open([PHP_BINARY,__DIR__.'/residual_worker.php',$argv[1],$at,json_encode($payload,JSON_THROW_ON_ERROR),$key],
                [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if (!is_resource($process)) throw new RuntimeException('Worker start failed');
            fclose($pipes[0]);
            stream_set_timeout($pipes[1],20);
            $children[] = [$process,$pipes];
        }
        foreach ($children as [$process,$pipes]) {
            if (trim((string)fgets($pipes[1]))!=='READY') throw new RuntimeException('Worker did not connect');
        }
        // Both workers now compete for the same lock; do not allow either to read uncommitted funding.
        usleep(300000);
    } finally {
        $db->transCommit();
    }
    $results = [];
    foreach ($children as [$process,$pipes]) {
        $results[] = trim(stream_get_contents($pipes[1]));
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process)!==0) throw new RuntimeException('Concurrent worker failed: '.$error);
    }
    $winners = array_values(array_filter($results,fn($r)=>str_starts_with($r,'BOUGHT:')));
    verified(count($winners)===1 && in_array('INSUFFICIENT',$results,true),'concurrent purchases yield exactly one success and one insufficient-funds rejection');
    $winner = (int)substr($winners[0],7);
    $rows = $db->table('finance_residual_funding')->where('package_id',$winner)->orderBy('source_package_id')->get()->getResultArray();
    verified(array_map('intval',array_column($rows,'source_package_id'))===$sources
        && array_map('intval',array_column($rows,'amount_cents'))===array_fill(0,count($sources),75000)
        && $balance($prep,$at)===$beforeBalance
        && $db->table('finance_requests')->whereIn('request_key',$keys)->countAllResults()===1,
        'only winning request funded; every source used once; money conserved');
};
$makePreparation(11);
$one = $fundPackage(11,'2027-08-08 15:00:00');
$halfLesson(11,'2027-08-09');
$race(11,'2027-08-09 15:00:00','750',[$one]);
$makePreparation(12);
$first = $fundPackage(12,'2027-08-10 15:00:00');
$second = $fundPackage(12,'2027-08-10 15:00:00');
$halfLesson(12,'2027-08-11');
$exec('2027-08-11 15:00:00','freeze',['id'=>(string)$first]+$why);
$halfLesson(12,'2027-08-12');
$exec('2027-08-12 15:00:00','thaw',['id'=>(string)$first]+$why);
$now = '2027-08-12 15:00:00';
$before = $snapshot();
$db->query("CREATE TRIGGER test_residual_rollback BEFORE INSERT ON finance_ledger FOR EACH ROW BEGIN IF NEW.kind='package_created' AND NEW.preparation_id=12 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic residual purchase failure'; END IF; END");
try {
    rejected(fn()=>$purchase($now,12,'1500','1','90',''),'late failure in multi-source purchase',RuntimeException::class);
} finally {
    $db->query('DROP TRIGGER test_residual_rollback');
}
verified($snapshot()===$before,'multi-source failure rolls back all financial facts and request key');
$race(12,$now,'1500',[$first,$second]);
verified($integrity($now)===[],'callback and concurrent multi-source transfers reconcile with immutable history');

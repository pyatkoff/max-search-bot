<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/../services/Manager3ForecastCalibration.php';
require_once __DIR__.'/../services/Manager3ForecastObservations.php';
require_once __DIR__.'/../services/Manager3IdeaFeed.php';

function calibrationCheck(bool $valid,string $reason): void
{
    if (!$valid) throw new RuntimeException($reason);
    echo "PASS $reason\n";
}

$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$now=strtotime('2026-12-20 07:00 UTC');
calibrationCheck(Manager3ForecastCalibration::current($pdo,$now)===[],'optional migration can be absent');
$pdo->exec("CREATE TABLE conversations(id INTEGER PRIMARY KEY,customer_id INTEGER,customer_channel_id INTEGER,
    channel TEXT,external_chat_id TEXT,project_key TEXT,is_test INTEGER DEFAULT 0,lead_outcome TEXT,lead_sale_date TEXT,
    lead_sale_amount TEXT,lead_close_reason TEXT,lead_outcome_note TEXT,lead_outcome_updated_at TEXT,lead_outcome_manager_id INTEGER);
    CREATE TABLE manager_request_profiles(conversation_id INTEGER,version INTEGER,trip_id TEXT,boundary_message_id INTEGER,
    profile_json TEXT,context_sha256 TEXT,profile_sha256 TEXT,PRIMARY KEY(conversation_id,version));
    CREATE TABLE lead_outcome_trip_bindings(id INTEGER PRIMARY KEY,conversation_id INTEGER,manager_id INTEGER,
    operation_id TEXT,request_sha256 TEXT,trip_id TEXT,profile_version INTEGER,profile_sha256 TEXT,outcome_json TEXT,
    outcome_sha256 TEXT,scope_json TEXT,created_at TEXT);
    CREATE INDEX by_conversation ON lead_outcome_trip_bindings(conversation_id,id)");
$ddl=file_get_contents(__DIR__.'/../migrations/128_manager3_forecast_calibration.sql');
$pdo->exec(preg_replace(['/ CHARACTER SET ascii COLLATE ascii_bin/','/^ +KEY ix_m3_forecast_observed .*$/m',
    '/ ENGINE=InnoDB[^;]+;/'],['','',';'],$ddl));

$add=static function(int $id,int $age,?bool $won,string $source='sol',int $percent=50,?string $amount='142857.14',
        int $delay=5) use ($pdo,$now): void {
    $observed=$now-$age*86400;
    $at=gmdate('Y-m-d H:i:s',$observed+$delay*86400);
    $trip=str_pad(dechex($id),32,'0',STR_PAD_LEFT);
    $json=json_encode(['schema_version'=>1,'label'=>'PRIVATE_TRIP','fields'=>[]],JSON_THROW_ON_ERROR);
    $sha=hash('sha256',$json);
    $c=['id'=>$id,'customer_id'=>$id,'customer_channel_id'=>$id,'channel'=>'telegram','external_chat_id'=>'PRIVATE_'.$id,
        'project_key'=>'anytour','is_test'=>0,'lead_outcome'=>$won===null?'open':($won?'won':'lost'),
        'lead_sale_date'=>$won ? substr($at,0,10) : null,'lead_sale_amount'=>$won ? $amount : null,
        'lead_close_reason'=>$won===false ? 'plans_changed' : null,'lead_outcome_note'=>'PRIVATE_NOTE',
        'lead_outcome_updated_at'=>$at,'lead_outcome_manager_id'=>1];
    $pdo->prepare('INSERT INTO conversations VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute(array_values($c));
    $pdo->prepare('INSERT INTO manager_request_profiles VALUES (?,?,?,?,?,?,?)')->execute([$id,1,$trip,1,$json,$sha,$sha]);
    $pdo->prepare('INSERT INTO manager3_forecast_observations VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$id,$trip,$id,$id,'telegram',Manager3ForecastObservations::scopeHash($c),
            1,$sha,$source,$percent*10000,10000,$percent*100,$observed,$observed+2592000]);
    if ($won===null) return;
    $pdo->beginTransaction();
    SalesOutcomeTripBinding::append($pdo,$c,1,$trip,$sha,['version'=>1,'trip_id'=>$trip,'profile_sha256'=>$sha]);
    $pdo->prepare('UPDATE lead_outcome_trip_bindings SET created_at=? WHERE conversation_id=?')->execute([$at,$id]);
    $pdo->commit();
};
$report=static fn(bool $save=false)=>Manager3ForecastCalibration::report($pdo,$now,$save);
$active=static fn(int $at)=>Manager3ForecastCalibration::current($pdo,$at);
$add(10,30,true,'sol',50,'142857.14',30);
$add(11,60,false);
$add(12,40,true,'sol',50,null);
$add(13,40,null);
$add(14,29,true);
$add(15,80,false);
$add(16,151,false);
$add(17,40,true,'sol',50,'10000',31);
$add(18,40,false,'sol',50,null,0);
foreach (range(19,24) as $id) $add($id,40,true);
$pdo->exec("UPDATE lead_outcome_trip_bindings SET trip_id='other' WHERE conversation_id=19;
    UPDATE conversations SET external_chat_id='another' WHERE id=20;
    UPDATE conversations SET lead_outcome='open' WHERE id=21;
    UPDATE manager_request_profiles SET profile_sha256='broken' WHERE conversation_id=22;
    UPDATE lead_outcome_trip_bindings SET outcome_sha256='broken' WHERE conversation_id=23;
    INSERT INTO lead_outcome_trip_bindings (conversation_id,id) VALUES (24,9999)");
$add(25,40,true,'saved');
$pdo->exec('UPDATE manager3_forecast_observations SET horizon_unix=observed_unix+86400 WHERE conversation_id=25');
calibrationCheck($report()['sources']['saved']['check']['matched']===0,'capturing an older prediction cannot extend its original horizon');
$sample=$report()['sources']['sol'];
calibrationCheck($sample['check']['observations']===12 && $sample['check']['matched']===3
    && $sample['check']['sales']===2 && $sample['check']['amount_pairs']===2
    && $sample['check']['crm_commission_proxy_rub']===10000 && $sample['check']['expected_rub']===10000,
    'only timely, explicit CRM results for the right trip count and absent prices stay unknown');
calibrationCheck($sample['decision']==='insufficient' && $pdo->query('SELECT count(*) FROM manager3_forecast_calibration')->fetchColumn()===0,
    'report is read-only and an immature sample stays neutral');
$pdo->exec("CREATE TABLE modeled_conversion_profile_versions(id INTEGER PRIMARY KEY,project_key TEXT,platform TEXT,
        customer_key TEXT,conversation_id TEXT,profile_json TEXT);
    CREATE TABLE modeled_conversion_profile_sources(project_key TEXT,source_kind TEXT,source_id INTEGER,
        platform TEXT,customer_key TEXT,conversation_id TEXT,journal_id INTEGER,source_status TEXT);
    INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',10,'telegram','10','10',1,'scope_excluded')");
calibrationCheck($report()['sources']['sol']['check']['matched']===2,'a scope revoked after capture is excluded');
foreach (range(1,100) as $i) {
    $add(1000+$i,100,$i<=20);
    $add(2000+$i,40,$i<=20);
    $add(3000+$i,100,$i<=20,'baseline',5);
    $add(4000+$i,40,$i<=4,'baseline',5);
}
foreach (range(1,50) as $i) {
    $add(5000+$i,90,$i<=30,'saved',40);
    $add(6000+$i,30,$i<=30,'saved',40);
}
$result=$report(true);
$valid=$result['sources']['sol'];
calibrationCheck($valid['factor']===0.8 && $valid['adjusted_check']['brier']<$valid['check']['brier']
    && $result['sources']['baseline']['decision']==='no_improvement' && $result['sources']['saved']['factor']===1.2
    && !str_contains(json_encode($result),'PRIVATE') && $report(true)===$result,'later CRM results veto a harmful change, both bounds apply, reruns are stable');
$factors=$active($now);
$sol=['source'=>'sol','probability'=>0.5,'base_rub'=>10000,'value_rub'=>5000];
$saved=['source'=>'saved','probability'=>0.4,'base_rub'=>10000,'value_rub'=>4000];
$key=static fn(array $f,array $adjust)=>Manager3IdeaFeed::rank(['id'=>1,'manager_id'=>1],[
    'needed'=>true,'restricted'=>false,'task_id'=>null,'promise'=>false,'due'=>null,'since'=>$now-300,
],['input_id'=>1],$now,Manager3ForecastCalibration::value($f,$adjust))['sort'];
calibrationCheck($factors===['saved'=>1.2,'sol'=>0.8] && $key($sol,[])<$key($saved,[])
    && $key($sol,$factors)>$key($saved,$factors),'the refreshed aggregate actually changes the order within a commercial group');
calibrationCheck($active($now+172799)===$factors && !$active($now+172800) && !$active($now-1),
    'future and expired calibration cannot change the feed');
$pdo->exec("UPDATE manager3_forecast_calibration SET report_json='broken'");
calibrationCheck(!$active($now),'invalid calibration cannot hide a dialogue');
foreach (range(1,30) as $id) $add(7000+$id,40,null);
calibrationCheck($report(true)['sources']['sol']['decision']==='insufficient' && !isset($active($now)['sol']),
    'low coverage disables adjustments without turning outstanding results into losses');

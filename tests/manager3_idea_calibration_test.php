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
    CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,
        actor_type TEXT,actor_id TEXT,payload_json TEXT);
    CREATE INDEX by_conversation_event ON conversation_events(conversation_id,id);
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
    $receipt=ConversationRecordClock::stamp(['version'=>1,'origin'=>'existing_sales_pipeline',
        'producer'=>'sales_pipeline_manager_assertion','evidence_basis'=>'manager_operational_assertion',
        'scope'=>['project_key'=>'anytour','platform'=>'telegram','customer_key'=>(string)$id,'conversation_id'=>(string)$id],
        'actor_role'=>'manager','outcome'=>$c['lead_outcome'],'reason_key'=>$c['lead_close_reason'],
        'sale_date'=>$c['lead_sale_date'],'sale_amount'=>$c['lead_sale_amount']],$observed+$delay*86400);
    $pdo->prepare("INSERT INTO conversation_events (conversation_id,event_type,actor_type,actor_id,payload_json)
        VALUES (?,'sales_pipeline_outcome_observed','manager','1',?)")->execute([$id,json_encode($receipt)]);
};
$report=static fn(bool $save=false)=>Manager3ForecastCalibration::report($pdo,$now,$save);
$active=static fn(int $at)=>Manager3ForecastCalibration::current($pdo,$at);
require_once __DIR__.'/../services/Manager3ForecastValidation.php';
$validation=static fn()=>Manager3ForecastValidation::collect($pdo,$now);
$empty=['validation_recorded'=>0,'validation_observations'=>0,'validation_matched'=>0,'validation_sales'=>0];
calibrationCheck($validation()===$empty,'no historical estimates is distinct from a measured zero conversion');
$ledger=static function(string $json) use($pdo,$now):array {
    $pdo->exec('PRAGMA query_only=ON');
    try {return Manager3ForecastCalibration::commissionReport($pdo,$now,$json);}
    finally {$pdo->exec('PRAGMA query_only=OFF');}
};
$lines=[];
foreach (range(101,120) as $id) {
    // Deliberately between the training and validation periods. This review
    // covers mature forecasts, never the gap as a source of training data.
    $add($id,70,$id<=110);
    if ($id<=110) {
        $trip=str_pad(dechex($id),32,'0',STR_PAD_LEFT);
        $lines[]=[$id,$trip,$trip,800000];
    }
}
$audit=$ledger(json_encode($lines));
calibrationCheck($audit===['observations'=>20,'sales'=>10,'losses'=>10,'submitted'=>10,'paired_sales'=>10,
    'ready'=>true,'gross_commission_error_bps'=>2000] && $validation()===['validation_recorded'=>1]+$empty
    && $pdo->query('SELECT COUNT(*) FROM manager3_forecast_calibration')->fetchColumn()===0,
    'commission review uses owner-supplied kopecks on matched sales and zero for confirmed losses, never a 7 percent proxy');
foreach ([1,2,3] as $i) {
    $wrong=$lines;
    $wrong[0][$i]=$i===3 ? 99999999 : str_repeat('f',32);
    $partial=$ledger(json_encode($wrong));
    calibrationCheck(!$partial['ready'] && $partial['paired_sales']===9 && $partial['gross_commission_error_bps']===null,
        'a different trip, operation or impossible commission cannot supply a missing label');
}
foreach (['{}','[]','bad',json_encode([...$lines,$lines[0]]),json_encode([[101,$trip,$trip,-1]]),
    json_encode([[101,$trip,$trip,'800000']]),json_encode([[101,$trip,$trip,5000,'private']])] as $bad) {
    try {
        $ledger($bad);
        throw new RuntimeException('unexpected ledger acceptance');
    } catch (InvalidArgumentException $invalid) {
        calibrationCheck($invalid->getMessage()==='invalid_commissions','invalid or duplicate commission input fails closed');
    }
}
foreach ([
    "DELETE FROM conversation_events WHERE conversation_id=101",
    "INSERT INTO conversation_events (conversation_id,event_type) VALUES (101,'sales_pipeline_outcome_observed')",
    "UPDATE manager3_forecast_observations SET observed_unix=observed_unix+5*86400-60 WHERE conversation_id=101",
    "UPDATE manager3_forecast_observations SET observed_unix=observed_unix+6*86400 WHERE conversation_id=101",
    "UPDATE conversations SET external_chat_id='another' WHERE id=101",
    "UPDATE manager3_forecast_observations SET observed_unix=$now-86400,horizon_unix=$now+86400 WHERE conversation_id=101"
] as $change) {
    $pdo->exec('SAVEPOINT invalid_pair; '.$change);
    $invalid=$ledger(json_encode($lines));
    calibrationCheck($invalid['paired_sales']===9 && !$invalid['ready'] && $invalid['gross_commission_error_bps']===null,
        'actual commission cannot qualify an ambiguous, late or immature forecast');
    $pdo->exec('ROLLBACK TO invalid_pair; RELEASE invalid_pair');
}
$pdo->exec('DELETE FROM manager3_forecast_observations; DELETE FROM conversation_events;
    DELETE FROM lead_outcome_trip_bindings; DELETE FROM manager_request_profiles; DELETE FROM conversations');
$none=$ledger(json_encode($lines));
calibrationCheck(!$none['observations'] && !$none['paired_sales'] && !$none['ready']
    && $none['gross_commission_error_bps']===null,'a ledger alone cannot supply a historical forecast or measured zero');
$add(14,29,true);
calibrationCheck($validation()===['validation_recorded'=>1]+$empty,'even a recorded win cannot leak into an immature control cohort');
$add(11,60,false);
calibrationCheck($validation()===['validation_recorded'=>1,'validation_observations'=>1,'validation_matched'=>1,'validation_sales'=>0],
    'one confirmed negative example gives a real zero in the matched set');
foreach ([
    'repeated'=>"INSERT INTO conversation_events (conversation_id,event_type) VALUES (11,'sales_pipeline_outcome_observed')",
    'absent'=>"DELETE FROM conversation_events WHERE conversation_id=11",
    'prior'=>"UPDATE conversation_events SET payload_json=json_set(payload_json,'$._recorded_clock.unix',".($now-61*86400).") WHERE conversation_id=11",
    'different manager'=>"UPDATE conversation_events SET actor_id='2' WHERE conversation_id=11",
    'changed outcome'=>"UPDATE conversation_events SET payload_json=json_set(payload_json,'$.outcome','won') WHERE conversation_id=11"
] as $reason=>$sql) {
    $pdo->exec('SAVEPOINT original');
    $pdo->exec($sql);
    calibrationCheck($validation()===['validation_recorded'=>1,'validation_observations'=>1]+$empty,
        'calibration excludes an uncertain result when the receipt is invalid ('.$reason.')');
    $pdo->exec('ROLLBACK TO original; RELEASE original');
}
$add(10,30,true,'sol',50,'142857.14',30);
$add(12,40,true,'sol',50,null);
$add(13,40,null);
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
$pdo->exec('PRAGMA query_only=ON');
calibrationCheck($validation()===['validation_recorded'=>1,'validation_observations'=>13,'validation_matched'=>3,'validation_sales'=>2],
    'the read-only control cohort counts unknown outcomes separately and discloses only counts');
$pdo->exec('PRAGMA query_only=OFF');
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
calibrationCheck($validation()===['validation_recorded'=>1,'validation_observations'=>12,'validation_matched'=>2,'validation_sales'=>1],
    'validation excludes revoked observations');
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
$pdo->exec("SAVEPOINT inconsistent; UPDATE manager3_forecast_calibration SET report_json=json_set(report_json,
    '$.sources.saved.adjusted_check.brier',1,'$.sources.sol.adjusted_check.sales',0)");
calibrationCheck(!$active($now),'invalid improvement evidence cannot enable a saved adjustment');
$pdo->exec('ROLLBACK TO inconsistent; RELEASE inconsistent');
$pdo->exec("UPDATE manager3_forecast_calibration SET report_json=json_set(report_json,
    '$.sources.saved.train.matched',0,'$.sources.sol.check.priced_sales',0)");
calibrationCheck(!$active($now),'a validation label without sufficient underlying evidence cannot change the feed');
$pdo->exec("UPDATE manager3_forecast_calibration SET report_json='broken'");
calibrationCheck(!$active($now),'invalid calibration cannot hide a dialogue');
foreach (range(1,30) as $id) $add(7000+$id,40,null);
calibrationCheck($report(true)['sources']['sol']['decision']==='insufficient' && !isset($active($now)['sol']),
    'low coverage disables adjustments without turning outstanding results into losses');

// Separate retrospective. The current stage, messages after the reply and the outcome itself
// must never enter the classifier. Only a journalled pre-reply customer turn can qualify.
$pdo->exec("ALTER TABLE modeled_conversion_profile_versions ADD COLUMN journal_cursor INTEGER;
    CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,
        channel TEXT,text TEXT,metadata_json TEXT);
    CREATE TABLE modeled_conversion_stream_versions(id INTEGER PRIMARY KEY, project_key TEXT,source_kind TEXT,
        source_id INTEGER,version_no INTEGER,observed_at_unix INTEGER,snapshot_json TEXT);
    CREATE TABLE customer_channels(id INTEGER PRIMARY KEY,customer_id INTEGER,project_key TEXT,channel TEXT,
        external_chat_id TEXT,external_user_id TEXT)");
$retro=static function()use($pdo,$now):array{
    $pdo->exec('PRAGMA query_only=ON');
    try {return Manager3ForecastValidation::retrospective($pdo,$now);}
    finally {$pdo->exec('PRAGMA query_only=OFF');}
};
$at=$now-40*86400;
foreach ([8001=>true,8002=>false] as $id=>$sold) {
    $add($id,40,$sold);
    $mid=10*$id;
    $pdo->exec("UPDATE manager_request_profiles SET boundary_message_id=$mid WHERE conversation_id=$id;
        INSERT INTO customer_channels VALUES($id,$id,'anytour','telegram','PRIVATE_$id','synthetic');
        INSERT INTO modeled_conversion_profile_versions VALUES($id,'anytour','telegram','$id','$id','{\"access_status\":\"allowed\"}',$mid);
        INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',$mid,'telegram','$id','$id',$mid,'present')");
    $message=$pdo->prepare("INSERT INTO messages VALUES(?,?,?,?,'telegram',?,?)");
    $body=$sold?'Подберите тур на двоих в Турцию на 7 ночей':'Думаем';
    $meta=json_encode(ConversationRecordClock::stamp([],$at));
    $message->execute([$mid,$id,'inbound','customer',$body,$meta]);
    $message->execute([$mid+1,$id,'outbound','manager','PRIVATE',json_encode(ConversationRecordClock::stamp([],$at+120))]);
    $message->execute([$mid+2,$id,'inbound','customer','Бронируйте',json_encode(ConversationRecordClock::stamp([],$at+121))]);
    $journal=['source_status'=>'present','payload_status'=>'copied','source_kind'=>'message','source_id'=>(string)$mid,
        'project_key'=>'anytour','platform'=>'telegram','customer_key'=>$sold ? $id : (string)$id,'conversation_id'=>$id,
        'source_created_at_unix'=>$at,'source_timestamp_basis'=>'canonical_recording_unix_v1',
        'payload_sha256'=>hash('sha256',json_encode(['inbound','customer',$body,$meta],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))];
    $pdo->prepare("INSERT INTO modeled_conversion_stream_versions VALUES(?,'anytour','message',?,1,?,?)")
        ->execute([$mid,$mid,$at+60,json_encode($journal)]);
}
calibrationCheck($retro()===['retro_closed'=>2,'retro_matched'=>2,'retro_sales'=>1,'retro_signals'=>1,'retro_signal_sales'=>1],
    'signals use only immutable first questions, before both the manager reply and recorded result');
foreach ([
    'edited message'=>"UPDATE messages SET text='edited' WHERE id=80010",
    'journal after cutoff'=>"UPDATE modeled_conversion_stream_versions SET observed_at_unix=".($at+120)." WHERE id=80010",
    'access denied'=>"UPDATE modeled_conversion_profile_versions SET profile_json='{\"access_status\":\"denied\"}' WHERE id=8001",
    'unbound outcome'=>"UPDATE lead_outcome_trip_bindings SET trip_id=NULL WHERE conversation_id=8001",
    'changed trip boundary'=>"UPDATE manager_request_profiles SET boundary_message_id=80012 WHERE conversation_id=8001",
    'premature outcome'=>"UPDATE lead_outcome_trip_bindings SET created_at='2026-01-01 00:00:00' WHERE conversation_id=8001",
    'revised journal'=>"INSERT INTO modeled_conversion_stream_versions VALUES(90000,'anytour','message',80010,2,1,'{}')",
    'earlier reply'=>"INSERT INTO messages VALUES(80009,8001,'outbound','manager','telegram','prior','{}')"
] as $reason=>$change) {
    $pdo->exec('SAVEPOINT original');
    $pdo->exec($change);
    $subset=$retro();
    calibrationCheck($subset['retro_matched']===1 && $subset['retro_sales']===0 && $subset['retro_signals']===0,
        'retrospective excludes '.$reason);
    $pdo->exec('ROLLBACK TO original; RELEASE original');
}
$beforeSameDay=$report()['sources']['sol']['check']['sales'];
$pdo->exec("UPDATE conversations SET lead_sale_date='".gmdate('Y-m-d',$at)."' WHERE id=8001");
$sameDay=$pdo->query("SELECT * FROM conversations WHERE id=8001")->fetch(PDO::FETCH_ASSOC);
$json=json_encode(SalesOutcomeTripBinding::outcome($sameDay),SalesOutcomeTripBinding::FLAGS);
$pdo->prepare("UPDATE lead_outcome_trip_bindings SET outcome_json=?,outcome_sha256=? WHERE conversation_id=8001")
    ->execute([$json,hash('sha256',$json)]);
$pdo->prepare("UPDATE conversation_events SET payload_json=json_set(payload_json,'$.sale_date',?) WHERE conversation_id=8001")
    ->execute([$sameDay['lead_sale_date']]);
calibrationCheck($retro()['retro_matched']===1,'a sale date without time on the same day is ambiguous');
calibrationCheck($report()['sources']['sol']['check']['sales']===$beforeSameDay-1,
    'a date-only sale on the forecast day stays unknown for calibration');

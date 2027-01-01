<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/support/manager-request-profile-fixture.php';
require_once __DIR__.'/../services/Manager3ForecastObservations.php';

function observationCheck(bool $valid, string $reason): void
{
    if (!$valid) throw new RuntimeException($reason);
}

function observationFixture(int $at): PDO
{
    $pdo = requestProfileFixture();
    $pdo->exec("ALTER TABLE conversations ADD COLUMN is_test INTEGER DEFAULT 0;
    ALTER TABLE conversations ADD COLUMN lead_outcome TEXT DEFAULT 'open';
    ALTER TABLE conversations ADD COLUMN lead_sale_date TEXT;
    ALTER TABLE conversations ADD COLUMN lead_sale_amount TEXT;
    ALTER TABLE conversations ADD COLUMN customer_channel_id INTEGER DEFAULT 21;
    UPDATE conversations SET channel='max';
    UPDATE messages SET channel='max';
    CREATE TABLE customer_channels(id INTEGER PRIMARY KEY,customer_id INTEGER,project_key TEXT,channel TEXT,
        external_chat_id TEXT,external_user_id TEXT);
    INSERT INTO customer_channels VALUES(21,10,'anytour','max','synthetic-chat','synthetic-user');
    CREATE TABLE lead_tasks(id INTEGER PRIMARY KEY,conversation_id INTEGER,status TEXT,due_at_utc TEXT);
    CREATE TABLE manager_task_promises(task_id INTEGER,conversation_id INTEGER,kind TEXT);
    CREATE TABLE lead_outcome_trip_bindings(id INTEGER PRIMARY KEY,conversation_id INTEGER)");
    $ddl = file_get_contents(__DIR__.'/../migrations/128_manager3_forecast_calibration.sql');
    $pdo->exec(preg_replace(['/ CHARACTER SET ascii COLLATE ascii_bin/','/^ +KEY ix_m3_forecast_observed .*$/m',
        '/ ENGINE=InnoDB[^;]+;/'],['','',';'],$ddl));
    $pdo->prepare('UPDATE messages SET metadata_json=? WHERE id=11')->execute([json_encode(ConversationRecordClock::stamp([],$at))]);
    return $pdo;
}

function confirmObservationTrip(): array
{
    $get = static fn()=>ManagerRequestProfileService::read(1,1);
    foreach ([1,2] as $version) {
        $result = ManagerRequestProfileService::save(1,1,requestProfileCommand($get(),['label'=>'PRIVATE_'.$version]));
        observationCheck(($result['saved_version'] ?? null)===$version, 'real manager confirmation');
    }
    return $get()['profile'];
}

$at = time()-60;
$pdo = observationFixture($at);
$capture = static fn()=>Manager3ForecastObservations::capture($pdo,time());
$all = static fn()=>$pdo->query('SELECT * FROM manager3_forecast_observations ORDER BY conversation_id')->fetchAll();
observationCheck($capture()===0, 'unconfirmed conversations do not enter history');
$current = confirmObservationTrip();
$profile = SalesOutcomeTripBinding::profile($pdo,1,$current['trip_id'],2);
observationCheck($capture()===1, 'one forecast for the one confirmed trip without analytical tables');
$first = $all();
$scope = ['conversation_id'=>1,'project_key'=>'anytour','customer_id'=>10,'customer_channel_id'=>21,
    'channel'=>'max','external_chat_id'=>'synthetic-chat'];
observationCheck($first===[['conversation_id'=>1,'trip_id'=>$current['trip_id'],'customer_id'=>10,
    'customer_channel_id'=>21,'channel'=>'max','scope_sha256'=>SalesOutcomeTripBinding::hash($scope),
    'profile_version'=>2,'profile_sha256'=>$profile['profile_sha256'],'source'=>'baseline','probability_ppm'=>50000,
    'base_rub'=>10000,'value_rub'=>500,'observed_unix'=>$first[0]['observed_unix'],
    'horizon_unix'=>$first[0]['observed_unix']+2592000]]
    && $first[0]['observed_unix']>=$at && $first[0]['observed_unix']<=time(),
    'persist only pre-outcome scalar pins and a hash of the exact sales identity');
$sol = "CREATE TABLE sol_dialogue_assessments(input_message_id INTEGER PRIMARY KEY,conversation_id INTEGER,
    recorded_at_unix INTEGER,version INTEGER,purchase_30d_pct INTEGER,priority TEXT,reason_code TEXT);
    INSERT INTO sol_dialogue_assessments VALUES(11,1,$at,1,83,'normal','specific')";
$pdo->exec($sol);
observationCheck($capture()===0 && $all()===$first, 'late assessment cannot rewrite the original estimate');
$pdo->exec('DELETE FROM manager3_forecast_observations');
observationCheck($capture()===1 && $all()[0]['source']==='sol' && $all()[0]['probability_ppm']===830000
    && $all()[0]['value_rub']===8300 && $all()[0]['horizon_unix']===$at+2592000, 'new observations use raw estimates before calibration');

$shadow = "CREATE TABLE modeled_conversion_profile_versions(id INTEGER PRIMARY KEY,project_key TEXT,platform TEXT,
        customer_key TEXT,conversation_id TEXT,profile_json TEXT);
    CREATE TABLE modeled_conversion_profile_sources(project_key TEXT,source_kind TEXT,source_id INTEGER,
        platform TEXT,customer_key TEXT,conversation_id TEXT,journal_id INTEGER,source_status TEXT)";
foreach ([
    "UPDATE conversations SET lead_outcome='won'",
    "UPDATE conversations SET lead_stage_key='lost'",
    "UPDATE conversations SET lead_sale_amount='150000.00'",
    "UPDATE conversations SET closed_at='2026-01-01'",
    "UPDATE conversations SET project_key='foreign'",
    "UPDATE conversations SET is_test=1",
    "UPDATE customer_channels SET external_chat_id='another'",
    "UPDATE conversations SET customer_id=11",
    "UPDATE manager_request_profiles SET profile_sha256='broken' WHERE version=2",
    "UPDATE manager_request_profiles SET created_at='2099-01-01 01:02:03' WHERE version=2",
    "UPDATE manager_request_profiles SET trip_id='0123456789abcdef0123456789abcdef' WHERE version=1",
    "UPDATE messages SET text='edited' WHERE id=10",
    "INSERT INTO messages(id,conversation_id,direction,sender_type,channel,text) VALUES(12,1,'inbound','customer','max','new trip')",
    "INSERT INTO lead_outcome_trip_bindings VALUES(1,1)",
    "INSERT INTO conversation_events(id,conversation_id,event_type) VALUES(1,1,'tour_booking_record')",
    "INSERT INTO conversation_events(id,conversation_id,event_type) VALUES(1,1,'sales_pipeline_outcome_observed')",
    "UPDATE sol_dialogue_assessments SET reason_code='support'",
    "INSERT INTO modeled_conversion_profile_versions VALUES(1,'anytour','max','10','1','{\"access_status\":\"denied\"}')",
    "INSERT INTO modeled_conversion_profile_versions VALUES(1,'anytour','max','10','1','broken')",
    "INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',10,'max','10','1',1,'scope_excluded')",
] as $change) {
    $changed = observationFixture($at);
    confirmObservationTrip();
    $changed->exec($sol.';'.$shadow.';'.$change);
    observationCheck(Manager3ForecastObservations::capture($changed,time())===0, 'forbidden observation: '.$change);
}
(new ReflectionProperty(ConversationDb::class,'pdo'))->setValue(null,$pdo);
$pdo->exec('DELETE FROM manager3_forecast_observations;'.$shadow);
observationCheck($capture()===1 && $all()[0]['source']==='sol', 'other analytical rows do not prevent valid capture');
$pdo->exec('DELETE FROM conversations WHERE id=1');
observationCheck(!$all(), 'deleting the private trip also deletes the observation');

// A whole page without usable forecasts must still advance the cursor.
$page = observationFixture($at);
confirmObservationTrip();
$page->exec("UPDATE conversations SET lead_stage_key='lost'");
foreach (range(3,52) as $id) {
    $start = $id*10;
    $end = $start+1;
    $page->exec("INSERT INTO conversations (id,customer_id,project_key,source_id,channel,status,lead_stage_key,manager_id,external_chat_id)
        SELECT $id,customer_id,project_key,source_id,channel,status,lead_stage_key,manager_id,external_chat_id FROM conversations WHERE id=1;
        INSERT INTO messages SELECT id+$start-10,$id,direction,sender_type,text,created_at,channel,metadata_json,sender_id,external_message_id
        FROM messages WHERE conversation_id=1");
    if ($id===52) break;
    $page->exec("INSERT INTO manager_request_profiles
        SELECT $id,version,trip_id,$start,manager_id,lower(hex(randomblob(16))),request_sha256,context_sha256,profile_json,
            profile_sha256,changed_fields_json,created_at FROM manager_request_profiles WHERE conversation_id=1 AND version=2");
}
$page->exec("UPDATE conversations SET lead_stage_key='new' WHERE id=52");
$command = requestProfileCommand(ManagerRequestProfileService::read(1,52),['boundary_message_id'=>$start]);
$command['fields']['dates']['source_id'] = $start;
$command['fields']['party']['source_id'] = $command['fields']['hotel']['source_id'] = $end;
observationCheck(ManagerRequestProfileService::save(1,52,$command)['ok'], 'confirmed trip on second page');
observationCheck(Manager3ForecastObservations::capture($page,time())===1
    && $page->query('SELECT conversation_id FROM manager3_forecast_observations')->fetchColumn()===52,
    'continue after a full ineligible batch');
$page->exec("CREATE TABLE manager3_dialogue_observation_cursor(id INTEGER PRIMARY KEY,last_id INTEGER);
    INSERT INTO manager3_dialogue_observation_cursor VALUES (1,99),(2,0);
    DELETE FROM manager3_forecast_observations");
observationCheck(Manager3ForecastObservations::captureNext($page,time())===0
    && $page->query('SELECT last_id FROM manager3_dialogue_observation_cursor WHERE id=2')->fetchColumn()===51
    && Manager3ForecastObservations::captureNext($page,time())===1
    && $page->query('SELECT conversation_id FROM manager3_forecast_observations')->fetchColumn()===52
    && $page->query('SELECT last_id FROM manager3_dialogue_observation_cursor WHERE id=2')->fetchColumn()===0
    && $page->query('SELECT last_id FROM manager3_dialogue_observation_cursor WHERE id=1')->fetchColumn()===99,
    'background capture is bounded, advances despite rejected trips and then wraps independently');
$page->exec($shadow.';DROP TABLE modeled_conversion_profile_versions');
try {
    Manager3ForecastObservations::capture($page,time());
    throw new RuntimeException('partial access schema must stop history writes');
} catch (RuntimeException $e) {
    observationCheck($e->getMessage()==='forecast_profile_scope_unavailable', 'partial access schema fails closed');
}
echo "PASS Manager3 private forecast observations\n";

// Frozen V3 forecasts are a separate cohort from today's ranking and a replay of message rules.
require_once __DIR__.'/../services/Manager3ForecastValidation.php';
require_once __DIR__.'/../services/ArchiveResearchSemanticExtractor.php';
$crmFixture=static function()use($at,$shadow):PDO{
    $db=observationFixture($at);
    $ddl=file_get_contents(__DIR__.'/../migrations/129_manager3_dialogue_observations.sql');
    $db->exec(preg_replace(['/ CHARACTER SET ascii COLLATE ascii_bin/','/ ENGINE=InnoDB[^;]+;/','/INSERT IGNORE/'],
        ['',';','INSERT OR IGNORE'],$ddl));
    $db->exec($shadow.";
        ALTER TABLE modeled_conversion_profile_versions ADD COLUMN journal_cursor INTEGER;
        ALTER TABLE modeled_conversion_profile_versions ADD COLUMN observed_at_unix INTEGER;
        ALTER TABLE modeled_conversion_profile_versions ADD COLUMN assessment_kind TEXT DEFAULT 'live';
        CREATE TABLE modeled_conversion_stream_versions(id INTEGER PRIMARY KEY,project_key TEXT,source_kind TEXT,
            source_id INTEGER,version_no INTEGER,observed_at_unix INTEGER,snapshot_json TEXT);
        ALTER TABLE conversation_events ADD COLUMN actor_id TEXT;
        ALTER TABLE conversations ADD COLUMN lead_close_reason TEXT;
        ALTER TABLE conversations ADD COLUMN lead_outcome_note TEXT;
        ALTER TABLE conversations ADD COLUMN lead_outcome_updated_at TEXT;
        ALTER TABLE conversations ADD COLUMN lead_outcome_manager_id INTEGER;
        DROP TABLE lead_outcome_trip_bindings;
        CREATE TABLE lead_outcome_trip_bindings(id INTEGER PRIMARY KEY,conversation_id INTEGER,manager_id INTEGER,
            operation_id TEXT,request_sha256 TEXT,trip_id TEXT,profile_version INTEGER,profile_sha256 TEXT,outcome_json TEXT,
            outcome_sha256 TEXT,scope_json TEXT,created_at TEXT)");
    return $db;
};
$db=$crmFixture();
$freeze=strtotime('2026-10-19 21:30:00 UTC'); // October 20 in Moscow.
$review=static function(int $days=40)use($db,$freeze):array{
    $db->exec('PRAGMA query_only=ON');
    try {return Manager3ForecastValidation::crm($db,$freeze+$days*86400);}
    finally {$db->exec('PRAGMA query_only=OFF');}
};
$empty=['crm_total'=>0,'crm_total_sales'=>0,'crm_closed'=>0,'crm_sales'=>0,'crm_priced_sales'=>0,
    'crm_bound'=>0,'crm_bound_sales'=>0,'crm_forecasted'=>0,'crm_matched'=>0,'crm_matched_sales'=>0,
    'crm_amount_pairs'=>0,'crm_quality_ready'=>0,'crm_brier_ppm'=>0,'crm_proxy_ready'=>0,'crm_proxy_error_bps'=>0,'crm_limited'=>0];
$empty+=['crm_trip_pending'=>0,'crm_trip_pending_sales'=>0,'crm_trip_matched'=>0,'crm_trip_sales'=>0,
    'crm_trip_priced'=>0,'crm_trip_quality_ready'=>0,'crm_trip_brier_ppm'=>0,
    'crm_trip_proxy_ready'=>0,'crm_trip_proxy_error_bps'=>0];
observationCheck($review()===$empty,'open cases are not a zero conversion cohort');
$addClosed=static function(int $id,bool $sold,?string $price='142857.14',int $delay=5)use($db,$freeze):void{
    $when=$freeze+$delay*86400+60;
    $at=$freeze-240;
    $mid=10*$id;
    $iso=static fn(int $t)=>gmdate('Y-m-d\TH:i:s\Z',$t);
    $trip=str_pad(dechex($id),32,'0',STR_PAD_LEFT);
    $profile=json_encode(['schema_version'=>1,'label'=>'PRIVATE_TRIP','fields'=>[]]);
    $sha=hash('sha256',$profile);
    $db->prepare('INSERT INTO conversations (id,customer_id,customer_channel_id,channel,external_chat_id,project_key,
        lead_outcome,lead_sale_date,lead_sale_amount,lead_close_reason,lead_outcome_note,lead_outcome_updated_at,lead_outcome_manager_id)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,$id,$id,'max','PRIVATE_'.$id,'anytour',
            $sold?'won':'lost',$sold?gmdate('Y-m-d',$when+10800):null,$sold?$price:null,$sold?null:'plans_changed',
            'PRIVATE_NOTE',gmdate('Y-m-d H:i:s',$when),1]);
    $c=$db->query("SELECT * FROM conversations WHERE id=$id")->fetch();
    $db->exec("INSERT INTO customer_channels VALUES($id,$id,'anytour','max','PRIVATE_$id','synthetic')");
    $db->prepare('INSERT INTO manager_request_profiles (conversation_id,version,trip_id,boundary_message_id,
        manager_id,profile_json,context_sha256,profile_sha256,created_at) VALUES (?,1,?,?,1,?,?,?,?)')
        ->execute([$id,$trip,$mid,$profile,$sha,$sha,gmdate('Y-m-d H:i:s',$freeze)]);
    $db->beginTransaction();
    SalesOutcomeTripBinding::append($db,$c,1,$trip,$sha,['version'=>1,'trip_id'=>$trip,'profile_sha256'=>$sha]);
    $db->prepare('UPDATE lead_outcome_trip_bindings SET created_at=? WHERE conversation_id=?')->execute([$c['lead_outcome_updated_at'],$id]);
    $db->commit();
    $subject=['project_key'=>'anytour','platform'=>'max','customer_key'=>(string)$id,'conversation_id'=>(string)$id];
    $receipt=ConversationRecordClock::stamp(['version'=>1,'producer'=>'sales_pipeline_manager_assertion',
        'origin'=>'existing_sales_pipeline','actor_role'=>'manager','scope'=>$subject,'evidence_basis'=>'manager_operational_assertion',
        'outcome'=>$c['lead_outcome'],'reason_key'=>$c['lead_close_reason'],'sale_amount'=>$c['lead_sale_amount'],
        'sale_date'=>$c['lead_sale_date']],$when+1);
    $db->prepare("INSERT INTO conversation_events (conversation_id,event_type,actor_type,actor_id,payload_json)
        VALUES (?,'sales_pipeline_outcome_observed','manager','1',?)")->execute([$id,json_encode($receipt)]);
    $body='Подберите тур в Турцию на 7 ночей. Бюджет 300000 рублей на всех.';
    $meta=json_encode(ConversationRecordClock::stamp([],$at));
    $db->prepare("INSERT INTO messages (id,conversation_id,direction,sender_type,text,channel,metadata_json)
        VALUES (?,?,'inbound','customer',?,'max',?)")->execute([$mid,$id,$body,$meta]);
    $payload=['direction'=>'inbound','sender_type'=>'customer','text'=>$body,'metadata_json'=>$meta];
    $doc=$subject+['source_kind'=>'message','source_id'=>$mid,'source_status'=>'present','payload_status'=>'copied',
        'source_created_at_unix'=>$at,'source_timestamp_basis'=>'canonical_recording_unix_v1','payload'=>$payload,
        'payload_sha256'=>hash('sha256',json_encode(array_values($payload), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))];
    ksort($doc);ksort($doc['payload']);
    $db->prepare("INSERT INTO modeled_conversion_stream_versions VALUES(?,'anytour','message',?,1,?,?)")
        ->execute([$mid,$mid,$at+1,json_encode($doc)]);
    $db->exec("INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',$mid,'max','$id','$id',$mid,'present')");
    $ref='journal:'.$mid;
    $model=new ModeledConversionSemanticPrediction($subject,$iso($freeze),$iso($freeze),$iso($freeze),(string)$mid,(string)$mid,null,true);
    $semantic=ArchiveResearchSemanticExtractor::step(['source_ref'=>$ref,'created_at'=>$at,'read_status'=>'available',
        'text'=>$body,'role'=>'customer','direction'=>'inbound','role_verified'=>true,'text_minimized'=>true,
        'forwarded'=>false,'media'=>[],'media_contents_read'=>false,'selection_links_unread'=>false,'links_redacted'=>false],
        ArchiveResearchSemanticExtractor::initialState());
    $model->observeMessage('customer',$body,$ref,$at,$at+1,1,$semantic);
    $reference=['source'=>'message','id'=>$ref,'at'=>$iso($at),'available_at'=>$iso($at+1)];
    $packet=['access_status'=>'allowed','subject'=>$subject,'profile'=>['prediction_at'=>$iso($freeze),
        'observation_input'=>['evidence'=>[['id'=>'message:'.$ref,'subject'=>$subject,'kind'=>'customer_message',
            'references'=>[$reference],'at'=>$iso($at),'available_at'=>$iso($at+1)]]]],
        'source_references'=>[['source_kind'=>'message','source_id'=>(string)$mid,'source_version_no'=>1,
            'journal_id'=>(string)$mid,'progress_journal_id'=>(string)$mid,'source_status'=>'present',
            'observed_at'=>$iso($at+1),'snapshot_sha256'=>hash('sha256',json_encode($doc,JSON_UNESCAPED_SLASHES))]],
        'semantic_prediction'=>$model->finish(['early_forecast'=>['status'=>'early_assessment']])];
    $case=['subject'=>$subject,'rows'=>[['journal_id'=>(string)$mid,'source_kind'=>'message','source_id'=>$mid,
        'source_version_no'=>1,'observed_at_unix'=>$at+1,'snapshot'=>$doc]]];
    $packet['deal_value_prediction']=ModeledConversionDealValue::freeze($packet,$case);
    $db->prepare("INSERT INTO modeled_conversion_profile_versions VALUES(?,'anytour','max',?,?,?,?,?,'live')")
        ->execute([$id,$id,$id,json_encode($packet),$mid,$freeze]);
};
$addClosed(2,true);
observationCheck($review()===$empty,'exclude the internal owner even with a fully bound result');
$addClosed(42,true);
$addClosed(3,false);
$pair=['crm_total'=>2,'crm_total_sales'=>1,'crm_closed'=>2,'crm_sales'=>1,'crm_priced_sales'=>1,
    'crm_bound'=>2,'crm_bound_sales'=>1,'crm_forecasted'=>2,'crm_matched'=>2,'crm_matched_sales'=>1,'crm_amount_pairs'=>2]+$empty;
observationCheck($review()===$pair,'exact V3 predictions from the original inquiry only, no small-group metrics');
observationCheck($review(29)===array_replace($pair,['crm_matched'=>0,'crm_matched_sales'=>0,'crm_amount_pairs'=>0]),
    'mature both wins and losses even after a result is known');
foreach ([
    'test'=>"UPDATE conversations SET is_test=1 WHERE id=42",
    'foreign'=>"UPDATE conversations SET project_key='another' WHERE id=42",
    'changed chat'=>"UPDATE customer_channels SET external_chat_id='another' WHERE id=42",
    'denied'=>"UPDATE modeled_conversion_profile_versions SET profile_json='{\"access_status\":\"denied\"}' WHERE id=42",
    'revoked'=>"UPDATE modeled_conversion_profile_sources SET source_status='scope_excluded' WHERE source_id=420",
    'invalid access'=>"UPDATE modeled_conversion_profile_versions SET profile_json='bad' WHERE id=42",
    'revised'=>"INSERT INTO lead_outcome_trip_bindings (conversation_id) VALUES (42)",
    'changed scope'=>"UPDATE lead_outcome_trip_bindings SET scope_json='{}' WHERE conversation_id=42",
    'changed profile'=>"UPDATE manager_request_profiles SET profile_sha256='broken' WHERE conversation_id=42",
    'changed result'=>"UPDATE conversations SET lead_sale_amount='1.00' WHERE id=42",
    'different trip'=>"UPDATE manager_request_profiles SET boundary_message_id=30 WHERE conversation_id=42",
    'changed message'=>"UPDATE messages SET text='edited' WHERE id=420",
    'earlier denied profile'=>"INSERT INTO modeled_conversion_profile_versions VALUES(1,'anytour','max','42','42',
        '{\"access_status\":\"denied\"}',420,$freeze,'live')",
    'retrospective repair'=>"UPDATE modeled_conversion_profile_versions SET assessment_kind='repair' WHERE id=42",
    'changed source'=>"UPDATE modeled_conversion_stream_versions SET snapshot_json='{}' WHERE id=420",
    'revised journal'=>"INSERT INTO modeled_conversion_stream_versions VALUES(99,'anytour','message',420,2,1,'{}')",
    'invalid prediction'=>"UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.deal_value_prediction.value_rub',42) WHERE id=42",
    'missing receipt'=>"DELETE FROM conversation_events WHERE conversation_id=42",
    'wrong actor'=>"UPDATE conversation_events SET actor_id='1another' WHERE conversation_id=42",
    'wrong receipt'=>"UPDATE conversation_events SET payload_json=json_set(payload_json,'$.outcome','lost') WHERE conversation_id=42",
    'duplicated receipt'=>"INSERT INTO conversation_events (conversation_id,event_type) VALUES (42,'sales_pipeline_outcome_observed')",
    'late outcome'=>"UPDATE lead_outcome_trip_bindings SET created_at='2026-12-01 10:00:00' WHERE conversation_id=42"
] as $reason=>$sql) {
    $db->exec('SAVEPOINT original');
    $db->exec($sql);
    $subset=$review();
    $excluded=in_array($reason,['test','foreign','changed chat','denied','revoked','invalid access'],true);
    observationCheck($subset['crm_total']===($excluded?1:2) && $subset['crm_matched']===1 && !$subset['crm_matched_sales'],
        'CRM excludes '.$reason);
    $db->exec('ROLLBACK TO original; RELEASE original');
}
// A separate dialogue-level audit works without a trip binding. Its two arms must stay independent.
$trial=static function()use($db,$freeze):array{
    $db->exec('PRAGMA query_only=ON');
    try {return Manager3ForecastValidation::dialogue($db,$freeze+40*86400);}
    finally {$db->exec('PRAGMA query_only=OFF');}
};
$db->exec("SAVEPOINT without_trip; DELETE FROM lead_outcome_trip_bindings; DELETE FROM manager_request_profiles;
    UPDATE messages SET sender_id='synthetic',external_message_id='synthetic-'||id WHERE id IN (30,420)");
$two=$trial();
observationCheck(count($two)===36 && count(array_filter($two,'is_int'))===36 && $two['dialogue_closed']===2
    && $two['dialogue_no_prior']===2 && $two['dialogue_no_prior_sales']===1
    && $two['dialogue_dated_sales']===1 && $two['dialogue_v3']===2 && $two['dialogue_v3_sales']===1
    && !$two['dialogue_v3_strong'] && $two['dialogue_replay']===2 && $two['dialogue_replay_strong_sales']===1,
    'frozen scores and synthetic pre-reply message evidence are independent, no trip, no prices');
$db->exec('SAVEPOINT records');
$scope=Manager3ForecastObservations::scopeHash($db->query('SELECT * FROM conversations WHERE id=42')->fetch());
$db->prepare("INSERT INTO manager3_dialogue_observations VALUES (42,1,0,?,420,'baseline',0,NULL,300000,10000,3000,?,?)")
    ->execute([$scope,$freeze+10*86400,$freeze+40*86400]);
observationCheck($trial()['dialogue_before_records']===2,'the earliest retained recording is later than either outcome');
$db->exec("UPDATE manager3_dialogue_observations SET observed_unix=$freeze,horizon_unix=$freeze+30*86400");
$seen=$trial();
observationCheck($seen['dialogue_no_prior']===1 && $seen['dialogue_prior_confirmed_sales']===1,
    'early Manager3 forecast can be confirmed at dialogue level without claiming a trip');
$db->exec("UPDATE manager3_dialogue_observations SET horizon_unix=$freeze+86400");
observationCheck($trial()['dialogue_prior_unverified_sales']===1,'a prior estimate outside its horizon is not a match');
$db->exec("UPDATE manager3_dialogue_observations SET scope_sha256='another'");
observationCheck($trial()['dialogue_no_prior_sales']===1,'an estimate for another customer cannot be attributed');
$db->exec('ROLLBACK TO records; RELEASE records');
$stamp=static fn(int $at)=>json_encode(ConversationRecordClock::stamp([],$at));
$reply=$stamp($freeze+30);
$later=$stamp($freeze+40);
$early=$stamp($freeze-120);
foreach ([
    'edited'=>["UPDATE messages SET text='edited' WHERE id=420",'v3_invalid','replay_unverified'],
    'wrong customer'=>["UPDATE messages SET sender_id='another' WHERE id=420",'v3_invalid','replay_unverified'],
    'late'=>["UPDATE conversations SET lead_sale_date='2026-10-20' WHERE id=42;DELETE FROM conversation_events WHERE conversation_id=42",'v3_late','replay_late'],
    'expired'=>["UPDATE conversations SET lead_sale_date='2026-11-20',lead_outcome_updated_at='2026-11-20 12:00:00' WHERE id=42;
        DELETE FROM conversation_events WHERE conversation_id=42",'v3_expired','replay_strong'],
    'repair'=>["UPDATE modeled_conversion_profile_versions SET assessment_kind='repair' WHERE id=42",'v3_missing','replay_strong'],
    'later observation'=>["UPDATE modeled_conversion_profile_versions SET observed_at_unix=".($freeze+6*86400)." WHERE id=42",
        'v3_late','replay_strong'],
    'changed money'=>["UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,
        '$.deal_value_prediction.value_rub',42) WHERE id=42",'v3_invalid','replay_strong'],
    'revised source'=>["INSERT INTO modeled_conversion_stream_versions VALUES(99,'anytour','message',420,2,1,'{}')",
        'v3_invalid','replay_unverified'],
    'no initial message'=>["INSERT INTO messages(id,conversation_id,direction,sender_type,channel,metadata_json) VALUES(419,42,'outbound','manager','max','$early')",'v3','replay_no_input'],
    'no chronology'=>["UPDATE messages SET metadata_json='{}' WHERE id=420; DELETE FROM modeled_conversion_profile_sources WHERE source_id=420;
        DELETE FROM modeled_conversion_stream_versions WHERE id=420",'v3_invalid','replay_clock'],
    'revoked'=>["UPDATE modeled_conversion_profile_sources SET source_status='scope_excluded' WHERE source_id=420",null,null],
    'conflicting receipt'=>["INSERT INTO conversation_events (conversation_id,event_type) VALUES (42,'sales_pipeline_outcome_observed')",'closed',null],
    'no sale date'=>["DELETE FROM conversation_events WHERE conversation_id=42;UPDATE conversations SET lead_sale_date=NULL WHERE id=42",'closed',null],
] as $reason=>[$change,$first,$second]) {
    $db->exec('SAVEPOINT before_trial');
    $db->exec($change);
    $test=$trial();
    observationCheck($test['dialogue_closed_sales']===(int)($first!==null) && $test['dialogue_dated_sales']===(int)($second!==null)
        && (!$first || $test['dialogue_'.$first.'_sales']===1) && (!$second || $test['dialogue_'.$second.'_sales']===1),
        'dialogue checks '.$reason);
    $db->exec('ROLLBACK TO before_trial; RELEASE before_trial');
}
$db->exec("DELETE FROM conversation_events; DELETE FROM modeled_conversion_profile_versions;
    DELETE FROM modeled_conversion_profile_sources; DELETE FROM modeled_conversion_stream_versions;
    UPDATE messages SET text='Добрый день',metadata_json='{}',created_at='2026-10-20 04:00:00' WHERE id IN (30,420);
    INSERT INTO messages(id,conversation_id,direction,sender_type,channel,sender_id,external_message_id,text,metadata_json)
    VALUES(421,42,'inbound','customer','max','synthetic','2','Ищем тур в Турцию на 7 ночей','$early'),
    (422,42,'outbound','manager','max','1','3','reply','$reply'),
    (31,3,'outbound','manager','max','1','4','reply','$reply'),
    (32,3,'inbound','customer','max','synthetic','5','Бронируйте','$later')");
$old=$trial();
observationCheck($old['dialogue_dated']===2 && $old['dialogue_v3_missing']===2 && $old['dialogue_replay']===2
    && $old['dialogue_replay_strong']===1 && $old['dialogue_replay_strong_sales']===1,
    'legacy wall clocks use conservative date windows, no messages after first manager reply');
$boundary=json_encode(ConversationRecordClock::stamp([ManagerReplyQueueService::SEND_BOUNDARY=>[
    'version'=>1,'customer_message_id'=>420,'request_event_id'=>0]],$freeze+30));
$db->prepare('UPDATE messages SET metadata_json=? WHERE id=422')->execute([$boundary]);
observationCheck($trial()['dialogue_replay_strong_sales']===0,'no input after the manager send boundary');
$db->exec("UPDATE messages SET created_at='2026-10-24 19:00:00' WHERE id=420");
observationCheck($trial()['dialogue_replay_late_sales']===1,'ambiguous calendar days are not early input');
$db->exec("UPDATE messages SET created_at='2026-10-20 04:00:00',metadata_json='{\"_recorded_clock\":null}' WHERE id=420");
observationCheck($trial()['dialogue_replay_clock_sales']===1,'bad recorded clock cannot fall back to a legacy wall clock');
$db->exec('ROLLBACK TO without_trip; RELEASE without_trip');
$addClosed(4,true,'140000.00',0);
$addClosed(5,true,null);
$addClosed(6,true,'140000.00',31);
observationCheck($review()['crm_forecasted']===4 && $review()['crm_matched']===3 && $review()['crm_amount_pairs']===2,
    'same day and after horizon stay unknown. A missing amount does not become zero commission');
foreach (range(51,68) as $id) $addClosed($id,$id%2===1);
$db->exec('SAVEPOINT pinned');
foreach ([3,42,...range(51,68)] as $id) {
    $scope=Manager3ForecastObservations::scopeHash($db->query("SELECT * FROM conversations WHERE id=$id")->fetch());
    $db->prepare("INSERT INTO manager3_forecast_observations
        SELECT conversation_id,trip_id,?,?, 'max',?,version,profile_sha256,'baseline',300000,10000,3000,?,?
        FROM manager_request_profiles WHERE conversation_id=?")->execute([$id,$id,$scope,$freeze,$freeze+30*86400,$id]);
}
$immature=$review(29);
observationCheck($immature['crm_trip_pending']===20 && $immature['crm_trip_pending_sales']===10
    && !$immature['crm_trip_matched'] && !$immature['crm_trip_quality_ready'],'early verified trips stay out of scoring');
$measured=$review();
observationCheck($measured['crm_trip_matched']===20 && $measured['crm_trip_sales']===10 && $measured['crm_trip_priced']===10
    && $measured['crm_trip_quality_ready'] && $measured['crm_trip_brier_ppm']===290000
    && $measured['crm_trip_proxy_ready'] && $measured['crm_trip_proxy_error_bps']===4000,
    'trip scores use the frozen Manager3 probability and price, independent from V3');
foreach ([
    "UPDATE manager3_forecast_observations SET profile_sha256='another' WHERE conversation_id=42",
    "UPDATE manager3_forecast_observations SET trip_id='another' WHERE conversation_id=42",
    "UPDATE manager3_forecast_observations SET observed_unix=$freeze+5*86400 WHERE conversation_id=42",
    "UPDATE manager3_forecast_observations SET scope_sha256='another' WHERE conversation_id=42",
    "UPDATE manager3_forecast_observations SET value_rub=123 WHERE conversation_id=42",
    "UPDATE manager_request_profiles SET created_at='2099-12-01 10:00:00' WHERE conversation_id=42",
    "UPDATE conversations SET lead_outcome_manager_id=9 WHERE id=42",
    "INSERT INTO lead_outcome_trip_bindings (conversation_id) VALUES(42)",
    "DELETE FROM conversation_events WHERE conversation_id=42",
] as $mutation) {
    $db->exec('SAVEPOINT reject;'.$mutation);
    $rejected=$review();
    observationCheck($rejected['crm_trip_matched']===19 && !$rejected['crm_trip_quality_ready']
        && !$rejected['crm_trip_brier_ppm'] && !$rejected['crm_trip_proxy_error_bps'],'ambiguous trip or small sample: '.$mutation);
    $db->exec('ROLLBACK TO reject; RELEASE reject');
}
$db->exec('ROLLBACK TO pinned; RELEASE pinned');
$scored=$review();
observationCheck($scored['crm_quality_ready']===1 && $scored['crm_proxy_ready']===1
    && $scored['crm_brier_ppm']===(int)round((11*(1-0.083333)**2+10*0.083333**2)/21*1000000)
    && $scored['crm_amount_pairs']===20 && $scored['crm_proxy_error_bps']===8334,
    'separate proper probability score and capped 7 percent commission proxy on sufficiently large cohorts');
foreach (range(101,200) as $id) {
    $db->exec("INSERT INTO conversations(id,customer_id,customer_channel_id,channel,project_key,external_chat_id,
        lead_outcome,lead_outcome_updated_at) VALUES($id,$id,$id,'max','anytour','test-$id','lost','2026-11-25 01:00:00');
        INSERT INTO customer_channels VALUES($id,$id,'anytour','max','test-$id','test')");
}
observationCheck($review()===array_replace($empty,['crm_total'=>123,'crm_total_sales'=>13,'crm_closed'=>100,'crm_limited'=>1]),
    'all permitted results counted, only the latest hundred inspected and no guessed trip bindings');
echo "PASS Manager3 read-only CRM validation\n";
observationCheck($trial()['dialogue_closed']===100 && !$trial()['dialogue_dated'],'cap and invalid outcomes');
echo "PASS Manager3 independent dialogue-level trial\n";

// Exercise the real two capture paths on the same living case. Neither the
// outcome nor a V3 prediction exists during collection. Resolve it in the
// fixture on a later Moscow date and remove it from the open queue.
require_once __DIR__.'/../services/Manager3DialogueObservations.php';
require_once __DIR__.'/../services/ModeledConversionOutcomeReceipt.php';
$db=$crmFixture();
confirmObservationTrip();
$t=time();
observationCheck(Manager3DialogueObservations::capture($db,$t)===1
    && Manager3ForecastObservations::captureNext($db,$t)===1,'regular scheduled capture of a confirmed trip and dialogue');
$trip=$db->query('SELECT * FROM manager3_forecast_observations')->fetch(PDO::FETCH_ASSOC);
$frozen=$db->query('SELECT * FROM manager3_dialogue_observations')->fetch(PDO::FETCH_ASSOC);
observationCheck($trip['probability_ppm']===$frozen['probability_ppm'] && $trip['value_rub']===$frozen['value_rub']
    && $trip['observed_unix']===$t && $frozen['observed_unix']===$t,'same frozen source before closure');
$when=$t+2*86400;
$day=gmdate('Y-m-d',$when+10800);
$wall=gmdate('Y-m-d H:i:s',$when);
$db->prepare("UPDATE conversations SET lead_outcome='won',lead_sale_amount='150000.00',lead_sale_date=?,
    lead_outcome_updated_at=?,lead_outcome_manager_id=1,status='closed',closed_at=? WHERE id=1")->execute([$day,$wall,$wall]);
$c=$db->query('SELECT * FROM conversations WHERE id=1')->fetch(PDO::FETCH_ASSOC);
$db->beginTransaction();
SalesOutcomeTripBinding::append($db,$c,1,str_repeat('1',32),str_repeat('a',64),
    SalesOutcomeTripBinding::profile($db,1,$trip['trip_id'],$trip['profile_version']));
$db->prepare('UPDATE lead_outcome_trip_bindings SET created_at=?')->execute([$wall]);
$db->commit();
observationCheck(ModeledConversionOutcomeReceipt::observe($db,1,'won',null,1,'150000.00',$day),'CRM receipt recorded');
$db->exec("UPDATE conversation_events SET payload_json=json_set(payload_json,'$._recorded_clock.unix',$when)
    WHERE event_type='sales_pipeline_outcome_observed'");
observationCheck(Manager3DialogueObservations::capture($db,$when)===0 && Manager3ForecastObservations::captureNext($db,$when)===0,
    'outcomes never produce a second forecast');
$db->exec('PRAGMA query_only=ON');
$exact=Manager3ForecastValidation::crm($db,$when);
$mature=Manager3ForecastValidation::crm($db,$when+30*86400);
observationCheck(!$exact['crm_matched'] && $exact['crm_trip_pending_sales']===1 && !$exact['crm_trip_sales']
    && $mature['crm_trip_sales']===1 && !$mature['crm_trip_pending'] && !$mature['crm_trip_quality_ready']
    && Manager3DialogueObservations::report($db,$when)['observations_pending_sales']===1
    && Manager3DialogueObservations::report($db,$when+30*86400)['observations_sales']===1
    && Manager3ForecastValidation::dialogue($db,$when)['dialogue_prior_confirmed_sales']===1,
    'after leaving the open queue a verified sale is first provisional, then a single measured result per cohort');
$checkAt=$t+40*86400;
observationCheck(Manager3ForecastValidation::collect($db,$checkAt)['validation_sales']===1,
    'the same unique sale also qualifies for the calibration check');
$db->exec('PRAGMA query_only=OFF');
$db->exec("INSERT INTO conversation_events (conversation_id,event_type,actor_type,actor_id,payload_json)
    SELECT conversation_id,event_type,actor_type,actor_id,json_set(payload_json,'$._recorded_clock.unix',".($t-60).")
    FROM conversation_events WHERE event_type='sales_pipeline_outcome_observed'");
$db->exec('PRAGMA query_only=ON');
observationCheck(!Manager3ForecastValidation::crm($db,$checkAt)['crm_trip_sales']
    && !Manager3DialogueObservations::report($db,$checkAt)['observations_sales']
    && Manager3ForecastValidation::collect($db,$checkAt)===['validation_recorded'=>1,'validation_observations'=>1,
        'validation_matched'=>0,'validation_sales'=>0],
    'a repeated outcome invalidates the historical pair without erasing the original forecast or treating it as a loss');
echo "PASS Manager3 live capture through a synthetic CRM closure\n";

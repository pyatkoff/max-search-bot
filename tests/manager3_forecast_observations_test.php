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
$db=observationFixture($at);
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
$freeze=strtotime('2026-10-19 21:30:00 UTC'); // October 20 in Moscow.
$review=static function(int $days=40)use($db,$freeze):array{
    $db->exec('PRAGMA query_only=ON');
    try {return Manager3ForecastValidation::crm($db,$freeze+$days*86400);}
    finally {$db->exec('PRAGMA query_only=OFF');}
};
$empty=['crm_total'=>0,'crm_total_sales'=>0,'crm_closed'=>0,'crm_sales'=>0,'crm_priced_sales'=>0,
    'crm_bound'=>0,'crm_bound_sales'=>0,'crm_forecasted'=>0,'crm_matched'=>0,'crm_matched_sales'=>0,
    'crm_amount_pairs'=>0,'crm_quality_ready'=>0,'crm_brier_ppm'=>0,'crm_proxy_ready'=>0,'crm_proxy_error_bps'=>0,'crm_limited'=>0];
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
$addClosed(4,true,'140000.00',0);
$addClosed(5,true,null);
$addClosed(6,true,'140000.00',31);
observationCheck($review()['crm_forecasted']===4 && $review()['crm_matched']===3 && $review()['crm_amount_pairs']===2,
    'same day and after horizon stay unknown. A missing amount does not become zero commission');
foreach (range(51,68) as $id) $addClosed($id,$id%2===1);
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

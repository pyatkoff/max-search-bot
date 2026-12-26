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

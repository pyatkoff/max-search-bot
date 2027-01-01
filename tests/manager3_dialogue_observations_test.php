<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404); exit;}
require_once __DIR__.'/support/manager-request-profile-fixture.php';
require_once __DIR__.'/../services/Manager3DialogueObservations.php';

function dialogueObservationCheck(bool $ok,string $why): void
{
    if (!$ok) throw new RuntimeException($why);
}

function dialogueObservationFixture(int $at): PDO
{
    $pdo=requestProfileFixture();
    $pdo->exec("ALTER TABLE conversations ADD COLUMN is_test INTEGER DEFAULT 0;
        ALTER TABLE conversations ADD COLUMN lead_outcome TEXT DEFAULT 'open';
        ALTER TABLE conversations ADD COLUMN lead_sale_date TEXT;
        ALTER TABLE conversations ADD COLUMN lead_sale_amount TEXT;
        ALTER TABLE conversations ADD COLUMN lead_close_reason TEXT;
        ALTER TABLE conversations ADD COLUMN lead_outcome_note TEXT;
        ALTER TABLE conversations ADD COLUMN lead_outcome_updated_at TEXT;
        ALTER TABLE conversations ADD COLUMN lead_outcome_manager_id INTEGER;
        ALTER TABLE conversations ADD COLUMN customer_channel_id INTEGER DEFAULT 21;
        ALTER TABLE conversation_events ADD COLUMN actor_id TEXT;
        UPDATE conversations SET channel='max';
        UPDATE messages SET channel='max';
        CREATE TABLE customer_channels(id INTEGER PRIMARY KEY,customer_id INTEGER,project_key TEXT,channel TEXT,
            external_chat_id TEXT,external_user_id TEXT);
        INSERT INTO customer_channels VALUES(21,10,'anytour','max','synthetic-chat','tourist');
        CREATE TABLE lead_tasks(id INTEGER PRIMARY KEY,conversation_id INTEGER,status TEXT,due_at_utc TEXT);
        CREATE TABLE manager_task_promises(task_id INTEGER,conversation_id INTEGER,kind TEXT);
        CREATE TABLE lead_outcome_trip_bindings(id INTEGER PRIMARY KEY,conversation_id INTEGER,scope_json TEXT,outcome_sha256 TEXT);
        CREATE TABLE sol_dialogue_assessments(input_message_id INTEGER PRIMARY KEY,conversation_id INTEGER,
            recorded_at_unix INTEGER,version INTEGER,purchase_30d_pct INTEGER,priority TEXT,reason_code TEXT)");
    $ddl=file_get_contents(__DIR__.'/../migrations/129_manager3_dialogue_observations.sql');
    $pdo->exec(preg_replace(['/ CHARACTER SET ascii COLLATE ascii_bin/','/ ENGINE=InnoDB[^;]+;/','/INSERT IGNORE/'],
        ['',';','INSERT OR IGNORE'],$ddl));
    $pdo->prepare('UPDATE messages SET metadata_json=? WHERE id=11')->execute([json_encode(ConversationRecordClock::stamp([],$at-60))]);
    return $pdo;
}

$now=time();
$db=dialogueObservationFixture($now);
$all=static fn()=>$db->query('SELECT * FROM manager3_dialogue_observations ORDER BY individual')->fetchAll();
$capture=static fn()=>Manager3DialogueObservations::capture($db,$now);
$report=static function(int $days=31)use($db,$now):array {
    $db->exec('PRAGMA query_only=ON');
    try {return Manager3DialogueObservations::report($db,$now+$days*86400);}
    finally {$db->exec('PRAGMA query_only=OFF');}
};
$empty=['observations_total'=>0,'observations_individual'=>0,'observations_matched'=>0,
    'observations_sales'=>0,'observations_priced'=>0,
    'observations_compared'=>0,'observations_compared_matched'=>0,'observations_compared_sales'=>0,
    'observations_closed'=>0,'observations_closed_sales'=>0,'observations_pending'=>0,'observations_pending_sales'=>0];
$empty+=['observations_quality_ready'=>0,'observations_brier_ppm'=>0,'observations_proxy_ready'=>0,'observations_proxy_error_bps'=>0];
dialogueObservationCheck($report()===$empty && $capture()===1,'unconfirmed dialogue must get a first estimate');
$general=$all();
dialogueObservationCheck(count($general)===1 && !$general[0]['individual'] && $general[0]['source']==='baseline'
    && $general[0]['value_rub']===500 && $capture()===0 && $general===$all(),'freeze once, never call a general prior individual');
$at=$now-60;
$db->exec("INSERT INTO sol_dialogue_assessments VALUES(11,1,$at,1,75,'normal','specific')");
dialogueObservationCheck($capture()===1,'a later individual estimate must not be blocked by a general estimate');
$both=$all();
dialogueObservationCheck($both[0]===$general[0] && $both[1]['individual']===1 && $both[1]['source']==='sol'
    && $both[1]['value_rub']===7500 && $both[1]['probability_ppm']===750000 && $both[1]['horizon_unix']===$at+30*86400
    && !preg_match('/synthetic|tourist|Москва|Даты/u',json_encode($both,JSON_UNESCAPED_UNICODE)),'private scalar fields only');
$db->exec('UPDATE sol_dialogue_assessments SET purchase_30d_pct=90');
dialogueObservationCheck($capture()===0 && $both===$all(),'later prediction is not a correction to history');
$open=array_replace($empty,['observations_total'=>1,'observations_individual'=>1]);
dialogueObservationCheck($report()===$open,'both estimates count as one unresolved dialogue');

$when=intdiv($now,86400)*86400+4*86400+43200;
$subject=['project_key'=>'anytour','platform'=>'max','customer_key'=>'10','conversation_id'=>'1'];
$receipt=ConversationRecordClock::stamp(['version'=>1,'producer'=>'sales_pipeline_manager_assertion',
    'origin'=>'existing_sales_pipeline','actor_role'=>'manager','scope'=>$subject,'evidence_basis'=>'manager_operational_assertion',
    'outcome'=>'won','reason_key'=>null,'sale_amount'=>'150000.00','sale_date'=>gmdate('Y-m-d',$when+10800)],$when);
$db->prepare("UPDATE conversations SET lead_outcome='won',lead_close_reason=NULL,lead_sale_date=?,lead_sale_amount=?,
    lead_outcome_updated_at=?,lead_outcome_manager_id=1")->execute([$receipt['sale_date'],$receipt['sale_amount'],gmdate('Y-m-d H:i:s',$when)]);
$db->prepare("INSERT INTO conversation_events (conversation_id,event_type,actor_type,actor_id,payload_json)
    VALUES (1,'sales_pipeline_outcome_observed','manager','1',?)")->execute([json_encode($receipt)]);
$closed=array_replace($open,['observations_closed'=>1,'observations_closed_sales'=>1]);
$pending=array_replace($closed,['observations_pending'=>1,'observations_pending_sales'=>1]);
$won=array_replace($closed,['observations_matched'=>1,'observations_sales'=>1,'observations_priced'=>1]);
dialogueObservationCheck($report(1)===$closed && $report(29)===$pending && $report()===$won,
    'a confirmed sale is visible once before maturity, never a quality pair until its horizon closes');
$db->exec('SAVEPOINT earlier; UPDATE manager3_dialogue_observations SET horizon_unix=observed_unix+20*86400 WHERE individual=0');
dialogueObservationCheck($report(29)===$won,'a mature prior takes precedence over a provisional individual forecast');
$db->exec('ROLLBACK TO earlier; RELEASE earlier');
$db->exec('SAVEPOINT before_late');
$shift=$db->prepare('UPDATE manager3_dialogue_observations SET observed_unix=?,horizon_unix=? WHERE individual=1');
$shift->execute([$when-1,$when+30*86400-1]);
dialogueObservationCheck($report(35)===$won,'an ineligible individual observation cannot hide an earlier valid general forecast');
$db->exec('DELETE FROM manager3_dialogue_observations WHERE individual=0');
dialogueObservationCheck($report(35)===$closed && $report(29)===$closed,'exclude a sale on the forecast day');
$db->exec('ROLLBACK TO before_late; RELEASE before_late');
$db->exec('SAVEPOINT no_price; UPDATE conversations SET lead_sale_amount=NULL');
$db->prepare('UPDATE conversation_events SET payload_json=?')->execute([json_encode(array_replace($receipt,['sale_amount'=>null]))]);
dialogueObservationCheck($report()===array_replace($won,['observations_priced'=>0]),'missing sale amount does not become zero');
$db->exec('ROLLBACK TO no_price; RELEASE no_price');
$shadow="CREATE TABLE modeled_conversion_profile_versions(id INTEGER PRIMARY KEY,project_key TEXT,platform TEXT,
        customer_key TEXT,conversation_id TEXT,profile_json TEXT);
    CREATE TABLE modeled_conversion_profile_sources(project_key TEXT,source_kind TEXT,source_id INTEGER,
        platform TEXT,customer_key TEXT,conversation_id TEXT,journal_id INTEGER,source_status TEXT)";
$denied="INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',11,'max','10','1',1,'scope_excluded')";
foreach ([
    "DELETE FROM conversation_events",
    "UPDATE conversation_events SET actor_id='2'",
    "UPDATE conversations SET lead_sale_amount='999.00'",
    "INSERT INTO conversation_events (conversation_id,event_type) VALUES(1,'sales_pipeline_outcome_observed')",
    "UPDATE manager3_dialogue_observations SET horizon_unix=observed_unix+60",
    "UPDATE manager3_dialogue_observations SET value_rub=1",
    "UPDATE conversations SET lead_outcome='open'",
    "UPDATE conversations SET lead_outcome='lost'",
    "INSERT INTO lead_outcome_trip_bindings VALUES (1,1,'{}','bad')",
] as $change) {
    $db->exec('SAVEPOINT before_check;'.$change);
    dialogueObservationCheck($report()['observations_matched']===0 && $report(29)['observations_pending']===0,'unknown sale: '.$change);
    $db->exec('ROLLBACK TO before_check; RELEASE before_check');
}
foreach ([
    "UPDATE conversations SET project_key='foreign'",
    "UPDATE conversations SET is_test=1",
    "UPDATE customer_channels SET external_chat_id='another'",
    $shadow.';'.$denied
] as $change) {
    $db->exec('SAVEPOINT before_check;'.$change);
    dialogueObservationCheck($report()===$empty,'scope must remain live: '.$change);
    $db->exec('ROLLBACK TO before_check; RELEASE before_check');
}
$db->exec("UPDATE conversations SET lead_outcome='lost',lead_close_reason='plans_changed',lead_sale_date=NULL,lead_sale_amount=NULL");
$loss=array_replace($receipt,['outcome'=>'lost','sale_date'=>null,'sale_amount'=>null,'reason_key'=>'plans_changed']);
$db->prepare('UPDATE conversation_events SET payload_json=?')->execute([json_encode($loss)]);
dialogueObservationCheck($report()===array_replace($open,['observations_closed'=>1,'observations_matched'=>1])
    && $report(29)===array_replace($open,['observations_closed'=>1,'observations_pending'=>1]),'confirmed loss');
$db->exec('DELETE FROM conversations');
dialogueObservationCheck(!$all(),'private observations cascade with dialogue');

foreach ([
    "UPDATE conversations SET lead_outcome='won'",
    "UPDATE conversations SET lead_sale_amount='200000.00'",
    "UPDATE conversations SET lead_stage_key='lost'",
    "UPDATE conversations SET closed_at='2026-01-01'",
    "UPDATE conversations SET project_key='another'",
    "UPDATE conversations SET is_test=1",
    "UPDATE conversations SET channel='telegram'",
    "UPDATE conversations SET lead_outcome_updated_at='2025-01-01 10:00:00'",
    "UPDATE messages SET metadata_json='".json_encode(ConversationRecordClock::stamp([],$now+60))."'",
    "UPDATE customer_channels SET customer_id=11",
    "INSERT INTO lead_outcome_trip_bindings (conversation_id) VALUES(1)",
    "INSERT INTO conversation_events (conversation_id,event_type) VALUES(1,'tour_booking_record')",
    "INSERT INTO conversation_events (conversation_id,event_type) VALUES(1,'sales_pipeline_outcome_observed')",
    "INSERT INTO sol_dialogue_assessments VALUES(11,1,$at,1,1,'normal','support')",
    $denied,
    "INSERT INTO modeled_conversion_profile_versions VALUES(1,'anytour','max','10','1','{}')",
] as $change) {
    $other=dialogueObservationFixture($now);
    $other->exec($shadow.';'.$change);
    dialogueObservationCheck(Manager3DialogueObservations::capture($other,$now)===0,'forbidden capture: '.$change);
}

// Interpose a committed-state change between projection and the final eligibility check.
final class DialogueObservationChange extends PDOStatement
{
    protected function __construct(private PDO $pdo,private string $change) {}
    public function execute(?array $params=null): bool
    {
        if ($this->pdo->inTransaction() && str_contains($this->queryString,'tail_hash')) $this->pdo->exec($this->change);
        return parent::execute($params);
    }
}
foreach ([
    "UPDATE conversations SET lead_outcome='won'",
    "UPDATE messages SET text='revised' WHERE id=11",
    "UPDATE messages SET sender_id='changed' WHERE id=11",
    "UPDATE conversations SET manager_id=5",
    "INSERT INTO conversation_events (conversation_id,event_type) VALUES(1,'tour_booking_record')",
    "INSERT INTO messages(id,conversation_id,channel) VALUES(12,1,'max')",
] as $change) {
    $racing=dialogueObservationFixture($now);
    $racing->setAttribute(PDO::ATTR_STATEMENT_CLASS,[DialogueObservationChange::class,[$racing,$change]]);
    dialogueObservationCheck(Manager3DialogueObservations::capture($racing,$now)===0 && !$racing->inTransaction()
        && !$racing->query('SELECT COUNT(*) FROM manager3_dialogue_observations')->fetchColumn(),'stale input: '.$change);
}

$archive=static function()use($now): PDO {
    $pages=dialogueObservationFixture($now);
    for ($id=3;$id<=111;++$id) {
        $pages->exec("INSERT INTO conversations (id,customer_id,project_key,source_id,channel,status,lead_stage_key,manager_id,
                external_chat_id,last_message_at)
            SELECT $id,customer_id,project_key,source_id,channel,status,lead_stage_key,manager_id,external_chat_id,last_message_at
            FROM conversations WHERE id=1;
            INSERT INTO messages SELECT id+$id*100,$id,direction,sender_type,text,created_at,channel,metadata_json,sender_id,external_message_id
            FROM messages WHERE conversation_id=1");
    }
    return $pages;
};
foreach ([
    "INSERT INTO conversation_events (conversation_id,event_type) SELECT id,'tour_booking_record' FROM conversations WHERE id>87",
    "INSERT INTO conversation_events (conversation_id,event_type) SELECT id,'sales_pipeline_outcome_observed' FROM conversations WHERE id>87",
    "INSERT INTO lead_outcome_trip_bindings (conversation_id) SELECT id FROM conversations WHERE id>87",
    "UPDATE conversations SET external_chat_id='another' WHERE id>87",
    $shadow."; INSERT INTO modeled_conversion_profile_sources
        SELECT 'anytour','message',id*100+11,'max','10',CAST(id AS TEXT),id,'scope_excluded' FROM conversations WHERE id>87"
] as $denyFresh) {
    $pages=$archive();
    $pages->exec($denyFresh);
    dialogueObservationCheck(Manager3DialogueObservations::capture($pages,$now)===48 && !$pages->inTransaction()
        && $pages->query('SELECT COUNT(*) FROM manager3_dialogue_observations WHERE conversation_id BETWEEN 64 AND 87')->fetchColumn()===24
        && !$pages->query('SELECT COUNT(*) FROM manager3_dialogue_observations WHERE conversation_id>87')->fetchColumn(),
        'ineligible recent rows cannot displace the newest eligible forecasts: '.$denyFresh);
}
$pages=$archive();
$pages->setAttribute(PDO::ATTR_STATEMENT_CLASS,[DialogueObservationChange::class,[$pages,
    "INSERT INTO conversation_events (conversation_id,event_type) VALUES(111,'tour_booking_record')"]]);
dialogueObservationCheck(Manager3DialogueObservations::capture($pages,$now)===47 && !$pages->inTransaction()
    && $pages->query('SELECT MAX(conversation_id) FROM manager3_dialogue_observations')->fetchColumn()===110,
    'a booking during the fresh scan excludes that forecast at commit without losing other rows');
$pages=$archive();
$pages->exec("INSERT INTO conversation_events (conversation_id,event_type) SELECT id,'tour_booking_record' FROM conversations WHERE id>61");
for ($i=0;$i<4;++$i) Manager3DialogueObservations::capture($pages,$now);
dialogueObservationCheck($pages->query('SELECT COUNT(*) FROM manager3_dialogue_observations')->fetchColumn()===60
    && $pages->query('SELECT MAX(conversation_id) FROM manager3_dialogue_observations')->fetchColumn()===61,
    'the archive cursor still covers every eligible dialogue beyond a full reserve of ineligible rows');
$pages=$archive();
$page=static fn()=>Manager3DialogueObservations::capture($pages,$now);
dialogueObservationCheck($page()===48 && $pages->query('SELECT MAX(conversation_id) FROM manager3_dialogue_observations')->fetchColumn()===111,
    'one bounded page includes the freshest enquiries');
// An entire first half of ineligible rows must not block unprocessed older conversations.
for ($id=64;$id<=87;++$id) $pages->exec("INSERT INTO conversation_events (conversation_id,event_type) VALUES($id,'tour_booking_record')");
for ($i=0;$i<6;++$i) $page();
dialogueObservationCheck($pages->query('SELECT COUNT(*) FROM manager3_dialogue_observations')->fetchColumn()===86,
    'progress past denied rows and previously stored general forecasts');
$pages->exec("INSERT INTO sol_dialogue_assessments VALUES(11,1,$at,1,80,'normal','specific')");
for ($i=0;$i<6;++$i) $page();
dialogueObservationCheck($pages->query('SELECT COUNT(*) FROM manager3_dialogue_observations WHERE individual=1')->fetchColumn()===1,
    'cursor wraps back to an old turn with late evidence');
$pages->beginTransaction();
try {
    $page();
    throw new RuntimeException('external transaction');
} catch (LogicException $e) {
    dialogueObservationCheck($pages->inTransaction(),'the caller owns this transaction');
}
$pages->rollBack();

// The background collector has no manager identity.
// Preserve the same request comparison after a customer asks about the offer.
$fit=dialogueObservationFixture($now);
$fit->exec($shadow.";
    ALTER TABLE modeled_conversion_profile_versions ADD COLUMN journal_cursor INTEGER;
    ALTER TABLE modeled_conversion_profile_versions ADD COLUMN observed_at_unix INTEGER;
    CREATE TABLE modeled_conversion_stream_versions(id INTEGER PRIMARY KEY,project_key TEXT,source_kind TEXT,
        source_id INTEGER,version_no INTEGER,observed_at_unix INTEGER,snapshot_json TEXT)");
$date=gmdate('d.m',$now+21*86400);
$fit->exec("INSERT INTO sol_dialogue_assessments VALUES(11,1,$at,1,80,'normal','specific')");
dialogueObservationCheck(Manager3DialogueObservations::capture($fit,$now)===1,'record the pre-offer forecast');
$early=$fit->query('SELECT * FROM manager3_dialogue_observations')->fetch(PDO::FETCH_ASSOC);
$fit->prepare("INSERT INTO messages(id,conversation_id,direction,sender_type,channel,sender_id,external_message_id,text,metadata_json)
    VALUES(12,1,'inbound','customer','max','tourist','synthetic-12',?,?)")
    ->execute(["Нужен тур в Египет из Казани с $date на 7 ночей",json_encode(ConversationRecordClock::stamp([],$now+60))]);
$fit->prepare("INSERT INTO messages(id,conversation_id,direction,sender_type,channel,sender_id,external_message_id,text,metadata_json)
    SELECT 13,1,direction,sender_type,channel,sender_id,'synthetic-13',?,? FROM messages WHERE id=10")
    ->execute(["✈️ из Казани → Египет, Хургада\n📅 $date на 🌙 7+1 ночей\n🌴 Palm Beach 4*\n🛌 Standard, 2 взрослых\n🍽 AI\n🔥 210 000 RUB",
        json_encode(ConversationRecordClock::stamp(['_manager_reply_boundary'=>['version'=>1,'customer_message_id'=>12,
            'request_event_id'=>0]],$now+120))]);
$fit->exec("CREATE TABLE manager_send_attempts(conversation_id INTEGER,state TEXT,updated_at TEXT,result_json TEXT);
    DELETE FROM messages WHERE id IN (10,11)");
$rows=$fit->query('SELECT c.*,13 AS latest_message_id FROM conversations c WHERE c.id=1')->fetchAll(PDO::FETCH_ASSOC);
$contact=Manager3IdeaOutreach::read($fit,1,$rows,$now+240,0,true)[1];
$packages=[1=>['id'=>13,'at'=>$contact['last_touch'],'rub'=>$contact['package_rub'],'options'=>$contact['options'],
    'estimate_only'=>!empty($contact['estimate_only'])]];
$work=Manager3IdeaObligations::read($fit,1,'admin',$rows,$now+240);
$signals=Manager3IdeaSignals::actionable($fit,1,$rows,'admin',$work);
$feed=Manager3IdeaValue::forecasts($fit,$rows,$signals,$now+240,$settled,$packages)[1];
dialogueObservationCheck($feed['base_rub']===14700 && Manager3DialogueObservations::capture($fit,$now+240)===1
    && $fit->query('SELECT base_rub,value_rub FROM manager3_dialogue_observations WHERE after_offer=1')
        ->fetch(PDO::FETCH_NUM)===[$feed['base_rub'],$feed['value_rub']],
    'confirmed package price in a private observation agrees with the feed even without a stated budget');
$fit->exec('DELETE FROM manager3_dialogue_observations WHERE after_offer=1');
$fit->prepare("INSERT INTO messages(id,conversation_id,direction,sender_type,channel,sender_id,external_message_id,text,metadata_json)
    VALUES(14,1,'inbound','customer','max','tourist','synthetic-14','Какая предоплата?',?)")
    ->execute([json_encode(ConversationRecordClock::stamp([],$now+180))]);
dialogueObservationCheck(Manager3DialogueObservations::capture($fit,$now+240)===1
    && $fit->query('SELECT fit FROM manager3_dialogue_observations WHERE after_offer=1')->fetchColumn()==='match',
    'freeze the follow-up with the original match, without a separate reminder or manager session');
dialogueObservationCheck(Manager3DialogueObservations::capture($fit,$now+300)===0
    && $fit->query('SELECT * FROM manager3_dialogue_observations WHERE after_offer=0')->fetch(PDO::FETCH_ASSOC)===$early
    && Manager3DialogueObservations::report($fit,$now+300)===array_replace($open,['observations_compared'=>1]),
    'do not rewrite the prior, duplicate an offer or count a dialogue twice');
$fit->prepare("UPDATE conversations SET lead_outcome='won',lead_close_reason=NULL,lead_sale_date=?,lead_sale_amount=?,
    lead_outcome_updated_at=?,lead_outcome_manager_id=1 WHERE id=1")
    ->execute([$receipt['sale_date'],$receipt['sale_amount'],gmdate('Y-m-d H:i:s',$when)]);
$fit->prepare("INSERT INTO conversation_events (conversation_id,event_type,actor_type,actor_id,payload_json)
    VALUES (1,'sales_pipeline_outcome_observed','manager','1',?)")->execute([json_encode($receipt)]);
dialogueObservationCheck(Manager3DialogueObservations::report($fit,$now+20*86400)===array_replace($pending,
    ['observations_compared'=>1]),'a sale after an offer is still one provisional outcome');
dialogueObservationCheck(Manager3DialogueObservations::report($fit,$now+32*86400)===array_replace($won,
    ['observations_compared'=>1,'observations_compared_matched'=>1,'observations_compared_sales'=>1]),
    'one sale belongs to both stages without being counted twice in the main population');
// Exercise the real read-only report over several pages. The original sale
// sits alone on the last page. Removing access in the middle must not stop it.
final class ObservationRangeCheck extends PDOStatement
{
    public static array $pages=[];
    public static bool $fail=false;
    public function execute(?array $params=null): bool
    {
        if (str_contains($this->queryString,'FROM manager3_dialogue_observations o JOIN conversations')) {
            if (self::$fail && self::$pages) throw new PDOException('synthetic_page_failure');
            self::$pages[]=array_slice($params,-2);
        }
        return parent::execute($params);
    }
}
$scope=$fit->query('SELECT * FROM conversations WHERE id=1')->fetch(PDO::FETCH_ASSOC);
$copy=$fit->prepare("INSERT INTO manager3_dialogue_observations
    SELECT ?,individual,after_offer,?,latest_message_id,source,history_only,fit,probability_ppm,base_rub,value_rub,
        observed_unix,horizon_unix FROM manager3_dialogue_observations WHERE conversation_id=1");
for ($id=3;$id<=514;++$id) {
    $fit->exec("INSERT INTO conversations (id,customer_id,project_key,source_id,channel,status,lead_stage_key,manager_id,
            external_chat_id,last_message_at)
        SELECT $id,customer_id,project_key,source_id,channel,status,lead_stage_key,manager_id,external_chat_id,last_message_at
        FROM conversations WHERE id=1");
    $copy->execute([$id,Manager3ForecastObservations::scopeHash(['id'=>$id]+$scope)]);
}
$fit->exec("UPDATE conversations SET external_chat_id='changed' WHERE id BETWEEN 3 AND 258;
    PRAGMA query_only=ON");
$fit->setAttribute(PDO::ATTR_STATEMENT_CLASS,[ObservationRangeCheck::class]);
$many=Manager3DialogueObservations::report($fit,$now+32*86400);
dialogueObservationCheck(ObservationRangeCheck::$pages===[[259,514],[3,258],[1,1]] && !$fit->inTransaction()
    && $many===array_replace($won,['observations_total'=>257,'observations_individual'=>257,
        'observations_compared'=>257,'observations_compared_matched'=>1,'observations_compared_sales'=>1]),
    'three bounded reads include a final sale beyond an entire page of revoked conversations');
ObservationRangeCheck::$pages=[];
ObservationRangeCheck::$fail=true;
try {
    Manager3DialogueObservations::report($fit,$now+32*86400);
    throw new RuntimeException('partial observation report');
} catch (PDOException $e) {
    dialogueObservationCheck($e->getMessage()==='synthetic_page_failure' && !$fit->inTransaction(),
        'a page error invalidates the whole observation report and releases the snapshot');
}
echo "PASS Manager3 dialogue forecast capture and mature CRM check\n";

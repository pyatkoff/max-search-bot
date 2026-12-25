<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__.'/../services/Manager3IdeaValue.php';
require_once __DIR__.'/../services/ArchiveResearchSemanticExtractor.php';

final class IdeaValueDb extends PDO
{
    public int $calls = 0;
    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        ++$this->calls;
        return parent::prepare($query,$options);
    }
}

function valueCheck(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

$pdo = new IdeaValueDb('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE conversations(id INTEGER PRIMARY KEY,project_key TEXT,channel TEXT,status TEXT,
        manager_id INTEGER,is_test INTEGER DEFAULT 0,closed_at TEXT,source_id INTEGER,customer_id INTEGER,
        customer_channel_id INTEGER,lead_outcome TEXT);
    CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,
        text TEXT,channel TEXT,metadata_json TEXT);
    CREATE INDEX by_conversation ON messages(conversation_id,id)");
$now = 1800000000;
$at = $now - 240;
$question = 'Подберите тур в Турцию на 7 ночей. Бюджет 300000 рублей на всех.';
$metadata = json_encode(ConversationRecordClock::stamp([], $at));
$rows = $inputs = [];
foreach (range(10,109) as $id) {
    $channel = $id % 2 ? 'max' : 'telegram';
    $pdo->exec("INSERT INTO conversations VALUES($id,'anytour','$channel','manager',7,0,NULL,1,$id,$id,'open')");
    $pdo->prepare("INSERT INTO messages VALUES(?,?,'inbound','customer',?,?,?)")->execute([$id*10,$id,$question,$channel,$metadata]);
    $rows[$id] = $pdo->query("SELECT * FROM conversations WHERE id=$id")->fetch(PDO::FETCH_ASSOC) + ['latest_message_id'=>$id*10];
    $inputs[$id] = ['input_id'=>$id*10,'input_at'=>$at,
        'sol'=>['purchase_30d_pct'=>83,'priority'=>'normal','reason_code'=>'specific']];
}
$read = static function(array $page, array $signals, int $clock=1800000000) use ($pdo): array {
    $pdo->calls = 0;
    $pdo->exec('PRAGMA query_only=ON');
    try { return Manager3IdeaValue::read($pdo,$page,$signals,$clock); }
    finally { $pdo->exec('PRAGMA query_only=OFF'); }
};
$one = [$rows[10]];
valueCheck($read($one,$inputs)===[10=>8300], 'only admitted current Sol without analytics');
valueCheck($read($one,[])===[], 'unknown probability stays absent');
$pdo->exec("CREATE TABLE modeled_conversion_profile_versions(id INTEGER PRIMARY KEY,project_key TEXT,platform TEXT,
        customer_key TEXT,conversation_id TEXT,journal_cursor INTEGER,observed_at_unix INTEGER,profile_json TEXT);
    CREATE TABLE modeled_conversion_profile_sources(project_key TEXT,source_kind TEXT,source_id INTEGER,
        platform TEXT,customer_key TEXT,conversation_id TEXT,journal_id INTEGER,source_status TEXT);
    CREATE TABLE modeled_conversion_stream_versions(id INTEGER PRIMARY KEY,project_key TEXT,source_kind TEXT,
        source_id INTEGER,version_no INTEGER,observed_at_unix INTEGER,snapshot_json TEXT)");

// Freeze the real semantic and monetary decisions over the synthetic native input.
$freeze = gmdate('Y-m-d\TH:i:s\Z',$now);
foreach ([10=>300000,11=>2000000,12=>null] as $id=>$price) {
    $subject = ['project_key'=>'anytour','platform'=>$rows[$id]['channel'],'customer_key'=>(string)$id,'conversation_id'=>(string)$id];
    $journal = $id+20;
    $ref = 'journal:'.$journal;
    $model = new ModeledConversionSemanticPrediction($subject,$freeze,$freeze,$freeze,'100','100',null,true);
    $semantic = ArchiveResearchSemanticExtractor::step(['source_ref'=>$ref,'created_at'=>$at,'read_status'=>'available',
        'text'=>$question,'role'=>'customer','direction'=>'inbound','role_verified'=>true,'text_minimized'=>true,
        'forwarded'=>false,'media'=>[],'media_contents_read'=>false,'selection_links_unread'=>false,'links_redacted'=>false],
        ArchiveResearchSemanticExtractor::initialState());
    $model->observeMessage('customer',$question,$ref,$at,$at+1,1,$semantic);
    $reference = ['source'=>'message','id'=>$ref,'at'=>gmdate('Y-m-d\TH:i:s\Z',$at),'available_at'=>gmdate('Y-m-d\TH:i:s\Z',$at+1)];
    $evidence = ['id'=>'message:'.$ref,'subject'=>$subject,'kind'=>'customer_message','references'=>[$reference],
        'at'=>$reference['at'],'available_at'=>$reference['available_at']];
    $packet = ['access_status'=>'allowed','subject'=>$subject,'profile'=>['prediction_at'=>$freeze,
        'observation_input'=>['evidence'=>[$evidence]]],
        'semantic_prediction'=>$model->finish(['early_forecast'=>['status'=>'early_assessment']])];
    if ($price !== null) $packet['profile']['fields']['budget'] = ['status'=>'known','usable_at_prediction'=>true,
        'available_at'=>$freeze,'references'=>[$reference],'value'=>['minimum'=>$price,'maximum'=>$price,'currency'=>'RUB','unit'=>'party_total']];
    $payload = ['direction'=>'inbound','sender_type'=>'customer','text'=>$question,'metadata_json'=>$metadata];
    $snapshot = $subject + ['source_kind'=>'message','source_id'=>$id*10,'source_status'=>'present','payload_status'=>'copied',
        'source_created_at_unix'=>$at,'source_timestamp_basis'=>'canonical_recording_unix_v1','payload'=>$payload,
        'payload_sha256'=>hash('sha256',json_encode(array_values($payload), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))];
    $case = ['subject'=>$subject,'rows'=>[['journal_id'=>(string)$journal,'source_kind'=>'message','source_id'=>$id*10,
        'source_version_no'=>1,'observed_at_unix'=>$at+1,'snapshot'=>$snapshot]]];
    $packet['deal_value_prediction'] = ModeledConversionDealValue::freeze($packet,$case);
    $pdo->prepare("INSERT INTO modeled_conversion_profile_versions VALUES(?,?,?,?,?,100,?,?)")
        ->execute([$id,...array_values($subject),$now,json_encode($packet)]);
    $pdo->prepare("INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',?,?,?, ?,?,'present')")
        ->execute([$id*10,$subject['platform'],$id,$id,$journal]);
    $pdo->prepare("INSERT INTO modeled_conversion_stream_versions VALUES(?,'anytour','message',?,1,?,?)")
        ->execute([$journal,$id*10,$at+1,json_encode($snapshot)]);
}
valueCheck($read($one,[])===[10=>1750], 'a real current V3 forecast works even without a Sol assessment');
$count = $pdo->calls;
$all = $read($rows,$inputs);
valueCheck(count($all)===100 && $pdo->calls===$count && $count<=3 && count(array_filter($all,'is_int'))===100,
    'bounded batched scalar reads without a public profile');
valueCheck($all[10]===1750 && $all[11]===8333 && $all[12]===833 && $all[13]===8300,
    'stored percentage, cap and provisional price take precedence over Sol');
valueCheck($read($one,$inputs,$now+2592000)===[] && $read($one,$inputs,$now-1)===[], 'expired and future estimates rejected');
$bad = $inputs;
$bad[13]['sol']['purchase_30d_pct'] = 101;
$bad[14]['input_id'] = 130;
$bad[15]['input_at']++;
$bad[16]['sol']['purchase_30d_pct'] = 0;
$checked = $read($rows,$bad);
valueCheck(!isset($checked[13]) && !isset($checked[14]) && !isset($checked[15]) && $checked[16]===0,
    'invalid or foreign assessment rejected and genuine zero preserved');

$pdo->exec('SAVEPOINT next_turn');
$pdo->prepare("INSERT INTO messages VALUES(101,10,'inbound','customer','Другой запрос','telegram',?)")
    ->execute([json_encode(ConversationRecordClock::stamp([], $now+1))]);
$fresh = [array_replace($one[0],['latest_message_id'=>101])];
$signals = [10=>array_replace($inputs[10],['input_id'=>101,'input_at'=>$now+1])];
valueCheck($read($fresh,[],$now+2)===[], 'previous trip does not price a new unprocessed message');
valueCheck($read($fresh,$signals,$now+2)===[10=>8300], 'new independent Sol assessment survives normal processing lag');
$pdo->exec("UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.access_status','denied') WHERE id=10");
valueCheck($read($fresh,$signals,$now+2)===[], 'denied profile forbids even a fallback during lag');
$pdo->exec('ROLLBACK TO next_turn; RELEASE next_turn');

$pdo->exec("INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',130,'max','13','13',31,'scope_excluded')");
valueCheck($read([$rows[13]],$inputs)===[], 'an excluded input cannot use the missing-profile fallback');

foreach ([
    "UPDATE messages SET text='edited' WHERE id=100",
    "INSERT INTO messages SELECT 101,10,direction,sender_type,'next question',channel,metadata_json FROM messages WHERE id=100",
    "UPDATE conversations SET customer_id=11 WHERE id=10",
    "UPDATE conversations SET project_key='other' WHERE id=10",
    "UPDATE conversations SET lead_outcome='won' WHERE id=10",
    "UPDATE modeled_conversion_profile_sources SET source_status='scope_excluded' WHERE source_id=100",
    "UPDATE modeled_conversion_profile_sources SET journal_id=31 WHERE source_id=100",
    "UPDATE modeled_conversion_profile_sources SET customer_key='11' WHERE source_id=100",
    "UPDATE modeled_conversion_stream_versions SET snapshot_json=json_set(snapshot_json,'$.customer_key','11') WHERE id=30",
    "UPDATE modeled_conversion_stream_versions SET snapshot_json=json_set(snapshot_json,'$.source_id',110) WHERE id=30",
    "UPDATE modeled_conversion_profile_versions SET journal_cursor=29 WHERE id=10",
    "INSERT INTO modeled_conversion_stream_versions SELECT 200,project_key,source_kind,source_id,2,observed_at_unix,snapshot_json
        FROM modeled_conversion_stream_versions WHERE id=30",
    "INSERT INTO modeled_conversion_profile_versions SELECT 200,project_key,platform,customer_key,conversation_id,101,observed_at_unix,'{}'
        FROM modeled_conversion_profile_versions WHERE id=10",
    "UPDATE modeled_conversion_profile_versions SET profile_json='malformed' WHERE id=10",
    "UPDATE modeled_conversion_profile_versions SET profile_json=(SELECT profile_json FROM modeled_conversion_profile_versions WHERE id=11) WHERE id=10",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.access_status','denied') WHERE id=10",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.semantic_prediction.estimated_probability',0.9) WHERE id=10",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.deal_value_prediction.value_rub',99999) WHERE id=10",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_remove(profile_json,'$.profile.observation_input.evidence') WHERE id=10",
] as $change) {
    $pdo->exec('SAVEPOINT changed');
    $pdo->exec($change);
    valueCheck($read($one,$inputs)===[], 'no stale, foreign or inaccessible forecast: '.$change);
    $pdo->exec('ROLLBACK TO changed; RELEASE changed');
}
echo "PASS Manager3 private idea value\n";

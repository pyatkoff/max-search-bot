<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/../services/Manager3IdeaValue.php';

final class DialogueActivityDb extends PDO
{
    public int $calls=0;
    public function prepare(string $query,array $options=[]): PDOStatement|false
    {
        ++$this->calls;
        return parent::prepare($query,$options);
    }
}
function activityCheck(bool $ok,string $why): void
{
    if (!$ok) throw new RuntimeException($why);
}

$db=new DialogueActivityDb('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE conversations(id INTEGER PRIMARY KEY,project_key TEXT,channel TEXT,status TEXT,
    manager_id INTEGER,is_test INTEGER DEFAULT 0,closed_at TEXT,source_id INTEGER,customer_id INTEGER,
    customer_channel_id INTEGER,lead_outcome TEXT,lead_stage_key TEXT);
    CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,
    text TEXT,channel TEXT,metadata_json TEXT,sender_id TEXT,external_message_id TEXT,created_at TEXT);
    CREATE INDEX idx_messages_conversation ON messages(conversation_id,id);
    CREATE TABLE customer_channels(id INTEGER PRIMARY KEY,customer_id INTEGER,channel TEXT,project_key TEXT,external_user_id TEXT);
    CREATE TABLE conversation_events(conversation_id INTEGER,event_type TEXT);
    CREATE INDEX by_conversation ON conversation_events(conversation_id,event_type);
    CREATE TABLE modeled_conversion_profile_versions(id INTEGER PRIMARY KEY,project_key TEXT,platform TEXT,
        customer_key TEXT,conversation_id TEXT,journal_cursor INTEGER,observed_at_unix INTEGER,profile_json TEXT);
    CREATE INDEX ix_profile_scope_time ON modeled_conversion_profile_versions(project_key,platform,customer_key,conversation_id,id);
    CREATE TABLE modeled_conversion_profile_sources(project_key TEXT,source_kind TEXT,source_id INTEGER,
        platform TEXT,customer_key TEXT,conversation_id TEXT,journal_id INTEGER,source_status TEXT,PRIMARY KEY(project_key,source_kind,source_id));
    CREATE INDEX ix_profile_scope ON modeled_conversion_profile_sources(project_key,platform,customer_key,conversation_id,journal_id);
    CREATE TABLE modeled_conversion_stream_versions(id INTEGER PRIMARY KEY,project_key TEXT,source_kind TEXT,
        source_id INTEGER,version_no INTEGER,observed_at_unix INTEGER,snapshot_json TEXT,UNIQUE(project_key,source_kind,source_id,version_no))");
$now=1800000000;
$stamp=static fn(int $at):string=>json_encode(ConversationRecordClock::stamp([],$at));
$message=$db->prepare("INSERT INTO messages VALUES(?,?,?,?,?,'telegram',?,?,?,'2020-01-01 03:00:00')");
foreach (range(10,209) as $id) {
    $db->exec("INSERT INTO conversations VALUES($id,'anytour','telegram','manager',7,0,NULL,1,$id,$id,'open','new');
        INSERT INTO customer_channels VALUES($id,$id,'telegram','anytour','user$id')");
    $message->execute([$id*10,$id,'outbound','manager','Отправлено',$stamp($now-3600),'7','sent'.$id]);
}
$load=static function(int $first,int $last) use ($db):array {
    return $db->query("SELECT c.*,(SELECT MAX(m.id) FROM messages m WHERE m.conversation_id=c.id) AS latest_message_id
        FROM conversations c WHERE c.id BETWEEN $first AND $last")->fetchAll(PDO::FETCH_ASSOC);
};
$forecast=static function(array $page,array $signals=[],int $later=0) use ($db,$now):array {
    $db->exec('PRAGMA query_only=ON');
    $db->calls=0;
    try { return Manager3IdeaValue::forecasts($db,$page,$signals,$now+$later); }
    finally { $db->exec('PRAGMA query_only=OFF'); }
};
$neutral=Manager3IdeaValue::general();
$all=$forecast($load(10,209));
activityCheck(count($all)===200 && $db->calls<=3,'one scope and one bounded activity read on a full page');
foreach ($all as $v) activityCheck(!empty($v['behavioural']) && !empty($v['history_only']) && !empty($v['contextual'])
    && $v['source']==='baseline' && $v['base_rub']===$neutral['base_rub'] && $v['value_rub']<$neutral['value_rub']
    && !isset($v['priced']) && !isset($v['confirmed_request']),'confirmed outbound is a discount only');
$one=$load(10,10);
$value=static fn(int $later=0)=>$forecast($one,[],$later)[10];
activityCheck($value(86400)['value_rub']<$value()['value_rub'] && $value(40*86400)['value_rub']<$value(86400)['value_rub'],
    'actual elapsed silence continues to discount old receipts');
activityCheck($value(14*86400)['probability']<=$value(14*86400-3600)['probability']
    && $value(365*86400)['probability']>0,'no age-boundary jump or fabricated zero after a year');
$db->exec("SAVEPOINT unbound;
    UPDATE messages SET metadata_json=json_set(metadata_json,'$._manager_reply_boundary',
        json_object('version',0,'customer_message_id',0,'request_event_id',0)) WHERE id=100");
activityCheck($value()===$all[10],'an explicit unbound marker cannot grant any extra value');
$db->exec('ROLLBACK TO unbound; RELEASE unbound');
activityCheck($forecast($one,[10=>[]])[10]===$neutral && $forecast($one,[10=>['support'=>true]])===[],
    'a pending handoff and a service case cannot inherit a prior send');
$reject=static function(string $mutation) use ($value,$db,$neutral): void {
    $db->exec('SAVEPOINT bad');
    $db->exec($mutation);
    activityCheck($value()===$neutral,'unexpected activity for '.$mutation);
    $db->exec('ROLLBACK TO bad; RELEASE bad');
};
foreach ([
    "UPDATE messages SET sender_id='8' WHERE id=100",
    "UPDATE messages SET external_message_id='' WHERE id=100",
    "UPDATE customer_channels SET customer_id=11 WHERE id=10",
    "UPDATE messages SET sender_type='system' WHERE id=100",
    "UPDATE messages SET metadata_json='bad' WHERE id=100",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$._recorded_clock.unix',1800000001) WHERE id=100",
    "UPDATE messages SET metadata_json=json_remove(metadata_json,'$._recorded_clock.version') WHERE id=100",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$.forwarded',1) WHERE id=100",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$._manager_reply_boundary.version',1,
        '$._manager_reply_boundary.customer_message_id',99) WHERE id=100",
    "INSERT INTO conversation_events VALUES(10,'tour_booking_record')",
    "INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',90,'telegram','10','10',88,'scope_excluded')",
    "INSERT INTO modeled_conversion_stream_versions VALUES(88,'anytour','message',100,1,1,'{}')",
    "INSERT INTO messages VALUES(99,10,'inbound','customer','Текст','max','{}','user10','bad',NULL)",
] as $mutation) $reject($mutation);

// No recording clock. Vary only proved participation and receipt direction.
$db->exec("UPDATE messages SET metadata_json='{}' WHERE id=100");
$single=$value();
$message->execute([99,10,'inbound','customer','Вопрос','{}','user10','received99']);
$pair=$value();
$message->execute([98,10,'inbound','customer','Вопрос','{}','user10','received98']);
$repeat=$value();
activityCheck($single['probability']<$pair['probability'] && $pair['probability']<$repeat['probability']
    && $repeat['probability']<$neutral['probability'],'different verified turn counts change legacy estimates');
$db->exec("UPDATE messages SET created_at='2099-12-01 22:00:00' WHERE conversation_id=10");
activityCheck($value(60*86400)===$repeat,'neither bare DATETIME nor run time is a legacy interaction clock');
foreach ([
    "UPDATE messages SET sender_id='user11' WHERE id=99",
    "UPDATE messages SET text='/start' WHERE id=99",
    "UPDATE messages SET metadata_json='{\"type\":\"callback\"}' WHERE id=99",
    "UPDATE messages SET metadata_json='{\"is_spam\":true}' WHERE id=99",
    "UPDATE messages SET metadata_json='{\"is_hidden\":true}' WHERE id=99",
    "UPDATE messages SET metadata_json='{\"is_bot\":true}' WHERE id=99",
    "UPDATE messages SET metadata_json='{\"is_deleted\":true}' WHERE id=99",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$._manager_reply_boundary',
        json_object('version',0,'customer_message_id',0,'request_event_id',0)) WHERE id=100",
] as $mutation) $reject($mutation);
$db->exec('SAVEPOINT customer');
$message->execute([101,10,'inbound','customer','Сообщение','{}','user10','received101']);
$customer=$forecast($load(10,10))[10];
activityCheck(!empty($customer['contextual']) && $customer['probability']!==$repeat['probability']
    && $forecast($one)===[],'actual inbound direction matters and a stale page cannot inherit it');
$db->exec('ROLLBACK TO customer; RELEASE customer');

// Later profile admission requires an immutable journal link for every turn.
$subject=['project_key'=>'anytour','platform'=>'telegram','customer_key'=>'10','conversation_id'=>'10'];
$freeze=gmdate('Y-m-d\TH:i:s\Z',$now);
$packet=['subject'=>$subject,'access_status'=>'allowed','profile'=>['prediction_at'=>$freeze,
    'observation_input'=>['evidence'=>[],'subject'=>$subject,'prediction_at'=>$freeze]]];
$packet['semantic_prediction']=(new ModeledConversionSemanticPrediction($subject,$freeze,$freeze,$freeze,
    '100','100',null,true))->finish([]);
$packet['deal_value_prediction']=ModeledConversionDealValue::freeze($packet,['rows'=>[]]);
foreach ($db->query("SELECT id,direction,sender_type,text,metadata_json FROM messages WHERE conversation_id=10 ORDER BY id")
    ->fetchAll(PDO::FETCH_ASSOC) as $msg) {
    $mid=$msg['id'];
    unset($msg['id']);
    $jid=$mid-10;
    $observed=$now-100+$jid;
    $hash=hash('sha256',json_encode(array_values($msg),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    ksort($msg);
    $doc=$subject+['source_kind'=>'message','source_id'=>(string)$mid,'source_status'=>'present','payload_status'=>'copied',
        'source_timestamp_basis'=>'database_session_timezone_to_unix','source_created_at_unix'=>1,'payload_sha256'=>$hash,'payload'=>$msg];
    ksort($doc);
    $packet['source_references'][]=['source_kind'=>'message','source_id'=>(string)$mid,'source_version_no'=>1,
        'journal_id'=>(string)$jid,'progress_journal_id'=>(string)$jid,'source_status'=>'present',
        'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$observed),'snapshot_sha256'=>hash('sha256',json_encode($doc,JSON_UNESCAPED_SLASHES))];
    $db->prepare("INSERT INTO modeled_conversion_stream_versions VALUES(?,'anytour','message',?,1,?,?)")
        ->execute([$jid,$mid,$observed,json_encode($doc)]);
    $db->exec("INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',$mid,'telegram','10','10',$jid,'present')");
}
$db->prepare("INSERT INTO modeled_conversion_profile_versions VALUES(1,'anytour','telegram','10','10',100,?,?)")
    ->execute([$now,json_encode($packet)]);
activityCheck($value()===$repeat,'an independently verified legacy receipt still carries no time or price');
activityCheck($value(60*86400)===$repeat,'the native ordinal facts are independent of an expired probability');
foreach ([
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.access_status','denied')",
    "INSERT INTO modeled_conversion_profile_versions VALUES(2,'anytour','telegram','10','10',101,1800000000,'{}')",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_remove(profile_json,'$.source_references[2]')",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.source_references[1].snapshot_sha256','bad')",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.deal_value_prediction.payment_hold_observed',1)",
    "UPDATE modeled_conversion_profile_sources SET customer_key='11' WHERE source_id=99",
    "UPDATE modeled_conversion_profile_sources SET source_status='scope_excluded' WHERE source_id=100",
    "UPDATE modeled_conversion_stream_versions SET observed_at_unix=1800000001 WHERE source_id=99",
    "UPDATE messages SET text='Изменено' WHERE id=99",
    "DELETE FROM modeled_conversion_stream_versions WHERE source_id=100",
    "INSERT INTO modeled_conversion_stream_versions VALUES(101,'anytour','message',99,2,1800000000,'{}')",
] as $mutation) $reject($mutation);
echo "PASS Manager3 bounded activity, receipt and legacy evidence\n";

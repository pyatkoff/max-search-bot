<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/../services/Manager3IdeaValue.php';
require_once __DIR__.'/../services/Manager3IdeaSignals.php';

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
activityCheck(count($all)===200 && $db->calls<=4,'one scope, one bounded activity read and one offer scan on a full page');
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

// Pending contact, navigation, and fresh handoff proofs. The user's own
// text and the linked quotation are distinct fields on both adapters.
$db->exec('SAVEPOINT contact');
$peer=$now-7200;
$record=static fn(array $meta,int $at)=>json_encode(ConversationRecordClock::stamp($meta,$at));
$reply=$record(['source_key'=>'telegram:default','type'=>'message',
    'linked_message'=>['type'=>'reply','text'=>'quoted material']],$peer);
$message->execute([101,10,'inbound','customer','Ответ',$reply,'user10','received101']);
$direct=[10=>['input_id'=>101,'input_at'=>$peer,'courtesy'=>false,'sol'=>null,
    'evidence'=>['id'=>101,'at'=>$peer,'interest'=>null,'trip'=>[]]]];
$pending=static fn(array $signals)=>$forecast($load(10,10),$signals)[10] ?? null;
$quoted=$pending($direct);
activityCheck(!empty($quoted['history_only']) && $quoted['probability']<$neutral['probability'],
    'a proved pending reply can establish activity');
$db->exec("UPDATE messages SET metadata_json=json_set(metadata_json,'$.linked_message.text','5000000') WHERE id=101");
activityCheck($pending($direct)===$quoted,'changing a quote cannot supply a budget or intent');
foreach ([['input_id'=>100],['input_at'=>$peer-1],['idea_preview'=>'old'],['evidence'=>['id'=>99,'at'=>$peer]]]
    as $invalid) activityCheck($pending([10=>$invalid+$direct[10]])===$neutral,'a pending anchor cannot be substituted');
$db->exec("UPDATE messages SET metadata_json=json_set(metadata_json,'$.linked_message.type','forward') WHERE id=101");
activityCheck($pending($direct)===$neutral,'a forwarded message is not a reply by the speaker');
$db->prepare("UPDATE messages SET metadata_json=? WHERE id=101")->execute([$record(['type'=>'contact'],$peer)]);
$contact=$pending($direct);
activityCheck(!empty($contact['behavioural']) && $contact['probability']<$quoted['probability'],
    'a native shared contact is an action only');
$db->prepare("UPDATE messages SET metadata_json=? WHERE id=101")->execute([$reply]);
$db->exec('SAVEPOINT ghost');
$message->execute([102,10,'outbound','ai','Принято',$record(['has_buttons'=>true,'ghost_handoff_ack_for'=>101],$peer+2),null,null]);
$handed=$pending($direct);
activityCheck(!empty($handed['history_only']) && $handed['probability']<$quoted['probability'],
    'a verified handoff reflects the exact originating customer, never the acknowledgement time');
$db->exec("UPDATE messages SET metadata_json=json_set(metadata_json,'$.ghost_handoff_ack_for',99) WHERE id=102");
activityCheck($pending($direct)===$neutral && $pending([10=>[]])===$neutral,'wrong or unbound handoff cannot reuse the previous input');
$db->exec('ROLLBACK TO ghost; RELEASE ghost');
$message->execute([102,10,'inbound','customer','control',
    $record(['type'=>'callback','source_key'=>'telegram:default','is_bot'=>true],$peer+20),'user10','cb102']);
$interrupted=[10=>['evidence'=>$direct[10]['evidence'],'input_at'=>$peer,'support'=>false]];
$behind=$pending($interrupted);
activityCheck(!empty($behind['history_only']) && $behind['probability']<$quoted['probability'],
    'only an independently matched human message behind a callback earns a discounted estimate');
$db->exec("UPDATE messages SET metadata_json=json_set(metadata_json,'$._recorded_clock.unix',1799999999) WHERE id=102");
activityCheck($pending($interrupted)===$behind,'navigation is never a recency clock');
$db->exec("UPDATE messages SET sender_id='other' WHERE id=102");
activityCheck($pending($interrupted)===$neutral,'an unrelated actor is a barrier');
$db->exec("UPDATE messages SET sender_id='user10' WHERE id=102;
    UPDATE messages SET metadata_json=json_set(metadata_json,'$._recorded_clock.unix',1799994000) WHERE id=102");
$message->execute([103,10,'outbound','manager','Отправлено',$record(['_manager_reply_boundary'=>[
    'version'=>1,'customer_message_id'=>101,'request_event_id'=>0]],$peer+2400),'7','send103']);
$anchor=[10=>['evidence'=>$direct[10]['evidence']]];
activityCheck(!empty($pending($anchor)['history_only']),'the send boundary targets the earlier customer, never a click');
$db->exec("UPDATE messages SET metadata_json=json_set(metadata_json,'$._manager_reply_boundary.customer_message_id',102) WHERE id=103");
activityCheck($pending($anchor)===$neutral,'a boundary pointing at the callback grants nothing');
$db->exec('ROLLBACK TO contact; RELEASE contact');
$db->exec('SAVEPOINT undated');
$db->exec("UPDATE messages SET external_message_id=NULL WHERE id=100");
$undated=$value();
activityCheck(!empty($undated['behavioural']) && $undated['probability']<$repeat['probability'],
    'a missing legacy receipt can only retain separate verified participation');
$db->exec("UPDATE messages SET sender_id='8' WHERE id=100");
activityCheck($value()===$neutral,'an unrelated owner breaks the chain');
$db->exec("UPDATE messages SET sender_id='7',external_message_id='send100' WHERE id=100");
$message->execute([101,10,'outbound','system','Служебное','{}',null,null]);
activityCheck($pending([])===$repeat,'a system tail cannot advance a real delivery or erase its evidence');
$db->exec('ROLLBACK TO undated; RELEASE undated');

// An old MAX menu can occupy the entire twelve-row activity window.
// The final outbound receipt proves one-way contact, never a customer turn.
$db->exec("SAVEPOINT old_menu;
    DELETE FROM messages WHERE conversation_id=10;
    UPDATE conversations SET channel='max' WHERE id=10;
    UPDATE customer_channels SET channel='max' WHERE id=10");
$tap=json_encode(['type'=>'callback','source_key'=>'max:default','is_bot'=>true]);
foreach (range(89,99) as $n) {
    if ($n%2) $message->execute([$n,10,'outbound','ai','Меню','{}',null,null]);
    else $message->execute([$n,10,'inbound','customer','control',$tap,'user10','cb'.$n]);
}
$message->execute([100,10,'outbound','manager','Отправлено','{}','7','sent100']);
$db->exec("UPDATE messages SET channel='max' WHERE conversation_id=10");
$menu=static fn(int $later=0)=>$forecast($load(10,10),[],$later)[10];
$oneSided=$menu();
activityCheck(!empty($oneSided['history_only']) && !empty($oneSided['behavioural'])
    && $oneSided['probability']>0 && $oneSided['probability']<$single['probability']
    && $oneSided['base_rub']===$neutral['base_rub'] && !isset($oneSided['priced']) && !isset($oneSided['days']),
    'a verified native owner receipt survives an undated menu with no textual demand');
$db->exec("DELETE FROM messages WHERE conversation_id=10 AND id<98;
    UPDATE messages SET created_at='2099-12-01 22:00:00',text='Бронирую за 900000' WHERE id=98");
activityCheck($menu(60*86400)===$oneSided && $forecast($load(10,10),[10=>[]])[10]===$neutral,
    'button count, payload and wall time never change the discount or carry it into a new handoff');
foreach ([
    "DELETE FROM messages WHERE id=100",
    "UPDATE messages SET external_message_id=NULL WHERE id=100",
    "UPDATE messages SET sender_id='8' WHERE id=100",
    "UPDATE messages SET sender_id='foreign' WHERE id=98",
    "UPDATE messages SET external_message_id=NULL WHERE id=98",
    "UPDATE messages SET metadata_json=json_remove(metadata_json,'$.source_key') WHERE id=98",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$.is_hidden',1) WHERE id=98",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$._manager_reply_boundary',
        json_object('version',1,'customer_message_id',98,'request_event_id',0)) WHERE id=100",
    "INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',98,'max','10','10',88,'present')",
] as $mutation) {
    $db->exec('SAVEPOINT invalid_menu; '.$mutation);
    activityCheck($menu()===$neutral,'a menu cannot replace an incomplete delivery chain');
    $db->exec('ROLLBACK TO invalid_menu; RELEASE invalid_menu');
}
$db->prepare('UPDATE messages SET metadata_json=? WHERE id=100')->execute([$stamp($now-3600)]);
$recordedSend=$menu();
activityCheck(!empty($recordedSend['history_only']) && $recordedSend['probability']<$all[10]['probability']
    && $menu(7*86400)['probability']<$recordedSend['probability'],
    'a receipt recorded after an undated button decays from the actual outbound time');
$db->prepare('UPDATE messages SET metadata_json=? WHERE id=98')->execute([
    $record(json_decode($tap,true),$now-7200)]);
activityCheck($menu()===$recordedSend,'a recorded callback cannot change the age of an outbound receipt');
$db->prepare('UPDATE messages SET metadata_json=? WHERE id=98')->execute([
    $record(json_decode($tap,true),$now-300)]);
activityCheck($menu()===$neutral,'a callback timestamp later than its supposed answer is not admissible');
$db->exec('ROLLBACK TO old_menu; RELEASE old_menu');

// Later profile admission requires an immutable journal link for every turn.
$journal=static function(string $platform,array $evidence=[],array $errors=[],array $legacyTimes=[]) use ($db,$now):void {
    $subject=['project_key'=>'anytour','platform'=>$platform,'customer_key'=>'10','conversation_id'=>'10'];
    $freeze=gmdate('Y-m-d\TH:i:s\Z',$now);
    $packet=['subject'=>$subject,'access_status'=>'allowed','profile'=>['prediction_at'=>$freeze,
        'observation_input'=>['evidence'=>$evidence,'subject'=>$subject,'prediction_at'=>$freeze]]];
    if ($errors) $packet['coverage']=['errors'=>$errors];
    $packet['semantic_prediction']=(new ModeledConversionSemanticPrediction($subject,$freeze,$freeze,$freeze,
        '100','100',null,true))->finish([]);
    $packet['deal_value_prediction']=ModeledConversionDealValue::freeze($packet,['rows'=>[]]);
    foreach ($db->query("SELECT id,direction,sender_type,text,metadata_json FROM messages WHERE conversation_id=10 ORDER BY id")
        ->fetchAll(PDO::FETCH_ASSOC) as $msg) {
        $mid=$msg['id'];
        unset($msg['id']);
        $jid=$mid-10;
        $observed=$now-100+$jid;
        $clock=ConversationRecordClock::read($msg['metadata_json']);
        $hash=hash('sha256',json_encode(array_values($msg),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        ksort($msg);
        $doc=$subject+['source_kind'=>'message','source_id'=>(string)$mid,'source_status'=>'present','payload_status'=>'copied',
            'source_timestamp_basis'=>$clock ? 'canonical_recording_unix_v1' : 'database_session_timezone_to_unix',
            'source_created_at_unix'=>$clock ?? $legacyTimes[$mid] ?? 1,'payload_sha256'=>$hash,'payload'=>$msg];
        ksort($doc);
        $packet['source_references'][]=['source_kind'=>'message','source_id'=>(string)$mid,'source_version_no'=>1,
            'journal_id'=>(string)$jid,'progress_journal_id'=>(string)$jid,'source_status'=>'present',
            'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$observed),'snapshot_sha256'=>hash('sha256',json_encode($doc,JSON_UNESCAPED_SLASHES))];
        $db->prepare("INSERT INTO modeled_conversion_stream_versions VALUES(?,'anytour','message',?,1,?,?)")
            ->execute([$jid,$mid,$observed,json_encode($doc)]);
        $db->exec("INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',$mid,'$platform','10','10',$jid,'present')");
    }
    $db->prepare("INSERT INTO modeled_conversion_profile_versions VALUES(1,'anytour','$platform','10','10',100,?,?)")
        ->execute([$now,json_encode($packet)]);
};
// The journal adapter deliberately omits contact cards and untyped
// historic actions from customer_message. Scope and payload are still bound.
$evidence=[['id'=>'message:journal:88','kind'=>'customer_message'],
    ['id'=>'message:journal:90','kind'=>'manager_message']];
$legacy=static function(array $meta,array $errors,?int $wall=null,bool $navigation=false)use(
    $db,$journal,$evidence,$value,$reject
):array {
    $db->exec('SAVEPOINT legacy_action');
    if ($navigation) $db->exec('DELETE FROM messages WHERE id=98');
    $db->prepare('UPDATE messages SET metadata_json=? WHERE id=99')->execute([json_encode($meta)]);
    $journal('telegram',$navigation ? [$evidence[1]] : $evidence,$errors,[99=>$wall]);
    $result=$value();
    $reject("UPDATE messages SET sender_id='someone-else' WHERE id=99");
    $reject("UPDATE messages SET text='changed' WHERE id=99");
    $reject("UPDATE modeled_conversion_profile_sources SET source_status='scope_excluded' WHERE source_id=99");
    $db->exec('ROLLBACK TO legacy_action; RELEASE legacy_action');
    return $result;
};
$omit=['action_or_unknown_message_type'=>1];
$contactOnly=$legacy(['type'=>'contact','source_key'=>'telegram:default'],$omit,$peer);
activityCheck(!empty($contactOnly['history_only']) && $contactOnly['probability']<$repeat['probability']
    && $contactOnly['base_rub']===$neutral['base_rub'] && !isset($contactOnly['priced']),
    'a journalled contact changes participation but never provides a budget');
activityCheck($legacy([],$omit,$peer)===$repeat && $legacy([],[],$peer)===$neutral,
    'only a documented legacy action can bridge missing textual evidence');
$unresolved=['source_clock_unresolved'=>1];
activityCheck($legacy(['type'=>'message'],$unresolved,$now+3600)===$repeat
    && $legacy(['type'=>'message'],$unresolved,$peer)===$neutral
    && $legacy(['type'=>'message'],[],$now+3600)===$neutral,
    'a legacy wall-clock omission can establish direction and count, never age or a substitute for missing evidence');
activityCheck($legacy(['type'=>'message'],$omit,$peer)===$neutral
    && $legacy(['type'=>'contact','is_bot'=>true],$omit,$peer)===$neutral,
    'an ordinary message and a bot action cannot borrow an omission from another source');
$oneWay=$legacy(['type'=>'callback','source_key'=>'telegram:default'],$omit,$peer,true);
activityCheck(!empty($oneWay['history_only']) && $oneWay['probability']<$single['probability']
    && !isset($oneWay['days']) && !isset($oneWay['confirmed_request']),
    'a legacy owner receipt behind a verified control discounts a one-sided send with no customer interest');
activityCheck($legacy(['type'=>'callback','source_key'=>'telegram:default'],[],$peer,true)===$neutral
    && $legacy(['type'=>'callback'],$omit,$peer,true)===$neutral
    && $legacy(['type'=>'callback','source_key'=>'telegram:default'],$omit,$now+3600,true)===$neutral,
    'an incomplete control chain cannot justify even a one-sided historical discount');
$db->exec('SAVEPOINT mixed_receipt');
$db->prepare('UPDATE messages SET metadata_json=? WHERE id=100')->execute([$stamp($now-3600)]);
$control=['type'=>'callback','source_key'=>'telegram:default'];
activityCheck($legacy($control,$omit,$peer,true)===$recordedSend
    && $legacy($control,[],$peer,true)===$neutral && $legacy($control,$omit,$now+3600,true)===$neutral,
    'a receipt recorded after a journalled button still requires proof of the specific omission');
$db->exec('ROLLBACK TO mixed_receipt; RELEASE mixed_receipt');
$journal('telegram');
activityCheck($value()===$repeat,'an independently verified legacy receipt still carries no time or price');
activityCheck($forecast($load(10,11))===[10=>$repeat,11=>$all[11]],
    'mixed profile and native pages preserve both independent estimates');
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
    "UPDATE modeled_conversion_stream_versions SET snapshot_json=json_set(snapshot_json,'$.bad',json('1e9999')) WHERE source_id=99",
    "UPDATE messages SET text='Изменено' WHERE id=99",
    "DELETE FROM modeled_conversion_stream_versions WHERE source_id=100",
    "INSERT INTO modeled_conversion_stream_versions VALUES(101,'anytour','message',99,2,1800000000,'{}')",
] as $mutation) $reject($mutation);
// Five-turn MAX handoff. The observation knows a bare date range, but
// the semantic layer has no sales intent. A button can carry the bot flag.
$db->exec("DELETE FROM modeled_conversion_profile_sources;
    DELETE FROM modeled_conversion_stream_versions;
    DELETE FROM modeled_conversion_profile_versions;
    DELETE FROM messages WHERE conversation_id=10;
    UPDATE conversations SET channel='max',status='waiting_manager',manager_id=NULL WHERE id=10;
    UPDATE customer_channels SET channel='max' WHERE id=10;
    ALTER TABLE conversation_events ADD COLUMN id INTEGER;
    ALTER TABLE conversation_events ADD COLUMN actor_type TEXT;
    ALTER TABLE conversation_events ADD COLUMN created_at TEXT;
    ALTER TABLE conversation_events ADD COLUMN payload_json TEXT");
$greeting=$record(['has_buttons'=>true],$peer-10);
$dateMeta=$record(['type'=>'message','source_key'=>'max:default'],$peer);
$replyMeta=$record(['has_buttons'=>true,'ghost_bot_reply_for'=>101],$peer+10);
$button=$record(['type'=>'callback','source_key'=>'max:default','is_bot'=>true],$peer+20);
$notice=$record(['has_buttons'=>true],$peer+30);
$message->execute([100,10,'outbound','ai','Здравствуйте',$greeting,null,null]);
$message->execute([101,10,'inbound','customer','12–14 апреля',$dateMeta,'user10','mid.101']);
$message->execute([102,10,'outbound','ai','Уточните даты',$replyMeta,null,null]);
$message->execute([103,10,'inbound','customer','button',$button,'user10','action103']);
$message->execute([104,10,'outbound','ai','Запрос передан',$notice,null,null]);
$db->exec("UPDATE messages SET channel='max' WHERE conversation_id=10");
$subject=['project_key'=>'anytour','platform'=>'max','customer_key'=>'10','conversation_id'=>'10'];
$journal('max',[
    ['id'=>'message:journal:91','subject'=>$subject,'kind'=>'customer_message'],
    ['id'=>'event:journal:95','subject'=>$subject,'kind'=>'manager_request'],
]);
$work=[10=>['needed'=>true,'since'=>$peer+22,'restricted'=>false,'evidence'=>Manager3IdeaInterest::evidence(
    ['input_text'=>'12–14 апреля','input_meta'=>$dateMeta,'input_id'=>101])]];
$signals=Manager3IdeaSignals::actionable($db,7,$load(10,10),'admin',$work);
$five=$pending($signals);
activityCheck(($signals[10]['input_at'] ?? null)===$peer && !isset($signals[10]['input_id'])
    && !empty($five['history_only']) && $five['value_rub']<$neutral['value_rub'] && $five['value_rub']>0
    && !isset($five['days']) && !isset($five['confirmed_request']) && !isset($five['priced']),
    'the verified pre-callback personal message can discount a general forecast, with no request or date uplift');
activityCheck($pending([10=>[]])===$neutral,'a new unrelated handoff cannot reuse the previous turn');
foreach ([
    "UPDATE messages SET text='другой текст' WHERE id=101",
    "UPDATE messages SET sender_id='other' WHERE id=103",
    "DELETE FROM modeled_conversion_stream_versions WHERE source_id=102",
    "UPDATE modeled_conversion_stream_versions SET snapshot_json=json_set(snapshot_json,'$.bad',json('1e9999')) WHERE source_id=101",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_remove(profile_json,'$.profile.observation_input.evidence[0]')",
    "UPDATE modeled_conversion_profile_sources SET source_status='scope_excluded' WHERE source_id=104",
] as $change) {
    $db->exec('SAVEPOINT mismatch; '.$change);
    activityCheck($pending($signals)===$neutral,'no estimate from broken participation or control records');
    $db->exec('ROLLBACK TO mismatch; RELEASE mismatch');
}
// Exercise the actual query. Large outbound offers should never go through
// the restart command normalizer, even when they contain many links.
$normalizations=0;
$db->sqliteCreateFunction('replace',static function($text,$search,$replacement) use (&$normalizations) {
    if ($text===null) return null;
    if (strlen($text)>4096) ++$normalizations;
    return str_replace($search,$replacement,$text);
},3);
$db->prepare('UPDATE messages SET text=? WHERE id=110')->execute([str_repeat('long/offer ',1200)]);
activityCheck($forecast($load(11,11))===[11=>$all[11]] && $normalizations===0,
    'a long outbound offer is never normalized as an inbound command');
echo "PASS Manager3 bounded activity, receipt and legacy evidence\n";

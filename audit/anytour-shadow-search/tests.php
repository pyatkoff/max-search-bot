<?php
declare(strict_types=1);
require __DIR__.'/library.php';
$root=$argv[1]??getcwd();
foreach (['InternalOwnerDialogueScope','ConversationRecordClock','ManagerAiTextRedactor','ArchiveResearchSemanticExtractor'] as $name)
    require_once $root.'/services/'.$name.'.php';

function checkRead($x) {if (!$x) throw new RuntimeException('check failed');}
$db=new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE customer_channels (id INTEGER PRIMARY KEY,customer_id INTEGER,project_key TEXT,channel TEXT,external_user_id TEXT,external_chat_id TEXT);
CREATE TABLE conversations (id INTEGER PRIMARY KEY,customer_id INTEGER,customer_channel_id INTEGER,project_key TEXT,channel TEXT,external_chat_id TEXT,is_test INTEGER);
CREATE TABLE messages (id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,sender_id TEXT,channel TEXT,text TEXT,metadata_json TEXT,created_at TEXT);
CREATE TABLE max2_common_value_accounts_v2 (counter_id INTEGER,goal_id INTEGER,target TEXT,project_key TEXT,platform TEXT,customer_key TEXT,conversation_id TEXT,tracker_record_id TEXT,binding_kind TEXT,inquiry_native_message_id TEXT,inquiry_recorded_at_unix INTEGER,created_at_unix INTEGER,initial_common_kopeks INTEGER)");
$from=1710000000;
foreach([2,4,5,6,7,8,9,10,11,12] as $i) {
    $project=$i===6?'other':'anytour';
    $platform=$i===8?'telegram':'max';
    $ex=(string)($i+8010111);
    $db->prepare('INSERT INTO customer_channels VALUES(?,?,?,?,?,?)')->execute([$i,$i,$project,$platform,$ex,'-'.$ex]);
    $db->prepare('INSERT INTO conversations VALUES(?,?,?,?,?,?,?)')->execute([$i,$i,$i,$project,$platform,'-'.$ex,$i===7?1:0]);
}
function sendMsg(int $c,int $d,string $txt,array $meta=[],bool $mgr=false,?string $user=null):int{
    global $db,$from;
    $q=$db->prepare("INSERT INTO messages VALUES(NULL,?,?,?,?,?,?,?,?)");
    $time=$from+$d;
    $m=$meta+['type'=>'message'];
    if(!isset($m['disableclock']))$m=ConversationRecordClock::stamp($m,$time);
    $q->execute([$c,$mgr?'outbound':'inbound',$mgr?'manager':'customer',$mgr?'11':($user??(string)($c+8010111)),
        $c===8?'telegram':'max',$txt,json_encode($m),gmdate('Y-m-d H:i:s',$time)]);
    return (int)$db->lastInsertId();
}
foreach([2,6,7,8]as$i) sendMsg($i,1,'bad');
sendMsg(4,-33*86400,'older');
sendMsg(4,-26*86400,'раннее обращение');
sendMsg(4,-1,'bad',['type'=>'callback']);
sendMsg(4,-1,'bad',['is_bot'=>true]);
sendMsg(4,-1,'bad',['linked_message'=>['type'=>'forward']]);
sendMsg(4,0,'/start campaign');
$inq=sendMsg(4,30,'Подберите тур в Турцию на 7 ночей на двоих.');
sendMsg(4,45,'Готово https://example.test/secret?key=12345, 99 000 руб',[],true);
sendMsg(4,75,'Я оплатила тур');
sendMsg(4,80,'Оплату за тур получили.', ['edited_at'=>gmdate('Y-m-d H:i:s',$from+85)],true);
sendMsg(4,120,'Тур отменён.',[],true);
sendMsg(4,180,'bad');
sendMsg(5,1,'Ещё сообщение',['attachments'=>[['type'=>'file']]]);
sendMsg(5,0,'Первое сообщение менеджера',[],true);
sendMsg(9,7,'bad',[],false,'1111111');
sendMsg(10,8,'bad',['disableclock'=>true]);
sendMsg(11,10,'bad',['edited_at'=>gmdate('Y-m-d H:i:s',$from+300)],true);
sendMsg(12,10,'bad',['edited_at'=>'invalid'],true);
$db->prepare("INSERT INTO max2_common_value_accounts_v2 VALUES(98615635,687941321,'anytour_modeled_value_v2_max2','anytour','max','4','4','123','UNIQUE_OBSERVED_MAX2',?,?,?,1799)")
  ->execute([(string)$inq,$from+30,$from+39]);
$db->exec("CREATE TABLE post_entries (id INTEGER PRIMARY KEY,conversation_id INTEGER,publication_id INTEGER,availability_reason TEXT);
 CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,actor_type TEXT,actor_id TEXT,payload_json TEXT);
 INSERT INTO post_entries VALUES(1,4,563,''),(2,5,565,''),(3,5,564,'')");
$testTag=hash('sha256','anytour/max2/bind/v1|'.str_repeat('f',30));
$mark=json_encode(ConversationRecordClock::stamp(['version'=>1,'tag_sha256'=>$testTag],$from+3));
$db->prepare("INSERT INTO conversation_events VALUES (1,4,'max2_hotel_entry_observed','system','max2-entry:1',?)")->execute([$mark]);
$db->prepare("INSERT INTO conversation_events VALUES (2,4,'max2_hotel_entry_observed','system','max2-entry:2',?)")->execute([$mark]);
$db->prepare("INSERT INTO conversation_events VALUES (3,5,'max2_hotel_entry_observed','system','max2-entry:1',?)")->execute([$mark]);
$db->prepare("INSERT INTO conversation_events VALUES (4,5,'max2_hotel_entry_observed','manager','max2-entry:2',?)")->execute([$mark]);
$base=['version'=>1,'source'=>'max_membership_history','origin'=>'existing_membership_producer','identity_scope'=>'same_chat_and_source'];
$sub=ConversationRecordClock::stamp($base+['occurred_at_unix'=>$from-1800,'state'=>'subscribed'],$from+2);
$chk=ConversationRecordClock::stamp($base+['occurred_at_unix'=>$from+5,'state'=>'retained','minimum_age_seconds'=>1800,'subscription_event_id'=>'8'],$from+25);
$insert=$db->prepare("INSERT INTO conversation_events VALUES(?,?,?,'system',?,?)");
$insert->execute([8,4,'channel_subscription_observed','max-membership:31',json_encode($sub)]);
$insert->execute([9,4,'channel_retention_30m_observed','max-retention:31:retained:45',json_encode($chk)]);
$insert->execute([10,4,'channel_retention_30m_observed','max-retention:32:retained:45',json_encode($chk)]);
$insert->execute([11,5,'channel_retention_30m_observed','max-retention:31:retained:45',json_encode($chk)]);
$salt=str_repeat('x',32);
$e=SearchRead::read($db,$from,$from+180,$salt);
checkRead(!$db->inTransaction()&&$e['diagnostics']['read_only_transaction_rolled_back']===true);
checkRead($e['diagnostics']['bindings']===1);
checkRead(count($e['rows'])===6);
$r=$e['rows'][0];
checkRead($r['post_count']===1 && $e['rows'][1]['post_count']===2);
checkRead($r['hotel_receipts']===[['link_v1'=>hash_hmac('sha256','hotel_link:'.$testTag,$salt),'post'=>'563','at'=>$from+3]]);
checkRead($r['retention_receipts']===[['member'=>hash_hmac('sha256','member:31',$salt),'check'=>hash_hmac('sha256','retention:45',$salt),
    'sub_at'=>$from-1800,'at'=>$from+5,'seen'=>$from+25]]);
checkRead($e['rows'][1]['hotel_receipts']===[] && $e['rows'][1]['retention_receipts']===[]);
checkRead(!str_contains(json_encode($e),$testTag));
checkRead($r['actor']===hash_hmac('sha256','actor:8010115',$salt));
checkRead($r['binding']===['entry'=>hash_hmac('sha256','entry:123',$salt),'inquiry_at'=>$from+30,'bound_at'=>$from+39,'reserve_kopeks'=>1799]);
checkRead($r['complete']&&$r['earlier']&&$r['earlier_customer_messages']===1);
checkRead(count($r['messages'])===6);
checkRead($r['messages'][4]['edited_at']===$from+85);
checkRead($e['rows'][1]['messages'][0]['role']==='manager'&&$e['rows'][1]['messages'][1]['media']);
checkRead(!$e['rows'][2]['complete']&&!$e['rows'][3]['complete']&&!$e['rows'][5]['complete']);
checkRead(!str_contains(json_encode($e),'bad')||!str_contains(json_encode($e),'"bad"'));
checkRead(!str_contains(json_encode($e),'example.test'));
checkRead(in_array('booking_cancellation',array_column($r['outcomes'],'kind'),true));
checkRead(in_array('payment_self_report',array_column($r['outcomes'],'kind'),true));
checkRead(in_array('manager_payment_ack',array_column($r['outcomes'],'kind'),true));
foreach($r['outcomes'] as $v) if ($v['kind']==='manager_payment_ack') checkRead($v['at']===$from+85);
try { SearchRead::read($db,$from,$from+180,str_repeat('x',4));throw new RuntimeException('salt'); }
catch (RuntimeException $x) { checkRead($x->getMessage()==='SEARCH_INPUT'); }
checkRead(count(ShadowTokens::convert($r['messages']))===6);
echo 'Synthetic read and numeric feature checks passed'.PHP_EOL;

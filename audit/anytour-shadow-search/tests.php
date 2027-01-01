<?php
declare(strict_types=1);
if (is_file(__DIR__.'/library.php')) require __DIR__.'/library.php';
else {
    require __DIR__.'/SearchRead.php';
    require __DIR__.'/ShadowTokens.php';
}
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
checkRead($r['price_events']===[] && $r['quotes']===[] && $e['diagnostics']['pricing']['reader_available']===false);

// Synthetic SQLite integration, never a request to the source site. The legacy
// fixture below also runs on the isolated observer branch before an APP update.
$db->exec('PRAGMA query_only=OFF; ALTER TABLE messages ADD COLUMN external_message_id TEXT;');
$from=time()-48;
foreach([13,14,15] as $i) {
    $ex=(string)($i+8010111);
    $db->prepare('INSERT INTO customer_channels VALUES(?,?,?,?,?,?)')->execute([$i,$i,'anytour','max',$ex,'-'.$ex]);
    $db->prepare('INSERT INTO conversations VALUES(?,?,?,?,?,?,?)')->execute([$i,$i,$i,'anytour','max','-'.$ex,0]);
}
function priceMsg(int $c,int $d,string $txt,bool $mgr=false,array $extra=[]):int {
    global $db,$from;
    $q=$db->prepare('INSERT INTO messages VALUES(NULL,?,?,?,?,?,?,?,?,?)');
    $meta=ConversationRecordClock::stamp($extra+['type'=>'message','project_key'=>'anytour'],$from+$d);
    $q->execute([$c,$mgr?'outbound':'inbound',$mgr?'manager':'customer',$mgr?'11':(string)($c+8010111),'max',
        $txt,json_encode($meta),gmdate('Y-m-d H:i:s',$from+$d),'example']);
    return (int)$db->lastInsertId();
}
$link='Готово https://qui-quo.ru/AAAA-0001';
$inquiry=priceMsg(13,1,'Ищем вариант на двоих.');
$other=priceMsg(14,1,'Ищем вариант на троих.');
$db->prepare("INSERT INTO max2_common_value_accounts_v2 VALUES(98615635,687941321,'anytour_modeled_value_v2_max2','anytour','max','13','13','124','UNIQUE_OBSERVED_MAX2',?,?,?,1799)")
  ->execute([(string)$inquiry,$from+1,$from+1]);
$a=priceMsg(13,2,$link,true);
$unbound=priceMsg(14,3,$link,true);
priceMsg(13,4,'Выбираю первый вариант'); // pre-observation
priceMsg(13,7,'Первый или второй вариант?');
priceMsg(13,8,'Выбираю второй вариант');
priceMsg(13,9,$link,true); // missing snapshot invalidates previous choice
priceMsg(13,10,'Выбираю первый вариант');
$b=priceMsg(13,12,$link,true);
priceMsg(13,13,$link,true,['edited_at'=>gmdate('Y-m-d H:i:s',$from+25)]);
priceMsg(13,15,'Выбираю первый вариант');
$c=priceMsg(13,18,$link,true);
priceMsg(13,20,'Выбираю второй вариант');
priceMsg(13,21,'Выбираю первый вариант',false,['edited_at'=>gmdate('Y-m-d H:i:s',$from+22)]);
priceMsg(13,22,'Отель Example Bay 5* — 220 000 ₽ за двоих',true);
priceMsg(13,23,'Отель Example Bay 5* — 230 000 ₽ за человека',true);
priceMsg(13,24,'Выбираю второй вариант');
priceMsg(14,25,'Отель Example Bay 5* — 990 000 ₽ за двоих',true);
priceMsg(15,1,'Тур на двоих');
priceMsg(15,3,$link,true);
priceMsg(15,7,'Выбираю первый вариант');
$db->exec("INSERT INTO post_entries VALUES (4,15,567,'')");
$db->prepare("INSERT INTO conversation_events VALUES (12,15,'max2_hotel_entry_observed','system','max2-entry:4',?)")
    ->execute([json_encode(ConversationRecordClock::stamp(['version'=>1,'tag_sha256'=>$testTag],$from))]);
$legacy=SearchRead::read($db,$from,$from+26,$salt);
checkRead($legacy['diagnostics']['pricing']['links']===7 && $legacy['diagnostics']['pricing']['missing']===7);
checkRead($legacy['rows'][0]['price_events'][0]===['kind'=>'selection','at'=>$from+2,'seq'=>1,'prices'=>[],'sent'=>$from+2]);
checkRead($legacy['rows'][1]['price_events'][0]['prices']===[] && $legacy['rows'][1]['quotes']===[]);
checkRead($legacy['diagnostics']['pricing']['scope_version']===2
    && $legacy['diagnostics']['pricing']['reader_unavailable']===6
    && $legacy['diagnostics']['pricing']['ambiguous_or_edited']===1);
checkRead($legacy['rows'][2]['price_events'][0]['prices']===[]);
checkRead(!str_contains(json_encode($legacy),'qui-quo.ru'));
echo 'Missing reader does not invent a price'.PHP_EOL;
if (is_file($root.'/services/ManagerSentSelectionSnapshot.php')) {
    require_once $root.'/services/ManagerSentSelectionSnapshot.php';
    $uninstalled=SearchRead::read($db,$from,$from+26,$salt);
    checkRead(!$uninstalled['diagnostics']['pricing']['reader_available']);
    checkRead($uninstalled['diagnostics']['pricing']['text_reader_available']);
    checkRead($uninstalled['rows'][0]['quotes']===[[$from+22,[[220000,2]]]]);
    $db->exec('PRAGMA query_only=OFF; CREATE TABLE manager_sent_selection_snapshots (
        message_id INTEGER PRIMARY KEY, source_sha256 TEXT, observed_at_unix INTEGER, snapshot_json TEXT, snapshot_sha256 TEXT)');
    $offer=['hotel'=>'Example Beach','amount'=>150000,'display_rub'=>150000,'departure'=>'Москва',
        'date_from'=>'2027-01-21','nights'=>7,'adults'=>2,'children'=>0,'room'=>'Standard','meal'=>'AI'];
    $options=[$offer,array_replace($offer,['hotel'=>'Example Coast','amount'=>240000,'display_rub'=>240000])];
    $db->beginTransaction();
    foreach ([$a=>5,$b=>14,$c=>19,$unbound=>6] as $mid=>$at) {
        $items=$options;
        if ($mid===$b) $items[1]['amount']=null;
        $snap=['version'=>1,'ordinal_safe'=>true,'observed_at_unix'=>$from+$at,'offers'=>$items];
        $q=$db->prepare('SELECT *,conversation_id AS customer_key,channel AS platform FROM messages WHERE id=?');
        $q->execute([$mid]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        $row['created_at_unix']=ConversationRecordClock::read($row['metadata_json']);
        checkRead(ManagerSentSelectionSnapshot::insert($db,$row,$row,$snap));
    }
    $db->commit();
    $before=SearchRead::read($db,$from,$from+5,$salt);
    checkRead($before['rows'][0]['price_events']===[['kind'=>'selection','at'=>$from+2,'seq'=>1,'prices'=>[],'sent'=>$from+2]]);
    $prior=SearchRead::read($db,$from,$from+25,$salt);
    $priced=SearchRead::read($db,$from,$from+26,$salt);
    checkRead($prior['rows'][0]['price_events']===array_slice($priced['rows'][0]['price_events'],0,-1));
    $p=$priced['rows'][0];
    $diag=$priced['diagnostics']['pricing'];
    checkRead($diag['reader_available'] && $diag['priced']===3 && $diag['choices']===2
        && $diag['display_only']===1 && $diag['not_comparable']===1 && $diag['text_quotes']===2);
    checkRead($p['price_events']===[
        ['kind'=>'selection','at'=>$from+5,'seq'=>1,'prices'=>[150000,240000],'sent'=>$from+2],
        ['kind'=>'choice','at'=>$from+8,'seq'=>1,'price'=>240000,'sent'=>$from+2],
        ['kind'=>'selection','at'=>$from+9,'seq'=>2,'prices'=>[],'sent'=>$from+9],
        ['kind'=>'selection','at'=>$from+14,'seq'=>3,'prices'=>[],'sent'=>$from+12],
        ['kind'=>'selection','at'=>$from+19,'seq'=>4,'prices'=>[150000,240000],'sent'=>$from+18],
        ['kind'=>'choice','at'=>$from+20,'seq'=>4,'price'=>240000,'sent'=>$from+18],
        ['kind'=>'selection','at'=>$from+25,'seq'=>5,'prices'=>[],'sent'=>$from+25],
    ]);
    checkRead($p['quotes']===[[$from+22,[[220000,2]]]]);
    $unlinked=$priced['rows'][1];
    checkRead($unlinked['binding']===null && !$unlinked['hotel_receipts']);
    checkRead($unlinked['price_windows']===[$from+1]);
    checkRead($unlinked['price_events']===[['kind'=>'selection','at'=>$from+6,'seq'=>1,
        'prices'=>[150000,240000],'sent'=>$from+3]]);
    checkRead($unlinked['quotes']===[[$from+25,[[990000,2]]]]);
    checkRead($diag['links']===$diag['snapshots']+$diag['missing'] && $diag['no_valid_snapshot']===2);
    checkRead($diag['missing']===$diag['reader_unavailable']+$diag['ambiguous_or_edited']+$diag['no_valid_snapshot']);
    checkRead($diag['eligible_windows']===3 && $diag['eligible_dialogues']===3);
    checkRead($diag['selection_check_version']===1);
    checkRead($legacy['rows'][0]['selection_checks'][0]===[1,2,0]);
    checkRead($before['rows'][0]['selection_checks']===[[1,7,0]]);
    checkRead($p['selection_checks']===[[1,0,0],[2,4,0],[3,11,1],[4,0,0],[5,1,0]]);
    $reason=new ReflectionMethod(SearchRead::class,'incompleteReason');
    foreach (['amount'=>[null,11],'adults'=>[null,12],'departure'=>[null,13],
              'children'=>[1,14],'city'=>['Сочи',15]] as $field=>[$value,$expected]) {
        $field=$field==='city'?'departure':$field;
        checkRead($reason->invoke(null,[$offer,array_replace($offer,[$field=>$value])])===$expected);
    }
    $result=$priced;
$filtered=[];
foreach($result['rows'] as $r) {
    $messages=$r['messages'];
    unset($r['messages']);
    if(!$r['binding'] && (!$messages || end($messages)['at']<$from)) continue;
    $r['tokens']=ShadowTokens::convert($messages);
    foreach($r['tokens'] as $token) {
        if(count($token)!==8||count(array_filter($token,'is_int'))!==8) throw new RuntimeException('SHADOW_TOKEN');
    }
    $filtered[]=$r;
}
$result['rows']=$filtered;
$result['diagnostics']['in_window']=count($filtered);
if(preg_match('/"(?:messages|text|metadata_json|external_user_id|customer_id|conversation_id|sender_id|raw|body|message_id|source_sha256|snapshot_sha256|snapshot_json|display_rub|offers|url)"\s*:/',json_encode($result,JSON_THROW_ON_ERROR))) throw new RuntimeException('SHADOW_PRIVATE_FIELD');

    checkRead(is_int($result['diagnostics']['message_count']) && !isset($result['diagnostics']['messages']));
    checkRead(isset($result['rows'][0]['tokens']) && !isset($result['rows'][0]['messages']));
    foreach ($priced['rows'] as &$v) unset($v['messages']);
    unset($v);
    $safe=json_encode($priced,JSON_THROW_ON_ERROR);
    foreach (['qui-quo.ru','Example','hotel_name','message_id','source_sha256','display_rub','external_message_id'] as $private)
        checkRead(!str_contains($safe,$private));
    checkRead(!$db->inTransaction() && $priced['diagnostics']['read_only_transaction_rolled_back']===true);
    // The record may not be transferred to another message, and simultaneous
    // selections cannot establish which set the customer saw.
    $db->exec('PRAGMA query_only=OFF');
    $db->prepare('UPDATE manager_sent_selection_snapshots SET snapshot_json=? WHERE message_id=?')
        ->execute(['{}',$a]);
    priceMsg(13,18,$link,true);
    $broken=SearchRead::read($db,$from,$from+26,$salt);
    checkRead($broken['diagnostics']['pricing']['priced']===1 && $broken['diagnostics']['pricing']['choices']===0);
    checkRead($broken['rows'][0]['price_events'][0]['prices']===[]);
    checkRead($broken['rows'][0]['selection_checks'][0]===[1,10,0]);
    $reorder=new ReflectionMethod(SearchRead::class,'orderChecks');
    $ordered=[['kind'=>'selection','at'=>10,'seq'=>2],['kind'=>'choice','at'=>15,'seq'=>2],['kind'=>'selection','at'=>30,'seq'=>1]];
    checkRead($reorder->invoke(null,$ordered,[[1,0,0],[2,4,0]])===[[2,4,0],[1,0,0]]);
    foreach ([[[1,0,0]],[[1,0,0],[1,0,0]],[[1,0,0],[2,4,0],[3,4,0]]] as $invalid) {
        $refused=false;
        try { $reorder->invoke(null,$ordered,$invalid); } catch (RuntimeException $error) { $refused=true; }
        checkRead($refused);
    }
    echo 'QQ checks passed'.PHP_EOL;
    echo 'Snapshot, exact choice, incomplete price, reset, revision, cutoff and privacy verified'.PHP_EOL;
}

// Last-touch coverage: no receipt, manager first, silence boundary, no reply,
// pre-existing dialogue, inclusive 48 hours and no lookups from another episode.
$db->exec('PRAGMA query_only=OFF');
foreach([16,17,18,19,20,21] as $i) {
    $ex=(string)($i+8010111);
    $db->prepare('INSERT INTO customer_channels VALUES(?,?,?,?,?,?)')->execute([$i,$i,'anytour','max',$ex,'-'.$ex]);
    $db->prepare('INSERT INTO conversations VALUES(?,?,?,?,?,?,?)')->execute([$i,$i,$i,'anytour','max','-'.$ex,0]);
}
$day=86400;
$from=time()-35*$day;
priceMsg(16,1,$link,true);
priceMsg(16,2,'Тур на двоих');
priceMsg(16,30*$day+2,'Снова нужен тур');
priceMsg(16,32*$day+2,$link,true); // inclusive at +48 h
priceMsg(16,32*$day+3,$link,true); // +48 h and one second
priceMsg(17,1,$link,true); // no reply
priceMsg(18,-2,'Ранее обращение');
priceMsg(18,1,'Продолжаем диалог');
priceMsg(18,2,$link,true);
priceMsg(19,1,'Пока изучаю');
priceMsg(20,0,'На границе ввода');
priceMsg(20,2,$link,true);
priceMsg(21,1,$link,true);
priceMsg(21,2*$day+2,'Ответ с опозданием');
$multi=SearchRead::read($db,$from,$from+33*$day,$salt);
$byActor=array_column($multi['rows'],null,'actor');
$sample=static fn(int $i)=>$byActor[hash_hmac('sha256','actor:'.(8010111+$i),$salt)];
checkRead($sample(16)['price_windows']===[$from+1,$from+30*$day+2]);
checkRead(array_column($sample(16)['price_events'],'sent')===[$from+1,$from+32*$day+2]);
checkRead(array_column($sample(16)['price_events'],'seq')===[1,2]);
foreach ([17,18,20,21] as $i) checkRead($sample($i)['price_windows']===[] && !$sample($i)['price_events']);
checkRead($sample(19)['price_windows']===[$from+1] && !$sample(19)['price_events']);
checkRead($multi['diagnostics']['pricing']['links']===2 && $multi['diagnostics']['pricing']['eligible_windows']===3);
checkRead($multi['diagnostics']['read_only_transaction_rolled_back']===true && !$db->inTransaction());
echo 'Candidate coverage and exact windows verified'.PHP_EOL;

if (is_file($root.'/services/ManagerSentSelectionSnapshot.php')) {
    // A real package followed by a recognized "details" footer is a text quote.
    // Keep an unrecognized footer and a per-person price unpriced.
    $db->exec('PRAGMA query_only=OFF');
    foreach ([22,23,24] as $i) {
        $ex=(string)($i+8010111);
        $db->prepare('INSERT INTO customer_channels VALUES(?,?,?,?,?,?)')->execute([$i,$i,'anytour','max',$ex,'-'.$ex]);
        $db->prepare('INSERT INTO conversations VALUES(?,?,?,?,?,?,?)')->execute([$i,$i,$i,'anytour','max','-'.$ex,0]);
        priceMsg($i,1,'Тур на двоих');
    }
    $footer="\nПодробнее: https://qui-quo.ru/AAAA-0001";
    $package='Отель Example Bay 5* — 220 000 ₽ за двоих';
    priceMsg(22,2,$package.$footer,true);
    priceMsg(23,2,$package."\n".$link,true);
    priceMsg(24,2,'Отель Example Bay 5* — 230 000 ₽ за человека'.$footer,true);
    $mixed=SearchRead::read($db,$from,$from+20,$salt);
    $got=array_column($mixed['rows'],null,'actor');
    foreach ([22,23,24] as $i) {
        $x=$got[hash_hmac('sha256','actor:'.(8010111+$i),$salt)];
        checkRead($x['price_events']===[['kind'=>'selection','at'=>$from+2,'seq'=>1,'prices'=>[],'sent'=>$from+2]]);
        checkRead($x['quotes']===($i===22 ? [[$from+2,[[220000,2]]]] : []));
    }
    checkRead($mixed['diagnostics']['pricing']['priced']===0 && $mixed['diagnostics']['pricing']['text_quotes']===1);
    checkRead(!str_contains(json_encode($mixed),'qui-quo.ru'));
    echo 'Single redaction, mixed quote, no attribution or page access verified'.PHP_EOL;
}

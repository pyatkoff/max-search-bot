<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/../services/ConversationRecorder.php';
require_once __DIR__.'/../services/ConversationRecordClock.php';
require_once __DIR__.'/../services/ManagerSentSelectionSnapshot.php';
$check=static function(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException('Sent request: '.$why);
};
foreach (['HOST','NAME','USER','PASS'] as $name) define('CONVERSATION_DB_'.$name,'fixture');
(new ReflectionProperty(ProjectConfig::class,'config'))->setValue(null,['id'=>'anytour','brand'=>['name'=>'AnyTour']]);
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(ConversationDb::class,'pdo'))->setValue(null,$db);
$db->sqliteCreateFunction('NOW',static fn():string=>gmdate('Y-m-d H:i:s'));
$db->exec("PRAGMA foreign_keys=ON;
    CREATE TABLE customer_channels(id INTEGER PRIMARY KEY,customer_id INTEGER,project_key TEXT,channel TEXT,external_user_id TEXT,external_chat_id TEXT);
    INSERT INTO customer_channels VALUES(3,10,'anytour','telegram','guest','guest'),(4,11,'anytour','max','peer','room');
    CREATE TABLE conversations(id INTEGER PRIMARY KEY,customer_id INTEGER,customer_channel_id INTEGER,project_key TEXT,channel TEXT,
        external_chat_id TEXT,status TEXT,manager_id INTEGER,is_test INTEGER,last_message_at TEXT);
    INSERT INTO conversations VALUES(17,10,3,'anytour','telegram','guest','manager',7,0,NULL),
        (18,11,4,'anytour','max','room','manager',7,0,NULL),(19,10,3,'anytour','telegram','guest','manager',7,1,NULL),
        (1,10,3,'anytour','telegram','guest','manager',7,0,NULL);
    CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,payload_json TEXT);
    INSERT INTO conversation_events VALUES(31,17,'waiting_manager',NULL),(32,18,'waiting_manager',NULL);
    CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,sender_id TEXT,
        channel TEXT,external_message_id TEXT,text TEXT,metadata_json TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP);");
foreach (['122_manager_sent_selection_snapshots','133_manager3_sent_requests'] as $migration) {
    $sql=file_get_contents(__DIR__.'/../migrations/'.$migration.'.sql');
    $db->exec(str_replace(['BIGINT UNSIGNED',' CHARACTER SET ascii COLLATE ascii_bin','    KEY sent_window (sent_at_unix),'],
        ['INTEGER','',''],explode(' ENGINE=',$sql)[0]));
}
$at=time()-180;
$db->prepare('UPDATE conversation_events SET payload_json=?')->execute([json_encode(ConversationRecordClock::stamp([],$at+40))]);
$in=static function(string $body,string $role='customer',array $meta=[],int $cid=17) use ($db,&$at):int {
    $customer=$role==='customer';
    $db->prepare('INSERT INTO messages (conversation_id,direction,sender_type,sender_id,channel,external_message_id,text,metadata_json)
        VALUES(?,?,?,?,?,?,?,?)')->execute([$cid,$customer?'inbound':'outbound',$role,$customer?($cid===18?'peer':'guest'):null,
            $cid===18?'max':'telegram',$customer?'in'.$at:null,$body,json_encode(ConversationRecordClock::stamp($meta,++$at))]);
    return (int)$db->lastInsertId();
};
$send=static function(string $body,int $anchor,int $cid=17,array $extra=[]) use ($db,$check):int {
    static $num=0;
    $mid=null;
    $ok=ConversationRecorder::outboundForConversation($cid,$cid===18?'max':'telegram',$body,'manager','7',
        $extra+['project_key'=>'anytour','_manager_reply_boundary'=>['version'=>1,'customer_message_id'=>$anchor,
            'request_event_id'=>$cid===18?32:31]],'native'.++$num,null,$mid);
    $check($ok && $mid>0 && $mid===(int)$db->query('SELECT MAX(id) FROM messages')->fetchColumn(),'delivery survives');
    return $mid;
};
$read=static fn(int $id,int $cid=17)=>Manager3SentRequest::forMessage($db,$cid,$id,time());
$count=static fn()=>(int)$db->query('SELECT COUNT(*) FROM manager3_sent_requests')->fetchColumn();
$date=(new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow')))->modify('+75 days');
$day=$date->format('d.m');
$body="✈️ из Уфы → Египет, Хургада\n📅 $day на 🌙 7 ночей\n🌴 Palm Beach 4*\n🛌 Standard, 2 взрослых\n🍽 AI\n🔥 138 000 RUB";
foreach (['Когда планируете отдых? Можно указать примерные даты.'=>$date->format('d.m.Y'),
    'Из какого города планируете вылет?'=>'Уфа','Куда хотите поехать?'=>'Египет','Сколько будет взрослых туристов?'=>'2',
    'Будут дети? Если да — сколько?'=>'0','На сколько ночей планируете поездку?'=>'7'] as $question=>$answer) {
    $in($question,'ai');
    $first=$in((string)$answer);
}
// This correction raced with the provider. It belongs to the second quote.
$second=$in('Теперь только Турция на 11 ночей');
$one=$send($body,$first);
$check($count()===1,'first quote was not paired with the original input');
$a=$read($one);
$check($a['customer_message_id']===$first && $a['request']['terms']['min_nights']===7
    && $a['request']['terms']['destination']==='Египет' && $a['request']['terms']['from']===$date->getTimestamp()
    && $a['offer']['options'][0]['nights']===7,'travel conditions at the send frontier');
$two=$send(str_replace('138 000','145 000',$body),$second);
$check($count()===2 && $read($two)['customer_message_id']===$second && $read($one)===$a,
    'new proposal does not replace or reinterpret the old one');
$check($read($one,18)===null && Manager3SentRequest::forMessage($db,17,$one,time()-300)===null,'conversation and time bound');
$link='Подборка https://qui-quo.ru/AAAA-0001';
$three=$send($link,$first);
$check($count()===3 && $read($three)['offer']['options']===[] && $read($three)['request']===$a['request'],
    'a missing page cannot erase the request or borrow a neighbouring price');
$row=$db->query("SELECT m.*,m.channel AS platform,10 AS customer_key FROM messages m WHERE id=$three")->fetch();
$row['created_at_unix']=ConversationRecordClock::read($row['metadata_json']);
$reply=static function(array $urls):array {
    return [$urls[0]=>['status'=>200,'type'=>'text/html','html'=>'<div class="tour"><div class="name">Synthetic Hotel</div>
        <span class="country">Турция</span><div class="details"><span class="depcity">Самара</span>
        <span class="dates">20.10.2028 — 27.10.2028</span><span class="nights">7 ночей</span>
        <span class="board">Всё включено</span><span class="room">2 взрослых, стандарт</span>
        <span class="price">125 000 RUB</span></div></div>']];
};
$page=ManagerSentSelectionPage::capture(17,$three,$link,$reply);
$db->beginTransaction();
$check($page && ManagerSentSelectionSnapshot::insert($db,$row,$row,$page),'synthetic page bound to own message');
$db->commit();
$check($read($three)['page']['offers'][0]['display_rub']===125000 && $read($three)['page']['offers'][0]['amount']===null
    && !isset($read($one)['page']),'no unverified total or cross-delivery borrowing');
$other=$in('Турция на 9 ночей','customer',[],18);
$four=$send($body,$other,18);
$check($read($four,18)['customer_message_id']===$other,'MAX peer separate from native chat');
$bad=$send($body,$other);
$check($read($bad)['customer_message_id']===null && $read($bad)['request']['state']==='unknown','another conversation is not a request');
$legacy=$send($body,$second,17,['_manager_reply_boundary'=>['version'=>0,'customer_message_id'=>0,'request_event_id'=>0]]);
$check($read($legacy)['request']['state']==='unknown','never assign a later customer to a recovered receipt');
$photo=$in('private text','customer',['attachments'=>[['type'=>'image']]]);
$media=$send($body,$photo,17,['attachments'=>[['type'=>'image']]]);
$check($read($media)['request']['state']==='unknown','unread input media is not consent or a date');
$before=$count();
$stats=Manager3SentRequest::counts($db,time());
$check($stats['archive_sends']===$before && $stats['archive_links']===1 && $stats['archive_pages']===1
    && $stats['archive_bound']===4 && $stats['archive_requests']>=2 && $stats['archive_options']>=2
    && Manager3SentRequest::counts($db,time()+15*86400)['archive_sends']===0,'counts by delivery within 14 days');
$send('Подборку пришлю завтра',$second);
$send($body,$first,19);
$send($body,$first,1);
$send($body,$first,17,['project_key'=>'elsewhere']);
$check($count()===$before,'no promises, internal, demo or cross-project capture');
$db->beginTransaction();
$send($body,$second);
$db->rollBack();
$check($count()===$before,'the recorder never commits a caller transaction');
$db->exec('SAVEPOINT scenarios');
$compact=$send("$day, 7н, Fiction, AI, 132 000 RUB",$first);
$check(($read($compact)['offer']['options'][0]['display_rub']??0)===132000,'a compact caption is a selection');
$addEvent=static function(int $id,string $type,int $time,array $meta=[]) use ($db):void {
    $db->prepare('INSERT INTO conversation_events VALUES(?,17,?,?)')->execute([$id,$type,json_encode(ConversationRecordClock::stamp($meta,$time))]);
};
$with=static fn(int $id,int $mid)=>['_manager_reply_boundary'=>['version'=>1,'customer_message_id'=>$mid,'request_event_id'=>$id]];
$callback=$in('tap','customer',['type'=>'callback']);
$addEvent(33,'waiting_manager',$at,['trip_after_message_id'=>$callback]);
$ref=$send($body,$first,17,$with(33,$first));
$check($read($ref)['request']['state']==='unknown','a new button handoff cannot reuse an old form');
$db->exec('ROLLBACK TO scenarios');
$addEvent(34,'ai_resumed',$at);
$call=$in('Позовите консультанта');
$addEvent(35,'waiting_manager',$at,['trip_after_message_id'=>$call]);
$ref=$send($body,$call,17,$with(35,$call));
$check($read($ref)['request']['state']==='unknown' && $read($one)===$a,
    'new request after a reset cannot reuse a prior trip or revise it');
$db->exec("UPDATE conversation_events SET payload_json='{}' WHERE id=31");
$check($read($one)===null,'original handoff version is pinned');
$db->exec('ROLLBACK TO scenarios');
$ok=ConversationRecorder::outboundForConversation(17,'telegram',$body,'manager','7',
    ['project_key'=>'anytour']+$with(31,$first),'native1');
$check($ok && $count()===$before,'a duplicate mirror does not create a second offer');
$db->exec('ROLLBACK TO scenarios');
$ok=ConversationRecorder::outboundForConversation(17,'telegram',$body,'manager','7',
    ['project_key'=>'anytour']+$with(31,$first),'',null,$withoutId);
$check($ok && $read($withoutId)['receipt']==='mirror_only','no native receipt is invented');
$db->exec('ROLLBACK TO scenarios');
$db->exec("UPDATE customer_channels SET external_user_id='other' WHERE id=3");
$send($body,$first);
$check($count()===$before && !$read($one),'Telegram peer must be the actual chat');
$db->exec('ROLLBACK TO scenarios');
$db->exec("CREATE TABLE manager_promise_calculation_deliveries(manager_id INTEGER,conversation_id INTEGER,operation_id TEXT,
    native_json TEXT,native_sha256 TEXT,message_id INTEGER,accepted_at TEXT)");
$db->exec('RELEASE scenarios');
$op=str_repeat('e',32);
$evidence=['channel'=>'telegram','text'=>$body,'native_mid'=>'saved-receipt','metadata'=>$with(31,$first)];
$proof=json_encode($evidence);
$accepted=time()-60;
$db->prepare("INSERT INTO manager_promise_calculation_deliveries VALUES(7,17,?,?,?,NULL,?)")
    ->execute([$op,$proof,hash('sha256',$proof),gmdate('Y-m-d H:i:s',$accepted)]);
$db->beginTransaction();
$ok=ConversationRecorder::outboundForConversation(17,'telegram',$body,'manager','7',
    ['project_key'=>'anytour','_manager_calculation'=>['operation_id'=>$op]]+$with(31,$first),'saved-receipt',null,$calc);
$db->exec("UPDATE manager_promise_calculation_deliveries SET message_id=$calc");
$db->commit();
$check($ok && $read($calc)['sent_at_unix']===$accepted && !$read($calc,99)
    && !Manager3SentRequest::forMessage($db,17,$calc,$accepted+1),'native acceptance and mirror clocks are separate');
$db->exec("DELETE FROM messages WHERE id=$calc");
$db->exec("CREATE TRIGGER broken_archive BEFORE INSERT ON manager3_sent_requests BEGIN SELECT RAISE(ABORT,'offline'); END");
$db->beginTransaction();
$send($body,$first);
$check($db->inTransaction(),'archive rejection preserves an active outer transaction');
$db->rollBack();
$db->exec('DROP TRIGGER broken_archive');
$db->exec('SAVEPOINT changed');
$db->exec("UPDATE messages SET text='другой город' WHERE id=".($first-8));
$check($read($one)===null,'an earlier answer edit invalidates the historical binding');
$db->exec('ROLLBACK TO changed');
$db->exec("UPDATE manager3_sent_requests SET snapshot_json='{}' WHERE message_id=$two");
$check($read($two)===null && $read($one)===$a,'tamper evidence on one pair');
$check(!preg_match('~guest|private text|qui-quo|AAAA|native|https?:|@~i',
    implode('',$db->query('SELECT snapshot_json FROM manager3_sent_requests')->fetchAll(PDO::FETCH_COLUMN))),'minimal typed data');
$db->exec("DELETE FROM messages WHERE id=$one");
$check($count()===$before-1,'deleting a delivered selection deletes its pair');
$db->exec("DELETE FROM messages WHERE id=$first");
$check(!$db->query("SELECT 1 FROM manager3_sent_requests WHERE message_id=$three")->fetchColumn(),'request deletion cascades');
$db->exec('RELEASE changed');
// SQLite may leave PDO's local transaction flag stale after RAISE(ROLLBACK).
// Check the missing table first and run the transaction-loss case last.
$db->exec('ALTER TABLE manager3_sent_requests RENAME TO absent_archive');
$send($body,$second);
$db->exec('ALTER TABLE absent_archive RENAME TO manager3_sent_requests');
$db->exec("CREATE TRIGGER lost_tx BEFORE INSERT ON manager3_sent_requests BEGIN SELECT RAISE(ROLLBACK,'offline'); END");
$db->beginTransaction();
$ok=ConversationRecorder::outboundForConversation(17,'telegram',$body,'manager','7',
    ['project_key'=>'anytour']+$with(31,$first),'rolled-back');
$check(!$ok && !$db->query("SELECT 1 FROM messages WHERE external_message_id='rolled-back'")->fetchColumn(),
    'lost outer transaction must not look like a delivered mirror');
$db->exec('DROP TRIGGER lost_tx');
echo "Manager3 sent request pairs OK\n";

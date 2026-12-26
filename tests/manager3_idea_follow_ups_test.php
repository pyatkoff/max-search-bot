<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__.'/../services/Manager3IdeaFollowUps.php';

final class FollowUpDb extends PDO
{
    public int $reads = 0;
    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        ++$this->reads;
        return parent::prepare($query,$options);
    }
}

function followCheck(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

$pdo = new FollowUpDb('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE conversations(id INTEGER PRIMARY KEY,project_key TEXT,channel TEXT,status TEXT,
        manager_id INTEGER,is_test INTEGER DEFAULT 0,closed_at TEXT,source_id INTEGER,customer_id INTEGER,
        customer_channel_id INTEGER,lead_stage_key TEXT,lead_outcome TEXT);
    CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,
        sender_id TEXT,text TEXT,created_at TEXT,channel TEXT,metadata_json TEXT,external_message_id TEXT);
    CREATE INDEX by_conversation ON messages(conversation_id,id);
    CREATE TABLE manager_request_profiles(conversation_id INTEGER,version INTEGER,trip_id TEXT,boundary_message_id INTEGER,
        manager_id INTEGER,context_sha256 TEXT,profile_json TEXT,profile_sha256 TEXT,created_at TEXT,PRIMARY KEY(conversation_id,version))");
$now = strtotime('2027-01-15T21:30:00Z'); // Already January 16 in Moscow.
$touch = $now-2*86400;
$stamp = static fn(array $meta,int $at) => json_encode(ConversationRecordClock::stamp($meta,$at),JSON_THROW_ON_ERROR);
$frontier = static fn(int $id) => [ManagerReplyQueueService::SEND_BOUNDARY=>['version'=>1,'customer_message_id'=>$id,'request_event_id'=>0]];
$seed = static function(int $cid,string $date='20.06.2028', string $prefix='Вылет ') use($pdo,$touch,$stamp,$frontier): void {
    $id = $cid*100;
    $pdo->exec("INSERT INTO conversations(id,project_key,channel,status,manager_id,customer_id,lead_stage_key)
        VALUES($cid,'anytour','max','manager',7,$cid,'waiting_customer')");
    $source = ['id'=>$id,'direction'=>'inbound','sender_type'=>'customer','text'=>$prefix.$date,
        'created_at'=>'2027-01-10 01:05:00','metadata'=>$stamp([], $touch-120)];
    $pdo->prepare("INSERT INTO messages VALUES(?,?,'inbound','customer',NULL,?,?,'max',?,NULL)")
        ->execute([$id,$cid,$source['text'],$source['created_at'],$source['metadata']]);
    $fields = ManagerRequestProfile::normalize(['dates'=>['value'=>$date,'kind'=>'customer_statement','importance'=>'hard',
        'note'=>'','source_id'=>$id,'quote'=>$date]], [$id=>ManagerRequestProfileService::messageSource($source)],$id);
    $json = json_encode(['schema_version'=>1,'label'=>'PRIVATE_TRIP','fields'=>$fields],ManagerRequestProfile::FLAGS);
    $pdo->prepare('INSERT INTO manager_request_profiles VALUES(?,1,?,?,7,?,?,?,?)')
        ->execute([$cid,str_repeat('a',32),$id,str_repeat('b',64),$json,hash('sha256',$json),gmdate('Y-m-d H:i:s',$touch-60)]);
    $pdo->prepare("INSERT INTO messages VALUES(?,?,'outbound','manager','7','PRIVATE_BODY','2000-01-01 10:00:00','max',?,'native')")
        ->execute([$id+1,$cid,$stamp($frontier($id),$touch)]);
};
$page = static fn()=>$pdo->query("SELECT c.*,(SELECT MAX(m.id) FROM messages m WHERE m.conversation_id=c.id) latest_message_id
    FROM conversations c ORDER BY c.id")->fetchAll(PDO::FETCH_ASSOC);
$read = static function(?array $rows=null) use($page,$pdo,$now): array {
    $rows ??= $page();
    $pdo->reads = 0;
    $pdo->exec('PRAGMA query_only=ON');
    try { return Manager3IdeaFollowUps::read($pdo,7,$rows,$now); }
    finally { $pdo->exec('PRAGMA query_only=OFF'); }
};

for ($cid=1;$cid<=100;$cid++) $seed($cid);
$valid = ['departure'=>'2028-06-20','last_touch'=>$touch];
$map = $read();
followCheck(count($map)===100 && $map[1]===$valid && $pdo->reads===1,'batch waiting with no intent storage, private projection and server clock');
$seed(101,'2028-02-29');
$seed(102,'29.02.2027');
$seed(103,'12.02');
$seed(104,'15.01.2027');
$seed(105,'16.01.2027');
$seed(106,'20.06.2028 - 30.06.2028');
$seed(107,'20.06.2028','Возвращение ');
$seed(108,'20.06.2028','Дата вылета: ');
$seed(109,'20.06.2028','Вылет не ');
$seed(110);
$pdo->exec("UPDATE conversations SET lead_stage_key='follow_up' WHERE id=110");
$pdo->exec("UPDATE conversations SET manager_id=8 WHERE id=2;
    UPDATE conversations SET lead_outcome='lost' WHERE id=3;
    UPDATE conversations SET lead_stage_key='booking' WHERE id=4;
    UPDATE conversations SET lead_stage_key='offer_sent' WHERE id=5;
    UPDATE messages SET external_message_id=NULL WHERE id=601;
    UPDATE messages SET metadata_json='{}' WHERE id=701;
    UPDATE messages SET sender_id='8' WHERE id=801;
    UPDATE messages SET text='changed' WHERE id=900;
    UPDATE manager_request_profiles SET profile_sha256=context_sha256 WHERE conversation_id=10;
    UPDATE manager_request_profiles SET manager_id=8 WHERE conversation_id=11;
    UPDATE manager_request_profiles SET created_at='2027-01-14 00:00:00' WHERE conversation_id=12;
    UPDATE manager_request_profiles SET boundary_message_id=1301 WHERE conversation_id=13;
    UPDATE conversations SET is_test=1 WHERE id=14;
    UPDATE conversations SET closed_at='closed' WHERE id=15;
    UPDATE conversations SET project_key='different' WHERE id=16;
    INSERT INTO manager_request_profiles SELECT conversation_id,2,'other',boundary_message_id,manager_id,context_sha256,
        profile_json,profile_sha256,created_at FROM manager_request_profiles WHERE conversation_id=17");
$pdo->prepare('UPDATE messages SET metadata_json=? WHERE id=1801')->execute([$stamp($frontier(1799),$touch)]);
$before = $page();
$pdo->prepare("INSERT INTO messages VALUES(1902,19,'outbound','manager','7','reply',NULL,'max',?,'second')")
    ->execute([$stamp($frontier(1900),$now-1)]);
$pdo->prepare("INSERT INTO messages VALUES(2002,20,'inbound','customer',NULL,'adjusted dates',NULL,'max',?,NULL)")
    ->execute([$stamp([],$now-50)]);
$pdo->prepare("INSERT INTO messages VALUES(2003,20,'outbound','manager','7','reply',NULL,'max',?,'second')")
    ->execute([$stamp($frontier(2002),$now-1)]);
followCheck(!isset($read($before)[19]),'last message changed during read');
$map = $read();
foreach ([...range(2,18),20,102,103,104,106,107,109] as $cid) followCheck(!isset($map[$cid]),'unsafe follow-up '.$cid);
followCheck($map[108]===$valid,'labeled departure');
followCheck($map[110]===$valid,'explicit follow-up stage with a verified date');
followCheck($map[19]['last_touch']===$now-1,'later manager contact resets elapsed time');
followCheck($map[101]['departure']==='2028-02-29' && $map[105]['departure']==='2027-01-16','leap day and Moscow day boundary');

foreach (['selection','calculation'] as $kind) {
    $pdo->exec("CREATE TABLE manager_promise_".$kind."_intents(conversation_id INTEGER,trip_id TEXT,profile_version INTEGER,
        profile_sha256 TEXT,publication_id TEXT,intent_id TEXT,publication_sha256 TEXT,task_revision INTEGER,manifest_sha256 TEXT,
        completed_at TEXT,evidence_json TEXT,created_by_manager_id INTEGER,state TEXT,cancelled_at TEXT,reason TEXT)");
    $cid = $kind==='selection' ? 21 : 22;
    $id = $cid*100;
    $key = str_repeat('c',32);
    $manifest = str_repeat('d',64);
    $hash = str_repeat('e',64);
    $op = str_repeat('f',32);
    $pin = $kind==='selection' ? ['tour_selection'=>$key,'tour_offer_id'=>22]
        : [ManagerPromiseCalculationService::MESSAGE_META=>['version'=>1,'intent_id'=>$key,'part_index'=>0,'operation_id'=>$op,'content_sha256'=>$hash]];
    $pdo->exec("UPDATE conversations SET lead_stage_key='offer_sent' WHERE id=$cid");
    $pdo->prepare('UPDATE messages SET metadata_json=? WHERE id=?')->execute([$stamp($frontier($id)+$pin,$touch),$id+1]);
    $message = $pdo->query('SELECT id,conversation_id,direction,sender_type,sender_id,channel,external_message_id,text,metadata_json
        FROM messages WHERE id='.($id+1))->fetch(PDO::FETCH_ASSOC);
    $proof = ['version'=>1,'actor'=>7,'manifest_sha256'=>$manifest,'task_outcome'=>'applied','task_revision'=>2];
    if ($kind==='selection') {
        $proof += ['publication_id'=>$key,'publication_sha256'=>$hash,'cards'=>[['index'=>0,'native_mid'=>'native',
            'offer_id'=>22,'transcript_message_id'=>$id+1,'transcript_sha256'=>hash('sha256',$message['text'])]]];
    } else {
        $proof += ['parts'=>[['index'=>0,'native_mid'=>'native','manager_id'=>7,'operation_id'=>$op,'content_sha256'=>$hash,
            'message_id'=>$id+1,'message_sha256'=>hash('sha256',json_encode($message,ManagerRequestProfile::FLAGS))]]];
    }
    $pdo->prepare('INSERT INTO manager_promise_'.$kind."_intents SELECT conversation_id,trip_id,version,profile_sha256,
        ?,?,?,1,?,?,?,7,'completed',NULL,NULL FROM manager_request_profiles WHERE conversation_id=?")
        ->execute([$key,$key,$hash,$manifest,gmdate('Y-m-d H:i:s',$touch+10),json_encode($proof),$cid]);
}
$map = $read();
followCheck($map[21]===$valid && $map[22]===$valid && $pdo->reads===3,'matching publication and calculation, one read per kind');
$pdo->exec("UPDATE manager_promise_selection_intents SET profile_version=2;
    UPDATE manager_promise_calculation_intents SET trip_id='wrong';
    UPDATE conversations SET lead_stage_key='waiting_customer' WHERE id=21");
$map = $read();
followCheck(!isset($map[21]) && !isset($map[22]),'other trip or version cannot be reused under either stage');
$pdo->exec("UPDATE manager_promise_selection_intents SET profile_version=1;
    UPDATE manager_promise_calculation_intents SET trip_id='".str_repeat('a',32)."';
    UPDATE messages SET text='altered' WHERE id IN (2101,2201)");
$map = $read();
followCheck(!isset($map[21]) && !isset($map[22]),'mismatched delivery content');
$think = static function(int $cid, string $text, array $metadata=[], int $offset=2) use($pdo,$stamp,$frontier,$now): void {
    $id = $cid*100+$offset;
    $pdo->prepare("INSERT INTO messages VALUES(?,?,'inbound','customer',NULL,?,NULL,'max',?,NULL)")
        ->execute([$id,$cid,$text,$stamp($metadata,$now-50)]);
    $pdo->prepare("INSERT INTO messages VALUES(?,?,'outbound','manager','7','reply',NULL,'max',?,'second')")
        ->execute([$id+1,$cid,$stamp($frontier($id),$now-1)]);
};
$think(30,'Подумаю');
$think(31,'Мы ещё думаем...');
$think(32,'Спасибо, подумаем!');
$think(33,'Подумаю, но вылет 01.07.2028');
$think(34,'Не пишите мне, мы ещё думаем');
$think(35,'Подумаем. А сколько стоит другой отель?');
$think(36,'Подумаю',['attachments'=>[['type'=>'image']]]);
$think(37,'Мы ещё думаем',['forwarded'=>true]);
$think(38,'Отмена');
$think(38,'Подумаю',[],4);
$think(39,'Мы ещё думаем');
$pdo->exec("UPDATE messages SET text='другой вылет' WHERE id=3900");
$map = $read();
foreach ([30,31,32] as $cid) followCheck($map[$cid]===['departure'=>'2028-06-20','last_touch'=>$now-1],'thinking keeps date and resets contact '.$cid);
foreach (range(33,39) as $cid) followCheck(!isset($map[$cid]),'ambiguous or stale thinking '.$cid);
followCheck($pdo->reads===4,'one prior-turn query for every thinking customer in batch');
echo "PASS Manager3 owner follow-up, verified dates, current trip, fresh contact and batched proof\n";

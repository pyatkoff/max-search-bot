<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__).'/services/ConversationRecorder.php';
require_once dirname(__DIR__).'/services/ManagerSentSelectionWorker.php';

function sentSelectionCheck(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException('FAIL '.$test);
    echo 'PASS '.$test.PHP_EOL;
}

foreach (['HOST','NAME','USER','PASS'] as $name) define('CONVERSATION_DB_'.$name, 'fixture');
(new ReflectionProperty(ProjectConfig::class,'config'))->setValue(null, ['id'=>'anytour','brand'=>['name'=>'AnyTour']]);
$pdo = new class('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
]) extends PDO {
    public bool $mysqlSlot=false;
    public function getAttribute(int $attribute): mixed
    {
        if ($attribute===PDO::ATTR_DRIVER_NAME && $this->mysqlSlot) return 'mysql';
        return parent::getAttribute($attribute);
    }
};
(new ReflectionProperty(ConversationDb::class,'pdo'))->setValue(null, $pdo);
$pdo->sqliteCreateFunction('NOW', static fn(): string => gmdate('Y-m-d H:i:s'));
$pdo->exec("PRAGMA foreign_keys=ON;
    CREATE TABLE projects(id INTEGER PRIMARY KEY,project_key TEXT,display_name TEXT,is_active INTEGER);
    INSERT INTO projects VALUES(1,'anytour','AnyTour',1);
    CREATE TABLE managers(id INTEGER PRIMARY KEY,login TEXT,display_name TEXT,role TEXT,email TEXT,is_active INTEGER,is_working INTEGER);
    INSERT INTO managers VALUES(7,'fixture','Synthetic','manager',NULL,1,0);
    CREATE TABLE manager_projects(manager_id INTEGER,project_id INTEGER);
    INSERT INTO manager_projects VALUES(7,1);
    CREATE TABLE manager_regional_access(manager_id INTEGER,project_id INTEGER,regional_scope_required INTEGER);
    CREATE TABLE customer_channels(id INTEGER PRIMARY KEY,customer_id INTEGER,project_key TEXT,channel TEXT);
    INSERT INTO customer_channels VALUES(3,10,'anytour','telegram'),(4,11,'anytour','max');
    CREATE TABLE conversations(id INTEGER PRIMARY KEY,customer_id INTEGER,customer_channel_id INTEGER,project_key TEXT,channel TEXT,
        source_id INTEGER,status TEXT,manager_id INTEGER,is_test INTEGER,started_at TEXT,last_message_at TEXT);
    INSERT INTO conversations VALUES(17,10,3,'anytour','telegram',NULL,'manager',7,0,NULL,NULL),
        (18,11,4,'anytour','max',NULL,'manager',7,0,NULL,NULL),
        (1,10,3,'anytour','telegram',NULL,'manager',7,0,NULL,NULL),
        (2,11,4,'anytour','max',NULL,'manager',7,0,NULL,NULL),
        (19,10,3,'anytour','telegram',NULL,'manager',7,1,NULL,NULL);
    CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,sender_id TEXT,
        channel TEXT,external_message_id TEXT,text TEXT,metadata_json TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE manager_promise_calculation_deliveries(manager_id INTEGER,operation_id TEXT,conversation_id INTEGER,
        message_id INTEGER,accepted_at TEXT);");
$migration = file_get_contents(dirname(__DIR__).'/migrations/122_manager_sent_selection_snapshots.sql');
$pdo->exec(str_replace(['BIGINT UNSIGNED',' CHARACTER SET ascii COLLATE ascii_bin'], ['INTEGER',''], explode(' ENGINE=', $migration)[0]));
$text = 'Вариант https://qui-quo.ru/AAAA-0001';
$make = static function (int $cid=17, string $channel='telegram', array $extra=[]) use ($pdo,$text): array {
    $id = null;
    $ok = ConversationRecorder::outboundForConversation($cid,$channel,$text,'manager','7',
        $extra+['project_key'=>'anytour'],'fixture',null,$id);
    if (!$ok || !$id) throw new RuntimeException('fixture recorder');
    $row = $pdo->query("SELECT m.*,m.channel AS platform,c.customer_id AS customer_key
        FROM messages m JOIN conversations c ON c.id=m.conversation_id WHERE m.id=".$id)->fetch();
    $row['created_at_unix'] = ConversationRecordClock::read($row['metadata_json']);
    $binding = ManagerSentSelectionDispatch::binding($id,$cid,$channel,'7','fixture',$text,$row['metadata_json']);
    return [$id,$binding,$row];
};
$read = static fn(PDO $db,array $data,int $cutoff) => ManagerSentSelectionSnapshot::forMessage(
    $db,(int)$data['conversation_id'],(int)$data['id'],$data['text'],$data['created_at_unix'],$cutoff
);
$calls = 0;
$reply = static function (array $urls) use (&$calls,$pdo): array {
    ++$calls;
    if ($pdo->inTransaction() || $urls !== ['https://qui-quo.ru/AAAA-0001']) throw new LogicException('unsafe request');
    $html = '<div class="tour"><div class="name">Synthetic Hotel</div><span class="country">Турция</span>
        <div class="details"><span class="depcity">Самара</span><span class="dates">20.10.2026 — 27.10.2026</span>
        <span class="nights">7 ночей</span><span class="board">Всё включено</span><span class="room">2 взрослых, стандарт</span>
        <span class="price">125 000 RUB</span></div></div>';
    return [$urls[0]=>['status'=>200,'type'=>'text/html','html'=>$html]];
};
$observe = static fn(int $id,string $binding): bool => ManagerSentSelectionWorker::observe($pdo,$id,$binding,$reply);
[$id,$binding,$row] = $make();
sentSelectionCheck($binding !== null && $calls === 0 && !$read($pdo,$row,time()),
    'recorder does not fetch or fabricate selection contents');
sentSelectionCheck($observe($id,$binding) && $calls === 1, 'eligible Telegram message reads one page outside transactions');
$first = $read($pdo,$row,time());
sentSelectionCheck(($first['offers'][0]['hotel'] ?? '') === 'Synthetic Hotel'
    && $first['offers'][0]['amount'] === null
    && !str_contains(json_encode($first),'qui-quo') && !str_contains(json_encode($first),'AAA')
    && $first['observed_at_unix'] >= $row['created_at_unix'], 'private normalized observation bound to recording');
sentSelectionCheck(!$observe($id,$binding) && $calls === 1 && $read($pdo,$row,time())===$first,
    'duplicate attempt cannot re-read or replace a snapshot');
// Simulate the advisory lock only. The existing snapshot must still be
// rechecked under that lock before any network call, including after a wait.
$pdo->sqliteCreateFunction('DATABASE',static fn():string=>'fixture');
$pdo->mysqlSlot=true;
$slot='sent_selection:'.substr(hash('sha256','fixture'),0,24).':'.($id%4);
foreach ([1,0] as $available) {
    $actions=[];
    $pdo->sqliteCreateFunction('GET_LOCK',static function(string $name,int $seconds) use (&$actions,$available):int {
        $actions[]=['wait',$name,$seconds];
        return $available;
    },2);
    $pdo->sqliteCreateFunction('RELEASE_LOCK',static function(string $name) use (&$actions):int {
        $actions[]=['release',$name];
        return 1;
    },1);
    $expected=[['wait',$slot,1]];
    if ($available) $expected[]=['release',$slot];
    sentSelectionCheck(!$observe($id,$binding) && $calls===1 && $actions===$expected,
        'bounded slot wait cannot read twice or release a busy slot');
}
$pdo->mysqlSlot=false;
$at = $row['created_at_unix'];
$cut = $first['observed_at_unix'];
$readOne = static fn()=>ManagerSentSelectionSnapshot::forMessage($pdo,17,$id,$text,$at,$cut);
sentSelectionCheck($readOne()===$first && $calls===1, 'source-bound reader sees an on-time snapshot, no network');
sentSelectionCheck(!ManagerSentSelectionSnapshot::forMessage($pdo,18,$id,$text,$at,$cut)
    && !ManagerSentSelectionSnapshot::forMessage($pdo,17,$id,$text.'!',$at,$cut)
    && !ManagerSentSelectionSnapshot::forMessage($pdo,17,$id,$text,$at+1,$cut+1)
    && !ManagerSentSelectionSnapshot::forMessage($pdo,17,$id,$text,$at,$cut-1)
    && $calls===1, 'reader rejects different conversation, text, clock, and past cutoff');
sentSelectionCheck($first['offers'][0]['display_rub']===125000
    && ManagerSentSelectionSnapshot::comparableTotals($first)===[]
    && ManagerSentSelectionSnapshot::chosenTotal($first,'Берём первый вариант',$cut+5)===null,
    'preserve an unattributed displayed number without treating it as a group total');
foreach (['sender_id'=>'8','external_message_id'=>'changed'] as $name=>$changed) {
    $old=$row[$name];
    $pdo->prepare("UPDATE messages SET ".$name."=? WHERE id=?")->execute([$changed,$id]);
    sentSelectionCheck(!$readOne() && $calls===1, 'reader refuses changed '.$name);
    $pdo->prepare("UPDATE messages SET ".$name."=? WHERE id=?")->execute([$old,$id]);
}
[$other,$otherBinding,$secondRow] = $make();
$otherHash = ManagerSentSelectionSnapshot::source($secondRow, $secondRow);
$pdo->prepare('INSERT INTO manager_sent_selection_snapshots SELECT ?,?,observed_at_unix,snapshot_json,snapshot_sha256
    FROM manager_sent_selection_snapshots WHERE message_id=?')->execute([$other,$otherHash,$id]);
sentSelectionCheck(!$read($pdo,$secondRow,time()), 'a different message cannot reuse a stored observation');
$pdo->exec('DELETE FROM messages WHERE id='.$other);
sentSelectionCheck(!$read($pdo,$row,$first['observed_at_unix']-1),
    'reader cannot use a later observation at an earlier cutoff');
foreach (['id'=>99,'conversation_id'=>18,'customer_key'=>11,'platform'=>'max','created_at'=>'changed',
    'created_at_unix'=>1,'text'=>$text.' changed','sender_type'=>'customer','direction'=>'inbound',
    'metadata_json'=>$row['metadata_json'].' '] as $key=>$value) {
    $changed = [$key=>$value]+$row;
    sentSelectionCheck(ManagerSentSelectionSnapshot::source($changed,$changed)!==ManagerSentSelectionSnapshot::source($row,$row),
        'source binding rejects changed '.$key);
}
$pdo->exec("UPDATE manager_sent_selection_snapshots SET snapshot_json='{}' WHERE message_id=".$id);
sentSelectionCheck(!$read($pdo,$row,time()) && !$observe($id,$binding) && $calls===1,
    'corrupt snapshot neither consumed nor rewritten');
$pdo->exec('DELETE FROM messages WHERE id='.$id);
sentSelectionCheck(!$pdo->query('SELECT COUNT(*) FROM manager_sent_selection_snapshots')->fetchColumn(), 'deletion cascades');
foreach ([[1,'telegram'],[2,'max'],[19,'telegram'],[17,'max']] as [$cid,$platform]) {
    [$id,$binding] = $make($cid,$platform);
    sentSelectionCheck(!$observe($id,$binding) && $calls===1, 'no read for excluded or mismatched scope '.$cid);
}
foreach ([['type'=>'callback'],['tour_selection'=>'native-card'],['project_key'=>'other']] as $metadata) {
    [$id,$binding] = $make(extra:$metadata);
    sentSelectionCheck(!$observe($id,$binding) && $calls===1, 'non-message, native publication or other project rejected');
}
foreach (['Не подборка', $text.'?id=private',$text.' https://qui-quo.ru/AAAA-0002'] as $unsafe) {
    sentSelectionCheck(ManagerSentSelectionDispatch::binding(1,17,'telegram','7','fixture',$unsafe,'{}')===null,
        'no scheduling for missing, unsupported or ambiguous link');
}
foreach (["text='changed'","direction='inbound'","sender_type='customer'","sender_id='99'",
    "metadata_json='{}'","external_message_id='changed'"] as $change) {
    [$id,$binding] = $make();
    $pdo->exec("UPDATE messages SET ".$change." WHERE id=".$id);
    sentSelectionCheck(!$observe($id,$binding) && $calls===1, 'source edit refused before any read');
}
foreach ([time()-61,time()+60] as $at) {
    [$id] = $make();
    $json = json_encode(ConversationRecordClock::stamp(['project_key'=>'anytour'],$at));
    $pdo->prepare('UPDATE messages SET metadata_json=? WHERE id=?')->execute([$json,$id]);
    $binding = ManagerSentSelectionDispatch::binding($id,17,'telegram','7','fixture',$text,$json);
    sentSelectionCheck(!$observe($id,$binding) && $calls===1,'old and future server clocks cannot authorize a read');
}
[$id,$binding] = $make(extra:['_manager_calculation'=>['operation_id'=>'old']]);
$pdo->prepare("INSERT INTO manager_promise_calculation_deliveries VALUES(7,'old',17,?,?)")
    ->execute([$id,gmdate('Y-m-d H:i:s',time()-1800)]);
sentSelectionCheck(!$observe($id,$binding) && $calls===1, 'late calculation recovery cannot read an old link');
[$id,$binding] = $make();
$pdo->beginTransaction();
sentSelectionCheck(!$observe($id,$binding) && $pdo->inTransaction() && $calls===1,'outer transaction remains untouched');
$pdo->rollBack();
[$id,$binding] = $make();
$pdo->exec('UPDATE managers SET is_active=0');
sentSelectionCheck(!$observe($id,$binding) && $calls===1,'disabled manager cannot trigger read');
$pdo->exec('UPDATE managers SET is_active=1');
$pdo->exec('DELETE FROM manager_projects');
sentSelectionCheck(!$observe($id,$binding) && $calls===1,'revoked access refused before reading');
$pdo->exec('INSERT INTO manager_projects VALUES(7,1)');
foreach ([
    ['DELETE FROM manager_projects','INSERT INTO manager_projects VALUES(7,1)'],
    ['UPDATE conversations SET manager_id=8','UPDATE conversations SET manager_id=7'],
    ['UPDATE conversations SET is_test=1 WHERE id=17','UPDATE conversations SET is_test=0 WHERE id=17'],
    ["UPDATE messages SET text='replaced'",'SELECT 1']
] as [$change,$restore]) {
    [$id,$binding] = $make();
    $count = $calls;
    $result = ManagerSentSelectionWorker::observe($pdo,$id,$binding,static function(array $urls) use ($pdo,$change,$reply): array {
        $body = $reply($urls);
        $pdo->exec($change);
        return $body;
    });
    sentSelectionCheck(!$result && $calls===$count+1 && !$pdo->inTransaction()
        && !$pdo->query('SELECT COUNT(*) FROM manager_sent_selection_snapshots')->fetchColumn(),
        'changed scope, owner or message during I/O discards result');
    $pdo->exec($restore);
}
[$id,$binding,$row] = $make(18,'max');
sentSelectionCheck($observe($id,$binding) && $read($pdo,$row,time())!==null,
    'authorized MAX observation');
[$id,$binding] = $make();
$count = $calls;
sentSelectionCheck(!ManagerSentSelectionWorker::observe($pdo,$id,$binding,static function(array $urls) use (&$calls): array {
    $calls++;
    return [$urls[0]=>['status'=>410,'type'=>'text/html','html'=>'']];
}) && $calls===$count+1 && !$pdo->query('SELECT 1 FROM manager_sent_selection_snapshots WHERE message_id='.$id)->fetchColumn(),
    'one unsuccessful read creates no evidence or retry');
[$id,$binding] = $make();
$reason = null;
sentSelectionCheck(ManagerSentSelectionWorker::observe($pdo,$id,$binding,$reply,$reason) && $reason===0,'successful commit code');
sentSelectionCheck(!ManagerSentSelectionWorker::observe($pdo,$id,$binding,$reply,$reason) && $reason===14,'duplicate code');
[$id,$binding] = $make();
sentSelectionCheck(!ManagerSentSelectionWorker::observe($pdo,$id,str_repeat('0',64),$reply,$reason) && $reason===13,'invalid source code');
sentSelectionCheck(!ManagerSentSelectionWorker::observe($pdo,$id,$binding,static fn($urls)=>[], $reason) && $reason===23,'no response code');
$pdo->exec("CREATE TRIGGER reject_snapshot BEFORE INSERT ON manager_sent_selection_snapshots BEGIN SELECT RAISE(ABORT,'fixture'); END");
sentSelectionCheck(!ManagerSentSelectionWorker::observe($pdo,$id,$binding,$reply,$reason) && $reason===32 && !$pdo->inTransaction(),'rollback code');
$pdo->exec('DROP TABLE manager_sent_selection_snapshots');
$count = $calls;
sentSelectionCheck(!$observe($id,$binding) && $calls===$count
    && $read($pdo,$row,time())===null,'missing migration leaves delivery and reader operational');

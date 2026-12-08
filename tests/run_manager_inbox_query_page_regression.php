<?php

declare(strict_types=1);
require_once __DIR__.'/fixtures/regional_access_schema.php';

require_once dirname(__DIR__).'/services/ManagerConversationService.php';
require_once dirname(__DIR__).'/services/ManagerQueueProjectionService.php';

/** Run the real service SQL; adapt only MySQL scalar syntax for SQLite. */
final class InboxQueryPdo extends PDO
{
    public PDO $database;
    public int $annotations=0;
    public string $lastListSql='';
    public array $lastListArgs=[];
    public int $executions=0;
    public array $listWork=[];
    public array $salesReads=[];
    public function __construct()
    {
        $this->database=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $this->database->sqliteCreateFunction('NOW',static fn():string=>'2026-10-14 12:00:00');
        $this->database->sqliteCreateFunction('TIMESTAMPDIFF',static fn($unit,$from,$to)=>$from!==null?strtotime((string)$to)-strtotime((string)$from):null);
        $this->database->sqliteCreateFunction('GREATEST',function($value,$minimum){$this->annotations++;return max((int)$value,(int)$minimum);});
        $this->database->sqliteCreateFunction('JSON_UNQUOTE',static fn($value)=>$value);
    }
    public function getAttribute(int $attribute):mixed{return $this->database->getAttribute($attribute);}
    public function inTransaction():bool{return $this->database->inTransaction();}
    public function prepare(string $query,array $options=[]):PDOStatement|false
    {
        if(str_contains($query,'FROM conversation_lead_tags ct JOIN lead_tags')||str_contains($query,'FROM lead_stage_history h JOIN'))
            $this->salesReads[]=substr_count($query,'?');
        $isList=str_starts_with($query,'SELECT c.id,c.project_key');
        $sqliteSql=str_replace('TIMESTAMPDIFF(SECOND,',"TIMESTAMPDIFF('SECOND',",$query);
        return new InboxQueryStatement($this->database->prepare($sqliteSql),$this,$isList?$query:null);
    }
    public function query(string $query,?int $fetchMode=null,mixed ...$fetchModeArgs):PDOStatement|false{$statement=$this->prepare($query);$statement->execute();return$statement;}
}

final class InboxQueryStatement extends PDOStatement
{
    public function __construct(private PDOStatement $statement,private InboxQueryPdo $database,private ?string $listSql){}
    public function execute(?array $params=null):bool
    {
        $this->database->executions++;
        if($this->listSql!==null){$this->database->lastListSql=$this->listSql;$this->database->lastListArgs=$params??[];}
        return$this->statement->execute($params);
    }
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $orientation=PDO::FETCH_ORI_NEXT,int $offset=0):mixed{return$this->statement->fetch($mode,$orientation,$offset);}
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args):array
    {
        $rows=$this->statement->fetchAll($mode,...$args);
        if($this->listSql!==null){
            $bytes=0;foreach($rows as $row)foreach($row as $value)$bytes+=strlen((string)$value);
            $this->database->listWork[]=['rows'=>count($rows),'columns'=>$rows?count($rows[0]):0,'value_bytes'=>$bytes];
        }
        return$rows;
    }
    public function fetchColumn(int $column=0):mixed{return$this->statement->fetchColumn($column);}
}

$pdo=new InboxQueryPdo();$db=$pdo->database;regionalAccessFixtureSchema($db);
(new ReflectionProperty(ConversationDb::class,'pdo'))->setValue(null,$pdo);
foreach([ProjectAccessService::class,ManagerAuthService::class,RoutingAccessService::class] as $class)(new ReflectionProperty($class,'schemaReady'))->setValue(null,true);
$db->exec("CREATE TABLE projects(id INTEGER PRIMARY KEY,project_key TEXT COLLATE NOCASE UNIQUE,display_name TEXT,is_active INTEGER);
CREATE TABLE manager_projects(manager_id INTEGER,project_id INTEGER);
CREATE TABLE managers(id INTEGER PRIMARY KEY,login TEXT,display_name TEXT,role TEXT,email TEXT,is_active INTEGER,is_working INTEGER);
CREATE TABLE customers(id INTEGER PRIMARY KEY,display_name TEXT);
CREATE TABLE manager_customer_names(customer_id INTEGER PRIMARY KEY,working_name TEXT,version INTEGER,updated_by_manager_id INTEGER,updated_at TEXT);
CREATE TABLE conversations(id INTEGER PRIMARY KEY,customer_id INTEGER,project_key TEXT COLLATE NOCASE,source_id INTEGER,channel TEXT,entry_channel TEXT,attribution_region TEXT,attribution_campaign TEXT,status TEXT,lead_stage_key TEXT,manager_id INTEGER,started_at TEXT,last_message_at TEXT,closed_at TEXT,is_test INTEGER);
CREATE TABLE conversation_sources(id INTEGER PRIMARY KEY,display_name TEXT,primary_group_id INTEGER,fallback_mode TEXT,fallback_group_id INTEGER,fallback_after_minutes INTEGER,is_active INTEGER);
CREATE TABLE manager_group_members(manager_id INTEGER,group_id INTEGER);
CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,created_at TEXT,payload_json TEXT,actor_type TEXT);
CREATE INDEX event_conversation ON conversation_events(conversation_id,id);
CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,text TEXT,metadata_json TEXT,created_at TEXT);
CREATE INDEX message_conversation ON messages(conversation_id,id);
CREATE TABLE manager_conversation_reads(manager_id INTEGER,conversation_id INTEGER,last_read_message_id INTEGER,PRIMARY KEY(manager_id,conversation_id));
CREATE TABLE lead_stages(stage_key TEXT PRIMARY KEY,display_name TEXT,color TEXT,sort_order INTEGER,is_active INTEGER,is_terminal INTEGER,is_won INTEGER);
CREATE TABLE lead_tags(id INTEGER PRIMARY KEY,tag_key TEXT,display_name TEXT,color TEXT,sort_order INTEGER,is_active INTEGER);
CREATE TABLE conversation_lead_tags(conversation_id INTEGER,tag_id INTEGER,PRIMARY KEY(conversation_id,tag_id));
CREATE TABLE lead_stage_history(id INTEGER PRIMARY KEY,conversation_id INTEGER,created_at TEXT);
INSERT INTO projects VALUES(1,'anytour','Fixture',1),(2,'other','Other',1);
INSERT INTO manager_projects VALUES(7,1);
INSERT INTO managers VALUES(7,'fixture','Fixture','admin','',1,1),(8,'other','Other','manager','',1,1);
INSERT INTO customers VALUES(1,'Fixture customer');
INSERT INTO lead_stages VALUES('new','New','blue',1,1,0,0),('quote','Quote','blue',2,1,0,0);
INSERT INTO lead_tags VALUES(1,'tag1','Tag 1','blue',1,1);
INSERT INTO conversation_sources VALUES(1,'Allowed',0,'none',0,0,1),(2,'Restricted',101,'none',0,0,1);");
$insert=$db->prepare('INSERT INTO conversations(id,customer_id,project_key,source_id,channel,status,lead_stage_key,manager_id,started_at,last_message_at,is_test) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
$message=$db->prepare('INSERT INTO messages VALUES(?,?,?,?,?,?,?)');
$event=$db->prepare("INSERT INTO conversation_events(id,conversation_id,event_type,created_at) VALUES(?,?,'waiting_manager',?)");
$read=$db->prepare('INSERT INTO manager_conversation_reads VALUES(7,?,?)');
$tag=$db->prepare('INSERT INTO conversation_lead_tags VALUES(?,1)');
$fixtures=[];$base=strtotime('2026-10-13 00:00:00');
$db->beginTransaction();
for($id=1;$id<=5000;$id++){
    $at=gmdate('Y-m-d H:i:s',$base+$id);
    $row=['id'=>$id,'customer_id'=>1,'project_key'=>$id%17===0?'other':'anytour','source_id'=>1,'channel'=>'max','status'=>$id<=2500?['ai','manager','waiting_manager'][$id%3]:'closed','lead_stage_key'=>$id%2===0?'quote':'new','manager_id'=>$id%3===0?8:($id%3===1?7:null),'started_at'=>$at,'last_message_at'=>$id%13===0?null:$at,'is_test'=>$id%19===0?1:0];
    // Put customer-less candidates near the head, where capping before the JOIN loses rows.
    if($id===2499||$id===4999)$row['customer_id']=99999;
    $fixtures[$id]=$row;
    $insert->execute(array_values($row));
    $message->execute([$id*2,$id,'inbound','customer','older-'.$id,'{"type":"message"}',$at]);
    $message->execute([$id*2+1,$id,'inbound','customer','latest-'.$id,'{"type":"message"}',$at]);
    if($id%7===0)$event->execute([$id,$id,$at]);
    if($id%5===0)$read->execute([$id,$id*2]);
    if($id%4===0)$tag->execute([$id]);
}
$db->commit();
$passed=0;$failed=0;
function queryPageCheck(string $name,bool $ok):void{global$passed,$failed;if($ok){$passed++;echo "PASS {$name}\n";}else{$failed++;echo "FAIL {$name}\n";}}
function queryPageExpected(array $fixtures,string $queue,int $limit=200,string $managerFilter='',string $stage='',int $tag=0,bool $admin=true,bool $restricted=false):array
{
    $rows=array_values(array_filter($fixtures,static function(array $row)use($queue,$managerFilter,$stage,$tag,$admin):bool{
        if($row['is_test']||$row['customer_id']!==1||strcasecmp($row['project_key'],'anytour')!==0)return false;
        if(($queue==='closed')!==($row['status']==='closed'))return false;
        if($queue==='mine'&&($row['status']!=='manager'||$row['manager_id']!==7))return false;
        if(!$admin&&$queue!=='closed'&&$row['manager_id']!==null&&$row['manager_id']!==7)return false;
        if($managerFilter==='unassigned'&&$row['manager_id']!==null)return false;
        if(($managerFilter==='mine'||$managerFilter==='7')&&$row['manager_id']!==7)return false;
        if($managerFilter==='8'&&$row['manager_id']!==8)return false;
        if($stage!==''&&$row['lead_stage_key']!==$stage)return false;
        if($tag>0&&$row['id']%4!==0)return false;
        return true;
    }));
    usort($rows,static function(array $a,array $b)use($queue):int{
        if($queue==='mine'){
            $rank=(int)($b['reply_needed']??true)<=>(int)($a['reply_needed']??true);
            if($rank!==0)return$rank;
        }
        return strcmp($b['last_message_at']??$b['started_at'],$a['last_message_at']??$a['started_at']);
    });
    $rows=array_slice($rows,0,200);
    // Preserve legacy routing visibility after selecting the page, without backfilling.
    if($restricted)$rows=array_values(array_filter($rows,static fn(array $row):bool=>$row['source_id']!==2));
    return array_column(array_slice($rows,0,$limit),'id');
}

foreach(['all','closed'] as $queue){
    $pdo->annotations=0;$rows=ManagerConversationService::list(7,$queue,200,'*');$calls=$pdo->annotations;
    queryPageCheck("{$queue} returns the exact newest customer-backed non-test accessible-project page",array_column($rows,'id')===queryPageExpected($fixtures,$queue));
    queryPageCheck("{$queue} annotates no more than the selected 200 candidates",$calls<=200);
    echo "EVIDENCE queue={$queue} eligible_candidates>200 projected_rows=".count($rows)." annotation_calls={$calls}\n";
    foreach($rows as $row){$id=(int)$row['id'];if(!str_ends_with((string)$row['last_text'],'latest-'.$id)||$row['last_direction']!=='inbound'||$row['last_sender_type']!=='customer'||((int)$row['unread_count']!==($id%5===0?1:2)))throw new RuntimeException('message/read projection changed');}
    queryPageCheck("{$queue} preserves latest messages and unread projection",true);
    $requestRows=array_filter($rows,static fn(array $row):bool=>(int)$row['id']%7===0);
    queryPageCheck("{$queue} preserves manager request timestamps",(bool)$requestRows&&!array_filter($requestRows,static fn(array $row):bool=>$row['manager_request_at']!==($fixtures[(int)$row['id']]['last_message_at']??$fixtures[(int)$row['id']]['started_at'])));
}

foreach([['all',37,'','',0],['closed',100,'unassigned','',0],['all',200,'mine','',0],['closed',200,'8','',0],['all',200,'7','quote',1],['closed',200,'','new',1]] as [$queue,$limit,$managerFilter,$stage,$tagId]){
    $rows=ManagerConversationService::list(7,$queue,$limit,'anytour',$managerFilter,$stage,$tagId);
    queryPageCheck("{$queue} preserves limit/owner/stage/tag filters ({$limit},{$managerFilter},{$stage},{$tagId})",array_column($rows,'id')===queryPageExpected($fixtures,$queue,$limit,$managerFilter,$stage,$tagId));
}

$db->exec("UPDATE managers SET role='manager' WHERE id=7");
$db->exec('UPDATE conversations SET source_id=2 WHERE id>2250 AND id%2=0');
foreach($fixtures as &$row){if($row['id']>2250&&$row['id']%2===0)$row['source_id']=2;}unset($row);
$rows=ManagerConversationService::list(7,'all',200,'*');$expected=queryPageExpected($fixtures,'all',200,'','',0,false,true);
queryPageCheck('ordinary ownership and source visibility remain post-page without backfill',array_column($rows,'id')===$expected&&count($rows)<200);
$rows=ManagerConversationService::list(7,'closed',200,'*');
queryPageCheck('ordinary archive ownership/source visibility preserves the capped candidate window',array_column($rows,'id')===queryPageExpected($fixtures,'closed',200,'','',0,false,true));

// Request-ranked queues retain their existing path.
$db->exec("UPDATE managers SET role='admin' WHERE id=7");
foreach(['waiting','attention','requested'] as $queue){
    $rows=ManagerConversationService::list(7,$queue,200,'*');
    queryPageCheck("{$queue} includes real fixture leads",count($rows)>0);
    queryPageCheck("{$queue} retains its original semantic query path",!str_contains($pdo->lastListSql,'inbox_page'));
}

// More than 200 recent answered assignments must not displace older clients
// awaiting a reply. The independently computed fixture rank stays before LIMIT.
$mineFixtures=array_values(array_filter($fixtures,static fn(array $row):bool=>$row['status']==='manager'&&$row['manager_id']===7&&!$row['is_test']&&$row['project_key']==='anytour'));
usort($mineFixtures,static fn(array $a,array $b):int=>strcmp($b['last_message_at']??$b['started_at'],$a['last_message_at']??$a['started_at']));
$answeredIds=[];
foreach(array_slice($mineFixtures,0,300) as $row){
    $id=$row['id'];$at=gmdate('Y-m-d H:i:s',strtotime($row['last_message_at']??$row['started_at'])+60);
    $message->execute([100000+$id*10,$id,'outbound','manager','answered-'.$id,'{}',$at]);
    // A later button stays in history without adding unread or pending reply work.
    $message->execute([100001+$id*10,$id,'inbound','customer','show_tours','{"type":"callback"}',$at]);
    $db->prepare('UPDATE conversations SET last_message_at=? WHERE id=?')->execute([$at,$id]);
    $fixtures[$id]['last_message_at']=$at;$fixtures[$id]['reply_needed']=false;$answeredIds[]=$id;
}
$readsBeforeMine=$db->query('SELECT * FROM manager_conversation_reads ORDER BY manager_id,conversation_id')->fetchAll();
$pdo->annotations=0;$minePage=null;
$mineRows=ManagerConversationService::list(7,'mine',200,'*','','',0,[],$minePage);
queryPageCheck('Mine ranks pending clients before over 200 newer answered assignments',array_column($mineRows,'id')===queryPageExpected($fixtures,'mine')&&!array_intersect(array_column($mineRows,'id'),$answeredIds));
queryPageCheck('Mine annotates only its 200 reply-ranked candidates',$pdo->annotations===200&&$minePage===['candidate_count'=>200,'limit_reached'=>true]);
echo 'EVIDENCE queue=mine answered_candidates=300 projected_rows='.count($mineRows).' annotation_calls='.$pdo->annotations."\n";
queryPageCheck('Mine keeps exact pending rank and unread values',!array_filter($mineRows,static fn(array $row):bool=>(int)$row['awaiting_manager_reply']!==1||(int)$row['unread_count']!==((int)$row['id']%5===0?1:2)));
$shortPage=null;$shortMine=ManagerConversationService::list(7,'mine',37,'anytour','','',0,[],$shortPage);
queryPageCheck('Mine caller limit keeps the same 200-candidate window',array_column($shortMine,'id')===queryPageExpected($fixtures,'mine',37)&&$shortPage===['candidate_count'=>200,'limit_reached'=>true]);
$savedMine=ManagerConversationService::list(7,'waiting',200,'anytour','','',0,['queues'=>['mine']]);
queryPageCheck('saved singleton Mine keeps the exact reply-ranked page',array_column($savedMine,'id')===array_column($mineRows,'id'));
$filteredMine=ManagerConversationService::list(7,'mine',200,'anytour','','quote',1);
queryPageCheck('Mine keeps stage and tag conditions ahead of the cap',array_column($filteredMine,'id')===queryPageExpected($fixtures,'mine',200,'','quote',1));
foreach(array_slice($mineRows,0,12) as $row){
    $id=(int)$row['id'];$db->prepare('UPDATE conversations SET source_id=2 WHERE id=?')->execute([$id]);$fixtures[$id]['source_id']=2;
}
$db->exec("UPDATE managers SET role='manager' WHERE id=7");
$visibleMine=ManagerConversationService::list(7,'mine',200,'*');
queryPageCheck('Mine keeps post-page routing visibility without backfill',count($visibleMine)===188&&array_column($visibleMine,'id')===queryPageExpected($fixtures,'mine',200,'','',0,false,true));
queryPageCheck('Mine ranking and list reads never advance read markers',$db->query('SELECT * FROM manager_conversation_reads ORDER BY manager_id,conversation_id')->fetchAll()===$readsBeforeMine);
$db->exec("UPDATE managers SET role='admin' WHERE id=7");

// Only sales display fields can be deferred; keep all candidate predicates,
// ownership, unread and operational facts intact, even beyond position 100.
foreach($mineRows as $row){
    $id=(int)$row['id'];
    $db->prepare('INSERT INTO lead_stage_history VALUES(?,?,?),(?,?,?)')->execute([$id*2,$id,'2026-10-12 00:00:00',$id*2+1,$id,'2026-10-13 00:00:00']);
}
foreach(['admin','manager'] as $role){
    $db->prepare('UPDATE managers SET role=? WHERE id=7')->execute([$role]);
    foreach([['mine','',0],['mine','quote',1],['waiting','',0]] as [$queue,$stage,$tagId]){
        $pdo->salesReads=[];
        $full=ManagerConversationService::list(7,$queue,200,'anytour','',$stage,$tagId);
        $fullSalesReads=$pdo->salesReads;$pdo->salesReads=[];
        $candidates=ManagerConversationService::listPipelineCandidates(7,$queue,'anytour','',$stage,$tagId);
        $label=$role.'/'.$queue.'/'.$stage.'/'.$tagId;
        queryPageCheck($label.' deferred sales read retains exact candidate IDs and no sales queries',
            array_column($full,'id')===array_column($candidates,'id')&&$pdo->salesReads===[]);
        queryPageCheck($label.' queue count and unread remain exact',
            ManagerQueueProjectionService::summarize($queue,ManagerQueueProjectionService::actionableRows($queue,$full))===
            ManagerQueueProjectionService::summarize($queue,ManagerQueueProjectionService::actionableRows($queue,$candidates)));
        // Simulate final sorting selecting late candidates as well as early ones.
        $page=array_slice(array_reverse($candidates),0,100);
        $actual=SalesPipelineService::decorateConversationRows($page);
        $byId=array_column($full,null,'id');$same=true;
        foreach($actual as $row){
            $old=$byId[$row['id']];
            foreach(['lead_stage','lead_tags','lead_stage_since_at','awaiting_manager_reply','unread_count','can_edit_customer_name','source_id','status','manager_id','lead_stage_key'] as $field)
                if($row[$field]!==$old[$field])$same=false;
        }
        queryPageCheck($label.' selected page retains exact stage/tag/history and operational data',$same&&array_column($actual,'id')===array_column($page,'id'));
        queryPageCheck($label.' only returned IDs enter sales queries',
            $pdo->salesReads===($page?[count($page),count($page)]:[])&&$fullSalesReads===($full?[count($full),count($full)]:[]));
        echo 'SALES_PAGE_WORK '.json_encode(['scope'=>$label,'candidates'=>count($candidates),'page'=>count($page),'before_binds'=>$fullSalesReads,'after_binds'=>$pdo->salesReads])."\n";
    }
}
$db->exec("UPDATE managers SET role='admin' WHERE id=7");

// Compare both projections against the same real SQL, data and routing owner.
// The smaller path must preserve the full list's page and current-wait rank.
$countFields=['id','project_key','source_id','manager_id','status','started_at','last_message_at','unread_count'];
$projectCountRows=static function(array $rows,string $queue)use($countFields):array{
    $fields=[...$countFields,$queue==='mine'?'awaiting_manager_reply':'manager_request_at'];
    if($queue==='waiting')array_push($fields,'reply_wait_started_unix','delivery_failure_category');
    return array_map(static fn(array $row):array=>array_intersect_key($row,array_flip($fields)),$rows);
};
$pdo->executions=0;$pdo->listWork=[];$pdo->annotations=0;$fullCountRows=[];
foreach(['waiting','requested','mine'] as $queue){
    $fullCountRows[$queue]=ManagerConversationService::list(7,$queue,200,'anytour');
    if($queue==='waiting'||$queue==='mine'){
        $listSql=str_replace('JSON_UNQUOTE(','(',$pdo->lastListSql);
        queryPageCheck("{$queue} list reuses its canonical reply decision for the wait clock",substr_count($listSql,ManagerReplyQueueService::neededSql('c',false))===1);
    }
}
$fullCountWork=['sql'=>$pdo->executions,'list'=>$pdo->listWork,'annotations'=>$pdo->annotations];
echo 'COUNT_WORK before '.json_encode($fullCountWork,JSON_THROW_ON_ERROR)."\n";
queryPageCheck('dedicated counter projection is available',is_callable([ManagerConversationService::class,'queueCountRows']));
if(is_callable([ManagerConversationService::class,'queueCountRows'])){
    $pdo->executions=0;$pdo->listWork=[];$pdo->annotations=0;
    foreach(['waiting','requested','mine'] as $queue){
        $actual=ManagerConversationService::queueCountRows(7,$queue,'anytour');
        queryPageCheck("{$queue} counter fields equal the full bounded visible page",$actual===$projectCountRows($fullCountRows[$queue],$queue));
    }
    $countWork=['sql'=>$pdo->executions,'list'=>$pdo->listWork,'annotations'=>$pdo->annotations];
    queryPageCheck('counter SQL omits display annotations and reduces executions and transferred values',$countWork['annotations']===0&&$countWork['sql']<$fullCountWork['sql']&&array_sum(array_column($countWork['list'],'value_bytes'))<array_sum(array_column($fullCountWork['list'],'value_bytes')));
    echo 'COUNT_WORK after '.json_encode($countWork,JSON_THROW_ON_ERROR)."\n";
    $pdo->listWork=[];$tabs=ManagerQueueProjectionService::counts(7,'anytour',true);
    queryPageCheck('standalone inbox tabs read both complete candidate pages',count($pdo->listWork)===2);
    foreach(['waiting'=>'mine','mine'=>'waiting'] as $current=>$other){
        $pdo->executions=0;$pdo->listWork=[];$rows=ManagerConversationService::list(7,$current,200,'anytour');
        $listQueries=$pdo->executions;
        $fromList=ManagerQueueProjectionService::summarize($current,ManagerQueueProjectionService::actionableRows($current,$rows));
        $missing=ManagerQueueProjectionService::counts(7,'anytour',true,$other);
        queryPageCheck($current.' complete authorized page and one fresh complementary read reproduce both badges',
            count($rows)>100&&$fromList===$tabs[$current]&&$missing===[$other=>$tabs[$other]]&&count($pdo->listWork)===2);
        $complementQueries=$pdo->executions-$listQueries;
        $pdo->executions=0;ManagerQueueProjectionService::counts(7,'anytour',true);
        echo 'COMBINED_QUEUE_READS '.json_encode(['queue'=>$current,'rows'=>count($rows),'previous_sql'=>$listQueries+$pdo->executions,'new_sql'=>$listQueries+$complementQueries])."\n";
    }
    foreach([['manager',1,'*'],['manager',0,'anytour'],['admin',1,'anytour'],['manager',1,'other']] as [$role,$working,$project]){
        $db->prepare('UPDATE managers SET role=?,is_working=? WHERE id=7')->execute([$role,$working]);
        foreach(['waiting','requested','mine'] as $queue){
            $full=ManagerConversationService::list(7,$queue,200,$project);
            queryPageCheck("{$role}/{$working}/{$project}/{$queue} keeps capped source/project visibility",ManagerConversationService::queueCountRows(7,$queue,$project)===$projectCountRows($full,$queue));
        }
    }
    queryPageCheck('counter projections preserve read cursors',$db->query('SELECT * FROM manager_conversation_reads ORDER BY manager_id,conversation_id')->fetchAll()===$readsBeforeMine);
    $db->exec("UPDATE managers SET role='admin',is_working=1 WHERE id=7");
    $db->beginTransaction();
    $db->exec("UPDATE conversations SET last_message_at='2026-10-14 12:00:00',started_at='2026-10-14 12:00:00'");
    $tied=array_values(array_filter($fixtures,static fn(array $r):bool=>$r['status']==='manager'&&$r['manager_id']===7&&!$r['is_test']&&$r['customer_id']===1&&$r['project_key']==='anytour'));
    usort($tied,static fn(array $a,array $b):int=>((int)($b['reply_needed']??true)<=>(int)($a['reply_needed']??true))?:($b['id']<=>$a['id']));
    $tiedIds=array_column(array_slice($tied,0,200),'id');
    queryPageCheck('equal-time Mine candidates have the same deterministic 200-row boundary',array_column(ManagerConversationService::list(7,'mine',200,'anytour'),'id')===$tiedIds&&array_column(ManagerConversationService::queueCountRows(7,'mine','anytour'),'id')===$tiedIds);
    $db->rollBack();
}

// The working New queue is personal even for an administrator. Administrative
// All/attention views remain available; this selection must never reassign leads.
$db->exec('DELETE FROM conversations; DELETE FROM messages; DELETE FROM conversation_events; DELETE FROM manager_conversation_reads; DELETE FROM conversation_lead_tags; DELETE FROM lead_stage_history');
foreach([[101,null,'waiting_manager',1],[102,7,'manager',2],[103,8,'manager',3],[104,7,'manager',1]] as [$id,$owner,$status,$unread]){
    $at='2026-10-14 10:00:'.str_pad((string)($id-100),2,'0',STR_PAD_LEFT);
    $insert->execute([$id,1,'anytour',1,'max',$status,'new',$owner,$at,$at,0]);
    $event->execute([$id,$id,$at]);
    for($i=0;$i<$unread;$i++)$message->execute([$id*10+$i,$id,'inbound','customer','queue fixture','{"type":"message"}',$at]);
}
$message->execute([1049,104,'outbound','manager','answered','{}','2026-10-14 10:01:00']);
$queueSnapshot=static fn():array=>[
    $db->query('SELECT * FROM conversations ORDER BY id')->fetchAll(),
    $db->query('SELECT * FROM messages ORDER BY id')->fetchAll(),
    $db->query('SELECT * FROM conversation_events ORDER BY id')->fetchAll(),
    $db->query('SELECT * FROM manager_conversation_reads ORDER BY manager_id,conversation_id')->fetchAll(),
];
$beforeQueueReads=$queueSnapshot();
foreach(['admin','manager'] as $role){
    $db->prepare('UPDATE managers SET role=? WHERE id=7')->execute([$role]);
    $new=ManagerConversationService::list(7,'waiting',200,'anytour');
    queryPageCheck("{$role} New contains only unassigned and own unanswered leads",array_column($new,'id')===[101,102]);
    $counts=ManagerQueueProjectionService::counts(7,'anytour');
    queryPageCheck("{$role} New count matches its personal list",$counts['waiting']['count']===count($new)&&$counts['waiting']['count']===2);
    queryPageCheck("{$role} New unread counts only unassigned customer messages",$counts['waiting']['unread']===1);
    queryPageCheck("{$role} Mine remains own assignments including answered leads",$counts['mine']===['count'=>2,'unread'=>3]);
    queryPageCheck("{$role} notification badge excludes another manager's New lead",$counts['notification_unread']===4);
    queryPageCheck("{$role} queue reads preserve ownership, transcript, events and read state",$queueSnapshot()===$beforeQueueReads);
    $all=ManagerConversationService::list(7,'all',200,'anytour');
    queryPageCheck("{$role} All keeps its existing role visibility",array_column($all,'id')===($role==='admin'?[104,103,102,101]:[104,102,101]));
    $attention=ManagerConversationService::list(7,'attention',200,'anytour');
    queryPageCheck("{$role} attention keeps its existing role visibility",array_column($attention,'id')===($role==='admin'?[101,102,103]:[101,102]));
}
$db->exec("UPDATE managers SET role='admin' WHERE id=7");
queryPageCheck('admin All still filters another manager without altering assignments',array_column(ManagerConversationService::list(7,'all',200,'anytour','8'),'id')===[103]);
queryPageCheck('admin attention still permits another-manager oversight',array_column(ManagerConversationService::list(7,'attention',200,'anytour','8'),'id')===[103]);
queryPageCheck('admin manager filter cannot make another assignment a personal New lead',ManagerConversationService::list(7,'waiting',200,'anytour','8')===[]);
queryPageCheck('admin requested history remains a separate shared projection',ManagerQueueProjectionService::counts(7,'anytour')['requested']===['count'=>4,'unread'=>7]);
queryPageCheck('all queue projections remain read-only',$queueSnapshot()===$beforeQueueReads);

// The latest row is selected by its conversation/id, never timestamp or text.
$previewIds=range(201,209);
foreach($previewIds as $id)$insert->execute([$id,1,'anytour',1,'max','ai','new',null,'2026-10-15 10:00:00','2026-10-15 10:00:'.str_pad((string)($id-200),2,'0',STR_PAD_LEFT),0]);
$previewMessages=[
    [202,'inbound','customer','show_tours','{"type":"callback"}'],
    [203,'inbound','customer','tour_like_synthetic','{"type":"callback"}'],
    [204,'outbound','ai','show_tours','{"type":"callback"}'],
    [205,'outbound','manager','Ответ &amp; привет 👋','{}'],
    [206,'inbound','customer','','{"attachments":[{"type":"photo"}]}'],
    [207,'inbound','customer','Malformed metadata','{invalid'],
    [208,'inbound','customer','Higher ID with older time',null],
    [209,'outbound','manager','Identical timestamps','{}'],
];
foreach($previewMessages as [$id,$direction,$sender,$text,$meta]){
    $message->execute([$id*10,$id,'outbound','ai','Old unrelated fields','{"type":"callback"}','2026-10-16 10:00:00']);
    $message->execute([$id*10+3,$id,$direction,$sender,$text,$meta,$id===209?'2026-10-16 10:00:00':'2026-10-15 10:00:00']);
}
$message->execute([900000,99999,'inbound','customer','Foreign newest row','{}','2026-10-17 10:00:00']);
$previewBefore=$queueSnapshot();$previewPage=null;
$previewArgs=[7,'all',200,'anytour','','',0,['ids'=>$previewIds]];
$previewRows=ManagerConversationService::list(...[...$previewArgs,&$previewPage]);
$previewSql=$pdo->lastListSql;$previewSqlArgs=$pdo->lastListArgs;$previewById=array_column($previewRows,null,'id');
queryPageCheck('latest-row join retains empty conversations and nullable message fields',count($previewRows)===9&&$previewById[201]['last_text']===null&&$previewById[201]['last_direction']===null&&$previewById[201]['last_sender_type']===null&&$previewById[201]['last_preview_text']==='');
queryPageCheck('callback previews use the same exact row direction sender and metadata',$previewById[202]['last_preview_text']==='Нажата кнопка «Показать туры»'&&$previewById[203]['last_preview_text']==='Нажата кнопка «Нравится»'&&$previewById[204]['last_preview_text']==='show_tours');
queryPageCheck('empty attachment Unicode malformed and null metadata keep their original text',$previewById[205]['last_text']==='Ответ &amp; привет 👋'&&$previewById[206]['last_text']===''&&$previewById[207]['last_preview_text']==='Malformed metadata'&&$previewById[208]['last_text']==='Higher ID with older time');
queryPageCheck('message selection ignores foreign IDs and reversed or equal timestamps',$previewById[208]['last_direction']==='inbound'&&$previewById[208]['last_sender_type']==='customer'&&$previewById[209]['last_text']==='Identical timestamps'&&!str_contains(json_encode($previewRows),'Foreign newest row'));
$baselineFile=getenv('MANAGER_INBOX_QUERY_BASELINE_FILE');
if(is_string($baselineFile)&&$baselineFile!==''){
    $source=(string)file_get_contents($baselineFile);
    if(hash('sha256',$source)!=='ecbd74848d10d0c4c3d91fcd8a38af63b490ee3793c6e9b1e5e987f23140e636')throw new RuntimeException('preview_baseline_identity_mismatch');
    $source=str_replace('class ManagerConversationService','class PreviewBaselineManagerConversationService',$source,$replacements);
    if($replacements!==1)throw new RuntimeException('preview_baseline_class_mismatch');
    $code='';foreach(token_get_all($source) as $token){if(!is_array($token)){$code.=$token;continue;}if($token[0]===T_OPEN_TAG)continue;$code.=$token[0]===T_DIR?var_export(dirname(__DIR__).'/services',true):$token[1];}eval($code);
    $baselinePage=null;$baselineRows=PreviewBaselineManagerConversationService::list(...[...$previewArgs,&$baselinePage]);
    $expectedRows=$baselineRows;$redactedLikeRows=0;$excludedActionRows=0;
    foreach($expectedRows as &$expectedRow){
        $id=(int)$expectedRow['id'];
        if(in_array($id,[202,203],true)){
            queryPageCheck('installed baseline counts exactly the designated recorded action '.$id,(int)$expectedRow['unread_count']===1&&(int)$previewById[$id]['unread_count']===0&&$expectedRow['last_direction']==='inbound'&&$expectedRow['last_sender_type']==='customer');
            $expectedRow['unread_count']=0;$excludedActionRows++;
        }
        if($id!==203)continue;
        queryPageCheck('installed baseline has the exact recorded like fixture before public token redaction',
            $expectedRow['last_direction']==='inbound'&&$expectedRow['last_sender_type']==='customer'
            &&$expectedRow['last_text']==='tour_like_synthetic'&&$expectedRow['last_preview_text']==='Нажата кнопка «Нравится»');
        $expectedRow['last_text']='Нажата кнопка «Нравится»';$redactedLikeRows++;
    }unset($expectedRow);
    $compatibleRows=$previewRows;$waitFields=['reply_wait_started_unix','reply_wait_started_at','reply_wait_age_seconds','reply_wait_time_known'];$validWait=true;
    foreach($compatibleRows as $index=>&$row){
        $added=array_diff_key($row,$baselineRows[$index]);
        $validWait=$validWait&&array_keys($added)===$waitFields&&$added===array_combine($waitFields,[null,null,null,false]);
        foreach($waitFields as $field)unset($row[$field]);
    }unset($row);
    queryPageCheck('AI preview fixtures add exactly the four truthful unknown current-wait fields',$validWait);
    queryPageCheck('every legacy preview field and candidate metadata match installed source except designated action counts and like token',
        $redactedLikeRows===1&&$excludedActionRows===2&&$expectedRows===$compatibleRows&&$baselinePage===$previewPage);
}
$plan=$pdo->prepare('EXPLAIN QUERY PLAN '.$previewSql);$plan->execute($previewSqlArgs);
$lookups=count(array_filter($plan->fetchAll(),static fn(array $row):bool=>preg_match('/\b(?:SEARCH|SCAN) mm\b/',$row['detail'])===1));
queryPageCheck('actual SQLite plan resolves the latest message only once',$lookups===1);
queryPageCheck('preview projection changes no transcript ownership or read state',$queueSnapshot()===$previewBefore);
echo 'PREVIEW_PLAN '.json_encode(['driver'=>'sqlite','candidate_rows'=>count($previewRows),'latest_message_lookups'=>$lookups],JSON_THROW_ON_ERROR)."\n";

// The same raw value is a service action only on its own recorded callback row.
foreach ([210=>'callback',211=>'message'] as $id=>$type) {
    $insert->execute([$id,1,'anytour',1,'max','ai','new',null,'2026-10-15 10:00:00','2026-10-15 10:00:00',0]);
    $message->execute([$id*10,$id,'inbound','customer','manager_after_tours',json_encode(['type'=>$type]),'2026-10-15 10:00:00']);
}
$callbackPreviewBefore=$queueSnapshot();$callbackPreviewPage=null;
$callbackPreviewArgs=[7,'all',200,'anytour','','',0,['ids'=>[210,211]]];
$callbackPreviewRows=ManagerConversationService::list(...[...$callbackPreviewArgs,&$callbackPreviewPage]);
$callbackPreviewById=array_column($callbackPreviewRows,null,'id');
queryPageCheck('Inbox excludes recorded actions while keeping identical typed text unread',(int)$callbackPreviewById[210]['unread_count']===0&&(int)$callbackPreviewById[211]['unread_count']===1);
queryPageCheck('SQL callback preview explains manager help while identical customer text stays literal',
    count($callbackPreviewRows)===2
    && $callbackPreviewById[210]['last_preview_text']==='Нажата кнопка «Нужна помощь с подбором»'
    && $callbackPreviewById[211]['last_preview_text']==='manager_after_tours'
    && $callbackPreviewById[210]['last_text']==='manager_after_tours'
    && $callbackPreviewById[211]['last_text']==='manager_after_tours'
    && $queueSnapshot()===$callbackPreviewBefore);

// Routing needs the same timestamps even when display columns are omitted.
$db->exec("UPDATE managers SET role='manager',is_working=1 WHERE id=7;
INSERT INTO manager_group_members VALUES(7,101);
UPDATE conversation_sources SET primary_group_id=102,fallback_mode='delayed',fallback_group_id=101,fallback_after_minutes=30 WHERE id=2");
foreach([[105,'2000-01-01 00:00:00'],[106,'2099-01-01 00:00:00']] as [$id,$at]){
    $insert->execute([$id,1,'anytour',2,'max','waiting_manager','new',null,$at,$at,0]);
    $event->execute([$id,$id,$at]);$message->execute([$id*10,$id,'inbound','customer','routing fixture','{}',$at]);
}
$db->exec("INSERT INTO conversation_events(id,conversation_id,event_type,created_at,payload_json) VALUES(900100,101,'manager_message_failed','2026-10-17 00:00:00','{\"category\":\"suspended\"}')");
$countState=$queueSnapshot();$counts=ManagerQueueProjectionService::counts(7,'anytour');
queryPageCheck('delayed fallback keeps eligible and future Waiting rows identical',ManagerConversationService::queueCountRows(7,'waiting','anytour')===$projectCountRows(ManagerConversationService::list(7,'waiting',200,'anytour'),'waiting')&&in_array(105,array_column(ManagerConversationService::queueCountRows(7,'waiting','anytour'),'id'),true)&&!in_array(106,array_column(ManagerConversationService::queueCountRows(7,'waiting','anytour'),'id'),true));
queryPageCheck('suspended Waiting is excluded but its raw notification unread remains',$counts['waiting']===['count'=>2,'unread'=>1]&&$counts['notification_unread']===5);
queryPageCheck('counter reads preserve all prepared business state',$queueSnapshot()===$countState);
$db->exec("INSERT INTO conversation_events(id,conversation_id,event_type,created_at,actor_type) VALUES(900101,101,'bot_started','2026-10-17 00:00:00','system')");
$restartCounts=ManagerQueueProjectionService::counts(7,'anytour');
queryPageCheck('canonical same-second MAX restart restores actionable Waiting only',$restartCounts['waiting']===['count'=>3,'unread'=>2]&&$restartCounts['notification_unread']===5);

echo 'TOTAL '.($passed+$failed)." | PASS {$passed} | FAIL {$failed}\n";
exit($failed?1:0);

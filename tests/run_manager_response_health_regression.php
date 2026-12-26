<?php
require_once dirname(__DIR__).'/services/ManagerResponseHealth.php';

$passed=0;$failed=0;
function mrhCheck(string $name,bool $ok):void{global $passed,$failed;if($ok){echo "PASS  {$name}\n";$passed++;}else{echo "FAIL  {$name}\n";$failed++;}}

$rows=[
    ['conversation_id'=>1,'project_key'=>'anytour','channel'=>'max','status'=>'waiting_manager','manager_id'=>null,'manager_request_at'=>'2026-08-25 10:00:00','wait_seconds'=>45,'first_reply_at'=>null,'eligible_working_manager_ids'=>[5,4,4]],
    ['conversation_id'=>2,'project_key'=>'anytour','channel'=>'max','status'=>'manager','manager_id'=>4,'manager_request_at'=>'2026-08-25 10:00:00','wait_seconds'=>120,'first_reply_at'=>null,'eligible_working_manager_ids'=>[4]],
    ['conversation_id'=>3,'project_key'=>'anytour','channel'=>'max','status'=>'waiting_manager','manager_id'=>null,'manager_request_at'=>'2026-08-25 10:00:00','wait_seconds'=>900,'first_reply_at'=>null,'eligible_working_manager_ids'=>[]],
    ['conversation_id'=>4,'project_key'=>'anytour','channel'=>'max','status'=>'manager','manager_id'=>4,'manager_request_at'=>'2026-08-25 10:00:00','wait_seconds'=>1200,'first_reply_at'=>'2026-08-25 10:01:00'],
    ['conversation_id'=>5,'project_key'=>'anytour','channel'=>'max','status'=>'manager','manager_id'=>4,'manager_request_at'=>'2026-08-25 10:00:00','wait_seconds'=>1800,'first_reply_at'=>null,'delivery_suspended'=>true],
];
$health=ManagerResponseHealth::evaluate($rows,90,600);
$firstReplyIds=null;
$withIds=ManagerResponseHealth::evaluate($rows,90,600,$firstReplyIds);
mrhCheck('private reconciliation uses exactly the unanswered, unsuspended requests',
    $firstReplyIds===[3,2,1] && $withIds===$health);
mrhCheck('pending unanswered requests counted',($health['pending_count']??null)===3);
mrhCheck('overdue includes warning and stuck',($health['overdue_count']??null)===2);
mrhCheck('stuck request makes health unhealthy',($health['stuck_count']??null)===1 && ($health['ok']??true)===false);
mrhCheck('answered request excluded',!in_array(4,array_column($health['requests'],'conversation_id'),true));
mrhCheck('suspended recipient excluded',!in_array(5,array_column($health['requests'],'conversation_id'),true));
mrhCheck('oldest active wait retained',($health['oldest_wait_seconds']??null)===900);
mrhCheck('requests sorted by urgency',($health['requests'][0]['conversation_id']??0)===3 && ($health['requests'][0]['severity']??'')==='stuck');
mrhCheck('routing-blocked unanswered request surfaced',($health['routing_blocked_count']??null)===1 && !empty($health['requests'][0]['routing_blocked']));
$first=null;foreach($health['requests'] as $request){if(($request['conversation_id']??0)===1){$first=$request;break;}}
mrhCheck('eligible working managers normalized',is_array($first) && ($first['eligible_working_manager_ids']??[])===[4,5] && ($first['eligible_working_manager_count']??0)===2 && empty($first['routing_blocked']));

$healthy=ManagerResponseHealth::evaluate([
    ['conversation_id'=>9,'status'=>'waiting_manager','wait_seconds'=>89,'first_reply_at'=>null,'eligible_working_manager_ids'=>[4]],
],90,600);
mrhCheck('sub-warning wait remains healthy',($healthy['ok']??false)===true && ($healthy['overdue_count']??-1)===0);

require_once dirname(__DIR__).'/services/ManagerDeliveryStateService.php';
require_once __DIR__.'/fixtures/regional_access_schema.php';

final class ManagerResponseHealthFixturePdo extends PDO
{
    public int $rosterReads=0;
    public int $accessReads=0;

    public function query(string $query,?int $fetchMode=null,mixed ...$fetchModeArgs): PDOStatement|false
    {
        if(str_starts_with($query,'SELECT id FROM managers WHERE is_active=1 AND is_working=1'))++$this->rosterReads;
        // Adapt only the MySQL clock expression to the seeded SQLite age.
        $query=str_replace('TIMESTAMPDIFF(SECOND,r.manager_request_at,NOW())','c.fixture_age',$query);
        return $fetchMode===null?parent::query($query):parent::query($query,$fetchMode,...$fetchModeArgs);
    }

    public function prepare(string $query,array $options=[]): PDOStatement|false
    {
        if(str_starts_with($query,'SELECT 1 FROM manager_projects mp JOIN projects p'))++$this->accessReads;
        return parent::prepare($query,$options);
    }
}

$pdo=new ManagerResponseHealthFixturePdo('sqlite::memory:',null,null,[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
]);
(new ReflectionProperty(ConversationDb::class,'pdo'))->setValue(null,$pdo);
$pdo->exec(<<<'SQL'
CREATE TABLE conversations (id INTEGER PRIMARY KEY,project_key TEXT,source_id INTEGER,channel TEXT,status TEXT,manager_id INTEGER,started_at TEXT,last_message_at TEXT,fixture_age INTEGER);
CREATE TABLE conversation_events (id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,created_at TEXT,payload_json TEXT,actor_type TEXT);
CREATE TABLE messages (conversation_id INTEGER,direction TEXT,sender_type TEXT,created_at TEXT);
CREATE TABLE managers (id INTEGER PRIMARY KEY,login TEXT,display_name TEXT,role TEXT,email TEXT,is_active INTEGER,is_working INTEGER);
CREATE TABLE projects (id INTEGER PRIMARY KEY,project_key TEXT,display_name TEXT,is_active INTEGER);
CREATE TABLE manager_projects (manager_id INTEGER,project_id INTEGER);
INSERT INTO managers VALUES (4,'admin','Admin','admin',NULL,1,1),(5,'no-grant','No grant','admin',NULL,1,1),
    (6,'off-shift','Off shift','admin',NULL,1,0),(7,'inactive','Inactive','admin',NULL,0,1);
INSERT INTO manager_projects VALUES (4,1),(6,1),(7,1);
INSERT INTO messages VALUES (4,'outbound','manager','2026-08-25 10:01:00');
INSERT INTO conversation_events VALUES (10,5,'manager_message_failed','2026-08-25 10:01:00','{"category":"suspended"}','manager');
SQL);
regionalAccessFixtureSchema($pdo);
$project=ProjectConfig::projectId();
$projectName=(string)ProjectConfig::get('brand.name',$project);
$pdo->prepare('INSERT INTO projects VALUES (1,?,?,1)')->execute([$project,$projectName!==''?$projectName:$project]);
ProjectAccessService::initializeReadOnly();
$insertConversation=$pdo->prepare('INSERT INTO conversations VALUES (?,?,NULL,?,?,?,?,?,?)');
$insertEvent=$pdo->prepare("INSERT INTO conversation_events VALUES (?,?,'waiting_manager',?,NULL,'system')");
foreach($rows as &$row){
    $id=$row['conversation_id'];
    $row['project_key']=$id===3?'outside-grants':$project;
    if($id<3)$row['eligible_working_manager_ids']=[4];
    $requestAt=$row['manager_request_at'];
    $insertConversation->execute([$id,$row['project_key'],$row['channel'],$row['status'],$row['manager_id'],$requestAt,$requestAt,$row['wait_seconds']]);
    $insertEvent->execute([$id,$id,$requestAt]);
}
unset($row);
$firstReplyIds=null;
$collected=ManagerResponseHealth::collect($pdo,90,600,$firstReplyIds);
mrhCheck('collection includes other projects and excludes answered and suspended IDs',$firstReplyIds===[3,2,1]);
mrhCheck('collection preserves full SLA output and per-conversation authorization',$collected===ManagerResponseHealth::evaluate($rows));
printf("MANAGER_RESPONSE_HEALTH_READS rows=%d roster=%d access=%d\n",count($rows),$pdo->rosterReads,$pdo->accessReads);
mrhCheck('one roster read for the whole collection',$pdo->rosterReads===1);
mrhCheck('answered and suspended rows skip authorization',$pdo->accessReads===6);

$pdo->exec("UPDATE conversations SET status='closed' WHERE id IN (1,2,3)");
$pdo->rosterReads=$pdo->accessReads=0;
mrhCheck('an available empty set replaces the previous reconciliation IDs',
    ManagerResponseHealth::collect($pdo,90,600,$firstReplyIds)['pending_count']===0 && $firstReplyIds===[]);
mrhCheck('no roster or access reads when all requests are excluded',$pdo->rosterReads===0&&$pdo->accessReads===0);

$pdo->exec("UPDATE conversations SET status='waiting_manager' WHERE id IN (1,2)");
$pdo->exec('UPDATE managers SET is_working=0');
$pdo->rosterReads=$pdo->accessReads=0;
$unstaffed=ManagerResponseHealth::collect($pdo);
mrhCheck('empty roster is read once and preserves blocked counts',$pdo->rosterReads===1&&$pdo->accessReads===0&&$unstaffed['routing_blocked_count']===2);

foreach (range(11,45) as $id) {
    $insertConversation->execute([$id,$project,'telegram','waiting_manager',null,$requestAt,$requestAt,1000+$id]);
    $insertEvent->execute([$id,$id,$requestAt]);
}
$pdo->rosterReads=0;
$many=ManagerResponseHealth::collect($pdo,90,600,$firstReplyIds);
mrhCheck('all 37 first-reply IDs reach reconciliation before the 30-request sample limit',
    $firstReplyIds===[...range(45,11),2,1] && $many['pending_count']===37 && $pdo->rosterReads===1);
mrhCheck('the response report retains its exact shape and only the 30 oldest requests',
    array_keys($many)===['ok','warning_after_seconds','stuck_after_seconds','pending_count','overdue_count',
        'stuck_count','oldest_wait_seconds','routing_blocked_count','requests']
    && array_column($many['requests'],'conversation_id')===range(45,16));

$unavailable=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$readFailed=false;
try {
    ManagerResponseHealth::collect($unavailable,firstReplyIds:$firstReplyIds);
} catch (PDOException) {
    $readFailed=true;
}
mrhCheck('an unavailable read leaves no stale private IDs and still reports its failure',
    $readFailed && $firstReplyIds===null);

echo "\n--------------------------\nTOTAL ".($passed+$failed)." | PASS {$passed} | FAIL {$failed}\n";
exit($failed?1:0);

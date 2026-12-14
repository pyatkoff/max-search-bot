<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/services/ProjectConfig.php';
require_once dirname(__DIR__).'/services/ConversationRecordClock.php';
require_once dirname(__DIR__).'/services/ManagerGhostTextTelemetry.php';
ProjectConfig::resetForTests(['id'=>'anytour','brand'=>['name'=>'Test']]);
function expectGhost(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
$pdo=new PDO('sqlite::memory:');
$pdo->exec("CREATE TABLE conversations(id INTEGER PRIMARY KEY,project_key TEXT,is_test INTEGER);
    INSERT INTO conversations VALUES (1,'anytour',0),(2,'anytour',0),(3,'anytour',1),(4,'foreign',0);
    CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,actor_id INTEGER,
        event_type TEXT,actor_type TEXT,payload_json TEXT);
    CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,sender_type TEXT,metadata_json TEXT);
    CREATE TABLE manager_prepared_replies(job_id TEXT PRIMARY KEY,conversation_id INTEGER,latest_message_id INTEGER,project_key TEXT);
    CREATE TABLE manager_ghost_trigger_latency(job_id TEXT,trigger_attempt_ms INTEGER,ready_ms INTEGER,
        has_draft INTEGER,incoming_message_id INTEGER);");
$from=time()-10000;
$until=$from+60;
$job=static fn(int $i):string=>ManagerPreparedReplyService::AUTOMATIC_JOB_PREFIX.substr(hash('sha256','job'.$i),12);
$event=static function(int $jobNo,int $actor,string $type,int $offset,int $cid=1)use($pdo,$job,$from):void{
    $payload=ConversationRecordClock::stamp(['job_id'=>$job($jobNo)],$from+$offset);
    $pdo->prepare("INSERT INTO conversation_events VALUES(NULL,?,?,?,'manager',?)")
        ->execute([$cid,$actor,'manager_ghost_'.$type,json_encode($payload)]);
};
$read=static fn():array=>ManagerGhostTextTelemetry::stats($pdo,$from,$until);
$event(1,1,'shown',10);
$event(2,1,'shown',11);
$event(3,1,'shown',12);
$event(3,1,'accepted',13);
$event(1,1,'shown',14);
$event(2,2,'accepted',60);
$event(2,1,'accepted',62,2);
$event(1,1,'edited',63);
$event(3,1,'edited',64);
$event(1,1,'accepted',3900);
$event(1,1,'accepted',3901);
$event(4,1,'shown',80);
$event(4,1,'accepted',81);
$event(4,1,'shown',5,3);
$event(4,1,'shown',5,4);
$stats=$read();
expectGhost($stats['shown_cohort']['accepted']===1&&$stats['shown_cohort']['edited']===0,'window metrics changed');
$follow=$stats['shown_followup']??[];
expectGhost(($follow['shown']??null)===3&&$follow['accepted']===2&&$follow['edited']===1
    &&$follow['accepted_after_window']===1&&$follow['edited_after_window']===1,'cross-window same actor/job/dialogue');
$event(1,1,'edited',3902);
expectGhost($read()['shown_followup']['edited']===2,'second late edit');
foreach([1,4,5,6,7,8] as $i){
    $pdo->prepare("INSERT INTO messages VALUES(?,?,'customer',NULL)")->execute([$i*10,$i<=4?1:2]);
    $pdo->prepare("INSERT INTO manager_prepared_replies VALUES(?,?,?,'anytour')")->execute([$job($i),$i<=4?1:2,$i*10]);
    $pdo->prepare("INSERT INTO manager_ghost_trigger_latency VALUES(?,?,?,1,?)")
        ->execute([$job($i),$from*1000,($from+4)*1000,$i*10]);
}
foreach([5=>[1,'manager'],6=>[4,'customer'],7=>[20,'customer']] as $i=>[$seconds,$type]){
    $pdo->prepare("INSERT INTO messages VALUES(?,2,?,?)")
        ->execute([$i*10+1,$type,json_encode(ConversationRecordClock::stamp([],$from+$seconds))]);
}
$stats=$read();
$ready=$stats['ready_followup'];
expectGhost($ready['ready']===6&&$ready['shown']===2&&$ready['shown_after_window']===1,'late impression');
expectGhost($ready['without_shown']===4&&$ready['next_message']['before_ready']['manager']===1
    &&$ready['next_message']['after_ready']['customer']===1
    &&$ready['next_message']['order_unknown']['customer']===1&&$ready['no_later_message']===1,'next message observations');
expectGhost(!str_contains(json_encode($stats),$job(1)),'private job ID leaked');
$pdo->exec('DROP TABLE manager_ghost_trigger_latency');
expectGhost($read()['ready_followup']===null&&$read()['shown_followup']['accepted']===2,'optional trace unavailable');
for($i=0;$i<2001;$i++)$event(8,1,'shown',65);
expectGhost($read()['shown_followup']===null&&$read()['complete']===true,'late truncation independent');
for($i=0;$i<2001;$i++)$event(8,1,'shown',55);
expectGhost($read()['shown_followup']===null&&$read()['complete']===false,'window truncation');
echo "GHOST_FOLLOWUP_OK\n";

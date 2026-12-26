<?php
declare(strict_types=1);
require_once __DIR__.'/fixtures/manager_reply_queue_fixture.php';
final class ReplyQueueTracePdo extends PDO
{
    public array $preparedSql=[];
    public function prepare(string $query,array $options=[]): PDOStatement|false
    {
        $this->preparedSql[]=$query;return parent::prepare($query,$options);
    }
}
$pdo=new ReplyQueueTracePdo('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);replyQueueFixture($pdo);
$passed=0;$now=time();
function rqCheck(string $name,bool $ok): void {global$passed;if(!$ok)throw new RuntimeException('FAIL '.$name);$passed++;echo 'PASS '.$name."\n";}
function rqView(int $actor=7,int $cid=101): array {$r=ManagerReplyQueueService::snapshot($actor,$cid);if(!$r['ok'])throw new RuntimeException('Unexpected snapshot refusal');return$r['reply_queue'];}
function rqResolve(string $op,?array $input=null,int $actor=7,int $cid=101): array {return ManagerReplyQueueService::mutate($actor,$cid,'resolve',$input??replyQueueInput(rqView($actor,$cid),$op));}
function rqProtected(PDO $pdo): array {$out=[];foreach(['managers','manager_projects','conversations','manager_conversation_reads'] as $t)$out[$t]=$pdo->query('SELECT * FROM '.$t.' ORDER BY 1,2')->fetchAll();return$out;}
function rqManualCoverage(PDO $pdo,int $id): bool
{
    $covered=ManagerReplyQueueService::manualRequestCoveredSql('c',false);
    $q=$pdo->prepare("SELECT $covered FROM conversations c WHERE c.id=?");
    $q->execute([$id]);
    return (bool)$q->fetchColumn();
}

replyQueueMessage($pdo,1,101,'inbound','customer',$now-600);
$request=replyQueueRequest($pdo,101,$now-300);$protected=rqProtected($pdo);$view=rqView();
rqCheck('initial wait starts at actual handoff, not earlier bot collection',$view['needed']&&$view['waiting_since_unix']===$now-300&&$view['customer_message_id']===1&&$view['request_event_id']===$request);
rqCheck('an unanswered handoff has no manual coverage',!rqManualCoverage($pdo,101));
rqCheck('same conversation queue context is bound to the current actor',$view['context']!==rqView(9)['context']);
$roleInput=replyQueueInput($view,'role-context-00000001');$roleEvents=(int)$pdo->query('SELECT COUNT(*) FROM conversation_events')->fetchColumn();
$pdo->exec("UPDATE managers SET role='admin' WHERE id=7");$roleView=rqView();
rqCheck('actor role change refreshes context without advancing the queue version or frontiers',$roleView['context']!==$view['context']&&$roleView['version']===$view['version']&&$roleView['customer_message_id']===$view['customer_message_id']&&$roleView['request_event_id']===$view['request_event_id']);
rqCheck('old role context cannot authorize a fresh decision even when current access remains',ManagerReplyQueueService::mutate(7,101,'resolve',$roleInput)['error']==='context_changed'&&(int)$pdo->query('SELECT COUNT(*) FROM conversation_events')->fetchColumn()===$roleEvents&&(int)$pdo->query('SELECT COUNT(*) FROM manager_reply_queue_operations')->fetchColumn()===0);
$pdo->exec("UPDATE managers SET role='manager' WHERE id=7");
$firstInput=replyQueueInput($view,'resolve-synthetic-0001');$first=rqResolve('resolve-synthetic-0001',$firstInput);
rqCheck('explicit decision clears only reply work and records actor plus two typed frontiers',!$first['reply_queue']['needed']&&$first['reply_queue']['resolution']['actor_id']===7&&$first['reply_queue']['resolution']['through_message_id']===1&&$first['reply_queue']['resolution']['through_request_event_id']===$request);
rqCheck('the current manual decision covers this handoff',rqManualCoverage($pdo,101));
rqCheck('read lifecycle assignment and shift remain unchanged',rqProtected($pdo)===$protected);
$events=(int)$pdo->query('SELECT COUNT(*) FROM conversation_events')->fetchColumn();$repeat=rqResolve('resolve-synthetic-0001',$firstInput);
rqCheck('same immutable command replays one receipt without another event',$repeat['saved_version']===$first['saved_version']&&(int)$pdo->query('SELECT COUNT(*) FROM conversation_events')->fetchColumn()===$events);
$changed=$firstInput;$changed['through_message_id']=0;
rqCheck('same operation cannot change its payload',rqResolve('resolve-synthetic-0001',$changed)['error']==='operation_mismatch');
$undo=['operation_id'=>'undo-synthetic-0001','context'=>$first['reply_queue']['context'],'expected_version'=>$first['reply_queue']['version'],'resolution_actor_id'=>7,'resolution_operation_id'=>'resolve-synthetic-0001'];
$undone=ManagerReplyQueueService::mutate(7,101,'undo',$undo);
rqCheck('undo restores the same wait and its original clock',$undone['reply_queue']['needed']&&$undone['reply_queue']['waiting_since_unix']===$now-300&&$undone['reply_queue']['resolution']===null);
rqCheck('undo clears coverage even though the earlier decision remains stored',!rqManualCoverage($pdo,101));
$second=rqResolve('resolve-synthetic-0002');replyQueueMessage($pdo,2,101,'inbound','customer',$now-120);$view=rqView();
rqCheck('new question automatically begins a new waiting cycle',$view['needed']&&$view['waiting_since_unix']===$now-120);
rqCheck('the previous handoff remains covered independently of the new question',rqManualCoverage($pdo,101));
$staleInput=replyQueueInput($view,'resolve-synthetic-0003');replyQueueMessage($pdo,3,101,'inbound','customer',$now-60);
rqCheck('another unanswered message never resets the elapsed wait',rqView()['waiting_since_unix']===$now-120);
$partial=rqResolve('resolve-synthetic-0003',$staleInput);
rqCheck('late incoming before decision stays pending above captured cutoff',$partial['reply_queue']['needed']&&$partial['reply_queue']['waiting_since_unix']===$now-60);
$staleUndo=$undo;$staleUndo['operation_id']='undo-synthetic-stale';
rqCheck('stale undo cannot replace a newer decision',ManagerReplyQueueService::mutate(7,101,'undo',$staleUndo)['error']==='conflict');

$pdo->preparedSql=[];$boundary=ManagerReplyQueueService::captureSendBoundary(101);$sendSql=$pdo->preparedSql;
rqCheck('send capture reads only its two required frontiers with one reference per table',count($sendSql)===1&&preg_match_all('/\bFROM\s+messages\b/i',$sendSql[0])===1&&preg_match_all('/\bFROM\s+conversation_events\b/i',$sendSql[0])===1&&$boundary===['version'=>1,'customer_message_id'=>3,'request_event_id'=>$request]);
replyQueueMessage($pdo,4,101,'inbound','customer',$now-30);
replyQueueMessage($pdo,5,101,'outbound','manager',$now-20,[ManagerReplyQueueService::SEND_BOUNDARY=>$boundary]);
rqCheck('question arriving during successful send remains unanswered despite its lower INSERT ID',rqView()['needed']&&rqView()['waiting_since_unix']===$now-30);
$boundary=ManagerReplyQueueService::captureSendBoundary(101);replyQueueMessage($pdo,6,101,'outbound','manager',$now-15,[ManagerReplyQueueService::SEND_BOUNDARY=>$boundary]);
rqCheck('successful reply resolves its captured cycle',!rqView()['needed']);
replyQueueMessage($pdo,7,101,'inbound','customer',$now-10);
rqCheck('subsequent incoming starts a fresh timer',rqView()['waiting_since_unix']===$now-10);
replyQueueMessage($pdo,8,101,'outbound','ai',$now-9);replyQueueMessage($pdo,9,101,'outbound','system',$now-8);replyQueueMessage($pdo,10,101,'inbound','customer',$now-7,['type'=>'callback']);
rqCheck('bot output system output callbacks and absent failed-send rows do not resolve or restart wait',rqView()['waiting_since_unix']===$now-10);
$resolved=rqResolve('resolve-synthetic-0004');
rqCheck('ordinary read operation is genuinely read-only',ManagerReplyQueueService::operation(7,101,'resolve-synthetic-0004')['found']&&rqProtected($pdo)===$protected);
rqCheck('unknown operation is not an acknowledgement',ManagerReplyQueueService::operation(7,101,'not-arrived-000000000')['found']===false);

$pdo->exec("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=102");replyQueueRequest($pdo,102,$now-45);
$empty=rqView(9,102);rqCheck('admin can settle a first handoff with zero genuine customer rows',$empty['customer_message_id']===0&&$empty['needed']&&$empty['can_resolve']&&$empty['waiting_since_unix']===$now-45);
rqCheck('unassigned ordinary viewer cannot mutate queue',!rqView(7,102)['can_resolve']&&ManagerReplyQueueService::mutate(7,102,'resolve',replyQueueInput(rqView(7,102),'unassigned-000000001'))['error']==='forbidden');
$zero=rqResolve('zero-inbound-00000001',replyQueueInput($empty,'zero-inbound-00000001'),9,102);
rqCheck('request-event cutoff settles empty handoff without technical close',!$zero['reply_queue']['needed']&&$pdo->query('SELECT status FROM conversations WHERE id=102')->fetchColumn()==='waiting_manager');
rqCheck('an unassigned handoff can be manually covered',rqManualCoverage($pdo,102));
replyQueueRequest($pdo,102,$now-4);rqCheck('a distinct later handoff cannot be covered by an old decision',rqView(9,102)['needed']);
rqCheck('a distinct later handoff exceeds the old coverage frontier',!rqManualCoverage($pdo,102));

$pdo->exec("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=103");replyQueueMessage($pdo,30,103,'outbound','manager',$now-600,[],'Historical answer before the uncaptured handoff');
$legacyWaiting=rqView(9,103);rqCheck('missing historical handoff event never drops waiting even with an old manager reply',$legacyWaiting['needed']&&$legacyWaiting['customer_message_id']===0&&$legacyWaiting['request_event_id']===0&&$legacyWaiting['waiting_since_unix']===null);
rqCheck('an old outbound and two zero frontiers do not prove manual coverage',!rqManualCoverage($pdo,103));
$legacyZero=rqResolve('legacy-zero-00000001',replyQueueInput($legacyWaiting,'legacy-zero-00000001'),9,103);
rqCheck('a current decision covers legacy waiting without an event',rqManualCoverage($pdo,103));
rqCheck('explicit zero frontier resolves only validated legacy waiting',!$legacyZero['reply_queue']['needed']);
$undoZero=['operation_id'=>'undo-legacy-zero-001','context'=>$legacyZero['reply_queue']['context'],'expected_version'=>$legacyZero['reply_queue']['version'],'resolution_actor_id'=>9,'resolution_operation_id'=>'legacy-zero-00000001'];
rqCheck('undo zero frontier restores its honest unknown wait',ManagerReplyQueueService::mutate(9,103,'undo',$undoZero)['reply_queue']['needed']&&rqView(9,103)['wait_age_seconds']===null);
rqCheck('undo clears the legacy diagnostic despite the undo operation ID',!rqManualCoverage($pdo,103));
$lateZero=replyQueueInput(rqView(9,103),'legacy-zero-00000002');replyQueueMessage($pdo,31,103,'inbound','customer',$now-3);$lateResolved=rqResolve('legacy-zero-00000002',$lateZero,9,103);
rqCheck('new genuine incoming before legacy zero decision remains pending above that snapshot',$lateResolved['reply_queue']['needed']&&$lateResolved['reply_queue']['waiting_since_unix']===$now-3);

foreach([[8,101],[7,104],[7,105],[10,101]] as [$actor,$cid])rqCheck('fresh access rejects foreign project source assignment or inactive actor',ManagerReplyQueueService::mutate($actor,$cid,'resolve',$firstInput)['error']==='forbidden');
$adminInput=replyQueueInput(rqView(9,101),'admin-change-00000001');$admin=rqResolve('admin-change-00000001',$adminInput,9);$eventCount=(int)$pdo->query('SELECT COUNT(*) FROM conversation_events')->fetchColumn();
$pdo->exec('UPDATE conversations SET manager_id=8 WHERE id=101');
rqCheck('fresh ordinary admin access can reconcile saved receipt after assignment changes',ManagerReplyQueueService::operation(9,101,'admin-change-00000001')['found']);
$replayed=rqResolve('admin-change-00000001',$adminInput,9);
rqCheck('explicit same-operation retry reads its receipt before stale context checks',$replayed['saved_version']===$admin['saved_version']&&(int)$pdo->query('SELECT COUNT(*) FROM conversation_events')->fetchColumn()===$eventCount);
$pdo->exec('UPDATE conversations SET manager_id=7 WHERE id=101');
replyQueueMessage($pdo,11,101,'inbound','customer',$now-2,null);
$legacy=rqView();rqCheck('historical bare time is not silently declared UTC',$legacy['needed']&&$legacy['waiting_since_unix']===null&&$legacy['wait_age_seconds']===null&&!$legacy['wait_time_known']);
$invalid=replyQueueInput($legacy,'foreign-cutoff-000001');$invalid['through_message_id']=999;
rqCheck('foreign missing or synthetic frontier cannot resolve a question',rqResolve('foreign-cutoff-000001',$invalid)['error']==='invalid_request');
rqCheck('pure decoration never falls back to legacy raw waiting age',ManagerReplyQueueService::decorate([['reply_wait_started_unix'=>null,'wait_age_seconds'=>999]],$now)[0]['reply_wait_age_seconds']===null);
replyQueueMessage($pdo,12,101,'outbound','manager',$now-1,[ManagerReplyQueueService::SEND_BOUNDARY=>['version'=>0,'customer_message_id'=>0,'request_event_id'=>0]]);
rqCheck('new unbound mirror never inherits legacy ID-based acknowledgement',rqView()['needed']);
rqCheck('snapshot exposes actual outgoing and event frontiers for late-response fencing',rqView()['manager_message_id']===12&&rqView()['queue_event_id']>=$request);

// Execute the real bounded Waiting/count queries, not a duplicate client sort.
$pdo->exec("UPDATE conversations SET status='closed';INSERT INTO conversations(id,customer_id,project_key,source_id,channel,status,manager_id) VALUES(201,1,'anytour',1,'telegram','manager',7),(202,1,'anytour',1,'telegram','manager',7),(203,1,'anytour',1,'telegram','manager',7)");
$r201=replyQueueRequest($pdo,201,$now-9000);$r202=replyQueueRequest($pdo,202,$now-1000);
replyQueueMessage($pdo,20,201,'outbound','manager',$now-600,[ManagerReplyQueueService::SEND_BOUNDARY=>['version'=>1,'customer_message_id'=>0,'request_event_id'=>$r201]]);
replyQueueMessage($pdo,21,201,'inbound','customer',$now-10);
replyQueueMessage($pdo,22,202,'outbound','manager',$now-500,[ManagerReplyQueueService::SEND_BOUNDARY=>['version'=>1,'customer_message_id'=>0,'request_event_id'=>$r202]]);
replyQueueMessage($pdo,23,202,'inbound','customer',$now-100);
replyQueueMessage($pdo,24,203,'inbound','customer',$now-200,null);
$ordered=ManagerConversationService::queueCountRows(7,'waiting','anytour');
rqCheck('Waiting ranks recurring current cycles before LIMIT rather than older handoff dates',array_map('intval',array_column($ordered,'id'))===[202,201,203]);
rqCheck('unknown clock has its own deterministic position instead of a fake age',$ordered[2]['reply_wait_started_unix']===null);
require_once dirname(__DIR__).'/services/ManagerQueueProjectionService.php';
$counts=ManagerQueueProjectionService::counts(7,'anytour');rqResolve('ordered-resolve-00001',null,7,201);$after=ManagerQueueProjectionService::counts(7,'anytour');
rqCheck('operational Waiting shrinks after resolution while all-assigned Mine and unread stay unchanged',$counts['waiting']['count']===3&&$after['waiting']['count']===2&&$counts['mine']['count']===3&&$after['mine']['count']===3&&$counts['notification_unread']===$after['notification_unread']&&$counts['mine']['unread']===$after['mine']['unread']);
$pdo->exec("INSERT INTO conversations(id,customer_id,project_key,source_id,channel,status,manager_id) VALUES(204,1,'anytour',1,'telegram','manager',7)");
rqCheck('a conversation without an actual incoming message has no pending customer reply',!rqView(7,204)['needed']);
replyQueueMessage($pdo,40,204,'inbound','customer',$now-90);
replyQueueMessage($pdo,41,204,'inbound','customer',$now-80);
replyQueueMessage($pdo,42,204,'outbound','manager',$now-70,[ManagerReplyQueueService::SEND_BOUNDARY=>['version'=>1,'customer_message_id'=>40]]);
replyQueueMessage($pdo,43,204,'inbound','customer',$now-60,['type'=>'callback']);
rqCheck('latest genuine inbound above the recorded send boundary keeps its original wait',rqView(7,204)['waiting_since_unix']===$now-80);
replyQueueMessage($pdo,44,204,'outbound','manager',$now-50,[ManagerReplyQueueService::SEND_BOUNDARY=>['version'=>1,'customer_message_id'=>41]]);
replyQueueMessage($pdo,45,204,'inbound','customer',$now-40,['type'=>'bot_started']);
rqCheck('newer callback or start cannot reopen an answered human message',!rqView(7,204)['needed']);
$neededSql=ManagerReplyQueueService::neededSql('c',false);
rqCheck('historical incoming rows cannot reevaluate the reply boundary inside the lookup',
    str_contains($neededSql,'SELECT ri.id FROM messages ri')
    &&str_contains($neededSql,'ORDER BY ri.id DESC LIMIT 1)>')
    &&!str_contains($neededSql,'AND ri.id>'));
$pdo->exec("INSERT INTO conversations(id,customer_id,project_key,source_id,channel,status,manager_id) VALUES(205,1,'anytour',1,'telegram','manager',7)");
rqCheck('empty manual and sent boundaries leave an empty conversation resolved',!rqView(7,205)['needed']);
replyQueueMessage($pdo,100,205,'inbound','customer',$now-40);
$firstRequest=replyQueueRequest($pdo,205,$now-35);
rqCheck('an unresolved handoff uses its recorded request time',rqView(7,205)['waiting_since_unix']===$now-35);
rqResolve('resolve-frontier-0001',null,7,205);
$sendBoundary=static function(int $message,int $request):array {
    return [ManagerReplyQueueService::SEND_BOUNDARY=>['version'=>1,'customer_message_id'=>$message,'request_event_id'=>$request]];
};
replyQueueMessage($pdo,101,205,'outbound','manager',$now-30,$sendBoundary(0,0));
rqCheck('the greater manual cutoffs cover the question and request',!rqView(7,205)['needed']);
replyQueueMessage($pdo,102,205,'outbound','manager',$now-25,$sendBoundary(100,$firstRequest));
rqCheck('equal manual and sent cutoffs retain the resolution',!rqView(7,205)['needed']);
replyQueueMessage($pdo,103,205,'inbound','customer',$now-20);
$secondRequest=replyQueueRequest($pdo,205,$now-15);
rqCheck('a newer request is beyond both cutoffs',rqView(7,205)['waiting_since_unix']===$now-15);
replyQueueMessage($pdo,104,205,'outbound','manager',$now-10,$sendBoundary(103,$secondRequest));
rqCheck('the greater sent cutoffs cover the new question and request',!rqView(7,205)['needed']);
rqCheck('a sent reply alone is not manual coverage of the newer handoff',!rqManualCoverage($pdo,205));

$plan=$pdo->query('EXPLAIN QUERY PLAN SELECT '.$neededSql.' FROM conversations c WHERE c.id=205')->fetchAll();
$sentReads=array_filter(array_column($plan,'detail'),static fn(string $step):bool=>preg_match('/\b(?:SCAN|SEARCH) ro\b/',$step)===1);
rqCheck('the query plan reads sent history once for each of the two distinct boundaries',count($sentReads)===2);
echo 'TOTAL '.$passed.' | PASS '.$passed." | FAIL 0\n";

<?php
declare(strict_types=1);

function preparedReplyGhostEvents(): void
{
    require_once dirname(__DIR__,2).'/services/ManagerGhostTextTelemetry.php';
    require_once dirname(__DIR__,2).'/services/Manager3ConversationSnapshot.php';
    $pdo=preparedReplyFixture();
    $pdo->mutate("ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40) DEFAULT NULL;
        ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
        ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32)");
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        $pdo->mutate('ALTER TABLE conversation_events MODIFY id INTEGER NOT NULL AUTO_INCREMENT');
    }
    $draft='Из какого города планируете вылет?';
    $job=ManagerAutomaticDraftService::request(101,2);
    $run=ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>'clarify','draft'=>$draft]);
    $row=$pdo->query("SELECT * FROM manager_prepared_replies WHERE status='ready'")->fetch();
    $id=$row['ghost_id']??null;
    preparedReplyCheck('generated binds one immutable Ghost version to the saved automatic text',
        $run['state']==='ready'&&is_string($id)&&$id!==$job&&strlen($id)===64
        &&$id===hash('sha256','ghost:v1:'.$job.':'.$row['proposal_sha256'])&&isset($row['prepared_at']));
    $m2=ManagerAutomaticDraftService::suggestion(101,1,2);
    $m3=Manager3ConversationSnapshot::read(101,static fn():int=>1);
    $observer=Manager3ConversationSnapshot::read(101,static fn():int=>2);
    preparedReplyCheck('only the owner gets the same public version in both cabinets; loading never logs an impression',
        ($m2['ghost_id']??null)===$id&&($m3['ghost_audit']['ghost_id']??null)===$id
        &&isset($observer['ghost_audit']['draft'])&&!isset($observer['ghost_audit']['ghost_id'])
        &&!str_contains(json_encode([$m2,$m3,$observer],JSON_THROW_ON_ERROR),$job)
        &&(int)$pdo->query('SELECT COUNT(*) FROM conversation_events')->fetchColumn()===0);
    $pdo->guard=false;
    $record=static fn(string $event,string $cabinet='manager2')=>ManagerGhostTextTelemetry::record(101,1,2,$event,$id,$cabinet);
    preparedReplyCheck('unknown version, wrong cabinet, nonowner and acceptance before display leave no history',
        !ManagerGhostTextTelemetry::record(101,1,2,'shown',$job,'manager2')
        &&!ManagerGhostTextTelemetry::record(101,2,2,'shown',$id,'manager3')
        &&!ManagerGhostTextTelemetry::record(101,1,2,'shown',null,'manager3')
        &&!$record('shown','manager4')&&!$record('generated')&&!$record('sent_diff')&&!$record('accepted')
        &&(int)$pdo->query('SELECT COUNT(*) FROM conversation_events')->fetchColumn()===0);
    preparedReplyCheck('both cabinets can display a version; acceptance cannot cross a cabinet boundary',
        ManagerGhostTextTelemetry::record(101,1,2,'shown',$id,'manager2',60000)&&$record('shown')&&!$record('accepted','manager3')
        &&$record('shown','manager3')&&$record('accepted','manager3')&&$record('accepted','manager3')
        &&!$record('edited','manager3'));
    $logs=$pdo->query('SELECT payload_json FROM conversation_events ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    $values=array_map(static fn(string $json)=>json_decode($json,true,16,JSON_THROW_ON_ERROR),$logs);
    preparedReplyCheck('only the first impression retains the optional foreground duration',
        array_column($values,'foreground_ms')===[60000]);
    preparedReplyCheck('idempotent impressions and clicks carry no message text',
        array_column($values,'cabinet')===['manager2','manager3','manager3']
        &&array_column($values,'ghost_id')===[$id,$id,$id]
        &&!str_contains(json_encode($values,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$draft));
    $pdo->exec("INSERT INTO messages VALUES(3,101,'inbound','customer','Из Москвы','".gmdate('Y-m-d H:i:s')."','telegram',NULL,'synthetic','new')");
    preparedReplyCheck('a late acceptance on a superseded question never attaches to the next version',!$record('accepted'));
    $pdo->guard=true;
    $next=ManagerAutomaticDraftService::request(101,3);
    $none=ManagerAutomaticDraftService::run($next,true,static fn()=>['next_action'=>'check_offer','draft'=>null]);
    preparedReplyCheck('automatic decisions without text do not count as generated',
        $none['state']==='ready'&&(int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_replies WHERE ghost_id IS NOT NULL')->fetchColumn()===1);
}

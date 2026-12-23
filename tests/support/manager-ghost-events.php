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
    ProjectAccessService::initializeReadOnly();
    $pdo->guard=false;
    $observe=static fn(int $owner,int $mid,?int $ms)=>ManagerGhostTextTelemetry::record(101,$owner,$mid,'observed',null,'manager2',$ms);
    $pdo->exec('UPDATE conversations SET closed_at=CURRENT_TIMESTAMP');
    preparedReplyCheck('an inconsistent closed conversation cannot claim presence',
        !ManagerGhostTextTelemetry::record(101,1,2,'observed',null,'manager3',100)&&!$observe(1,2,100));
    $pdo->exec('UPDATE conversations SET closed_at=NULL');
    preparedReplyCheck('only focused owners can report the current input before a job exists',
        !$observe(2,2,100)&&!$observe(1,1,100)&&!$observe(1,2,null)&&!$observe(1,2,60001)
        &&$observe(1,2,800)&&$observe(1,2,2000)
        &&(int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE event_type='manager_ghost_observed'")->fetchColumn()===1);
    $pdo->exec('DELETE FROM conversation_events');
    $pdo->guard=true;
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
    $diagnostic=static fn(string $event,?int $active=null,?string $reason=null,?int $ms=null)=>
        ManagerGhostTextTelemetry::record(101,1,2,$event,$id,'manager2',$active,$reason,$ms);
    preparedReplyCheck('diagnostics require current version, bounded clocks and finite codes',
        !ManagerGhostTextTelemetry::record(101,1,2,'received')
        &&!ManagerGhostTextTelemetry::record(101,2,2,'received',$id,'manager3')
        &&!ManagerGhostTextTelemetry::record(101,1,2,'visible',$job,'manager3')
        &&!$diagnostic('observed',50)&&!$diagnostic('blocked')&&!$diagnostic('blocked',null,'PRIVATE_REASON')
        &&!$diagnostic('received',-1)&&!$diagnostic('visible',null,null,3600001)
        &&!$diagnostic('blocked',null,'disabled')&&!$diagnostic('shown',null,'typing')&&!$diagnostic('received',null,null,0)
        &&(int)$pdo->query('SELECT COUNT(*) FROM conversation_events')->fetchColumn()===0);
    preparedReplyCheck('first receipt, obstruction and unconfirmed visibility do not authorize a click',
        $diagnostic('received',250)&&$diagnostic('received',1250)
        &&$diagnostic('blocked',null,'typing')&&$diagnostic('blocked',null,'covered')
        &&$diagnostic('visible',null,null,40)&&!$record('accepted')
        &&(int)$pdo->query('SELECT COUNT(*) FROM conversation_events')->fetchColumn()===3);
    $stages=array_map(static fn($v)=>json_decode($v,true,16,JSON_THROW_ON_ERROR),
        $pdo->query('SELECT payload_json FROM conversation_events ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    preparedReplyCheck('first diagnostic evidence has no text and never restamps a retry',
        array_column($stages,'foreground_ms')===[250]&&array_column($stages,'reason')===['typing']
        &&array_column($stages,'render_ms')===[40]&&is_int($stages[0]['stage_ms'])
        &&!str_contains(json_encode($stages,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$draft));
    preparedReplyCheck('both cabinets can display a version; acceptance cannot cross a cabinet boundary',
        $diagnostic('shown',60000,null,40)&&$record('shown')&&!$record('accepted','manager3')
        &&$record('shown','manager3')&&$record('accepted','manager3')&&$record('accepted','manager3')
        &&!$record('edited','manager3'));
    $logs=$pdo->query("SELECT payload_json FROM conversation_events WHERE event_type IN ('manager_ghost_shown','manager_ghost_accepted') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    $values=array_map(static fn(string $json)=>json_decode($json,true,16,JSON_THROW_ON_ERROR),$logs);
    preparedReplyCheck('only the first impression retains the optional foreground duration',
        array_column($values,'foreground_ms')===[60000]&&array_column($values,'render_ms')===[40]);
    preparedReplyCheck('idempotent impressions and clicks carry no message text',
        array_column($values,'cabinet')===['manager2','manager3','manager3']
        &&array_column($values,'ghost_id')===[$id,$id,$id]
        &&!str_contains(json_encode($values,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$draft));
    $pdo->exec("INSERT INTO messages VALUES(3,101,'inbound','customer','Из Москвы','".gmdate('Y-m-d H:i:s')."','telegram',NULL,'synthetic','new')");
    preparedReplyCheck('late UI and diagnostic receipts never attach to the next version',
        !$record('accepted')&&!$record('received')&&!$observe(1,2,10));
    $pdo->guard=true;
    $next=ManagerAutomaticDraftService::request(101,3);
    $none=ManagerAutomaticDraftService::run($next,true,static fn()=>['next_action'=>'check_offer','draft'=>null]);
    preparedReplyCheck('automatic decisions without text do not count as generated',
        $none['state']==='ready'&&(int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_replies WHERE ghost_id IS NOT NULL')->fetchColumn()===1);
}

<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
$workerEnteredMs=(int)(microtime(true)*1000);
$command=$argv[1]??'';
if ($command==='open'&&in_array(count($argv),[4,5],true)&&ctype_digit($argv[2])&&ctype_digit($argv[3])) {
    $trace=false;$openExit=0;
    try {
        require_once dirname(__DIR__).'/config.php';
        require_once dirname(__DIR__).'/services/ManagerAutomaticDraftService.php';
        ProjectAccessService::initializeReadOnly();
        $cid=(int)$argv[2];$expected=(int)$argv[3];
        $stamp=$argv[4]??'';
        $attempt=ctype_digit($stamp)&&(int)$stamp>0&&(int)$stamp<=$workerEnteredMs?(int)$stamp:null;
        if($attempt!==null){
            ManagerGhostTriggerLatency::deferWrites();
            $trace=true;
            ManagerGhostTriggerLatency::attempt($expected,'event',$attempt,$workerEnteredMs);
        }
        $gate=ManagerPreparedReplyService::inboundQuietGate($cid,$expected);
        if($gate!==null&&$attempt!==null)ManagerGhostTriggerLatency::input($gate,'event',$attempt);
        if($gate===null||$gate['remaining_ms']>3500){
            if($attempt!==null){
                ManagerGhostTriggerLatency::decision($expected,'event',$attempt,$gate===null?'input_unavailable':'quiet_window_limit');
            }
            return;
        }
        if($gate['remaining_ms']>0)usleep(($gate['remaining_ms']+1)*1000);
        // Any newer input owns its own webhook attempt; an opening also stays
        // bound to the exact input it observed before the quiet period.
        $lookupStarted=$attempt===null?null:ManagerGhostTriggerLatency::now();
        $lookupFinished=null;
        $stop='job_lookup_failed';
        try {
            $job=ManagerAutomaticDraftService::request($cid,$gate['message']);
            $lookupFinished=$attempt===null?null:ManagerGhostTriggerLatency::now();
            $stop=$job===null?'job_unavailable':null;
            if($job!==null)ManagerAutomaticDraftService::run($job,true,trigger:$attempt===null?null:['event',$attempt]);
        } finally {
            if($attempt!==null){
                ManagerGhostTriggerLatency::decision($expected,'event',$attempt,$stop,
                    $lookupStarted,$lookupFinished??ManagerGhostTriggerLatency::now());
            }
        }
        return;
    } catch (Throwable $ignored) {
        $openExit=1;
    } finally {
        if($trace)ManagerGhostTriggerLatency::flushWrites();
        // Warm for the next turn only after releasing generation slots and publishing the result.
        if(isset($cid)&&$cid>0&&isset($job)&&$job!==null){
            try {
                require_once dirname(__DIR__).'/services/ManagerGhostWarmup.php';
                ManagerGhostWarmup::refresh(ConversationDb::connection(),$cid);
            } catch(Throwable $ignored){/* Optional cache. */}
        }
        if(isset($gate['message'])&&$gate['remaining_ms']<=3500&&is_file(dirname(__DIR__).'/services/Manager3SolWorker.php')){
            try{
                require_once dirname(__DIR__).'/services/Manager3SolWorker.php';
                Manager3SolWorker::run(ConversationDb::connection(),$cid,(int)$gate['message']);
            }catch(Throwable $ignored){/* Independent of draft generation. */}
        }
    }
    exit($openExit);
}
if (in_array($command,['ghost-stats','ghost-latency'],true)&&count($argv)===4&&ctype_digit($argv[2])&&ctype_digit($argv[3])) {
    try {
        require_once dirname(__DIR__).'/config.php';
        require_once dirname(__DIR__).'/services/ManagerGhostTextTelemetry.php';
        ProjectAccessService::initializeReadOnly();
        $stats=$command==='ghost-latency'?ManagerGhostTriggerLatency::stats(...):ManagerGhostTextTelemetry::stats(...);
        echo json_encode($stats(ConversationDb::connection(),(int)$argv[2],(int)$argv[3]),JSON_THROW_ON_ERROR)."\n";
        exit;
    } catch (Throwable $ignored) { exit(1); }
}
if ($command!=='tick'||count($argv)!==2) {
    fwrite(STDERR,"Usage: php tools/manager_prepared_replies.php tick|open <conversation> <message>|ghost-stats|ghost-latency <from-unix> <until-unix>\n");exit(2);
}
require_once dirname(__DIR__).'/services/ManagerPreparationHealth.php';
$stage='bootstrap';$finished=false;
ManagerPreparationHealth::record('running',$stage);
register_shutdown_function(static function() use (&$finished,&$stage): void {
    if (!$finished) ManagerPreparationHealth::record('failed',$stage);
});

try {
    require_once dirname(__DIR__).'/config.php';
    require_once dirname(__DIR__).'/services/ManagerDraftPilotCollector.php';
    require_once dirname(__DIR__).'/services/ManagerAutomaticDraftService.php';
    require_once dirname(__DIR__).'/services/ManagerPreparationMcpService.php';
    $pdo=ConversationDb::connection();
    ProjectAccessService::initializeReadOnly();
    $project=ProjectConfig::projectId();
    $automatic=$project==='anytour';
    $service=$automatic?null:new ManagerPreparationMcpService($pdo,connectionActive:
        static fn(string $connection,int $admin):bool=>(new ManagerPreparationOAuth($pdo))->eventConnectionAuthorizedAcrossProfiles('replies',$connection,$admin));
    $stage='subscription';
    if ($service!==null&&!$service->hasActiveSubscriptions()) {
        ManagerPreparationHealth::record('awaiting_connection',$stage);$finished=true;
        echo "{\"ok\":true,\"state\":\"awaiting_connection\",\"provider_calls\":0}\n";exit;
    }
    $q=$pdo->prepare('SELECT DISTINCT m.id FROM managers m JOIN manager_projects mp ON mp.manager_id=m.id JOIN projects p ON p.id=mp.project_id WHERE m.is_active=1 AND p.is_active=1 AND p.project_key=? ORDER BY m.id');
    $q->execute([$project]);
    $cohort=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
    if (!$cohort) throw new RuntimeException('empty_cohort');
    $stage='collection';
    $batch=ManagerPreparedReplyService::collectAndEnqueue($cohort,automatic:$automatic);
    if (empty($batch['ok'])) {
        if (($batch['stage']??null)==='enqueue') $stage='enqueue';
        throw new RuntimeException('preparation_incomplete');
    }
    $stage='enqueue';
    $queued=$batch['queue'];
    $stage='delivery';
    $providerCalls=0;
    $delivered=$service===null?[]:$service->deliverPending();
    if($automatic){
        $inventory=ManagerPreparedReplyService::pending(automatic:true);
        if(empty($inventory['ok']))throw new RuntimeException('worker_inventory_unavailable');
        $deadline=hrtime(true)+18_000_000_000;
        $delivered=['ready'=>0,'stale'=>0,'failed'=>0,'skipped'=>0,'fallback'=>0];
        ManagerGhostTriggerLatency::deferWrites();
        try {
            foreach($inventory['jobs'] as $job){
                if(hrtime(true)>=$deadline)break;
                $result=ManagerAutomaticDraftService::run($job['job_id'],true,trigger:['cron',ManagerGhostTriggerLatency::now()]);
                ++$delivered[$result['state']];
                $delivered['fallback']+=$result['fallback'];
                $providerCalls+=$result['calls'];
            }
        } finally {
            ManagerGhostTriggerLatency::flushWrites();
        }
    }
    if($automatic){
        try {
            require_once dirname(__DIR__).'/services/ManagerGhostWarmup.php';
            ManagerGhostWarmup::sweep($pdo);
        } catch(Throwable $ignored){/* Failure here cannot invalidate completed work. */}
        if(hrtime(true)+7_000_000_000<$deadline&&is_file(dirname(__DIR__).'/services/Manager3SolWorker.php')){
            try{
                require_once dirname(__DIR__).'/services/Manager3SolWorker.php';
                $providerCalls+=Manager3SolWorker::sweep($pdo);
            }catch(Throwable $ignored){/* Optional backfill. */}
        }
    }
    // Aggregate counters only; snapshots and proposals never go to cron logs.
    $queueCounts=[];$deliveryCounts=[];
    foreach(['inserted','existing','skipped'] as $key) if(is_int($queued[$key]??null)) $queueCounts[$key]=$queued[$key];
    foreach($delivered as $key=>$value) if(is_int($value)&&preg_match('/\A[a-z_]{1,40}\z/D',(string)$key)) $deliveryCounts[$key]=$value;
    if(empty($queued['ok'])) {$stage='enqueue';throw new RuntimeException('preparation_incomplete');}
    // The existing AnyTour tick runs under flock. Both captures run only
    // after preparation, on spare time, never in the HTTP or read path.
    // No provider calls, calibration updates or CRM writes in this pass.
    if ($automatic && hrtime(true)+3_000_000_000<$deadline
        && is_file(dirname(__DIR__).'/services/Manager3DialogueObservations.php')) {
        try {
            require_once dirname(__DIR__).'/services/Manager3DialogueObservations.php';
            Manager3DialogueObservations::capture($pdo,time());
        } catch (Throwable $ignored) { /* Optional, including during migrations. */ }
        if (hrtime(true)+2_000_000_000<$deadline && is_file(dirname(__DIR__).'/services/Manager3ForecastObservations.php')) {
            try {
                require_once dirname(__DIR__).'/services/Manager3ForecastObservations.php';
                Manager3ForecastObservations::captureNext($pdo,time());
            } catch (Throwable $ignored) { /* Independent of the dialogue collector. */ }
        }
    }
    // Spare time only. A partial warm-up leaves unexamined rows on the live path.
    if ($automatic && hrtime(true)+4_000_000_000<$deadline
        && is_file(dirname(__DIR__).'/services/Manager3IdeaIndex.php')) {
        try {
            require_once dirname(__DIR__).'/services/Manager3IdeaIndex.php';
            for ($i=0;$i<3 && hrtime(true)+4_000_000_000<$deadline;++$i) {
                if (Manager3IdeaIndex::refresh($pdo,time())<200) break;
            }
        } catch (Throwable $ignored) { /* Independent of drafts, including during rollout. */ }
    }
    ManagerPreparationHealth::record('ok','complete',['candidates'=>$batch['candidate_count'],'captured'=>$batch['exported_count']]+['provider_calls'=>$providerCalls]+$queueCounts+$deliveryCounts);
    $finished=true;
    echo json_encode(['ok'=>true,'candidates'=>$batch['candidate_count'],'captured'=>$batch['exported_count'],
        'queue'=>$queueCounts,'delivery'=>$deliveryCounts,'provider_calls'=>$providerCalls],JSON_THROW_ON_ERROR)."\n";
} catch(Throwable $ignored) {
    ManagerPreparationHealth::record('failed',$stage);$finished=true;
    fwrite(STDERR,"manager_preparation_tick_failed\n");exit(1);
}

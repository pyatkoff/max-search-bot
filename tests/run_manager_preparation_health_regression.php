<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/services/ManagerPreparationHealth.php';

$tmp=sys_get_temp_dir().'/preparation-health-'.bin2hex(random_bytes(6));mkdir($tmp,0700);
DiagnosticLogger::setFile($tmp.'/structured.log');$file=$tmp.'/manager_preparation_health.json';$passed=0;
function healthCheck(string $name,bool $ok): void {
    global $passed;if (!$ok) throw new RuntimeException('FAIL '.$name);++$passed;echo 'PASS '.$name."\n";
}
try {
    healthCheck('missing checkpoint is unknown, never a healthy empty queue',ManagerPreparationHealth::snapshot()['available']===false);
    ManagerPreparationHealth::record('running','bootstrap');
    $s=ManagerPreparationHealth::snapshot();
    healthCheck('start is visible before any config or database work',$s['state']==='running' && !$s['stale'] && $s['last_finished_at']===null);
    healthCheck('checkpoint is private and outside application root',(fileperms($file)&0777)===0600 && !str_starts_with($file,dirname(__DIR__).'/'));
    ManagerPreparationHealth::record('ok','complete',['captured'=>0,'accepted'=>0,'secret'=>'PRIVATE TOKEN','payload'=>['text'=>'PRIVATE TEXT'],'retried'=>-1]);
    $s=ManagerPreparationHealth::snapshot();$success=$s['last_success_at'];
    healthCheck('successful empty pass is distinct from an unobserved pass',$s['state']==='ok' && $success!==null && $s['counts']===['captured'=>0,'accepted'=>0]);
    healthCheck('writer excludes sensitive/unknown fields',!str_contains((string)file_get_contents($file),'PRIVATE'));
    ManagerPreparationHealth::record('running','bootstrap');ManagerPreparationHealth::record('failed','collection');
    $s=ManagerPreparationHealth::snapshot();
    healthCheck('failure records its stage without erasing last successful run',$s['state']==='failed' && $s['last_error_stage']==='collection' && $s['last_error_at']!==null && $s['last_success_at']===$success);
    ManagerPreparationHealth::record('awaiting_connection','subscription');$s=ManagerPreparationHealth::snapshot();
    healthCheck('missing connection is explicit and preserves historical error/success',$s['state']==='awaiting_connection' && $s['last_success_at']===$success && $s['last_error_stage']==='collection');
    healthCheck('stale completed pass is never fresh',ManagerPreparationHealth::snapshot(time()+181)['stale']===true);
    healthCheck('future checkpoint is never fresh',ManagerPreparationHealth::snapshot(time()-10)['stale']===true);
    $raw=file_get_contents($file);ManagerPreparationHealth::record('PRIVATE STATE','PRIVATE STAGE');
    healthCheck('invalid categories cannot enter checkpoint',file_get_contents($file)===$raw);
    $injected=json_decode($raw,true)+['token'=>'PRIVATE TOKEN','callback_url'=>'PRIVATE CALLBACK','draft'=>'PRIVATE DRAFT'];
    $injected['counts']['conversation_id']=123;$injected['counts']['text']='PRIVATE TEXT';
    file_put_contents($file,json_encode($injected));$published=json_encode(ManagerPreparationHealth::snapshot());
    healthCheck('reader re-allowlists stored fields',!str_contains($published,'PRIVATE') && !str_contains($published,'conversation_id'));
    file_put_contents($file,str_repeat('x',8193));
    healthCheck('oversized checkpoint is unknown',ManagerPreparationHealth::snapshot()['available']===false);
    file_put_contents($file,'{broken');
    healthCheck('truncated checkpoint is unknown',ManagerPreparationHealth::snapshot()['available']===false);
    unlink($file);file_put_contents($tmp.'/sentinel','unchanged');symlink($tmp.'/sentinel',$file);
    ManagerPreparationHealth::record('running','bootstrap');
    healthCheck('symlink is neither read nor overwritten',ManagerPreparationHealth::snapshot()['available']===false && file_get_contents($tmp.'/sentinel')==='unchanged');
    unlink($file);unlink($tmp.'/sentinel');

    // Execute the actual CLI in an isolated synthetic application, including bootstrap failures.
    $app=$tmp.'/app';mkdir($app,0700);mkdir($app.'/tools',0700);mkdir($app.'/services',0700);
    copy(dirname(__DIR__).'/tools/manager_prepared_replies.php',$app.'/tools/manager_prepared_replies.php');
    foreach (['ManagerPreparationHealth','DiagnosticLogger','ManagerGhostTriggerLatency'] as $name) copy(dirname(__DIR__).'/services/'.$name.'.php',$app.'/services/'.$name.'.php');
    foreach (['ManagerDraftPilotCollector','ManagerPreparedReplyService','ManagerPreparationMcpService','ManagerGhostWarmup'] as $name) file_put_contents($app.'/services/'.$name.'.php','<?php');
    file_put_contents($app.'/services/ManagerAutomaticDraftService.php',"<?php\nrequire_once __DIR__.'/ManagerGhostTriggerLatency.php';\n");
    file_put_contents($app.'/services/Manager3DialogueObservations.php', <<<'PHP'
<?php
final class Manager3DialogueObservations {
    public static function capture($pdo,int $now):int {
        file_put_contents(dirname(__DIR__).'/forecast-ticks','1',FILE_APPEND);
        throw new RuntimeException('PRIVATE FORECAST STORAGE UNAVAILABLE');
    }
}
PHP);
    $fixture= <<<'PHP'
<?php
$mode=$argv[0]; // mode is supplied by an isolated fixture file, never a production option.
if (is_file(__DIR__.'/fail')) throw new RuntimeException('PRIVATE BOOTSTRAP ERROR');
class ConversationDb {public static function connection(){
    if(is_file(__DIR__.'/trace-fail')){
        echo "telemetry unavailable\n";
        throw new RuntimeException('fixture telemetry wait or failure');
    }
    return new class {
        function prepare($sql){
            return new class {
                function execute($args){}
                function fetchAll($mode){return [1];}
            };
        }
    };
}}
class ProjectAccessService {public static function initializeReadOnly(){}}
class ProjectConfig {public static function projectId(){return is_file(__DIR__.'/native')?'anytour':'legacy';}}
class ManagerGhostWarmup {
    public static function refresh($pdo,int $cid):bool {
        if($cid===101&&is_file(__DIR__.'/generated'))file_put_contents(__DIR__.'/warmed','1');
        throw new RuntimeException('PRIVATE CACHE UNAVAILABLE');
    }
    public static function sweep($pdo):int {
        file_put_contents(__DIR__.'/swept','1');
        throw new RuntimeException('PRIVATE CACHE UNAVAILABLE');
    }
}
class ManagerPreparationOAuth {
    public function __construct($pdo=null){}
    public function eventConnectionAuthorizedAcrossProfiles(string $domain,string $connection,int $admin):bool {
        if($domain!=='replies'||$connection!==str_repeat('a',32)||$admin!==1)throw new RuntimeException('PRIVATE WRONG AUTHORITY');
        if(is_file(__DIR__.'/authfail'))throw new RuntimeException('PRIVATE AUTHORITY UNAVAILABLE');
        return true;
    }
}
class ManagerPreparationMcpService {
    public function __construct($pdo=null,private $connectionActive=null){if(!is_callable($connectionActive))throw new RuntimeException('PRIVATE MISSING AUTHORITY');}
    public function hasActiveSubscriptions(){return ($this->connectionActive)(str_repeat('a',32),1)&&!is_file(__DIR__.'/waiting');}public function deliverPending(){return ['subscriptions'=>1,'accepted'=>0,'retried'=>0,'stopped'=>0,'unchanged'=>1];}}
class ManagerDraftPilotCollector {public static function collect($pdo,$cohort,$limit){return ['ok'=>true,'candidate_count'=>0,'exported_count'=>0,'conversations'=>[]];}}
class ManagerPreparedReplyService {public static function collectAndEnqueue($cohort,$automatic=false){if(is_file(__DIR__.'/enqueuefail'))return ['ok'=>false,'stage'=>'enqueue'];if(is_file(__DIR__.'/collectionfail'))return ['ok'=>false];return ['ok'=>true,'candidate_count'=>0,'exported_count'=>0,'queue'=>['ok'=>true,'inserted'=>0,'existing'=>0,'skipped'=>0]];}public static function pending($automatic=false){return ['ok'=>true,'jobs'=>[['job_id'=>'synthetic']]];}
    public static function inboundQuietGate(int $conversation,int $message): array {
        if($conversation!==101||$message!==2)throw new RuntimeException('unexpected open input');
        return ['message'=>$message,'remaining_ms'=>0];
    }
}
class ManagerAutomaticDraftService {
    public static function request(int $conversation,int $message): ?string {
        return $conversation===101&&$message===2?'synthetic':null;
    }
    public static function run(string $job, bool $fast, ?array $trigger=null): array {
        if(($GLOBALS['argv'][1]??null)==='open'){
            $expected=is_file(__DIR__.'/trace-fail')?'event':null;
            if($job!=='synthetic'||!$fast||($trigger[0]??null)!==$expected)throw new RuntimeException('unexpected open request');
            file_put_contents(__DIR__.'/generated','1');
            echo "open draft worker called\n";
            return ['state'=>'ready','calls'=>1,'fallback'=>0];
        }
        $timestamp=$trigger[1]??null;
        $now=(int)(microtime(true)*1000);
        if($job!=='synthetic'||!$fast||($trigger[0]??null)!=='cron'||!is_int($timestamp)||$timestamp<1||$timestamp>$now){
            throw new RuntimeException('PRIVATE BAD WORK');
        }
        return ['state'=>'ready','calls'=>1,'fallback'=>0];
    }
}
PHP;
    file_put_contents($app.'/config.php',$fixture);
    $script=escapeshellarg(PHP_BINARY).' '.escapeshellarg($app.'/tools/manager_prepared_replies.php');
    foreach(['absent'=>'','future'=>(string)((int)(microtime(true)*1000)+60_000),'malformed'=>'bad','zero'=>'0'] as $label=>$stamp){
        if(is_file($app.'/warmed'))unlink($app.'/warmed');
        if(is_file($app.'/generated'))unlink($app.'/generated');
        $out=[];$code=-1;
        $argument=$stamp===''?'':' '.escapeshellarg($stamp);
        exec($script.' open 101 2'.$argument.' 2>&1',$out,$code);
        healthCheck('real CLI processes open with '.$label.' telemetry stamp',$code===0&&$out===['open draft worker called']);
        healthCheck('history refresh follows the draft and can fail independently '.$label,is_file($app.'/warmed'));
    }
    file_put_contents($app.'/trace-fail','1');
    $past=(string)((int)(microtime(true)*1000)-1000);
    $out=[];$code=-1;exec($script.' open 101 2 '.escapeshellarg($past).' 2>&1',$out,$code);
    healthCheck('open processes the draft before attempting unavailable telemetry',
        $code===0&&($out[0]??null)==='open draft worker called'&&in_array('telemetry unavailable',$out,true));
    unlink($app.'/trace-fail');
    $checkpoint=$tmp.'/max-search-bot-private-logs/manager_preparation_health.json';
    foreach (['ok'=>0,'native'=>0,'waiting'=>0,'authfail'=>1,'collectionfail'=>1,'enqueuefail'=>1,'fail'=>1] as $mode=>$expected) {
        if ($mode!=='ok') file_put_contents($app.'/'.$mode,'1');
        $out=[];$code=-1;exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($app.'/tools/manager_prepared_replies.php').' tick 2>&1',$out,$code);
        $row=json_decode((string)file_get_contents($checkpoint),true);
        $state=['ok'=>'ok','native'=>'ok','waiting'=>'awaiting_connection','authfail'=>'failed','collectionfail'=>'failed','enqueuefail'=>'failed','fail'=>'failed'][$mode];
        healthCheck('real CLI records '.$mode.' without exposing private error',$code===$expected && ($row['state']??null)===$state && !str_contains(implode("\n",$out),'PRIVATE'));
        if (in_array($mode,['collectionfail','enqueuefail'],true)) healthCheck('real CLI distinguishes '.$mode,($row['stage']??null)===($mode==='enqueuefail'?'enqueue':'collection'));
        if ($mode==='authfail') healthCheck('unknown authority is not a healthy disconnected reply worker',($row['stage']??null)==='subscription');
        if ($mode==='native') healthCheck('AnyTour generates in background without a subscription', (json_decode(implode('',$out),true)['provider_calls']??null)===1);
        healthCheck('only successful native background work captures forecasts '.$mode,
            $mode==='ok' ? !is_file($app.'/forecast-ticks') : @file_get_contents($app.'/forecast-ticks')==='1');
        if(in_array($mode,['ok','native'],true))healthCheck('only native tick attempts optional history sweep '.$mode,
            is_file($app.'/swept')===($mode==='native'));
        if ($mode==='fail') healthCheck('real CLI catches configuration failure at bootstrap',($row['stage']??null)==='bootstrap');
        if ($mode!=='ok') unlink($app.'/'.$mode);
    }
    echo 'TOTAL '.$passed." PASS\n";
} finally {
    DiagnosticLogger::setFile('');
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $entry) {if ($entry->isDir() && !$entry->isLink()) rmdir($entry->getPathname());else unlink($entry->getPathname());}
    rmdir($tmp);
}

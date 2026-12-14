<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Real endpoint, authentication, CSRF, visibility and PHP session locks. Only
// database responses and secondary card loaders are synthetic. Two independent
// HTTP workers share the isolated session directory; no provider is contacted.
$root=dirname(__DIR__);$tmp=sys_get_temp_dir().'/manager-card-session-'.bin2hex(random_bytes(8));
$servers=[];$streams=[];$passed=0;$failed=0;
function cardCheck(string $name,bool $ok):void {global $passed,$failed;echo($ok?'PASS ':'FAIL ').$name."\n";$ok?$passed++:$failed++;}
function cardRemove(string $path):void {if(is_dir($path)){foreach(scandir($path)as$n)if($n!=='.'&&$n!=='..')cardRemove($path.'/'.$n);rmdir($path);}else @unlink($path);}
function cardCopy(string $relative):void {
    global $root,$tmp;$source=realpath($root.'/'.$relative);
    if(!$source||!str_starts_with($source,$root.'/'))throw new RuntimeException('Invalid fixture dependency');
    $relative=substr($source,strlen($root)+1);$target=$tmp.'/'.$relative;if(is_file($target))return;
    if(!is_dir(dirname($target)))mkdir(dirname($target),0700,true);copy($source,$target);
    preg_match_all("~require_once\\s+__DIR__\\s*\\.\\s*'([^']+)'~",(string)file_get_contents($source),$matches);
    foreach($matches[1]as$dependency)cardCopy(dirname($relative).'/'.$dependency);
    preg_match_all("~require_once\\s+\\\$baseDir\\s*\\.\\s*'([^']+)'~",(string)file_get_contents($source),$baseMatches);
    foreach($baseMatches[1]as$dependency)if(!in_array($dependency,['/config.php','/maxsearchclass.php'],true))cardCopy(ltrim($dependency,'/'));
}
function cardStart(string $address,string $path,array $data=[],string $cookie='',string $hold=''):array {
    global $streams;$stream=stream_socket_client('tcp://'.$address,$errno,$error,2);
    if(!$stream)throw new RuntimeException('Cannot connect to fixture');
    $body=json_encode($data,JSON_THROW_ON_ERROR);$headers="POST $path HTTP/1.1\r\nHost: $address\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: ".strlen($body)."\r\n";
    if($cookie!=='')$headers.="Cookie: $cookie\r\n";if($hold!=='')$headers.="X-Fixture-Hold: $hold\r\n";
    fwrite($stream,$headers."\r\n".$body);stream_set_blocking($stream,false);$streams[]=$stream;
    return ['stream'=>$stream,'raw'=>'','start'=>hrtime(true)];
}
function cardPoll(array &$request,float $seconds):bool {
    $deadline=microtime(true)+$seconds;
    do {$request['raw'].=(string)stream_get_contents($request['stream']);if(feof($request['stream']))return true;usleep(1000);}while(microtime(true)<$deadline);
    return false;
}
function cardFinish(array &$request):array {
    if(!cardPoll($request,3))throw new RuntimeException('Fixture response timeout');
    [$headers,$body]=array_pad(explode("\r\n\r\n",$request['raw'],2),2,'');preg_match('~^HTTP/[^ ]+ (\d+)~',$headers,$status);
    return ['status'=>(int)($status[1]??0),'body'=>json_decode($body,true),'headers'=>$headers,'ms'=>round((hrtime(true)-$request['start'])/1e6,2)];
}
function cardRequest(string $address,string $path,array $data=[],string $cookie=''):array {$request=cardStart($address,$path,$data,$cookie);return cardFinish($request);}
function cardWait(string $file):void {$deadline=microtime(true)+3;while(!is_file($file)){if(microtime(true)>$deadline)throw new RuntimeException('Fixture gate not reached');usleep(1000);}}
function cardQueries():array {global $tmp;return is_file($tmp.'/queries.jsonl')?array_map(static fn($line)=>json_decode($line,true),file($tmp.'/queries.jsonl',FILE_IGNORE_NEW_LINES)):[];}
function cardObservedRequest(string $address,string $path,array $data,string $cookie):array {
    $before=count(cardQueries());$response=cardRequest($address,$path,$data,$cookie);$queries=array_slice(cardQueries(),$before);
    $writes=count(array_filter($queries,static fn($row)=>str_starts_with($row['sql'],'INSERT INTO projects ')));
    $bootstrap=count(array_filter($queries,static fn($row)=>str_starts_with($row['sql'],'INSERT INTO projects ')||str_starts_with($row['sql'],'SELECT id FROM projects WHERE project_key=')||str_starts_with($row['sql'],'SELECT id,display_name,is_active FROM projects WHERE project_key=')));
    return ['response'=>$response,'project_writes'=>$writes,'bootstrap_queries'=>$bootstrap,'queries'=>$queries];
}

try {
    mkdir($tmp,0700);mkdir($tmp.'/sessions',0700);mkdir($tmp.'/manager',0700);
    foreach(['manager/pipeline-api.php','manager/api.php','manager/lib/ManagerHttp.php','services/ManagerRequestContext.php','services/ManagerConversationService.php',
        'services/ManagerLeadInboxService.php','services/ManagerAiInboxStatusService.php','services/ManagerQueueProjectionService.php','services/ManagerWorkspaceFilterService.php',
        'services/SalesPipelineCatalogAdminService.php','services/LeadTaskService.php']as$dependency)cardCopy($dependency);
    file_put_contents($tmp.'/config.php', <<<'PHP'
<?php
require_once __DIR__.'/services/ProjectConfig.php';
require_once __DIR__.'/services/ProjectMaxConnection.php';
ProjectConfig::resetForTests(['id'=>'fixture','brand'=>['name'=>'Fixture']]);
define('MAX_SEARCH_PROJECT_CONNECTIONS',[
    'repair_fixture'=>['project'=>['id'=>'repair_fixture','business'=>['kind'=>'device_repair']],
        'max'=>['bot_key'=>'synthetic_repair_bot','token'=>'synthetic-repair-token','webhook_secret'=>str_repeat('a',32)]],
    'general_fixture'=>['project'=>['id'=>'general_fixture','business'=>['kind'=>'manager_inbox']],
        'max'=>['bot_key'=>'synthetic_general_bot','token'=>'synthetic-general-token','webhook_secret'=>str_repeat('b',32)]],
    'invalid_fixture'=>['project'=>['id'=>'invalid_fixture','business'=>['kind'=>'device_repair','profile'=>'manager_inbox']],
        'max'=>['bot_key'=>'synthetic_invalid_bot','token'=>'synthetic-invalid-token','webhook_secret'=>str_repeat('c',32)]],
]);
PHP);
    file_put_contents($tmp.'/maxsearchclass.php', <<<'PHP'
<?php
class MaxSearchApi {
    static function getAiSearchContext($chat):array{
        file_put_contents(__DIR__.'/legacy-context-reads.jsonl',json_encode(['chat'=>(string)$chat])."\n",FILE_APPEND);
        return ['country'=>match((string)$chat){'-7001'=>'Synthetic MAX trip','7001'=>'Synthetic Telegram trip','8001'=>'Synthetic website trip',default=>'Unexpected chat'}];
    }
}
PHP);
    // This HTTP/session fixture has no cached AI jobs. The real metadata
    // reader is exercised on SQLite/native MySQL in the prepared-reply suite.
    file_put_contents($tmp.'/services/ManagerAiDraftService.php','<?php class ManagerAiDraftService {static function instructions($context=null):string{return "synthetic-inbox-instructions";} }');
    file_put_contents($tmp.'/services/ConversationDb.php', <<<'PHP'
<?php
class ConversationDb {static function connection(){return new CardSessionDb;}static function isConfigured():bool{return true;}}
class CardSessionDb extends PDO {
    function inTransaction():bool{return false;}
    function beginTransaction():bool{return true;}
    function rollBack():bool{return true;}
    function __construct(){}
    function getAttribute(int $attribute):mixed{if($attribute===PDO::ATTR_DRIVER_NAME)return 'mysql';throw new LogicException('Unsupported fixture attribute');}
    function prepare(string $sql,array $options=[]):PDOStatement|false{return new CardSessionStatement(preg_replace('/\s+/',' ',trim($sql)));}
}
class CardSessionStatement extends PDOStatement {
    private array $rows=[];function __construct(private string $sql){}
    function execute(?array $args=null):bool {
        $args??=[];
        $sql=$this->sql;$this->rows=[];
        file_put_contents(__DIR__.'/../queries.jsonl',json_encode(['sql'=>$sql,'active'=>session_status()===PHP_SESSION_ACTIVE,'action'=>$GLOBALS['action']??'','path'=>$_SERVER['SCRIPT_NAME']??''])."\n",FILE_APPEND);
        $projectFile=__DIR__.'/../project.json';$project=is_file($projectFile)?json_decode((string)file_get_contents($projectFile),true):['id'=>1,'project_key'=>'fixture','display_name'=>'Fixture','is_active'=>1];
        if(str_starts_with($sql,'INSERT INTO projects ')){file_put_contents($projectFile,json_encode(['id'=>1,'project_key'=>$args[0],'display_name'=>$args[1],'is_active'=>1]));return true;}
        if($sql==='SELECT id FROM projects WHERE project_key=? LIMIT 1'){$this->rows=$project?[[1]]:[];return true;}
        if($sql==='SELECT id,display_name,is_active FROM projects WHERE project_key=? LIMIT 1'){
            if(!empty($project['read_error']))throw new RuntimeException('Synthetic private project lookup failure');
            if($project&&$project['project_key']===$args[0])$this->rows=[$project];return true;
        }
        if(str_starts_with($sql,'SELECT id,login,display_name,role,email,is_active,is_working FROM managers ')){
            $id=(int)$args[0];if(in_array($id,[7,8,9],true))$this->rows=[['id'=>$id,'login'=>'fixture','display_name'=>'Fixture','role'=>$id===9?'admin':'manager','is_active'=>$id===8?0:1,'is_working'=>1]];return true;
        }
        if($sql==='SELECT id,role,is_active FROM managers WHERE id=?'){
            $id=(int)$args[0];if(in_array($id,[7,8,9],true))$this->rows=[['id'=>$id,'role'=>$id===9?'admin':'manager','is_active'=>$id===8?0:1]];return true;
        }
        // Pause only the first conversation lock. Missing fixture rows keep both
        // commands on the refusal path, without assignments or provider calls.
        if($sql==='SELECT id,is_active FROM managers WHERE id=? FOR UPDATE'&&$args===[7]){$this->rows=[['id'=>7,'is_active'=>1]];return true;}
        if(in_array($args,[[991],[992]],true)&&str_contains($sql,' FROM conversations WHERE id=?')&&str_ends_with($sql,' FOR UPDATE')){
            cardFixtureGate($GLOBALS['action']);return true;
        }
        if($sql==='SELECT id,payload_json FROM conversation_events WHERE conversation_id=? AND event_type=? ORDER BY id DESC LIMIT 1')return true;
        if(str_starts_with($sql,'SELECT (SELECT COALESCE(MAX(m.id),0) FROM messages m ')){
            $customer=in_array((int)$args[0],[46,47,48],true);$this->rows=[['customer_message_id'=>$customer?101:0,'request_event_id'=>0,'manager_message_id'=>$customer?0:101,'queue_event_id'=>0]];return true;
        }
        if(str_starts_with($sql,'SELECT CASE WHEN ')&&str_contains($sql,' AS reply_wait_started_unix FROM conversations c WHERE c.id=?')){
            $this->rows=[['needed'=>in_array((int)$args[0],[46,47,48],true)?1:0,'reply_wait_started_unix'=>null]];return true;
        }
        if(str_starts_with($sql,'SELECT p.id,p.project_key,p.display_name,COALESCE(ra.regional_scope_required,0) AS regional_scope_required FROM projects p JOIN manager_projects ')){$this->rows=[['id'=>1,'project_key'=>'fixture','display_name'=>'Fixture','regional_scope_required'=>0]];return true;}
        if(str_starts_with($sql,'SELECT s.id,s.source_key,s.display_name,s.channel,p.project_key,p.display_name AS project_name ')){
            cardFixtureGate('filter_options');
            if($args===['fixture'])$this->rows=[['id'=>3,'source_key'=>'test','display_name'=>'Test source','channel'=>'max','project_key'=>'fixture','project_name'=>'Fixture']];
            return true;
        }
        if(str_starts_with($sql,'SELECT 1 FROM manager_projects mp JOIN projects ')){$this->rows=in_array($args[1],['fixture','repair_fixture','general_fixture','unconfigured_fixture','invalid_fixture'],true)?[[1]]:[];return true;}
        if(str_contains($sql,' AS unread_count ')){cardFixtureGate(($GLOBALS['action']??'')==='counts'?'counts':'list');return true;}
        if(str_starts_with($sql,'SELECT id,direction,sender_type,text,created_at,sender_id FROM messages ')){$customer=in_array((int)$args[0],[46,47,48],true);$this->rows=[['id'=>101,'direction'=>$customer?'inbound':'outbound','sender_type'=>$customer?'customer':'manager','text'=>'Synthetic transcript &amp; retained','created_at'=>'2026-10-25 10:00:00','sender_id'=>null]];return true;}
        if(str_starts_with($sql,'SELECT EXISTS(SELECT 1 FROM messages ')){$this->rows=[[in_array((int)$args[0],[46,47,48],true)?0:1]];return true;}
        if($sql==='SELECT COALESCE(MAX(id),0) FROM messages WHERE conversation_id=?'){$this->rows=[[999]];return true;}
        if(str_starts_with($sql,'SELECT id,sender_type,text,created_at FROM messages ')){$this->rows=[['id'=>999,'sender_type'=>'manager','text'=>'Synthetic transcript &amp; retained','created_at'=>'2026-10-25 10:00:00']];return true;}
        if(str_starts_with($sql,'SELECT payload_json,created_at FROM conversation_events '))return true;
        if(str_starts_with($sql,'SELECT id,channel,direction,metadata_json FROM messages ')
            ||str_starts_with($sql,'SELECT id,channel,metadata_json FROM messages '))return true;
        if(str_starts_with($sql,'SELECT last_read_message_id FROM manager_conversation_reads ')){$this->rows=[[0]];return true;}
        if(str_starts_with($sql,'SELECT MIN(id) AS first_id,COUNT(*) AS unread_count FROM messages ')){$this->rows=[['first_id'=>null,'unread_count'=>0]];return true;}
        if(str_starts_with($sql,'SELECT c.id,c.project_key,c.source_id,c.channel,')){
            $id=(int)$args[0];if(in_array($id,[42,43,44,45,46,47,48,49,50,51],true))$this->rows=[['id'=>$id,'project_key'=>match($id){43=>'denied',46=>'repair_fixture',49=>'general_fixture',50=>'unconfigured_fixture',51=>'invalid_fixture',default=>'fixture'},'source_id'=>$id===44?99:0,'channel'=>$id===47?'telegram':($id===48?'website':'max'),'status'=>'manager','manager_id'=>$id===45?9:7,'external_chat_id'=>$id===47?'7001':($id===48?'8001':'-7001'),'phone'=>null,'email'=>null]];return true;
        }
        if(str_starts_with($sql,'SELECT id,primary_group_id,fallback_mode,fallback_group_id,fallback_after_minutes FROM conversation_sources ')){$this->rows=[['id'=>99,'primary_group_id'=>123,'fallback_mode'=>'none','fallback_group_id'=>0]];return true;}
        if(str_starts_with($sql,'SELECT group_id FROM manager_group_members '))return true;
        if(str_starts_with($sql,'SELECT p.id AS project_id,p.project_key,p.display_name,m.role FROM projects ')){
            if((int)$args[0]===9)$this->rows=[['project_id'=>1,'project_key'=>'fixture','display_name'=>'Fixture','role'=>'admin']];return true;
        }
        if(str_starts_with($sql,'SELECT s.project_id,s.id,s.display_name,s.channel FROM conversation_sources ')
            ||str_starts_with($sql,'SELECT g.project_id,g.version,g.include_unsourced,p.project_key,p.display_name FROM manager_supervision '))return true;
        throw new RuntimeException('Unexpected synthetic query: '.$sql);
    }
    function fetch(int $mode=PDO::FETCH_DEFAULT,int $orientation=PDO::FETCH_ORI_NEXT,int $offset=0):mixed{return $this->rows[0]??false;}function fetchAll(...$args):array{return $this->rows;}
    function fetchColumn(int $column=0):mixed{return array_values($this->rows[0]??[])[$column]??false;}
}
PHP);
    file_put_contents($tmp.'/services/SalesPipelineService.php', <<<'PHP'
<?php
function cardFixtureGate(string $kind):void {
    $directory=dirname(__DIR__);file_put_contents($directory.'/loads.jsonl',json_encode(['kind'=>$kind,'action'=>$GLOBALS['action']??'','active'=>session_status()===PHP_SESSION_ACTIVE])."\n",FILE_APPEND);
    if(($_SERVER['HTTP_X_FIXTURE_HOLD']??'')!==$kind)return;
    touch($directory.'/'.$kind.'.entered');$deadline=microtime(true)+5;
    while(!is_file($directory.'/'.$kind.'.release')){if(microtime(true)>$deadline)throw new RuntimeException('Held fixture timeout');usleep(1000);}
}
class SalesPipelineService {
    static function stages(bool $activeOnly):array{cardFixtureGate('catalog');return [['stage_key'=>'new']];}
    static function tags(bool $activeOnly):array{return [['id'=>3]];}
    static function outcomeOptions():array{return ['open'=>'Open'];}
    static function closeReasonOptions(bool $activeOnly):array{return ['other'=>'Other'];}
    static function conversationSnapshot($id):array{cardFixtureGate('read');return ['stage'=>null,'stage_history'=>[],'tags'=>[],'outcome'=>['outcome'=>'open']];}
    static function setStage(...$args):bool{cardFixtureGate('write');return true;}
    static function decorateConversationRows(array $rows):array{return $rows;}
}
PHP);
    file_put_contents($tmp.'/services/LeadTaskService.php','<?php class LeadTaskService {static function listForConversation($id):array{if(($_SERVER["HTTP_X_FIXTURE_HOLD"]??"")==="degraded")throw new RuntimeException("Synthetic card failure");return [];} }');
    file_put_contents($tmp.'/services/ManagerDeliveryStateService.php','<?php class ManagerDeliveryStateService {static function activeSuspensionSql($alias="c"):string{return "0";} static function activeFailure($id){return null;} static function activeFailures($ids):array{return [];} static function withoutSuspendedRecipients(array $rows):array{return $rows;} }');
    file_put_contents($tmp.'/manager/fixture-session.php', <<<'PHP'
<?php
require_once __DIR__.'/lib/ManagerHttp.php';session_id((string)$_GET['session']);ManagerHttp::startJson();
$_SESSION['manager_id']=(int)$_GET['manager'];$_SESSION['csrf']=isset($_GET['rotate'])?'fixture-rotated':'fixture-csrf';ManagerHttp::respond(['ok'=>true]);
PHP);
    file_put_contents($tmp.'/manager/fixture-transcript.php', <<<'PHP'
<?php
require_once dirname(__DIR__).'/config.php';require_once __DIR__.'/lib/ManagerHttp.php';require_once dirname(__DIR__).'/services/ManagerConversationService.php';
ManagerHttp::startJson();$m=ManagerHttp::requireManager();ManagerHttp::requireCsrf(ManagerHttp::body());
$c=ManagerConversationService::visibleConversation(42,(int)$m['id'],true);
ManagerHttp::respond(['ok'=>$c!==null,'actor'=>$m['id'],'session_active'=>session_status()===PHP_SESSION_ACTIVE]);
PHP);
    for($i=0;$i<2;$i++){
        $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);if(!$socket)throw new RuntimeException('No loopback port');
        $address=stream_socket_get_name($socket,false);fclose($socket);
        $process=proc_open([PHP_BINARY,'-d','session.save_path='.$tmp.'/sessions','-d','session.cache_limiter=','-S',$address,'-t',$tmp],
            [0=>['pipe','r'],1=>['file',$tmp.'/server.log','a'],2=>['file',$tmp.'/server.log','a']],$pipes,$tmp);
        if(!is_resource($process))throw new RuntimeException('No PHP HTTP worker');fclose($pipes[0]);$servers[]=['process'=>$process,'address'=>$address];
        $deadline=microtime(true)+3;do{$probe=@stream_socket_client('tcp://'.$address,$errno,$error,0.05);if($probe){fclose($probe);break;}if(microtime(true)>$deadline)throw new RuntimeException('HTTP worker not ready');usleep(1000);}while(true);
    }
    [$first,$second]=array_column($servers,'address');$cookies=[];
    foreach(['own'=>7,'other'=>7,'inactive'=>8,'admin'=>9]as$key=>$manager){
        $session=bin2hex(random_bytes(16));$seed=cardRequest($second,'/manager/fixture-session.php?session='.$session.'&manager='.$manager);
        if($seed['status']!==200)throw new RuntimeException('Cannot seed isolated session');$cookies[$key]='anytour_manager_panel='.$session;
    }
    $data=['action'=>'detail','conversation_id'=>42,'csrf'=>'fixture-csrf'];$samples=[];
    for($cycle=0;$cycle<3;$cycle++){
        @unlink($tmp.'/read.entered');@unlink($tmp.'/read.release');$held=cardStart($first,'/manager/pipeline-api.php',$data,$cookies['own'],'read');cardWait($tmp.'/read.entered');
        $other=cardRequest($second,'/manager/fixture-transcript.php',['csrf'=>'fixture-csrf'],$cookies['other']);
        cardCheck('different session remains available during card load '.$cycle,$other['status']===200&&$other['body']['ok']);
        $sibling=cardStart($second,'/manager/fixture-transcript.php',['csrf'=>'fixture-csrf'],$cookies['own']);
        $completed=cardPoll($sibling,0.75);$elapsed=round((hrtime(true)-$sibling['start'])/1e6,2);
        cardCheck('same-session transcript completes before held card '.$cycle,$completed);
        touch($tmp.'/read.release');$card=cardFinish($held);$siblingResult=cardFinish($sibling);
        cardCheck('card and transcript retain HTTP payload and actor '.$cycle,$card['status']===200&&$card['body']['ok']&&$card['body']['can_edit_pipeline']&&$siblingResult['status']===200&&$siblingResult['body']['actor']===7);
        $samples[]=['same_session_ms'=>$elapsed,'completed_while_card_held'=>$completed,'different_session_ms'=>$other['ms']];
    }
    echo 'SYNTHETIC_HTTP_SAMPLES '.json_encode($samples,JSON_THROW_ON_ERROR)."\n";
    $legacyContextFile=$tmp.'/legacy-context-reads.jsonl';
    $legacyCard=cardRequest($second,'/manager/pipeline-api.php',$data,$cookies['own']);
    cardCheck('default project MAX card retains its own legacy trip',$legacyCard['status']===200&&$legacyCard['body']['trip']===['country'=>'Synthetic MAX trip']);
    cardCheck('default project card identifies the configured travel profile',($legacyCard['body']['request_kind']??null)==='travel');
    $legacyReadCount=count(file($legacyContextFile));
    $isolated=cardRequest($second,'/manager/pipeline-api.php',['action'=>'detail','conversation_id'=>46,'csrf'=>'fixture-csrf'],$cookies['own']);
    cardCheck('another project with the same MAX user cannot read the legacy trip',$isolated['status']===200&&!empty($isolated['body']['ok'])&&$isolated['body']['trip']===[]&&count(file($legacyContextFile))===$legacyReadCount);
    cardCheck('repair card uses its configured business profile',($isolated['body']['request_kind']??null)==='device_repair');
    foreach([49,50,51] as $id){
        $otherCard=cardRequest($second,'/manager/pipeline-api.php',['action'=>'detail','conversation_id'=>$id,'csrf'=>'fixture-csrf','request_kind'=>'travel','project_key'=>'fixture'],$cookies['own']);
        cardCheck('nontravel card '.$id.' remains general despite a client-supplied travel hint',$otherCard['status']===200&&($otherCard['body']['request_kind']??null)==='general'&&$otherCard['body']['trip']===[]&&count(file($legacyContextFile))===$legacyReadCount);
    }
    $repairHint=cardRequest($second,'/manager/pipeline-api.php',['action'=>'detail','conversation_id'=>46,'csrf'=>'fixture-csrf','request_kind'=>'travel','project_key'=>'fixture'],$cookies['own']);
    cardCheck('repair kind comes from the authorized saved project without exposing its connection',($repairHint['body']['request_kind']??null)==='device_repair'&&!str_contains(json_encode($repairHint['body']),'synthetic-repair-token')&&!str_contains(json_encode($repairHint['body']),'synthetic_repair_bot'));
    $isolated=cardRequest($second,'/manager/api.php',['action'=>'detail','conversation_id'=>46,'csrf'=>'fixture-csrf','request_kind'=>'travel','project_key'=>'fixture'],$cookies['own']);
    cardCheck('another project with the same MAX user cannot read legacy handoff context',$isolated['status']===200&&!empty($isolated['body']['ok'])&&$isolated['body']['handoff_context']===null&&count(file($legacyContextFile))===$legacyReadCount);
    cardCheck('authorized repair transcript projects the saved business kind without its connection',($isolated['body']['conversation']['request_kind']??null)==='device_repair'&&!str_contains(json_encode($isolated['body']),'synthetic-repair-token')&&!str_contains(json_encode($isolated['body']),'synthetic_repair_bot'));
    foreach([49,50,51] as $id){
        $otherDetail=cardRequest($second,'/manager/api.php',['action'=>'detail','conversation_id'=>$id,'csrf'=>'fixture-csrf','request_kind'=>'travel','project_key'=>'fixture'],$cookies['own']);
        cardCheck('neutral or unavailable transcript profile '.$id.' ignores a client-supplied travel hint',$otherDetail['status']===200&&($otherDetail['body']['conversation']['request_kind']??null)==='general'&&$otherDetail['body']['conversation']['id']===$id&&$otherDetail['body']['handoff_context']===null&&count(file($legacyContextFile))===$legacyReadCount);
    }
    foreach([47=>['7001','Synthetic Telegram trip'],48=>['8001','Synthetic website trip']] as $id=>[$chatId,$country]){
        $card=cardRequest($second,'/manager/pipeline-api.php',['action'=>'detail','conversation_id'=>$id,'csrf'=>'fixture-csrf'],$cookies['own']);
        cardCheck($country.' retains its normalized legacy trip key',$card['status']===200&&$card['body']['trip']===['country'=>$country]);
        $detail=cardRequest($second,'/manager/api.php',['action'=>'detail','conversation_id'=>$id,'csrf'=>'fixture-csrf'],$cookies['own']);
        $summary=(string)($detail['body']['handoff_context']['summary']??'');
        $reads=array_map(static fn($line)=>json_decode($line,true),file($legacyContextFile,FILE_IGNORE_NEW_LINES));
        cardCheck($country.' keeps first-reply context without borrowing the MAX key',$detail['status']===200&&!empty($detail['body']['ok'])&&str_contains($summary,$country)&&!str_contains($summary,'Synthetic MAX trip')&&end($reads)===['chat'=>$chatId]);
        cardCheck($country.' transcript uses the configured legacy business kind',($detail['body']['conversation']['request_kind']??null)==='travel');
    }
    $listSamples=[];
    for($cycle=0;$cycle<3;$cycle++){
        @unlink($tmp.'/list.entered');@unlink($tmp.'/list.release');
        $held=cardStart($first,'/manager/pipeline-api.php',['action'=>'list','queue'=>'all','project_key'=>'fixture','csrf'=>'fixture-csrf'],$cookies['own'],'list');cardWait($tmp.'/list.entered');
        $sibling=cardStart($second,'/manager/fixture-transcript.php',['csrf'=>'fixture-csrf'],$cookies['own']);
        $completed=cardPoll($sibling,0.75);$elapsed=round((hrtime(true)-$sibling['start'])/1e6,2);
        cardCheck('same-session transcript completes before held Inbox list '.$cycle,$completed);
        touch($tmp.'/list.release');$list=cardFinish($held);$siblingResult=cardFinish($sibling);
        cardCheck('Inbox list and transcript retain HTTP payload and actor '.$cycle,$list['status']===200&&$list['body']===['ok'=>true,'conversations'=>[]]&&$siblingResult['status']===200&&$siblingResult['body']['actor']===7);
        $listSamples[]=['same_session_ms'=>$elapsed,'completed_while_list_held'=>$completed];
    }
    echo 'SYNTHETIC_INBOX_HTTP_SAMPLES '.json_encode($listSamples,JSON_THROW_ON_ERROR)."\n";
    foreach([['anonymous','',401],['inactive',$cookies['inactive'],401],['bad CSRF',$cookies['own'],403]]as[$label,$cookie,$status]){
        $before=is_file($tmp.'/loads.jsonl')?count(file($tmp.'/loads.jsonl')):0;
        $response=cardRequest($second,'/manager/pipeline-api.php',['action'=>'list','queue'=>'all','csrf'=>$label==='bad CSRF'?'wrong':'fixture-csrf'],$cookie);
        $after=is_file($tmp.'/loads.jsonl')?count(file($tmp.'/loads.jsonl')):0;
        cardCheck($label.' Inbox list is denied before loading rows',$response['status']===$status&&!isset($response['body']['conversations'])&&$before===$after);
    }

    $countSamples=[];
    for($cycle=0;$cycle<3;$cycle++){
        @unlink($tmp.'/counts.entered');@unlink($tmp.'/counts.release');
        $held=cardStart($first,'/manager/api.php',['action'=>'counts','project_key'=>'fixture','csrf'=>'fixture-csrf'],$cookies['own'],'counts');cardWait($tmp.'/counts.entered');
        $sibling=cardStart($second,'/manager/fixture-transcript.php',['csrf'=>'fixture-csrf'],$cookies['own']);
        $completed=cardPoll($sibling,0.75);$elapsed=round((hrtime(true)-$sibling['start'])/1e6,2);
        cardCheck('same-session transcript completes before held queue counts '.$cycle,$completed);
        touch($tmp.'/counts.release');$counts=cardFinish($held);$siblingResult=cardFinish($sibling);
        cardCheck('queue counts and transcript retain HTTP payload and actor '.$cycle,$counts['status']===200&&$counts['body']===['ok'=>true,'counts'=>['waiting'=>['count'=>0,'unread'=>0],'requested'=>['count'=>0,'unread'=>0],'mine'=>['count'=>0,'unread'=>0],'notification_unread'=>0]]&&$siblingResult['status']===200&&$siblingResult['body']['actor']===7);
        $countSamples[]=['same_session_ms'=>$elapsed,'completed_while_counts_held'=>$completed];
    }
    echo 'SYNTHETIC_COUNTS_HTTP_SAMPLES '.json_encode($countSamples,JSON_THROW_ON_ERROR)."\n";
    foreach([['anonymous','',401],['inactive',$cookies['inactive'],401],['bad CSRF',$cookies['own'],403]]as[$label,$cookie,$status]){
        $before=is_file($tmp.'/loads.jsonl')?count(file($tmp.'/loads.jsonl')):0;
        $response=cardRequest($second,'/manager/api.php',['action'=>'counts','csrf'=>$label==='bad CSRF'?'wrong':'fixture-csrf'],$cookie);
        $after=is_file($tmp.'/loads.jsonl')?count(file($tmp.'/loads.jsonl')):0;
        cardCheck($label.' queue counts are denied before loading rows',$response['status']===$status&&!isset($response['body']['counts'])&&$before===$after);
    }

    foreach([['anonymous','',42,'fixture-csrf',401],['inactive',$cookies['inactive'],42,'fixture-csrf',401],
        ['bad CSRF',$cookies['own'],42,'wrong',403],['denied project',$cookies['own'],43,'fixture-csrf',404],
        ['denied routing group',$cookies['own'],44,'fixture-csrf',404],['missing conversation',$cookies['own'],999,'fixture-csrf',404]]as[$label,$cookie,$id,$csrf,$status]){
        $response=cardRequest($second,'/manager/pipeline-api.php',['action'=>'detail','conversation_id'=>$id,'csrf'=>$csrf],$cookie);
        cardCheck($label.' stays denied without card payload',$response['status']===$status&&!isset($response['body']['pipeline'])&&!isset($response['body']['request_kind']));
    }
    $degraded=cardStart($second,'/manager/pipeline-api.php',$data,$cookies['own'],'degraded');$degraded=cardFinish($degraded);
    cardCheck('secondary failure preserves degraded read-only card',$degraded['status']===200&&$degraded['body']['degraded_components']===['tasks']&&!$degraded['body']['can_edit_pipeline']);
    $forbidden=cardRequest($second,'/manager/pipeline-api.php',['action'=>'set_stage','conversation_id'=>45,'stage_key'=>'open','csrf'=>'fixture-csrf'],$cookies['own']);
    cardCheck('visible foreign conversation still forbids ordinary manager writes',$forbidden['status']===403);
    $write=cardStart($first,'/manager/pipeline-api.php',['action'=>'set_stage','conversation_id'=>42,'stage_key'=>'open','csrf'=>'fixture-csrf'],$cookies['own'],'write');cardWait($tmp.'/write.entered');
    $sibling=cardStart($second,'/manager/fixture-transcript.php',['csrf'=>'fixture-csrf'],$cookies['own']);
    cardCheck('write action retains same-session serialization',!cardPoll($sibling,0.1));touch($tmp.'/write.release');
    $write=cardFinish($write);$sibling=cardFinish($sibling);cardCheck('write and following authenticated read finish normally',$write['status']===200&&$write['body']['ok']&&$sibling['status']===200);
    $loads=array_map(static fn($line)=>json_decode($line,true),file($tmp.'/loads.jsonl',FILE_IGNORE_NEW_LINES));
    cardCheck('card reads release the session before secondary loaders',array_filter($loads,static fn($row)=>$row['action']==='detail'&&$row['kind']==='read'&&$row['active'])===[]&&count(array_filter($loads,static fn($row)=>$row['kind']==='write'&&$row['active']))===1);
    cardCheck('Inbox list releases the session before loading rows',count(array_filter($loads,static fn($row)=>$row['action']==='list'&&$row['kind']==='list'))===3&&array_filter($loads,static fn($row)=>$row['action']==='list'&&$row['active'])===[]);
    cardCheck('queue counts release the session before all four bounded list reads',count(array_filter($loads,static fn($row)=>$row['action']==='counts'&&$row['kind']==='counts'))===12&&array_filter($loads,static fn($row)=>$row['action']==='counts'&&$row['active'])===[]);
    $tabs=cardRequest($second,'/manager/api.php',['action'=>'counts','scope'=>'inbox_tabs','project_key'=>'fixture','csrf'=>'fixture-csrf'],$cookies['own']);
    $tabLoads=array_slice(file($tmp.'/loads.jsonl',FILE_IGNORE_NEW_LINES),count($loads));
    $expectedTabs=array_intersect_key($counts['body']['counts'],['waiting'=>true,'mine'=>true]);
    cardCheck('Manager2 tabs receive the same badges with just two unlocked queue reads',$tabs['status']===200&&$tabs['body']===['ok'=>true,'counts'=>$expectedTabs]&&count($tabLoads)===2&&array_filter($tabLoads,static function($line){$load=json_decode($line,true);return $load['kind']!=='counts'||$load['active'];})===[]);
    foreach(['waiting'=>'mine','mine'=>'waiting']as$queue=>$other){
        $base=['csrf'=>'fixture-csrf','project_key'=>'fixture'];
        $before=count(file($tmp.'/loads.jsonl'));
        $receipt=cardRequest($second,'/manager/pipeline-api.php',$base+['action'=>'list','queue'=>$queue,'include_queue_count'=>true],$cookies['own']);
        $complement=cardRequest($second,'/manager/api.php',$base+['action'=>'counts','scope'=>'inbox_tabs','only_tab'=>$other],$cookies['own']);
        $newLoads=array_slice(file($tmp.'/loads.jsonl'),$before);
        cardCheck($queue.' list and complementary counts execute two authorized queue reads',$receipt['status']===200&&
            $receipt['body']['queue_count']===['queue'=>$queue,'project_key'=>'fixture']+$expectedTabs[$queue]
            &&$complement['body']===['ok'=>true,'counts'=>[$other=>$expectedTabs[$other]]]&&count($newLoads)===2);
    }
    $filtered=cardRequest($second,'/manager/pipeline-api.php',$base+['action'=>'list','queue'=>'waiting','include_queue_count'=>true,'lead_stage_key'=>'qualified'],$cookies['own']);
    cardCheck('a SQL-filtered list cannot issue an incomplete global tab count',$filtered['status']===200&&!isset($filtered['body']['queue_count']));
    $queries=array_map(static fn($line)=>json_decode($line,true),file($tmp.'/queries.jsonl',FILE_IGNORE_NEW_LINES));
    cardCheck('card conversation visibility is checked while session is still locked',array_filter($queries,static fn($row)=>($row['path']??'')==='/manager/pipeline-api.php'&&str_starts_with($row['sql'],'SELECT c.id,c.project_key,c.source_id,c.channel,')&&str_ends_with($row['sql'],'WHERE c.id=? LIMIT 1')&&!$row['active'])===[]);

    // Keep all original session/denial checks above unchanged. Observe real
    // endpoint wiring with the real auth/project owners, not a source substring.
    cardCheck('all existing card reads avoid the legacy project write',array_filter($queries,static fn($row)=>($row['path']??'')==='/manager/pipeline-api.php'&&($row['action']??'')==='detail'&&str_starts_with($row['sql'],'INSERT INTO projects '))===[]);
    $projectFile=$tmp.'/project.json';$readyProject=['id'=>1,'project_key'=>'fixture','display_name'=>'Fixture','is_active'=>1];
    $readCases=[
        ['latest','/manager/api.php',['action'=>'detail','conversation_id'=>42]],
        ['older','/manager/api.php',['action'=>'detail','conversation_id'=>42,'before_id'=>200]],
        ['quote','/manager/api.php',['action'=>'message_target','conversation_id'=>42,'source_message_id'=>999]],
        ['card','/manager/pipeline-api.php',['action'=>'detail','conversation_id'=>42]],
        ['search','/manager/api.php',['action'=>'message_search','conversation_id'=>42,'query'=>'transcript & retained']],
        ['search-context','/manager/api.php',['action'=>'message_context','conversation_id'=>42,'target_message_id'=>101]],
    ];$profiles=[];$sessionFile=$tmp.'/sessions/sess_'.substr($cookies['own'],strlen('anytour_manager_panel='));$sessionBefore=hash_file('sha256',$sessionFile);
    foreach($readCases as[$label,$path,$input]){
        file_put_contents($projectFile,json_encode($readyProject));$before=file_get_contents($projectFile);
        $observed=cardObservedRequest($second,$path,$input+['csrf'=>'fixture-csrf'],$cookies['own']);$result=$observed['response'];$body=$result['body'];
        $valid=$result['status']===200&&!empty($body['ok']);
        if(in_array($label,['latest','older'],true))$valid=$valid&&$body['conversation']['id']===42&&$body['messages'][0]['text']==='Synthetic transcript & retained'&&$body['messages'][0]['attachments']===[]&&$body['history']['mode']===($label==='older'?'older':'latest')&&$body['read_state']['last_read_message_id']===0;
        elseif($label==='quote')$valid=$valid&&$body['available']===false&&$body['conversation_id']===42;
        elseif($label==='search')$valid=$valid&&array_column($body['matches'],'message_id')===[999]&&!$body['has_more'];
        elseif($label==='search-context')$valid=$valid&&$body['available']===true&&$body['target_message_id']===101;
        else $valid=$valid&&$body['can_edit_pipeline']===true&&$body['degraded_components']===[];
        cardCheck($label.' actual HTTP read retains its payload',$valid);
        if(in_array($label,['latest','older'],true))cardCheck($label.' transcript projects the authorized travel kind',($body['conversation']['request_kind']??null)==='travel');
        cardCheck($label.' uses one project lookup and zero project writes',$observed['project_writes']===0&&$observed['bootstrap_queries']===1&&file_get_contents($projectFile)===$before);
        if(in_array($label,['search','search-context'],true))cardCheck($label.' releases the real HTTP session before message reads',array_filter($observed['queries'],static fn($row)=>str_contains($row['sql'],'FROM messages')&&$row['active'])===[]);
        $profiles[]=['read'=>$label,'project_writes'=>$observed['project_writes'],'project_bootstrap_queries'=>$observed['bootstrap_queries']];
    }
    echo 'SYNTHETIC_READ_BOOTSTRAP '.json_encode($profiles,JSON_THROW_ON_ERROR)."\n";
    cardCheck('read initialization preserves stored session identity and CSRF bytes',hash_file('sha256',$sessionFile)===$sessionBefore);
    foreach([0,2,3,4,5]as$index){[$label,$path,$input]=$readCases[$index];$observed=cardObservedRequest($second,$path,$input+['csrf'=>'fixture-csrf'],$cookies['admin']);$result=$observed['response'];$body=$result['body'];
        $access=match($label){'latest'=>(!empty($body['owner_read'])&&!empty($body['supervisor_read'])&&$body['read_state']===['acknowledge'=>false]),'quote'=>$body['available']===false,'search'=>array_column($body['matches'],'message_id')===[999],'search-context'=>$body['available']===true,default=>$body['can_edit_pipeline']===true};
        cardCheck('owner '.$label.' retains existing access without project writes',$result['status']===200&&!empty($body['ok'])&&$access&&$observed['project_writes']===0&&$observed['bootstrap_queries']===1);
    }
    foreach([['anonymous','',42,'fixture-csrf',401],['inactive',$cookies['inactive'],42,'fixture-csrf',401],['bad CSRF',$cookies['own'],42,'wrong',403],['denied project',$cookies['own'],43,'fixture-csrf',404],['denied group',$cookies['own'],44,'fixture-csrf',404],['missing',$cookies['own'],999,'fixture-csrf',404]]as[$label,$cookie,$id,$csrf,$status]){
        $observed=cardObservedRequest($second,'/manager/api.php',['action'=>'detail','conversation_id'=>$id,'csrf'=>$csrf],$cookie);$result=$observed['response'];
        cardCheck($label.' transcript stays denied without project writes',$result['status']===$status&&!isset($result['body']['messages'])&&!isset($result['body']['conversation'])&&!isset($result['body']['request_kind'])&&$observed['project_writes']===0&&($label!=='anonymous'||$observed['queries']===[]));
    }
    $startupCases=[
        ['manager startup','/manager/api.php',['action'=>'me'],'manager'],
        ['classic queue','/manager/api.php',['action'=>'list','queue'=>'all'],'conversations'],
        ['queue badges','/manager/api.php',['action'=>'counts','scope'=>'inbox_tabs'],'counts'],
        ['lead inbox','/manager/pipeline-api.php',['action'=>'list','queue'=>'all'],'conversations'],
    ];
    foreach($startupCases as [$label,$path,$input,$field]){
        file_put_contents($projectFile,json_encode($readyProject));$before=file_get_contents($projectFile);
        $observed=cardObservedRequest($second,$path,$input+['csrf'=>'fixture-csrf','project_key'=>'fixture'],$cookies['own']);
        $result=$observed['response'];$body=$result['body'];
        $authorized=$result['status']===200&&($body['ok']??false)===true&&is_array($body[$field]??null);
        if($field==='manager')$authorized=$authorized&&($body['manager']['id']??null)===7&&($body['csrf']??null)==='fixture-csrf';
        cardCheck($label.' reads the authorized payload without locking the project row',$authorized&&
            $observed['project_writes']===0&&$observed['bootstrap_queries']===1&&file_get_contents($projectFile)===$before);
    }
    foreach(['wrong_name','inactive','missing','lookup_failure']as$state){
        $project=$state==='missing'?null:$readyProject;if($state==='wrong_name')$project['display_name']='Operator-owned name';if($state==='inactive')$project['is_active']=0;if($state==='lookup_failure')$project['read_error']=true;
        foreach([0,2,3,4,5]as$index){[$label,$path,$input]=$readCases[$index];file_put_contents($projectFile,json_encode($project));$before=file_get_contents($projectFile);
            $observed=cardObservedRequest($second,$path,$input+['csrf'=>'fixture-csrf'],$cookies['own']);$result=$observed['response'];
            cardCheck($state.' '.$label.' fails closed without repair',$result['status']===503&&$result['body']===['ok'=>false,'error'=>'project_unavailable']&&$observed['project_writes']===0&&file_get_contents($projectFile)===$before);
        }
        // Startup still takes its existing repair path after read-only admission refuses.
        $recovery=cardObservedRequest($second,'/manager/api.php',['action'=>'me'],$cookies['own']);
        cardCheck($state.' retains the legacy startup lifecycle',$recovery['response']['status']===200&&$recovery['response']['body']['manager']['id']===7&&$recovery['response']['body']['csrf']==='fixture-csrf'&&$recovery['project_writes']===1&&$recovery['bootstrap_queries']===3);
        $again=cardObservedRequest($second,'/manager/pipeline-api.php',['action'=>'detail','conversation_id'=>42,'csrf'=>'fixture-csrf'],$cookies['own']);
        cardCheck($state.' next read independently validates recovered metadata',$again['response']['status']===200&&!empty($again['response']['body']['ok'])&&$again['project_writes']===0&&$again['bootstrap_queries']===1);
    }
    $write=cardObservedRequest($second,'/manager/api.php',['action'=>'ack_read','conversation_id'=>42,'message_ids'=>[],'read_context'=>str_repeat('a',64),'csrf'=>'fixture-csrf'],$cookies['own']);
    cardCheck('acknowledgement action keeps legacy bootstrap and invalid-input guard',$write['response']['status']===422&&$write['response']['body']['error']==='invalid_read_ack'&&$write['project_writes']===1);
    // A row lock in one chat must not block a different chat in the same login.
    foreach(['ack_read'=>'take','take'=>'send'] as $action=>$next){
        $blocked=['action'=>$action,'conversation_id'=>991,'csrf'=>'fixture-csrf'];
        if($action==='ack_read')$blocked+=['message_ids'=>[1],'read_context'=>str_repeat('a',64)];
        $held=cardStart($first,'/manager/api.php',$blocked,$cookies['own'],$action);
        cardWait($tmp.'/'.$action.'.entered');
        $command=['action'=>$next,'conversation_id'=>992,'csrf'=>'fixture-csrf'];
        if($next==='send')$command+=['text'=>'Synthetic only','operation_id'=>str_repeat('b',32)];
        $sibling=cardStart($second,'/manager/api.php',$command,$cookies['own']);
        $completed=cardPoll($sibling,0.75);
        touch($tmp.'/'.$action.'.release');
        $paused=cardFinish($held);$result=cardFinish($sibling);
        cardCheck("$next completes in the same session while $action waits for another conversation",$completed);
        cardCheck("$action and $next retain the service refusals for missing conversations",
            ($paused['body']['error']??null)===($action==='ack_read'?'read_context_changed':'unavailable')
            &&($result['body']['error']??null)===($next==='take'?'unavailable':'forbidden'));
    }
    $unknown=cardObservedRequest($second,'/manager/api.php',['action'=>'detail_extra','csrf'=>'fixture-csrf'],$cookies['own']);
    cardCheck('read action matching is exact and leaves other dispatch unchanged',$unknown['response']['status']===400&&$unknown['project_writes']===1);

    // Open the real transcript while one startup directory is still loading.
    // The parent controls the release, so completion order is the assertion.
    $directorySamples=[];
    foreach(['catalog','filter_options'] as $action){
        $request=['action'=>$action,'csrf'=>'fixture-csrf'];
        $entered=$tmp.'/'.$action.'.entered';
        $release=$tmp.'/'.$action.'.release';
        for($cycle=0;$cycle<3;$cycle++){
            @unlink($entered);@unlink($release);
            $held=cardStart($first,'/manager/pipeline-api.php',$request,$cookies['own'],$action);
            cardWait($entered);
            $detail=cardStart($second,'/manager/api.php',$data+['open_unread'=>true],$cookies['own']);
            $completed=cardPoll($detail,0.75);
            $observedMs=round((hrtime(true)-$detail['start'])/1e6,2);
            touch($release);
            $directory=cardFinish($held);$transcript=cardFinish($detail);
            cardCheck("chat opens before held $action ($cycle)",$completed);
            $directoryBody=$directory['body'];
            $expected=$action==='catalog'
                ?['ok'=>true,'stages'=>[['stage_key'=>'new']],'tags'=>[['id'=>3]],'outcomes'=>['open'=>'Open'],'close_reasons'=>['other'=>'Other']]
                :['ok'=>true,'filters'=>['projects'=>[['id'=>1,'project_key'=>'fixture','display_name'=>'Fixture','regional_scope_required'=>0]],
                    'sources'=>[['id'=>3,'source_key'=>'test','display_name'=>'Test source','channel'=>'max','project_key'=>'fixture','project_name'=>'Fixture']],'managers'=>[]]];
            cardCheck("$action and real chat retain their authorized data ($cycle)",$directory['status']===200&&$directoryBody===$expected
                &&$transcript['status']===200&&($transcript['body']['conversation']['id']??null)===42
                &&($transcript['body']['messages'][0]['text']??null)==='Synthetic transcript & retained');
            $directorySamples[]=['directory'=>$action,'chat_completed_before_release'=>$completed,'chat_observation_ms'=>$observedMs];
        }
        foreach([['anonymous','',401],['inactive',$cookies['inactive'],401],['bad CSRF',$cookies['own'],403]] as [$label,$cookie,$status]){
            $before=count(file($tmp.'/loads.jsonl'));
            $denied=cardRequest($second,'/manager/pipeline-api.php',
                ['action'=>$action,'csrf'=>$label==='bad CSRF'?'wrong':'fixture-csrf'],$cookie);
            cardCheck("$label cannot load $action",$denied['status']===$status&&empty($denied['body']['ok'])
                &&count(file($tmp.'/loads.jsonl'))===$before);
        }
        // Same CSRF/new manager and same manager/new CSRF exercise both fences.
        $session=bin2hex(random_bytes(16));$cookie='anytour_manager_panel='.$session;
        $seedPath='/manager/fixture-session.php?session='.$session.'&manager=';
        $seed=cardRequest($second,$seedPath.'7');
        if($seed['status']!==200)throw new RuntimeException('Cannot seed directory-change session');
        @unlink($entered);@unlink($release);
        $held=cardStart($first,'/manager/pipeline-api.php',$request,$cookie,$action);
        cardWait($entered);
        $change=cardStart($second,$seedPath.($action==='catalog'?'9':'7&rotate=1'));
        $changedBefore=cardPoll($change,0.75);
        touch($release);
        $changed=cardFinish($change);$late=cardFinish($held);
        cardCheck("late $action with a changed session returns no directory",$changedBefore&&$changed['status']===200
            &&$late['status']===($action==='catalog'?401:403)&&$late['body']===['ok'=>false,'error'=>$action==='catalog'?'unauthorized':'csrf']);
    }
    echo 'SYNTHETIC_DIRECTORY_CHAT_HTTP '.json_encode($directorySamples,JSON_THROW_ON_ERROR)."\n";

    $fallback=['action'=>'list','queue'=>'waiting','project_key'=>'fixture','csrf'=>'fixture-csrf'];
    $chat=['action'=>'detail','conversation_id'=>42,'csrf'=>'fixture-csrf'];
    $fallbackSamples=[];
    for($cycle=0;$cycle<3;$cycle++){
        @unlink($tmp.'/list.entered');@unlink($tmp.'/list.release');
        $held=cardStart($first,'/manager/api.php',$fallback,$cookies['own'],'list');
        cardWait($tmp.'/list.entered');
        $detail=cardStart($second,'/manager/api.php',$chat,$cookies['own']);
        $completed=cardPoll($detail,0.75);
        $elapsed=round((hrtime(true)-$detail['start'])/1e6,2);
        touch($tmp.'/list.release');
        $list=cardFinish($held);$transcript=cardFinish($detail);
        cardCheck("real chat opens while fallback list is held ($cycle)",$completed&&$transcript['status']===200
            &&($transcript['body']['messages'][0]['text']??null)==='Synthetic transcript & retained');
        cardCheck("fallback returns the original authorized list ($cycle)",$list['status']===200&&$list['body']===['ok'=>true,'conversations'=>[]]);
        $fallbackSamples[]=['chat_before_fallback_release'=>$completed,'chat_observation_ms'=>$elapsed];
    }
    echo 'SYNTHETIC_FALLBACK_CHAT_HTTP '.json_encode($fallbackSamples,JSON_THROW_ON_ERROR)."\n";
    foreach(['9','7&rotate=1'] as $changedIdentity){
        $session=bin2hex(random_bytes(16));$cookie='anytour_manager_panel='.$session;
        $seedPath='/manager/fixture-session.php?session='.$session.'&manager=';
        if(cardRequest($second,$seedPath.'7')['status']!==200)throw new RuntimeException('Cannot seed fallback-change session');
        @unlink($tmp.'/list.entered');@unlink($tmp.'/list.release');
        $held=cardStart($first,'/manager/api.php',$fallback,$cookie,'list');
        cardWait($tmp.'/list.entered');
        $change=cardStart($second,$seedPath.$changedIdentity);
        $changedBefore=cardPoll($change,0.75);
        touch($tmp.'/list.release');
        $changed=cardFinish($change);$late=cardFinish($held);
        cardCheck("a changed account or CSRF withholds the late fallback list ($changedIdentity)",$changedBefore&&$changed['status']===200
            &&$late['status']===($changedIdentity==='7&rotate=1'?403:401)&&$late['body']===['ok'=>false,'error'=>$changedIdentity==='7&rotate=1'?'csrf':'unauthorized']);
    }
    @unlink($tmp.'/list.entered');@unlink($tmp.'/list.release');
    $held=cardStart($first,'/manager/api.php',$fallback,$cookies['own'],'list');
    cardWait($tmp.'/list.entered');
    rename($tmp.'/sessions',$tmp.'/sessions-paused');
    try{
        touch($tmp.'/list.release');$late=cardFinish($held);
        cardCheck('session storage failing after the read withholds rows without expiring the login',
            $late['status']===503&&$late['body']===['ok'=>false,'error'=>'session_unavailable']);
    }finally{rename($tmp.'/sessions-paused',$tmp.'/sessions');}
} catch(Throwable $error){cardCheck('bounded actual HTTP/session fixture completes',false);echo $error->getMessage()."\n";if(is_file($tmp.'/server.log'))echo substr((string)file_get_contents($tmp.'/server.log'),-4000);}
finally {
    if(is_dir($tmp)){touch($tmp.'/read.release');touch($tmp.'/write.release');touch($tmp.'/list.release');touch($tmp.'/counts.release');touch($tmp.'/catalog.release');touch($tmp.'/filter_options.release');}
    foreach($streams as$stream)if(is_resource($stream))fclose($stream);
    foreach($servers as$server){proc_terminate($server['process']);proc_close($server['process']);}
    if(is_dir($tmp))cardRemove($tmp);
}
echo "TOTAL ".($passed+$failed)." | PASS $passed | FAIL $failed\n";exit($failed?1:0);

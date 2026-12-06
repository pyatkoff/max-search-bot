<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Execute byte-exact current outbound/recorder sources in an isolated app.
// Only their external dependencies are doubles: no config, real transport,
// provider or production DB is loaded. Feedback ownership/storage validation
// belongs to its own service suite; null below models its declined lookups.
final class DraftOutboundFixturePdo extends PDO
{
    public $afterCommit=null;
    public function commit(): bool {$ok=parent::commit();if($this->afterCommit){$hook=$this->afterCommit;$this->afterCommit=null;$hook($this);}return $ok;}
}

final class DraftOutboundFixture
{
    public static ?PDO $pdo = null;
    public static bool $configured = true;
    public static bool $visible = true;
    public static bool $delivered = true;
    public static bool $duplicate = false;
    public static bool $locked = true;
    public static string $channel = 'telegram';
    public static string $feedbackMode = 'available';
    public static string $proposal = '';
    public static string $recipient='synthetic-chat-42',$project='synthetic-project';
    public static int $assigned=7,$source=0;
    public static $afterAcquire=null;
    public static $duringSend=null;
    public static array $trace = [];
    public static int $connections = 0;
    public static string $nativeId = 'synthetic-delivery-id';

    public static function reset(string $channel = 'telegram'): PDO
    {
        self::$configured = self::$visible = self::$delivered = self::$locked = true;
        self::$duplicate = false;
        self::$nativeId = 'synthetic-delivery-id';
        self::$channel = $channel;self::$recipient='synthetic-chat-42';self::$project='synthetic-project';self::$assigned=7;self::$source=0;self::$afterAcquire=null;self::$duringSend=null;
        self::$feedbackMode = 'available';
        self::$proposal = 'Вариант <b>море</b> & "номер"';
        self::$trace = [];
        self::$connections = 0;
        $pdo = new DraftOutboundFixturePdo('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        ]);
        $pdo->sqliteCreateFunction('NOW', static fn(): string=>'2026-10-19 12:00:00');
        $pdo->sqliteCreateFunction('JSON_UNQUOTE',static fn($value)=>$value,1);
        $pdo->exec("CREATE TABLE conversations (id INTEGER PRIMARY KEY,last_message_at TEXT);
CREATE TABLE messages (id INTEGER PRIMARY KEY AUTOINCREMENT,conversation_id INTEGER,direction TEXT,sender_type TEXT,sender_id TEXT,channel TEXT,external_message_id TEXT,text TEXT,metadata_json TEXT);
CREATE TABLE conversation_events (id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,created_at TEXT,payload_json TEXT);
CREATE TABLE manager_ai_drafts(draft_id TEXT PRIMARY KEY,conversation_id INTEGER,manager_id INTEGER,project_key TEXT);
CREATE TABLE manager_ai_sent_texts(message_id INTEGER PRIMARY KEY,draft_id TEXT,conversation_id INTEGER,manager_id INTEGER,project_key TEXT,text_value TEXT,text_sha256 TEXT);
INSERT INTO manager_ai_drafts VALUES('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',42,7,'synthetic-project');
INSERT INTO conversations VALUES (42,'2026-10-18 12:00:00');");
        self::$pdo = $pdo;
        return $pdo;
    }

    public static function events(string $name): array
    {
        return array_values(array_filter(self::$trace, static fn(array $item): bool=>$item['event'] === $name));
    }

    public static function rows(): array
    {
        return self::$pdo->query('SELECT * FROM messages ORDER BY id')->fetchAll();
    }
}

class ConversationDb
{
    public static function isConfigured(): bool { return DraftOutboundFixture::$configured; }
    public static function connection(): PDO
    {
        ++DraftOutboundFixture::$connections;
        return DraftOutboundFixture::$pdo;
    }
}
class ManagerConversationService
{
    public static function visibleConversation(int $conversationId, int $managerId): ?array
    {
        if (!DraftOutboundFixture::$visible || $conversationId !== 42 || $managerId !== 7) return null;
        return ['id'=>42,'manager_id'=>DraftOutboundFixture::$assigned,'status'=>'manager','project_key'=>DraftOutboundFixture::$project,
            'source_id'=>DraftOutboundFixture::$source,'channel'=>DraftOutboundFixture::$channel,'external_chat_id'=>DraftOutboundFixture::$recipient];
    }
}
class ManagerSendGuardService
{
    public static function acquire(int $conversationId, int $managerId): bool {if(DraftOutboundFixture::$afterAcquire){$hook=DraftOutboundFixture::$afterAcquire;DraftOutboundFixture::$afterAcquire=null;$hook();}return DraftOutboundFixture::$locked; }
    public static function isImmediateDuplicate(int $conversationId, string $text): bool { return DraftOutboundFixture::$duplicate; }
    public static function release(int $conversationId, int $managerId): void
    {
        DraftOutboundFixture::$trace[] = ['event'=>'release','args'=>[$conversationId,$managerId]];
    }
}
class ManagerAiDraftFeedbackService
{
    public static function forMessage(int $conversationId, int $managerId, string $projectKey, ?string $draftId, string $text): ?array
    {
        DraftOutboundFixture::$trace[] = ['event'=>'feedback','args'=>func_get_args()];
        if (DraftOutboundFixture::$feedbackMode !== 'available') return null;
        return ['draft_id'=>$draftId,
            'text_matches_proposal'=>trim($text) === trim(DraftOutboundFixture::$proposal),
            'sent_text_sha256'=>hash('sha256',trim($text))];
    }
}
class ConversationControlService
{
    public static function event(int $conversationId, string $eventType, string $actorType, int $actorId, array $payload): bool
    {
        DraftOutboundFixture::$trace[] = ['event'=>'control','type'=>$eventType,'payload'=>$payload];
        return true;
    }
}
class ManagerPushService
{
    public static function notifyConversation(int $conversationId, string $notice): void
    {
        DraftOutboundFixture::$trace[] = ['event'=>'push'];
    }
}
class MetrikaConversionGoalService
{
    public static function managerReply(int $conversationId): void
    {
        DraftOutboundFixture::$trace[] = ['event'=>'reply_goal'];
    }
}
class ProjectConfig
{
    public static function projectId(): string { return 'synthetic-project'; }
}
class ProjectMaxMessengerFactory
{
    public static function forConversation(array $conversation, string $senderType = 'manager'): ?MaxMessengerAdapter
    {
        if (($conversation['channel'] ?? null) !== 'max'
            || ($conversation['project_key'] ?? null) !== ProjectConfig::projectId()) return null;
        return new MaxMessengerAdapter(null,null,$senderType,null,false);
    }
}
class ManagerDeliveryStateService
{
    public static function maxRestartsAfter(array $events): array { return []; }
}
class RoutingAccessService
{
    public static function lockConversationVisibilityInputs(int $actor,array $conversation): bool { return true; }
}
// Only this outbound-boundary suite doubles the scoped proof owner. Its actual
// persistence and task effects execute in the calculation service regression.
class ManagerPromiseCalculationService
{
    public static function senderIdentity(array $c): array
    {
        return ['conversation_id'=>(int)$c['id'],'project_key'=>$c['project_key'],'source_id'=>(int)$c['source_id'],
            'channel'=>$c['channel'],'external_chat_id'=>$c['external_chat_id'],'manager_id'=>(int)$c['manager_id'],'status'=>$c['status']];
    }
}
class DiagnosticLogger
{
    public static function log(...$args): void
    {
        DraftOutboundFixture::$trace[] = ['event'=>'recorder_failure','stage'=>$args[2]['stage'] ?? null];
    }
}
abstract class DraftOutboundAdapter
{
    public function __construct(...$args)
    {
        DraftOutboundFixture::$trace[] = ['event'=>'adapter_construct','class'=>static::class,'args'=>$args];
    }
    public function send($chatId, string $text): bool
    {
        DraftOutboundFixture::$trace[] = ['event'=>'adapter_send','args'=>func_get_args()];
        if(DraftOutboundFixture::$duringSend){$hook=DraftOutboundFixture::$duringSend;DraftOutboundFixture::$duringSend=null;$hook();}
        return DraftOutboundFixture::$delivered;
    }
    public function sendMedia($chatId, string $type, string $path, string $name, string $mime, string $caption, string $preview): bool
    {
        DraftOutboundFixture::$trace[] = ['event'=>'adapter_media','args'=>func_get_args()];
        if(DraftOutboundFixture::$duringSend){$hook=DraftOutboundFixture::$duringSend;DraftOutboundFixture::$duringSend=null;$hook();}
        return DraftOutboundFixture::$delivered;
    }
    public function lastExternalMessageId(): string { return DraftOutboundFixture::$nativeId; }
}
class MaxMessengerAdapter extends DraftOutboundAdapter {}
class TelegramMessengerAdapter extends DraftOutboundAdapter {}
class WebsiteMessengerAdapter extends DraftOutboundAdapter {}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir().'/manager-ai-outbound-'.bin2hex(random_bytes(6));
$passed = 0;
function draftOutboundCheck(string $name, bool $ok): void
{
    global $passed;
    if (!$ok) throw new RuntimeException('FAIL '.$name);
    ++$passed;
    echo 'PASS '.$name."\n";
}

function draftOutboundMetadata(string $json): array
{
    $clock=ConversationRecordClock::read($json);
    draftOutboundCheck('canonical row carries a fresh server recording instant',is_int($clock)&&$clock>=time()-10&&$clock<=time());
    $metadata=json_decode($json,true);$boundary=$metadata[ManagerReplyQueueService::SEND_BOUNDARY]??null;
    draftOutboundCheck('successful canonical row carries typed pre-transport frontiers',is_array($boundary)&&$boundary['version']===1&&is_int($boundary['customer_message_id'])&&is_int($boundary['request_event_id']));
    unset($metadata['_recorded_clock'],$metadata[ManagerReplyQueueService::SEND_BOUNDARY]);return $metadata;
}

function draftOutboundTelegramTransport(string $root,string $parent): void
{
    $dir=$parent.'/telegram-transport';
    foreach ([$dir,$dir.'/services',$dir.'/integrations',$dir.'/contracts'] as $path) mkdir($path,0700);
    foreach (['ManagerConversationService','ManagerPushService','ManagerSendGuardService','ManagerDeliveryStateService',
        'ConversationDb','ConversationRecorder','MetrikaConversionGoalService','ProjectMaxMessengerFactory',
        'ProjectTelegramMessengerFactory','ManagerReplyQueueService','DiagnosticLogger'] as $dependency)
        file_put_contents($dir.'/services/'.$dependency.'.php',"<?php\n// Isolated external dependency only.\n");
    file_put_contents($dir.'/integrations/WebsiteMessengerAdapter.php',"<?php\n");
    foreach (['integrations/TelegramMessengerAdapter.php','services/ManagerOutboundService.php','services/AppleService39ReplyFence.php',
        'services/ManagerSendAttemptService.php','contracts/MessengerInterface.php','contracts/OutboundMetadataMessengerInterface.php'] as $path) {
        if (!copy($root.'/'.$path,$dir.'/'.$path)) throw new RuntimeException('Cannot copy Telegram transport source');
        draftOutboundCheck($path.' executes exact bytes in the isolated transport process',hash_file('sha256',$root.'/'.$path)===hash_file('sha256',$dir.'/'.$path));
    }
    $worker= <<<'PHP'
<?php
declare(strict_types=1);
// Disabled native curl functions are replaced only inside this subprocess.
// The real adapter, outbound service and durable receipt service remain intact.
final class TelegramResultFixture
{
    public static PDO $pdo;
    public static TelegramMessengerAdapter $adapter;
    public static $response=false;
    public static int $http=0,$errno=0,$calls=0,$passed=0;
    public static array $events=[],$logs=[],$messages=[];
    public static function row(): array {return ['id'=>42,'manager_id'=>7,'status'=>'manager','project_key'=>'appleservice39','source_id'=>3,'channel'=>'telegram','external_chat_id'=>'123456789'];}
}
foreach (['CURLOPT_RETURNTRANSFER','CURLOPT_POST','CURLOPT_POSTFIELDS','CURLOPT_CONNECTTIMEOUT','CURLOPT_TIMEOUT','CURLINFO_HTTP_CODE'] as $i=>$name) if(!defined($name))define($name,$i+1);
function curl_init($url) {if($url!=='https://api.telegram.org/botfixture-private-token/sendMessage'&&$url!=='https://api.telegram.org/botfixture-private-token/sendDocument')throw new RuntimeException('Unexpected synthetic destination');return new stdClass();}
function curl_setopt($handle,$option,$value): bool {return true;}
function curl_exec($handle) {TelegramResultFixture::$calls++;return TelegramResultFixture::$response;}
function curl_errno($handle): int {return TelegramResultFixture::$errno;}
function curl_error($handle): string {return 'fixture-private-curl-error';}
function curl_getinfo($handle,$option): int {return TelegramResultFixture::$http;}
function curl_close($handle): void {}
if(!class_exists('CURLFile')){class CURLFile{public function __construct(...$args){}}}
class ConversationDb {public static function connection(): PDO {return TelegramResultFixture::$pdo;}}
class ManagerConversationService {public static function visibleConversation(int $id,int $actor): ?array {return $id===42&&$actor===7?TelegramResultFixture::row():null;}}
class ManagerSendGuardService {public static function acquire(...$args): bool{return true;}public static function release(...$args): void{}public static function isImmediateDuplicate(...$args): bool{return false;}}
class ManagerReplyQueueService {public const SEND_BOUNDARY='reply_boundary';public static function captureSendBoundary(int $id): array{return ['version'=>1,'customer_message_id'=>0,'request_event_id'=>0];}}
class ProjectTelegramMessengerFactory {public static function forConversation(...$args): TelegramMessengerAdapter{return TelegramResultFixture::$adapter;}}
class ConversationControlService {public static function event(...$args): bool {if($args[1]==='repair_manager_send_started'){TelegramResultFixture::$pdo->prepare('INSERT INTO conversation_events VALUES(?,?)')->execute([$args[0],$args[1]]);return true;}TelegramResultFixture::$events[]=$args;return true;}}
class ManagerPushService {public static function notifyConversation(...$args): void{}}
class ProjectConfig {public static function projectId(): string{return 'anytour';}}
class MetrikaConversionGoalService {public static function managerReply(...$args): void{throw new RuntimeException('Foreign project conversion');}}
class ConversationRecorder {public static function outboundForConversation(...$args): bool{TelegramResultFixture::$messages[]=$args;return true;}public static function attachmentPreview(...$args): string{return 'File';}}
class DiagnosticLogger {public static function log(...$args): void{TelegramResultFixture::$logs[]=$args;}public static function error(...$args): void{TelegramResultFixture::$logs[]=$args;}}
require __DIR__.'/integrations/TelegramMessengerAdapter.php';
require __DIR__.'/services/ManagerOutboundService.php';
function tgResultCheck(string $label,bool $ok): void {if(!$ok)throw new RuntimeException($label);TelegramResultFixture::$passed++;}
function tgResultReply(int $http,int $errno,$body): void {TelegramResultFixture::$http=$http;TelegramResultFixture::$errno=$errno;TelegramResultFixture::$response=is_array($body)?json_encode($body):$body;}
function tgResultSend(int $id): array {return ManagerOutboundService::sendAttempt(42,7,str_pad(dechex($id),32,'0',STR_PAD_LEFT),'Синтетический ответ');}
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
TelegramResultFixture::$pdo=$pdo;
$pdo->exec("CREATE TABLE managers(id INTEGER PRIMARY KEY,is_active INTEGER);INSERT INTO managers VALUES(7,1);
CREATE TABLE conversations(id INTEGER PRIMARY KEY);INSERT INTO conversations VALUES(42);
CREATE TABLE conversation_events(conversation_id INTEGER,event_type TEXT);
CREATE TABLE manager_send_attempts(manager_id INTEGER,operation_id TEXT,conversation_id INTEGER,context_hash TEXT,request_hash TEXT,operation_kind TEXT,state TEXT,result_json TEXT,created_at TEXT,updated_at TEXT,PRIMARY KEY(manager_id,operation_id))");
TelegramResultFixture::$adapter=new TelegramMessengerAdapter(null,'manager',false,'fixture-private-token','123456789');
$cases=[
    ['blocked',403,0,['ok'=>false,'error_code'=>403,'description'=>'Forbidden: bot was blocked by the user; fixture-private-description'],'rejected','blocked'],
    ['other forbidden',403,0,['ok'=>false,'error_code'=>403,'description'=>'Other fixture-private-description'],'rejected','provider_rejected'],
    ['bad request',400,0,['ok'=>false,'error_code'=>400,'description'=>'Bad fixture-private-description'],'rejected','provider_rejected'],
    ['bad credentials',401,0,['ok'=>false,'error_code'=>401,'description'=>'fixture-private-description'],'rejected','connection_unavailable'],
    ['not found',404,0,['ok'=>false,'error_code'=>404],'rejected','provider_rejected'],
    ['timeout',0,28,false,'unknown',null],
    ['partial forbidden',403,28,['ok'=>false,'error_code'=>403],'unknown',null],
    ['gateway forbidden',403,0,'<html>fixture-private-description</html>','unknown',null],
    ['malformed JSON',400,0,'{','unknown',null],
    ['missing provider error',400,0,['ok'=>false],'unknown',null],
    ['string provider error',400,0,['ok'=>false,'error_code'=>'400'],'unknown',null],
    ['inconsistent provider error',400,0,['ok'=>false,'error_code'=>403],'unknown',null],
    ['successful HTTP with refusal',200,0,['ok'=>false,'error_code'=>400],'unknown',null],
    ['refused HTTP with success',400,0,['ok'=>true,'result'=>['message_id'=>1]],'unknown',null],
];
foreach([408,409,429,500,503] as $http)$cases[]=['ambiguous '.$http,$http,0,['ok'=>false,'error_code'=>$http],'unknown',null];
foreach($cases as $i=>[$label,$http,$errno,$body,$state,$category]){
    tgResultReply($http,$errno,$body);$before=TelegramResultFixture::$calls;$id=$i+1;$operation=str_pad(dechex($id),32,'0',STR_PAD_LEFT);
    $result=tgResultSend($id);
    tgResultCheck($label.' must retain its actual delivery classification',($result['attempt']['state']??null)===$state&&($result['failure']['category']??null)===$category);
    tgResultCheck($label.' runs exactly one actual adapter request',TelegramResultFixture::$calls===$before+1);
    $rows=$pdo->query('SELECT * FROM manager_send_attempts ORDER BY operation_id')->fetchAll();
    tgResultCheck($label.' receipt is readable without transport',(ManagerSendAttemptService::receipt(7,42,$operation)['attempt']['state']??null)===$state);
    tgResultCheck($label.' replay and cancel retain the original outcome',tgResultSend($id)===$result&&(ManagerSendAttemptService::cancel(7,42,$operation)['attempt']['state']??null)===$state&&TelegramResultFixture::$calls===$before+1);
    tgResultCheck($label.' repeated checks do not rewrite any old receipt',$rows===$pdo->query('SELECT * FROM manager_send_attempts ORDER BY operation_id')->fetchAll());
    $public=json_encode([$result,TelegramResultFixture::$logs,TelegramResultFixture::$events,$rows]);
    tgResultCheck($label.' safe diagnostics contain no provider text token or recipient',!str_contains($public,'fixture-private-')&&!str_contains($public,'123456789'));
}
tgResultCheck('refused and uncertain delivery never create a false outbound message',TelegramResultFixture::$messages===[]);
tgResultReply(200,0,['ok'=>true,'result'=>['message_id'=>713]]);$before=TelegramResultFixture::$calls;
$result=tgResultSend(100);
tgResultCheck('success following a refusal clears the old adapter failure',($result['attempt']['state']??null)==='confirmed'&&TelegramResultFixture::$adapter->lastFailure()===null&&TelegramResultFixture::$adapter->lastExternalMessageId()==='713'&&count(TelegramResultFixture::$messages)===1);
tgResultCheck('confirmed receipt never calls Telegram twice',tgResultSend(100)===$result&&TelegramResultFixture::$calls===$before+1);
$before=TelegramResultFixture::$calls;
TelegramResultFixture::$adapter=new TelegramMessengerAdapter(null,'manager',false,'fixture-private-token','987654321');
$result=tgResultSend(101);
tgResultCheck('wrong recipient is distinct zero-dispatch rejection',($result['attempt']['state']??null)==='rejected'&&($result['failure']['category']??null)==='attempt_context_changed'&&TelegramResultFixture::$calls===$before);
TelegramResultFixture::$adapter=new TelegramMessengerAdapter(null,'manager',false,'','123456789');
$result=tgResultSend(102);
tgResultCheck('missing token is distinct zero-dispatch rejection',($result['attempt']['state']??null)==='rejected'&&($result['failure']['category']??null)==='connection_unavailable'&&TelegramResultFixture::$calls===$before);
TelegramResultFixture::$adapter=new TelegramMessengerAdapter(null,'manager',false,'fixture-private-token','123456789');
tgResultReply(400,0,['ok'=>false,'error_code'=>400,'description'=>'fixture-private-description']);
tgResultCheck('ordinary media preserves the same explicit provider refusal',!ManagerOutboundService::sendMedia(42,7,__FILE__,'synthetic.txt','text/plain','Synthetic caption')&&(ManagerOutboundService::lastFailure()['category']??null)==='provider_rejected'&&ManagerSendAttemptService::isDefiniteMediaFailure(ManagerOutboundService::lastFailure()));
$before=TelegramResultFixture::$calls;
tgResultCheck('missing media is not reported as uncertain delivery',!TelegramResultFixture::$adapter->sendMedia('123456789','file',__DIR__.'/missing','synthetic.txt','text/plain')&&TelegramResultFixture::$adapter->lastFailure()===['category'=>'not_dispatched','http_code'=>0,'reason'=>'file_unavailable']&&TelegramResultFixture::$calls===$before);
echo json_encode(['passed'=>TelegramResultFixture::$passed]);
PHP;
    file_put_contents($dir.'/worker.php',$worker);
    $disabled=array_filter(array_unique(array_merge(explode(',',(string)ini_get('disable_functions')),['curl_init','curl_setopt','curl_exec','curl_errno','curl_error','curl_getinfo','curl_close'])));
    $process=proc_open([PHP_BINARY,'-d','disable_functions='.implode(',',$disabled),$dir.'/worker.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,$dir);
    if(!is_resource($process))throw new RuntimeException('Cannot start isolated Telegram transport regression');
    fclose($pipes[0]);$output=stream_get_contents($pipes[1]);fclose($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[2]);$status=proc_close($process);
    if($status!==0)throw new RuntimeException('Telegram transport regression failed: '.$error.$output);
    $result=json_decode($output,true);
    draftOutboundCheck('actual Telegram adapter through canonical outbound and durable receipts passes isolated outcomes',is_array($result)&&($result['passed']??0)===121);
}

try {
    foreach ([$tmp,$tmp.'/services',$tmp.'/integrations'] as $directory) mkdir($directory,0700);
    foreach (['ManagerConversationService','ManagerPushService','ManagerSendGuardService',
        'ManagerDeliveryStateService','ConversationDb','ManagerAiDraftFeedbackService',
        'MetrikaConversionGoalService','ProjectConfig','ProjectMaxMessengerFactory','RoutingAccessService','ManagerPromiseCalculationService'] as $dependency) {
        file_put_contents($tmp.'/services/'.$dependency.'.php', "<?php\n// Dependency supplied by the isolated regression.\n");
    }
    foreach (['MaxMessengerAdapter','TelegramMessengerAdapter','WebsiteMessengerAdapter'] as $adapter) {
        file_put_contents($tmp.'/integrations/'.$adapter.'.php', "<?php\n// Synthetic adapter only.\n");
    }
    file_put_contents($tmp.'/config.php', "<?php\nthrow new LogicException('real_bootstrap_forbidden_in_outbound_fixture');\n");
    foreach (['ConversationRecordClock','ManagerReplyQueueService','ManagerOutboundService','AppleService39ReplyFence','ProjectTelegramMessengerFactory','ConversationRecorder','ManagerSendAttemptService','ManagerAiSentTextService','ManagerMediaCache'] as $service) {
        $source = $root.'/services/'.$service.'.php';
        $target = $tmp.'/services/'.$service.'.php';
        if (!copy($source,$target)) throw new RuntimeException('Cannot copy canonical service');
        draftOutboundCheck($service.' executes exact current canonical bytes',hash_file('sha256',$source) === hash_file('sha256',$target));
    }
    require $tmp.'/services/ManagerOutboundService.php';
    draftOutboundCheck('SQLite is required for real canonical recorder writes',in_array('sqlite',PDO::getAvailableDrivers(),true));

    $draftId = str_repeat('a',32);
    foreach (['telegram','max','website'] as $channel) {
        $pdo = DraftOutboundFixture::reset($channel);
        $raw = " \n".DraftOutboundFixture::$proposal."\t ";
        $trimmed = trim($raw);
        $escaped = htmlspecialchars($trimmed,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        draftOutboundCheck($channel.' delivered AI-associated text succeeds',ManagerOutboundService::send(42,7,$raw,$draftId));
        $feedback = DraftOutboundFixture::events('feedback');
        $rows = DraftOutboundFixture::rows();
        $meta = draftOutboundMetadata((string)($rows[0]['metadata_json'] ?? ''));
        $expectedFeedback = ['draft_id'=>$draftId,'text_matches_proposal'=>true,'sent_text_sha256'=>hash('sha256',$trimmed)];
        draftOutboundCheck($channel.' feedback gets authenticated scope and original trimmed text',
            count($feedback) === 1 && $feedback[0]['args'] === [42,7,'synthetic-project',$draftId,$trimmed]);
        draftOutboundCheck($channel.' adapter and canonical row receive the same escaped text',
            DraftOutboundFixture::events('adapter_send')[0]['args'] === ['synthetic-chat-42',$escaped]
            && count($rows) === 1 && $rows[0]['text'] === $escaped && $escaped !== $trimmed);
        draftOutboundCheck($channel.' minimal AI metadata is atomic with one canonical message row',
            $meta === ['project_key'=>'synthetic-project','ai_draft'=>$expectedFeedback]
            && (int)$rows[0]['id'] > 0 && (int)$rows[0]['id'] === (int)$pdo->lastInsertId()
            && (int)$rows[0]['conversation_id'] === 42 && $rows[0]['direction'] === 'outbound'
            && $rows[0]['sender_type'] === 'manager' && $rows[0]['sender_id'] === '7' && $rows[0]['channel'] === $channel);
        draftOutboundCheck($channel.' keeps original text hash distinct from escaped transport hash',
            $meta['ai_draft']['sent_text_sha256'] !== hash('sha256',$escaped)
            && $rows[0]['external_message_id'] === ($channel === 'website' ? null : 'synthetic-delivery-id'));
        $receipt=$pdo->query('SELECT * FROM manager_ai_sent_texts')->fetch();
        draftOutboundCheck($channel.' initial plaintext is privately bound to the exact canonical message',
            $receipt['message_id']===$rows[0]['id']&&$receipt['draft_id']===$draftId&&$receipt['conversation_id']===42
            &&$receipt['manager_id']===7&&$receipt['project_key']==='synthetic-project'
            &&$receipt['text_value']===$trimmed&&$receipt['text_sha256']===$expectedFeedback['sent_text_sha256']);
        $names = array_column(DraftOutboundFixture::$trace,'event');
        $constructed = DraftOutboundFixture::events('adapter_construct')[0]['args'];
        draftOutboundCheck($channel.' feedback follows successful adapter delivery and guard releases',
            array_search('adapter_send',$names,true) < array_search('feedback',$names,true)
            && count(DraftOutboundFixture::events('release')) === 1);
        draftOutboundCheck($channel.' AI association is not attached to lifecycle event payloads',
            DraftOutboundFixture::events('control') === [['event'=>'control','type'=>'manager_message',
                'payload'=>['channel'=>$channel,'project_key'=>'synthetic-project']]]);
        draftOutboundCheck($channel.' adapter remains explicitly non-mirroring',
            $constructed[count($constructed)-1] === false);
    }

    DraftOutboundFixture::reset();
    $edited = 'Другой текст <проверка> & дата';
    draftOutboundCheck('edited draft text still delivers',ManagerOutboundService::send(42,7,$edited,$draftId));
    $meta = draftOutboundMetadata(DraftOutboundFixture::rows()[0]['metadata_json']);
    draftOutboundCheck('edited text retains draft identity but hashes the sent original text',
        $meta['ai_draft'] === ['draft_id'=>$draftId,'text_matches_proposal'=>false,'sent_text_sha256'=>hash('sha256',$edited)]);

    $receipt=DraftOutboundFixture::$pdo->query('SELECT * FROM manager_ai_sent_texts')->fetch();
    DraftOutboundFixture::$pdo->exec("UPDATE messages SET text='Later provider edit' WHERE id=1");
    draftOutboundCheck('later message edits preserve the changed manager initial text',
        DraftOutboundFixture::$pdo->query('SELECT * FROM manager_ai_sent_texts')->fetch()===$receipt&&$receipt['text_value']===$edited);
    draftOutboundCheck('duplicate receipt cannot overwrite or relink initial text',
        !ManagerAiSentTextService::record(DraftOutboundFixture::$pdo,1,42,'manager','7',htmlspecialchars($edited,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),$meta,$edited)
        &&DraftOutboundFixture::$pdo->query('SELECT * FROM manager_ai_sent_texts')->fetch()===$receipt);
    foreach(['missing_store','receipt_write_failure','touch_failure'] as $failure){
        $pdo=DraftOutboundFixture::reset();
        if($failure==='missing_store')$pdo->exec('DROP TABLE manager_ai_sent_texts');
        elseif($failure==='receipt_write_failure')$pdo->exec("CREATE TRIGGER reject_receipt BEFORE INSERT ON manager_ai_sent_texts BEGIN SELECT RAISE(FAIL,'synthetic_capture_failure'); END");
        else $pdo->exec("CREATE TRIGGER reject_touch BEFORE UPDATE ON conversations BEGIN SELECT RAISE(FAIL,'synthetic_touch_failure'); END");
        draftOutboundCheck($failure.' cannot change successful transport or repeat message insertion',
            ManagerOutboundService::send(42,7,$edited,$draftId)&&count(DraftOutboundFixture::rows())===1
            &&count(DraftOutboundFixture::events('adapter_send'))===1);
        if($failure==='touch_failure')draftOutboundCheck('initial receipt survives a later recorder touch failure',
            $pdo->query('SELECT text_value FROM manager_ai_sent_texts')->fetchColumn()===$edited);
    }
    $pdo=DraftOutboundFixture::reset();$unicode=str_repeat('🧳',19980)."\nA &amp; <b> literal";
    draftOutboundCheck('near-limit Unicode and literal entities retain exact original plaintext',ManagerOutboundService::send(42,7,$unicode,$draftId)
        &&$pdo->query('SELECT text_value FROM manager_ai_sent_texts')->fetchColumn()===$unicode);
    $originalRow=DraftOutboundFixture::rows()[0];$originalMeta=json_decode($originalRow['metadata_json'],true);$before=$pdo->query('SELECT * FROM manager_ai_sent_texts')->fetchAll();
    foreach([[999,'manager','7'],[42,'ai','7'],[42,'manager','8']] as [$cid,$kind,$actor]){
        draftOutboundCheck('wrong message scope cannot attach or replace initial text '.implode(':',[$cid,$kind,$actor]),
            !ManagerAiSentTextService::record($pdo,1,$cid,$kind,$actor,$originalRow['text'],$originalMeta,$unicode)
            &&$pdo->query('SELECT * FROM manager_ai_sent_texts')->fetchAll()===$before);
    }
    $pdo=DraftOutboundFixture::reset();$tooLong=str_repeat('🧳',20001);
    draftOutboundCheck('oversized optional evidence does not clip text or change delivery',ManagerOutboundService::send(42,7,$tooLong,$draftId)
        &&count(DraftOutboundFixture::rows())===1&&(int)$pdo->query('SELECT COUNT(*) FROM manager_ai_sent_texts')->fetchColumn()===0);
    DraftOutboundFixture::reset();
    draftOutboundCheck('legacy three-argument text send still works',ManagerOutboundService::send(42,7,'Обычный ответ'));
    draftOutboundCheck('null draft ID performs no feedback lookup and stores no association',
        DraftOutboundFixture::events('feedback') === []
        && draftOutboundMetadata(DraftOutboundFixture::rows()[0]['metadata_json']) === ['project_key'=>'synthetic-project']);
    foreach (['missing_draft','invalid_draft','foreign_scope','unavailable_store'] as $mode) {
        DraftOutboundFixture::reset();
        DraftOutboundFixture::$feedbackMode = $mode;
        $id = $mode === 'invalid_draft' ? 'not-a-valid-draft-id' : $draftId;
        draftOutboundCheck($mode.' feedback cannot block delivered customer text',ManagerOutboundService::send(42,7,'Ответ без связи',$id));
        draftOutboundCheck($mode.' leaves the canonical row without AI metadata',
            count(DraftOutboundFixture::rows()) === 1
            && draftOutboundMetadata(DraftOutboundFixture::rows()[0]['metadata_json']) === ['project_key'=>'synthetic-project']);
    }

    DraftOutboundFixture::reset();
    draftOutboundCheck('initial send creates one associated row',ManagerOutboundService::send(42,7,'Повторяемый ответ',$draftId));
    DraftOutboundFixture::$trace = [];
    DraftOutboundFixture::$connections = 0;
    DraftOutboundFixture::$duplicate = true;
    draftOutboundCheck('suppressed duplicate remains legacy success',ManagerOutboundService::send(42,7,'Повторяемый ответ',$draftId));
    draftOutboundCheck('duplicate does not query feedback, redeliver, or call the real recorder',
        DraftOutboundFixture::events('feedback') === [] && DraftOutboundFixture::events('adapter_send') === []
        && DraftOutboundFixture::$connections === 0 && count(DraftOutboundFixture::rows()) === 1
        && (int)DraftOutboundFixture::$pdo->query('SELECT COUNT(*) FROM manager_ai_sent_texts')->fetchColumn()===1
        && array_column(DraftOutboundFixture::events('control'),'type') === ['manager_message_suppressed_duplicate']);

    DraftOutboundFixture::reset();
    DraftOutboundFixture::$delivered = false;
    draftOutboundCheck('failed delivery remains false',ManagerOutboundService::send(42,7,'Не доставлено',$draftId) === false);
    draftOutboundCheck('failed delivery cannot query feedback or create associated recorder row',
        DraftOutboundFixture::events('feedback') === [] && DraftOutboundFixture::rows() === []
        && (int)DraftOutboundFixture::$pdo->query('SELECT COUNT(*) FROM manager_ai_sent_texts')->fetchColumn()===0
        && DraftOutboundFixture::$connections === 1 && count(DraftOutboundFixture::events('push')) === 1
        && count(DraftOutboundFixture::events('release')) === 1 && ManagerOutboundService::lastFailure() !== null);

    foreach (['unconfigured','insert_failure'] as $failure) {
        $pdo = DraftOutboundFixture::reset();
        if ($failure === 'unconfigured') DraftOutboundFixture::$configured = false;
        else $pdo->exec("CREATE TRIGGER reject_message BEFORE INSERT ON messages BEGIN SELECT RAISE(FAIL,'synthetic_mirror_failure'); END;");
        draftOutboundCheck($failure.' recorder cannot undo successful transport delivery',ManagerOutboundService::send(42,7,'Доставлено, но не записано',$draftId));
        draftOutboundCheck($failure.' creates no canonical row or durable AI association',
            count(DraftOutboundFixture::events('adapter_send')) === 1 && DraftOutboundFixture::rows() === []);
        if ($failure === 'insert_failure') {
            draftOutboundCheck('actual recorder handles failed INSERT through its best-effort failure path',
                array_column(DraftOutboundFixture::events('recorder_failure'),'stage') === ['outbound_for_conversation']);
        }
    }

    foreach (['telegram','max'] as $channel) {
        DraftOutboundFixture::reset($channel);
        $file = $tmp.'/synthetic-media.txt';
        file_put_contents($file,'synthetic attachment bytes');
        draftOutboundCheck($channel.' media send keeps its existing behavior',
            ManagerOutboundService::sendMedia(42,7,$file,'synthetic.txt','text/plain',' <caption> '));
        $rows = DraftOutboundFixture::rows();
        $meta = draftOutboundMetadata($rows[0]['metadata_json']);
        draftOutboundCheck($channel.' media does not query or attach draft feedback',
            DraftOutboundFixture::events('feedback') === [] && count($rows) === 1
            && $meta === ['project_key'=>'synthetic-project','attachments'=>[['type'=>'file','name'=>'synthetic.txt','mime_type'=>'text/plain']]]
            && $rows[0]['text'] === '&lt;caption&gt;');
    }
    foreach(['text','media'] as $kind){
        $pdo=DraftOutboundFixture::reset('telegram');$proofs=[];$raw='Расчёт <240000> & условия';
        $identity=ManagerPromiseCalculationService::senderIdentity(ManagerConversationService::visibleConversation(42,7));
        $file=$tmp.'/calculation-proof.txt';file_put_contents($file,'Synthetic calculation bytes');
        $accepted=static function(array $proof)use(&$proofs):void{$proofs[]=$proof;};
        $send=static function(callable $hook)use($kind,$raw,$identity,$file):bool{
            return $kind==='text'?ManagerOutboundService::send(42,7,$raw,null,null,$hook,$identity)
                :ManagerOutboundService::sendMedia(42,7,$file,'calculation.txt','text/plain',$raw,'',null,$hook,$identity);
        };
        $ok=$send($accepted);$proof=$proofs[0]??[];
        draftOutboundCheck($kind.' actual adapter success alone supplies exact native completion hook',
            $ok&&count($proofs)===1&&$proof['native_mid']==='synthetic-delivery-id'&&$proof['identity']===$identity
            &&$proof['text']===htmlspecialchars($raw,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')
            &&$proof['metadata'][ManagerReplyQueueService::SEND_BOUNDARY]===['version'=>1,'customer_message_id'=>0,'request_event_id'=>0]
            &&DraftOutboundFixture::rows()===[]&&count(DraftOutboundFixture::events('reply_goal'))===1);
        DraftOutboundFixture::reset('telegram');DraftOutboundFixture::$nativeId='';$proofs=[];$ok=$send($accepted);
        draftOutboundCheck($kind.' accepted bool without native MID never calls completion hook',$ok&&$proofs===[]&&count(DraftOutboundFixture::rows())===1);
        DraftOutboundFixture::reset('telegram');$thrown=false;
        try{$send(static function(array $proof):void{throw new RuntimeException('synthetic local completion rollback');});}catch(RuntimeException $e){$thrown=true;}
        draftOutboundCheck($kind.' local completion failure preserves actual-send goal exactly once',$thrown&&count(DraftOutboundFixture::events('reply_goal'))===1&&count(DraftOutboundFixture::events($kind==='text'?'adapter_send':'adapter_media'))===1);
    }
    DraftOutboundFixture::reset('telegram');DraftOutboundFixture::$duplicate=true;$proofs=[];
    $identity=ManagerPromiseCalculationService::senderIdentity(ManagerConversationService::visibleConversation(42,7));
    $ok=ManagerOutboundService::send(42,7,'Suppressed calculation',null,null,static function(array $proof)use(&$proofs):void{$proofs[]=$proof;},$identity);
    draftOutboundCheck('actual suppressed-duplicate branch never supplies native completion proof',$ok&&$proofs===[]&&DraftOutboundFixture::events('adapter_send')===[]&&DraftOutboundFixture::rows()===[]);
    $pdo=DraftOutboundFixture::reset();
    $pdo->exec('CREATE TABLE managers(id INTEGER PRIMARY KEY,is_active INTEGER); INSERT INTO managers VALUES(7,1); CREATE TABLE manager_send_attempts(manager_id INTEGER,operation_id TEXT,conversation_id INTEGER,context_hash TEXT,request_hash TEXT,operation_kind TEXT NOT NULL DEFAULT \'text\',state TEXT,result_json TEXT,created_at TEXT,updated_at TEXT,PRIMARY KEY(manager_id,operation_id))');
    $attemptId=str_repeat('b',32);$original=DraftOutboundFixture::$proposal;
    $sent=ManagerOutboundService::sendAttempt(42,7,$attemptId,$original,$draftId);
    $repeated=ManagerOutboundService::sendAttempt(42,7,$attemptId,$original,$draftId);
    $readback=ManagerSendAttemptService::receipt(7,42,$attemptId);
    $rows=DraftOutboundFixture::rows();$meta=draftOutboundMetadata((string)($rows[0]['metadata_json']??''));
    draftOutboundCheck('receipt wrapper sends and records exactly once through canonical owners',($sent['attempt']['state']??'')==='confirmed'&&$repeated===$sent&&$readback===['ok'=>true,'attempt'=>['state'=>'confirmed']]&&count(DraftOutboundFixture::events('adapter_send'))===1&&count($rows)===1);
    draftOutboundCheck('receipt wrapper retains actual owner and canonical AI provenance',($rows[0]['sender_id']??'')==='7'&&($meta['ai_draft']['draft_id']??'')===$draftId&&($meta['ai_draft']['sent_text_sha256']??'')===hash('sha256',$original)&&count(DraftOutboundFixture::events('feedback'))===1);
    foreach(['recipient','project','source','channel','assignment','active','visibility'] as $change){
        $pdo=DraftOutboundFixture::reset();
        $pdo->exec('CREATE TABLE managers(id INTEGER PRIMARY KEY,is_active INTEGER); INSERT INTO managers VALUES(7,1); CREATE TABLE manager_send_attempts(manager_id INTEGER,operation_id TEXT,conversation_id INTEGER,context_hash TEXT,request_hash TEXT,operation_kind TEXT NOT NULL DEFAULT \'text\',state TEXT,result_json TEXT,created_at TEXT,updated_at TEXT,PRIMARY KEY(manager_id,operation_id))');
        $pdo->afterCommit=static function(PDO $db)use($change): void {
            if($change==='recipient')DraftOutboundFixture::$recipient='changed-recipient';
            if($change==='project')DraftOutboundFixture::$project='changed-project';
            if($change==='source')DraftOutboundFixture::$source=99;
            if($change==='channel')DraftOutboundFixture::$channel='max';
            if($change==='assignment')DraftOutboundFixture::$assigned=8;
            if($change==='active')$db->exec('UPDATE managers SET is_active=0 WHERE id=7');
            if($change==='visibility')DraftOutboundFixture::$visible=false;
        };
        $result=ManagerOutboundService::sendAttempt(42,7,str_repeat('c',32),'Synthetic scoped attempt',$draftId);
        draftOutboundCheck('post-reservation '.$change.' change cannot reach adapter or canonical message',($result['attempt']['state']??'')==='rejected'&&count(DraftOutboundFixture::events('adapter_send'))===0&&DraftOutboundFixture::rows()===[]);
        $freshReceipt=ManagerSendAttemptService::receipt(7,42,str_repeat('c',32));
        draftOutboundCheck('post-reservation '.$change.' immediate readback respects fresh owner/access',in_array($change,['assignment','active','visibility'],true)?($freshReceipt['error']??'')==='forbidden':($freshReceipt['attempt']['state']??'')==='rejected');
        DraftOutboundFixture::$recipient='synthetic-chat-42';DraftOutboundFixture::$project='synthetic-project';DraftOutboundFixture::$source=0;DraftOutboundFixture::$channel='telegram';DraftOutboundFixture::$assigned=7;DraftOutboundFixture::$visible=true;$pdo->exec('UPDATE managers SET is_active=1 WHERE id=7');
        draftOutboundCheck('post-reservation '.$change.' rejection remains reconcilable without replay',(ManagerSendAttemptService::receipt(7,42,str_repeat('c',32))['attempt']['state']??'')==='rejected'&&(ManagerOutboundService::sendAttempt(42,7,str_repeat('c',32),'Synthetic scoped attempt',$draftId)['attempt']['state']??'')==='rejected'&&count(DraftOutboundFixture::events('adapter_send'))===0);
    }
    foreach(['recipient','assignment','active'] as $change){
        $pdo=DraftOutboundFixture::reset();$pdo->exec('CREATE TABLE managers(id INTEGER PRIMARY KEY,is_active INTEGER); INSERT INTO managers VALUES(7,1); CREATE TABLE manager_send_attempts(manager_id INTEGER,operation_id TEXT,conversation_id INTEGER,context_hash TEXT,request_hash TEXT,operation_kind TEXT NOT NULL DEFAULT \'text\',state TEXT,result_json TEXT,created_at TEXT,updated_at TEXT,PRIMARY KEY(manager_id,operation_id))');
        DraftOutboundFixture::$afterAcquire=static function()use($change,$pdo): void {if($change==='recipient')DraftOutboundFixture::$recipient='changed-after-lock';if($change==='assignment')DraftOutboundFixture::$assigned=8;if($change==='active')$pdo->exec('UPDATE managers SET is_active=0 WHERE id=7');};
        $result=ManagerOutboundService::sendAttempt(42,7,str_repeat('d',32),'Synthetic lock boundary',$draftId);
        draftOutboundCheck('after-advisory-lock '.$change.' is checked on the actual dispatch row',($result['attempt']['state']??'')==='rejected'&&count(DraftOutboundFixture::events('adapter_send'))===0&&DraftOutboundFixture::rows()===[]);
    }
    $pdo=DraftOutboundFixture::reset('max');$pdo->exec('CREATE TABLE managers(id INTEGER PRIMARY KEY,is_active INTEGER); INSERT INTO managers VALUES(7,1); CREATE TABLE manager_send_attempts(manager_id INTEGER,operation_id TEXT,conversation_id INTEGER,context_hash TEXT,request_hash TEXT,operation_kind TEXT NOT NULL DEFAULT \'text\',state TEXT,result_json TEXT,created_at TEXT,updated_at TEXT,PRIMARY KEY(manager_id,operation_id)); ALTER TABLE messages ADD COLUMN created_at TEXT');
    $pdo->prepare('INSERT INTO conversation_events(id,conversation_id,event_type,created_at,payload_json) VALUES(1,42,?,?,?)')->execute(['manager_message_failed','2026-10-19 10:00:00',json_encode(['category'=>'suspended'])]);
    $pdo->afterCommit=static function(){DraftOutboundFixture::$recipient='changed-suspended-recipient';};
    $result=ManagerOutboundService::sendAttempt(42,7,str_repeat('e',32),'Synthetic suspended boundary',$draftId);
    draftOutboundCheck('changed MAX context is rejected before a different recipient suspension can mask its receipt',($result['failure']['category']??'')==='attempt_context_changed'&&(ManagerSendAttemptService::receipt(7,42,str_repeat('e',32))['attempt']['state']??'')==='rejected'&&count(DraftOutboundFixture::events('adapter_send'))===0);
    $result=ManagerOutboundService::sendAttempt(42,7,str_repeat('f',32),'Synthetic unchanged suspended context',$draftId);
    draftOutboundCheck('unchanged scoped MAX suspension still rejects before transport',($result['attempt']['state']??'')==='rejected'&&($result['failure']['category']??'')==='suspended'&&count(DraftOutboundFixture::events('adapter_send'))===0&&DraftOutboundFixture::rows()===[]);
    foreach(['text','media'] as $kind){
        $pdo=DraftOutboundFixture::reset('telegram');
        $pdo->exec("INSERT INTO messages(id,conversation_id,direction,sender_type,text,metadata_json) VALUES(1,42,'inbound','customer','Seen original','{}');INSERT INTO conversation_events VALUES(1,42,'waiting_manager','2026-10-19 11:00:00','{}')");
        DraftOutboundFixture::$duringSend=static function()use($pdo): void {$pdo->exec("INSERT INTO messages(id,conversation_id,direction,sender_type,text,metadata_json) VALUES(2,42,'inbound','customer','Arrived during transport','{}');INSERT INTO conversation_events VALUES(2,42,'waiting_manager','2026-10-19 12:00:00','{}')");};
        $file=$tmp.'/frontier-synthetic.txt';file_put_contents($file,'Synthetic file');
        $ok=$kind==='text'?ManagerOutboundService::send(42,7,'Original answer'):ManagerOutboundService::sendMedia(42,7,$file,'synthetic.txt','text/plain');
        $rows=DraftOutboundFixture::rows();$last=$rows[count($rows)-1];$boundary=json_decode($last['metadata_json'],true)[ManagerReplyQueueService::SEND_BOUNDARY]??[];
        draftOutboundCheck($kind.' successful canonical sender cannot cover a question or handoff arriving during transport',$ok&&$last['id']>2&&$boundary===['version'=>1,'customer_message_id'=>1,'request_event_id'=>1]&&count(DraftOutboundFixture::events($kind==='text'?'adapter_send':'adapter_media'))===1);
    }
    foreach(['max','telegram'] as $channel){
        $pdo=DraftOutboundFixture::reset($channel);
        $pdo->exec("ALTER TABLE conversations ADD COLUMN project_key TEXT DEFAULT 'synthetic-project';ALTER TABLE conversations ADD COLUMN source_id INTEGER DEFAULT 0;CREATE TABLE managers(id INTEGER PRIMARY KEY,role TEXT,is_active INTEGER);INSERT INTO managers VALUES(7,'manager',1);CREATE TABLE manager_send_attempts(manager_id INTEGER,operation_id TEXT,conversation_id INTEGER,context_hash TEXT,request_hash TEXT,operation_kind TEXT NOT NULL DEFAULT 'text',state TEXT,result_json TEXT,created_at TEXT,updated_at TEXT,PRIMARY KEY(manager_id,operation_id))");
        $file=$tmp.'/journal-media.txt';file_put_contents($file,'Synthetic journal media bytes');
        $beforeCache=count(glob($tmp.'/runtime/manager-media/*.json')?:[]);$id=str_repeat($channel==='max'?'8':'9',32);
        $first=ManagerOutboundService::sendMediaAttempt(42,7,$id,$file,'safe.txt','text/plain','Synthetic caption');
        $again=ManagerOutboundService::sendMediaAttempt(42,7,$id,$file,'safe.txt','text/plain','Synthetic caption');
        draftOutboundCheck($channel.' media journal uses one canonical provider mirror and private cache',($first['attempt']['state']??'')==='confirmed'&&$again===$first&&count(DraftOutboundFixture::events('adapter_media'))===1&&count(DraftOutboundFixture::rows())===1&&count(glob($tmp.'/runtime/manager-media/*.json')?:[])===$beforeCache+1);
        $meta=json_decode(DraftOutboundFixture::rows()[0]['metadata_json'],true);
        draftOutboundCheck($channel.' media journal preserves exact captured reply frontier and confirmed caption',$meta[ManagerReplyQueueService::SEND_BOUNDARY]===['version'=>1,'customer_message_id'=>0,'request_event_id'=>0]&&($first['attempt']['caption_included']??false)===true);
        $pdo->afterCommit=static function():void{DraftOutboundFixture::$recipient='changed-after-reservation';};$beforeCache=count(glob($tmp.'/runtime/manager-media/*.json')?:[]);
        $rejected=ManagerOutboundService::sendMediaAttempt(42,7,str_repeat($channel==='max'?'6':'7',32),$file,'safe.txt','text/plain','Keep caption');
        draftOutboundCheck($channel.' media context change has a durable zero-dispatch result and removes only its unused cache',($rejected['attempt']['state']??'')==='rejected'&&($rejected['failure']['category']??'')==='not_dispatched'&&count(DraftOutboundFixture::events('adapter_media'))===1&&count(glob($tmp.'/runtime/manager-media/*.json')?:[])===$beforeCache);
        DraftOutboundFixture::$recipient='synthetic-chat-42';DraftOutboundFixture::$delivered=false;$beforeCache=count(glob($tmp.'/runtime/manager-media/*.json')?:[]);
        $uncertain=ManagerOutboundService::sendMediaAttempt(42,7,str_repeat($channel==='max'?'4':'5',32),$file,'safe.txt','text/plain','Uncertain caption');
        draftOutboundCheck($channel.' unknown media keeps its private cache and never resends the operation',($uncertain['attempt']['state']??'')==='unknown'&&count(glob($tmp.'/runtime/manager-media/*.json')?:[])===$beforeCache+1&&ManagerOutboundService::sendMediaAttempt(42,7,str_repeat($channel==='max'?'4':'5',32),$file,'safe.txt','text/plain','Uncertain caption')===$uncertain&&count(DraftOutboundFixture::events('adapter_media'))===2);
    }
    $pdo=DraftOutboundFixture::reset();
    $mirrored=ConversationRecorder::outboundForConversation(42,'telegram','Already delivered without a capture','manager','7');
    $unbound=json_decode(DraftOutboundFixture::rows()[0]['metadata_json'],true)[ManagerReplyQueueService::SEND_BOUNDARY]??null;
    draftOutboundCheck('new uncaptured mirror is explicitly unknown instead of inheriting historical reply semantics',$mirrored&&$unbound===['version'=>0,'customer_message_id'=>0,'request_event_id'=>0]);
    DraftOutboundFixture::reset();
    draftOutboundCheck('empty text is rejected before feedback or delivery',ManagerOutboundService::send(42,7," \n ",$draftId) === false
        && DraftOutboundFixture::events('feedback') === [] && DraftOutboundFixture::events('adapter_send') === []);
    DraftOutboundFixture::$visible = false;
    draftOutboundCheck('inaccessible conversation is rejected before feedback or delivery',ManagerOutboundService::send(42,7,'Ответ',$draftId) === false
        && DraftOutboundFixture::events('feedback') === [] && DraftOutboundFixture::events('adapter_send') === []);
    draftOutboundTelegramTransport($root,$tmp);
} finally {
    DraftOutboundFixture::$pdo = null;
    $remove = static function(string $path) use (&$remove): void {
        if (is_link($path) || is_file($path)) { unlink($path); return; }
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) if ($entry !== '.' && $entry !== '..') $remove($path.'/'.$entry);
            rmdir($path);
        }
    };
    $remove($tmp);
}
echo "TOTAL {$passed} passed\n";

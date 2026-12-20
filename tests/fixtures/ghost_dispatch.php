<?php
declare(strict_types=1);

// Real recorder, queue owner and transports. Private fixture stubs replace
// external work. The namespaced dispatch cannot start a real process.
if(PHP_SAPI!=='cli')exit(1);
require_once dirname(__DIR__,2).'/contracts/OutboundMetadataMessengerInterface.php';
require_once dirname(__DIR__,2).'/services/ConversationRecordClock.php';
class ConversationDb {
    public static PDO $pdo;
    public static function isConfigured(){return true;}
    public static function connection(){return self::$pdo;}
}
class ProjectConfig {public static function projectId(){return 'anytour';}}
class RoutingAccessService {public static function sourceId(...$args){return 1;}}
class ConversationEntryRegionService {public static function record(...$args){return true;}}
class DialogueApplication {
    public function dispatch($input){
        if($input['type']==='contact'){$GLOBALS['order'][]='contact';return true;}
        $GLOBALS['order'][]='bot';
        return IntegrationRegistry::messenger()->send($input['user']['chat_id'],'fixture bot reply');
    }
}
class DiagnosticLogger {public static function log(...$args){}}
class ConversationAttributionService {
    public static function syncByChat($platform,$chatId){
        ConversationDb::connection()->exec("UPDATE conversations SET source_id=77");
        $GLOBALS['order'][]='sync';
    }
}
class SourceHandlingService {
    public static function handle($incoming){
        if(!empty($incoming['trace_source']))$GLOBALS['order'][]='source';
        if(!empty($incoming['handoff_in_source'])){
            $result=ManagerHandoffDispatchService::dispatch($incoming['user']['chat_id'],$incoming['platform']);
            return $result['sent']&&$result['queue_applied'];
        }
        return !empty($incoming['source_handled']);
    }
}
class ManagerAvailabilityService {public static function withinWorkingHours($now){return false;}}
class ManagerRequestService {public static function prepare(...$args){return ['back_callback'=>'back_check','outside_hours_text'=>'fixture greeting'];}}
class MaxSearchApi {public static function deletePrevMessage($chat){}}
class IntegrationRegistry {
    public static MessengerInterface $messenger;
    public static function messenger(){return self::$messenger;}
}
class ManagerPushService {public static function notifyConversation(...$args){$GLOBALS['order'][]='push';}}
class MetrikaConversionGoalService {
    public static function observeIncoming($incoming){$GLOBALS['order'][]='observe';}
    public static function customerActivity(...$args){}
    public static function customerReplyAfterManager(...$args){}
    public static function managerRequest($cid){$GLOBALS['order'][]='goals';}
}
class ManagerGhostTriggerLatency {
    public static function now(){return (int)(microtime(true)*1000);}
    public static function attempt(...$args){
        $GLOBALS['attempts'][]=$args;
        throw new RuntimeException('fixture timing unavailable');
    }
}
function dispatchCheck(string $name,bool $ok):void{
    if(!$ok)throw new RuntimeException('FAIL '.$name);
    echo 'PASS '.$name.PHP_EOL;
}
$services=dirname(__DIR__,2).'/services/';
$source=static function(string $file): string {
    $body=substr(file_get_contents($file),5);
    return preg_replace('/^\h*(?:require_once|declare\()[^\n]+\n/m','',$body);
};
eval(<<<'FIXTURE'
namespace GhostDispatchFixture;
use \Throwable;
use \ConversationRecordClock;
use \ManagerGhostTriggerLatency;
const PHP_SAPI='fpm-fcgi';
function is_executable(string $name):bool{return true;}
function function_exists(string $name):bool{return $name==='exec'||\function_exists($name);}
function exec(string $command):void{
    $pdo=\ConversationDb::connection();
    $GLOBALS['order'][]='launch';
    $GLOBALS['jobs'][]=[$command,$pdo->inTransaction(),$pdo->query("SELECT status FROM conversations WHERE id=101")->fetchColumn(),
        (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE event_type='waiting_manager'")->fetchColumn()];
}
FIXTURE
    .$source($services.'ManagerAutomaticDraftDispatch.php'));
class_alias(GhostDispatchFixture\ManagerAutomaticDraftDispatch::class,'ManagerAutomaticDraftDispatch');
foreach(['ConversationRecorder','ConversationControlService','ManagerHandoffDispatchService','IncomingUpdateDispatcher','../integrations/MaxMessengerAdapter',
         '../integrations/TelegramMessengerAdapter'] as $name)eval($source($services.$name.'.php'));
$pdo=ConversationDb::$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW',static fn()=>gmdate('Y-m-d H:i:s'));
$pdo->exec("CREATE TABLE customer_channels(id INTEGER PRIMARY KEY,customer_id INTEGER,project_key TEXT,channel TEXT,external_user_id TEXT,external_chat_id TEXT,username TEXT);
    INSERT INTO customer_channels VALUES(1,1,'anytour','max','7','7',NULL);
    CREATE TABLE conversations(id INTEGER PRIMARY KEY,project_key TEXT,customer_channel_id INTEGER,source_id INTEGER,channel TEXT,external_chat_id TEXT,status TEXT,manager_id INTEGER,last_message_at TEXT,is_test INTEGER DEFAULT 0);
    INSERT INTO conversations VALUES(101,'anytour',1,1,'max','7','ai',NULL,NULL,0);
    CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,actor_type TEXT,actor_id TEXT,payload_json TEXT);
    CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,sender_id TEXT,channel TEXT,external_message_id TEXT,text TEXT,metadata_json TEXT)");
$delivery=static function(...$args){
    $GLOBALS['order'][]='send';
    $GLOBALS['wire']=$args;
    return true;
};
$last=static fn()=>json_decode($pdo->query('SELECT metadata_json FROM messages ORDER BY id DESC LIMIT 1')->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
foreach(['max','telegram'] as $channel){
    IntegrationRegistry::$messenger=$channel==='max'?new MaxMessengerAdapter($delivery,$delivery):new TelegramMessengerAdapter($delivery);
    $pdo->prepare("UPDATE customer_channels SET channel=?")->execute([$channel]);
    foreach(['manager','waiting_manager','ai'] as $lane){
        $pdo->prepare("UPDATE conversations SET channel=?,status=?,manager_id=?,source_id=1")->execute([$channel,$lane,$lane==='manager'?1:null]);
        $pdo->exec('DELETE FROM conversation_events');
        $order=$jobs=$attempts=$wire=[];
        $input=['type'=>'message','platform'=>$channel,'user'=>['chat_id'=>7,'external_user_id'=>7],'text'=>'private inbound',
            'message_id'=>$channel.'-'.$lane,'source_key'=>'fixture','source_handled'=>true,'trace_source'=>$lane==='ai'];
        dispatchCheck($channel.' inbound handled for '.$lane,(new IncomingUpdateDispatcher())->dispatch($input));
        $id=(int)$pdo->query('SELECT MAX(id) FROM messages')->fetchColumn();
        if($lane==='ai'){
            $meta=$last();
            dispatchCheck($channel.' private launch after source handling leaves AI ownership and delivery untouched',
                $order===['sync','observe','source','launch']&&count($jobs)===1&&!$jobs[0][1]&&$jobs[0][2]==='ai'
                &&($meta['_ghost_before_handoff']??false)===true&&($meta['_ghost_quiet_ms']??null)===0
                &&$jobs[0][3]===0&&$wire===[]&&ManagerAutomaticDraftDispatch::botInput(101)===$id
                &&ManagerAutomaticDraftDispatch::botInput(102)===null);
            $result=ManagerHandoffDispatchService::dispatch(7,$channel);
            dispatchCheck($channel.' later handoff queues and confirms once without a second launch',
                $order===['sync','observe','source','launch','goals','push','send']
                &&$pdo->query('SELECT status FROM conversations WHERE id=101')->fetchColumn()==='waiting_manager'
                &&(int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE event_type='waiting_manager'")->fetchColumn()===1);
            $meta=$last();
            dispatchCheck($channel.' only the recorded greeting binds to the new input, no metadata on provider wire',
                $result['sent']&&$result['queue_applied']&&($meta['ghost_handoff_ack_for']??null)===$id
                &&!isset($meta['ghost_bot_reply_for'])&&ManagerAutomaticDraftDispatch::handoffToken(101,$channel)===null
                &&ManagerAutomaticDraftDispatch::botInput(101)===null
                &&($meta['has_buttons']??false)===true&&!str_contains(json_encode($wire),'ghost')
                &&ConversationRecordClock::read(json_encode($meta))!==null);
            ConversationRecorder::outbound($channel,7,'other','ai',['has_buttons'=>true,'ghost_handoff_ack_for'=>$id,'_ghost_handoff_token'=>new stdClass()]);
            dispatchCheck('arbitrary metadata cannot mint an acknowledgement',!str_contains(json_encode($last()),'ghost'));
        }else dispatchCheck($channel.' '.$lane.' starts after attribution without push or ACK',$order===['sync','launch','observe']);
        ManagerAutomaticDraftDispatch::beforeManagerPush(101);
        ManagerAutomaticDraftDispatch::afterResponse();
        (new IncomingUpdateDispatcher())->dispatch($input);
        ManagerAutomaticDraftDispatch::afterResponse();
        dispatchCheck($channel.' '.$lane.' uses one committed input even after duplicate, timing failure and ACK',
            count($jobs)===1&&!$jobs[0][1]&&str_contains($jobs[0][0]," open 101 $id ")&&!str_contains($jobs[0][0],'private')
            &&count($attempts)===1&&$attempts[0]['lane']===match($lane){'manager'=>'mine','ai'=>'ai',default=>'waiting'});
        if($lane!=='ai'){
            $order=$jobs=[];
            $input['source_handled']=false;
            $input['message_id'].='-push';
            (new IncomingUpdateDispatcher())->dispatch($input);
            ManagerAutomaticDraftDispatch::afterResponse();
            dispatchCheck($channel.' '.$lane.' normal route still pushes once with no second launch',
                $order===['sync','launch','observe','push']&&count($jobs)===1);
        }
        if($lane==='waiting_manager'){
            $order=$jobs=[];
            (new IncomingUpdateDispatcher())->dispatch(['type'=>'contact','message_id'=>$channel.'-contact','contact_phone'=>'123']+$input);
            ManagerAutomaticDraftDispatch::afterResponse();
            dispatchCheck($channel.' waiting contact preserves the phone flow and launches once after it',
                $order===['sync','observe','contact','launch']&&count($jobs)===1);
        }
    }
    $pdo->exec("UPDATE conversations SET status='ai',manager_id=NULL; DELETE FROM conversation_events");
    $order=$jobs=$attempts=$wire=[];
    $botInput=['message_id'=>$channel.'-bot','source_handled'=>false]+$input;
    dispatchCheck($channel.' conversation bot still handles ordinary input',(new IncomingUpdateDispatcher())->dispatch($botInput));
    $id=ConversationRecorder::currentInputId(101);
    $meta=$last();
    ManagerAutomaticDraftDispatch::afterResponse();
    dispatchCheck($channel.' one private launch precedes bot response, only the local record binds the reply',
        $order===['sync','observe','source','launch','bot','send']&&count($jobs)===1&&!$jobs[0][1]
        &&$jobs[0][2]==='ai'&&$jobs[0][3]===0&&$id>0&&str_contains($jobs[0][0]," open 101 $id ")
        &&count($attempts)===1&&$attempts[0]['lane']==='ai'&&($meta['ghost_bot_reply_for']??null)===$id
        &&!isset($meta['ghost_handoff_ack_for'])&&!str_contains(json_encode($wire),'ghost')
        &&ManagerAutomaticDraftDispatch::botInput(101)===null);

    $order=$jobs=$attempts=$wire=[];
    $sourceInput=['message_id'=>$channel.'-source-handoff','handoff_in_source'=>true]+$input;
    dispatchCheck($channel.' source handoff succeeds',(new IncomingUpdateDispatcher())->dispatch($sourceInput));
    $id=ConversationRecorder::currentInputId(101);
    ManagerAutomaticDraftDispatch::afterResponse();
    dispatchCheck($channel.' handoff during source handling launches once on committed queue before goals, push and confirmation',
        $order===['sync','observe','source','launch','goals','push','send']&&count($jobs)===1&&!$jobs[0][1]
        &&$jobs[0][2]==='waiting_manager'&&$jobs[0][3]===1&&$id>0&&str_contains($jobs[0][0]," open 101 $id ")
        &&count($attempts)===1&&$attempts[0]['lane']==='waiting'&&($last()['ghost_handoff_ack_for']??null)===$id
        &&!str_contains(json_encode($wire),'ghost'));

    $pdo->exec("UPDATE conversations SET status='ai',manager_id=NULL");
    $order=[];
    $input['message_id']=$channel.'-outer';
    ConversationRecorder::inbound($input);
    $pdo->beginTransaction();
    ManagerHandoffDispatchService::dispatch(7,$channel);
    $pdo->rollBack();
    dispatchCheck($channel.' no early worker under an uncommitted outer handoff',!in_array('launch',$order,true));
}

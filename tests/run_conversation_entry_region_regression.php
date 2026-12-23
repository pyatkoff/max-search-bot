<?php
declare(strict_types=1);

// Actual parser, recorder, SQL and catalogue; all identities and storage are synthetic.
foreach (['HOST','NAME','USER','PASS'] as $part) define('CONVERSATION_DB_'.$part,'entry-region-fixture');
require_once __DIR__.'/../services/ConversationRecorder.php';
require_once __DIR__.'/../services/ManagerAutomaticDraftDispatch.php';
require_once __DIR__.'/../services/ConversationAttributionService.php';
require_once __DIR__.'/../integrations/MaxIncomingAdapter.php';
require_once __DIR__.'/../integrations/TelegramIncomingAdapter.php';
require_once __DIR__.'/../integrations/WebsiteIncomingAdapter.php';

final class MaxSearchApi
{
    public static array $traffic = [];
    public static function getTrafficMeta($chatId): array { return self::$traffic[(string)$chatId] ?? []; }
}

// The legacy owner uses MySQL's UPDATE ORDER BY LIMIT. Keep production SQL intact;
// only translate that existing latest-row predicate for actual SQLite execution.
final class EntryRegionFixturePdo extends PDO
{
    public bool $failGhostRouting = false;
    public bool $failTouch = false;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->failTouch && str_starts_with($query, 'UPDATE conversations SET last_message_at=NOW()')) {
            throw new PDOException('fixture-touch-unavailable');
        }
        if ($this->failGhostRouting && str_starts_with($query, 'SELECT status,manager_id FROM conversations')) {
            throw new PDOException('fixture-ghost-routing-unavailable');
        }
        $suffix=" WHERE project_key=? AND channel=? AND external_chat_id=? AND status<>'closed' ORDER BY id DESC LIMIT 1";
        if (str_starts_with($query,'UPDATE conversations SET entry_channel=COALESCE(') && str_ends_with($query,$suffix)) {
            $query=substr($query,0,-strlen($suffix))." WHERE id=(SELECT id FROM conversations".$suffix.')';
            // MySQL coerces the bound decimal string; SQLite compares storage classes.
            $query=str_replace('source_id=CASE WHEN ?>0','source_id=CASE WHEN CAST(? AS INTEGER)>0',$query);
        }
        return parent::prepare($query,$options);
    }
}

$passed = 0;
function erCheck(string $name, bool $ok): void {
    global $passed;
    if (!$ok) throw new RuntimeException('FAIL '.$name);
    $passed++;
    echo 'PASS '.$name.PHP_EOL;
}
function erRow(PDO $pdo, int $id): array {
    $q=$pdo->prepare('SELECT * FROM conversations WHERE id=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC);
}
function erId(PDO $pdo, string $platform, string $chat, string $project='anytour'): int {
    $q=$pdo->prepare('SELECT id FROM conversations WHERE project_key=? AND channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
    $q->execute([$project,$platform,$chat]);return (int)$q->fetchColumn();
}
function erCount(PDO $pdo): int { return (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE event_type='entry_region_observed'")->fetchColumn(); }
function erMax(string $region, string $reference='max-entry-1'): array {
    return ['platform'=>'max','type'=>'bot_started','source_key'=>'max:fixture',
        'start_payload'=>'123456789_region_'.$region.'_campaign_42','raw'=>['timestamp'=>$reference],
        'user'=>['chat_id'=>-9001001,'external_user_id'=>9001001,'first_name'=>'Synthetic']];
}

$pdo = new EntryRegionFixturePdo('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW',static fn()=>gmdate('Y-m-d H:i:s'));
$pdo->exec("CREATE TABLE projects(id INTEGER PRIMARY KEY,project_key TEXT,display_name TEXT,is_active INTEGER);
    INSERT INTO projects VALUES(1,'anytour','Fixture',1),(2,'other','Other fixture',1);
    CREATE TABLE conversation_sources(id INTEGER PRIMARY KEY,project_id INTEGER,source_key TEXT,display_name TEXT,channel TEXT,is_active INTEGER,fallback_mode TEXT);
    INSERT INTO conversation_sources VALUES(11,1,'max:fixture','MAX fixture','max',1,'immediate'),(12,1,'tg:fixture','TG fixture','telegram',1,'immediate'),(13,1,'web:fixture','Web fixture','website',1,'immediate'),(21,2,'max:other','Other fixture','max',1,'immediate');
    CREATE TABLE customers(id INTEGER PRIMARY KEY AUTOINCREMENT,display_name TEXT);
    CREATE TABLE customer_channels(id INTEGER PRIMARY KEY AUTOINCREMENT,customer_id INTEGER,project_key TEXT,channel TEXT,external_user_id TEXT,external_chat_id TEXT,username TEXT,metadata_json TEXT);
    CREATE TABLE conversations(id INTEGER PRIMARY KEY AUTOINCREMENT,customer_id INTEGER,customer_channel_id INTEGER,project_key TEXT,source_id INTEGER,channel TEXT,external_chat_id TEXT,status TEXT,manager_id INTEGER,is_test INTEGER NOT NULL DEFAULT 0,entry_channel TEXT,attribution_region TEXT,attribution_campaign TEXT,last_message_at TEXT,metadata_json TEXT);
    CREATE TABLE conversation_events(id INTEGER PRIMARY KEY AUTOINCREMENT,conversation_id INTEGER,event_type TEXT,actor_type TEXT,payload_json TEXT);
    CREATE TABLE messages(id INTEGER PRIMARY KEY AUTOINCREMENT,conversation_id INTEGER,direction TEXT,sender_type TEXT,sender_id TEXT,channel TEXT,external_message_id TEXT,text TEXT,metadata_json TEXT);");
(new ReflectionProperty(ConversationDb::class,'pdo'))->setValue(null,$pdo);
ProjectConfig::resetForTests(['id'=>'anytour','brand'=>['name'=>'Fixture'],'routing'=>['source_key'=>'max:fixture'],'messenger'=>['provider'=>'max']]);
ProjectAccessService::initializeReadOnly();

erCheck('MAX captures its first advertising entry before any customer message',ConversationRecorder::captureEntryRegion(erMax('000213')));
$maxId=erId($pdo,'max','-9001001');
$first=ConversationEntryRegionService::forChat(-9001001,'max',null,$pdo);
erCheck('Yandex region is canonicalized without becoming a travel city',$first['yandex_region_id']==='213'&&$first['name']==='Москва'&&$first['kind']==='advertising');
erCheck('first MAX capture does not synthesize a customer message or bot-start event',(int)$pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn()===0&&(int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE event_type='bot_started'")->fetchColumn()===0);
erCheck('capture never creates or assigns a routing source',(int)$pdo->query('SELECT COUNT(*) FROM conversation_sources')->fetchColumn()===4&&erRow($pdo,$maxId)['source_id']===null);
$metadata=json_decode(erRow($pdo,$maxId)['metadata_json'],true);
$metadata['explicit_city']=['id'=>1,'name'=>'Москва','confirmed'=>true];$metadata['unrelated']=['keep'=>true];
$q=$pdo->prepare("UPDATE conversations SET metadata_json=?,source_id=11,entry_channel='existing-source',manager_id=77,status='manager',attribution_campaign='42' WHERE id=?");
$q->execute([json_encode($metadata,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$maxId]);
$protected=array_intersect_key(erRow($pdo,$maxId),array_flip(['source_id','entry_channel','manager_id','status','attribution_campaign']));
erCheck('an assigned reentry still records current advertising geography',ConversationRecorder::captureEntryRegion(erMax('2','max-entry-2')));
$after=erRow($pdo,$maxId);$afterMeta=json_decode($after['metadata_json'],true);
erCheck('reentry changes latest only and preserves first provenance',$afterMeta['entry_region']['yandex_region_id']==='2'&&$afterMeta['first_entry_region']===$first);
erCheck('region capture preserves manager, routing and campaign',array_intersect_key($after,array_flip(array_keys($protected)))===$protected);
erCheck('confirmed city and unrelated metadata survive geography capture',$afterMeta['explicit_city']===$metadata['explicit_city']&&$afterMeta['unrelated']===$metadata['unrelated']&&$afterMeta['_recorded_clock']===$metadata['_recorded_clock']);
erCheck('the advertising projection receives the canonical ID',$after['attribution_region']==='2');
$beforeReplay=$after['metadata_json'];$count=erCount($pdo);
ConversationEntryRegionService::record($maxId,'anytour',erMax('000213'),$pdo,1800000000);
ConversationEntryRegionService::record($maxId,'anytour',erMax('2','max-entry-2'),$pdo,1800000001);
erCheck('both old and latest native retries are idempotent',erCount($pdo)===$count&&erRow($pdo,$maxId)['metadata_json']===$beforeReplay);
foreach (['','0','-213','moscow','{region_id}',str_repeat('9',21)] as $region) {
    erCheck('invalid or missing advertising region is not defaulted: '.($region===''?'empty':$region),ConversationEntryRegionService::candidate(erMax($region))===null);
    ConversationEntryRegionService::record($maxId,'anytour',erMax($region),$pdo);
}
erCheck('invalid entries cannot erase a previously observed region',erRow($pdo,$maxId)['metadata_json']===$beforeReplay&&erCount($pdo)===$count);
erCheck('unknown positive region remains available for future catalogue enrichment',ConversationEntryRegionService::record($maxId,'anytour',erMax('99999999999999999999','max-entry-unknown'),$pdo,1800000002));
$unknown=ConversationEntryRegionService::forChat(-9001001,'max',null,$pdo);
erCheck('unknown IDs have no invented region name',$unknown['yandex_region_id']==='99999999999999999999'&&$unknown['name']==='');
erCheck('receipt is bounded and does not retain raw advertising IDs',!array_key_exists('raw',$unknown)&&!array_key_exists('yclid',$unknown)&&strlen(json_encode($unknown))<1024);
$beforeScope=erRow($pdo,$maxId)['metadata_json'];
erCheck('another project cannot update this conversation',!ConversationEntryRegionService::record($maxId,'other',erMax('54','wrong-project'),$pdo));
$wrongPlatform=erMax('54','wrong-transport');$wrongPlatform['platform']='telegram';$wrongPlatform['entry_attribution']=['region_id'=>'54'];
erCheck('another transport cannot update this conversation',!ConversationEntryRegionService::record($maxId,'anytour',$wrongPlatform,$pdo));
erCheck('wrong-scope reads do not leak geography',ConversationEntryRegionService::forChat(-9001001,'telegram',null,$pdo)===null&&ConversationEntryRegionService::forChat(-9001001,'max','other',$pdo)===null);
erCheck('failed scope checks leave the existing region byte-identical',erRow($pdo,$maxId)['metadata_json']===$beforeScope);

$telegram=TelegramIncomingAdapter::fromUpdate(['update_id'=>7001,'message'=>['message_id'=>91,'from'=>['id'=>9001002,'first_name'=>'Synthetic'],'text'=>'/start@Fixture_bot 123456789_region_0002_campaign_42']]);
$telegram['source_key']='tg:fixture';
erCheck('Telegram first input uses the same canonical recorder',ConversationRecorder::inbound($telegram));
// CLI never launches an external worker. Inspect what each webhook would hand off.
$dispatch=new ReflectionProperty(ManagerAutomaticDraftDispatch::class,'inbound');
$startMeta=$pdo->query("SELECT metadata_json FROM messages WHERE channel='telegram' AND external_message_id='91'")->fetchColumn();
erCheck('Telegram entry with a payload preserves the original message and handoff opportunity',
    json_decode($startMeta,true,32,JSON_THROW_ON_ERROR)['type']==='message'&&$dispatch->getValue()!==null);
$tgId=erId($pdo,'telegram','9001002');
erCheck('Telegram /start payload does not trigger a private draft before handoff',
    !str_contains($startMeta,'_ghost_before_handoff')&&ManagerAutomaticDraftDispatch::botInput($tgId)===null);
erCheck('Sol never rates a /start command', ConversationRecorder::solInputId(9001002)===null);
$dispatch->setValue(null,null);
$tg=ConversationEntryRegionService::forChat(9001002,'telegram',null,$pdo);
erCheck('Telegram stores region and provenance despite the project MAX provider',$tg['yandex_region_id']==='2'&&$tg['source']==='telegram_start_payload'&&erRow($pdo,$tgId)['attribution_region']==='2');
$changedRetry=$telegram;$changedRetry['text']='/start 123456789_region_54_campaign_42';
ConversationRecorder::inbound($changedRetry);
erCheck('duplicate native Telegram messages cannot change entry geography',ConversationEntryRegionService::forChat(9001002,'telegram',null,$pdo)===$tg);
$ordinary=$telegram;$ordinary['text']='Мы живём в регионе 213';$ordinary['message_id']='92';
erCheck('ordinary text is not treated as an advertising entry',ConversationEntryRegionService::candidate($ordinary)===null);
$pdo->failGhostRouting = true;
erCheck('Ghost Text routing failure preserves Telegram ingress success',ConversationRecorder::inbound($ordinary));
$pdo->failGhostRouting = false;
$saved = $pdo->query("SELECT metadata_json FROM messages WHERE channel='telegram' AND external_message_id='92'")->fetchAll(PDO::FETCH_COLUMN);
erCheck('ordinary Telegram input is durably recorded with the canonical clock despite Ghost Text failure',
    count($saved)===1 && ConversationRecordClock::read($saved[0])!==null && !str_contains($saved[0],'_ghost_quiet_ms'));
foreach ([['ai',null,'93','ai'],['waiting_manager',null,'94','waiting'],['manager',7,'95','mine']] as [$lane,$manager,$message,$expectedLane]) {
    $pdo->prepare('UPDATE conversations SET status=?,manager_id=? WHERE id=?')->execute([$lane,$manager,$tgId]);
    $ordinary['message_id']=$message;
    $stored=ConversationRecorder::inbound($ordinary);
    $receipt=$pdo->prepare("SELECT metadata_json FROM messages WHERE channel='telegram' AND external_message_id=?");
    $receipt->execute([$message]);
    $metadata=json_decode((string)$receipt->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
    $pending=$dispatch->getValue();
    erCheck('each new Telegram input is scheduled immediately in '.$lane,$stored&&($metadata['_ghost_quiet_ms']??null)===0
        &&$pending!==null&&$pending[0]===$tgId&&$pending[1]===ConversationRecorder::currentInputId($tgId)
        &&$pending[3]===$expectedLane&&($metadata['_ghost_before_handoff']??false)===($lane==='ai')
        &&ManagerAutomaticDraftDispatch::botInput($tgId)===($lane==='ai'?$pending[1]:null));
    erCheck('Sol keeps the Telegram ownership boundary for '.$lane,
        (ConversationRecorder::solInputId(9001002)!==null)===($lane==='ai'));
    if ($lane==='ai') erCheck('retry of the same Telegram turn cannot re-enter Sol',
        ConversationRecorder::inbound($ordinary) && ConversationRecorder::solDuplicate(9001002,$message)
        && ConversationRecorder::solInputId(9001002)===null);
    $dispatch->setValue(null,null);
}
// The inbound insert commits independently. A later bookkeeping failure cannot erase its dispatch.
$pdo->failTouch=true;
$failedTouch=array_replace($ordinary,['message_id'=>'post-insert']);
$ok=ConversationRecorder::inbound($failedTouch);
$pdo->failTouch=false;
$savedId=(int)$pdo->query("SELECT id FROM messages WHERE external_message_id='post-insert'")->fetchColumn();
$pending=$dispatch->getValue();
erCheck('committed input retains its private dispatch on a failed conversation touch',
    !$ok && $savedId>0 && ($pending[1]??null)===$savedId && $pending[3]==='mine');
$dispatch->setValue(null,null);
erCheck('retry after a touch error cannot schedule a second worker',
    ConversationRecorder::inbound($failedTouch) && $dispatch->getValue()===null);
$photo=MaxIncomingAdapter::fromUpdate(['update_type'=>'message_created','message'=>['sender'=>['user_id'=>9001001],
    'body'=>['mid'=>'photo-only','attachments'=>[['type'=>'image','payload'=>['token'=>'fixture']]]]]]);
$photo['source_key']='max:fixture';
foreach ([$photo,array_replace($photo,['message_id'=>'follow-up','text'=>'На двоих','attachments'=>[]])] as $item) {
    $stored=ConversationRecorder::inbound($item);
    $inputId=ConversationRecorder::currentInputId($maxId);
    $row=$pdo->query("SELECT id,metadata_json FROM messages WHERE channel='max' ORDER BY id DESC LIMIT 1")->fetch();
    $metadata=json_decode($row['metadata_json'],true,32,JSON_THROW_ON_ERROR);
    $pending=$dispatch->getValue();
    erCheck('consecutive MAX input triggers its own immediate Ghost attempt for '.$item['message_id'],
        $stored&&($metadata['_ghost_quiet_ms']??null)===0&&$inputId===(int)$row['id']
        &&$pending!==null&&$pending[0]===$maxId&&$pending[1]===$inputId&&$pending[3]==='mine');
    $dispatch->setValue(null,null);
    erCheck('duplicate delivery does not trigger Ghost again',ConversationRecorder::inbound($item)&&$dispatch->getValue()===null);
}
erCheck('an explicitly shared contact also triggers preparation for the existing dialogue',
    ConversationRecorder::inbound(array_replace($ordinary,['message_id'=>'shared','type'=>'contact','contact_phone'=>'+70000000000']))
    &&$dispatch->getValue()!==null);
$dispatch->setValue(null,null);
foreach (['start'=>['type'=>'start'],'blank'=>['text'=>'  '],'bot'=>['raw'=>['message'=>['from'=>['is_bot'=>true]]]],
    'callback'=>['type'=>'callback','callback_data'=>'test'],'system'=>['type'=>'system']] as $case=>$changes) {
    $item=array_replace($ordinary,$changes,['message_id'=>'excluded-'.$case]);
    erCheck('no Ghost event for '.$case,ConversationRecorder::inbound($item)&&$dispatch->getValue()===null);
}
$pdo->beginTransaction();
erCheck('an uncommitted input cannot launch Ghost',
    ConversationRecorder::inbound(array_replace($ordinary,['message_id'=>'uncommitted']))&&$dispatch->getValue()===null);
$pdo->rollBack();
$pdo->exec('UPDATE conversations SET is_test=1 WHERE id='.$tgId);
erCheck('a test chat cannot launch Ghost',
    ConversationRecorder::inbound(array_replace($ordinary,['message_id'=>'test-chat']))&&$dispatch->getValue()===null);
$pdo->exec('UPDATE conversations SET is_test=0 WHERE id='.$tgId);

// Real native ingress, then attribution, then the model. Only its response can
// append a forecast. A later turn, entry or handoff must invalidate this one.
$ddl=(string)file_get_contents(dirname(__DIR__).'/migrations/121_sol_dialogue_assessments.sql');
// Keep the migration's columns and constraints. Only MySQL's inline index and
// table options have no SQLite equivalent here.
$ddl=preg_replace(['/^ +KEY idx_sol_dialogue_window .*$/m','/ ENGINE=InnoDB[^;]+;/'],['',';'],$ddl);
$pdo->exec('PRAGMA foreign_keys=ON');
$pdo->exec($ddl);
$pdo->exec("UPDATE conversations SET status='ai',manager_id=NULL WHERE id=$maxId");
$turn=array_replace($photo,['message_id'=>'sol-1','text'=>'sensitive input','attachments'=>[]]);
erCheck('MAX pre-handoff input persists',ConversationRecorder::inbound($turn));
$pdo->exec("UPDATE conversations SET source_id=12 WHERE id=$maxId");
$input=ConversationRecorder::solInputId(-9001001);
erCheck('Sol binds to the inserted message and the post-attribution source',
    $input===(string)ConversationRecorder::currentInputId($maxId)
    && ConversationRecorder::solTurnCurrent(-9001001,$input)
    && !ConversationRecorder::solTurnCurrent(9001002,$input));
$score=['purchase_30d_pct'=>0,'priority'=>'high','reason_code'=>'support'];
foreach ([['purchase_30d_pct'=>-1],['purchase_30d_pct'=>101],['purchase_30d_pct'=>0.0],['purchase_30d_pct'=>'57'],
    ['purchase_30d_pct'=>true],['priority'=>'urgent'],['reason_code'=>'private note']] as $invalid) {
    erCheck('invalid Sol assessment is not coerced',!ConversationRecorder::solPrediction(-9001001,$invalid+$score,$input));
}
$previous=erRow($pdo,$maxId);
$events=(int)$pdo->query("SELECT COUNT(*) FROM conversation_events")->fetchColumn();
$earliest=time();
erCheck('Sol shadow receipt is written only once for this exact input',
    ConversationRecorder::solPrediction(-9001001,$score+['free_text'=>'secret','_recorded_clock'=>[]],$input)
    && !ConversationRecorder::solPrediction(-9001001,$score,$input)
    && ConversationRecorder::solTurnCurrent(-9001001,$input)
    && erRow($pdo,$maxId)===$previous);
$pdo->exec($ddl);
$entries=$pdo->query("SELECT * FROM sol_dialogue_assessments")->fetchAll();
$receipt=$entries[0];
$recorded=$receipt['recorded_at_unix'];
unset($receipt['recorded_at_unix']);
erCheck('Sol receipt retains independent urgency and zero purchase estimate, no free text or routing changes',
    count($entries)===1 && $recorded>=$earliest && $recorded<=time()
    && $events===(int)$pdo->query("SELECT COUNT(*) FROM conversation_events")->fetchColumn()
    && $receipt===['input_message_id'=>(int)$input,'conversation_id'=>$maxId,'version'=>1]+$score);
erCheck('MAX retry clears the previous input and is scoped to the exact native delivery',
    ConversationRecorder::inbound($turn) && ConversationRecorder::solDuplicate(-9001001,'sol-1')
    && !ConversationRecorder::solDuplicate(-9001001,'other') && !ConversationRecorder::solDuplicate(9001002,'sol-1')
    && ConversationRecorder::solInputId(-9001001)===null && !ConversationRecorder::solTurnCurrent(-9001001,$input));
foreach (['source_id=11',"status='waiting_manager'",'manager_id=7','is_test=1','reentry','newer message','nested turn'] as $change) {
    $pdo->exec("UPDATE conversations SET status='ai',manager_id=NULL,is_test=0,source_id=12 WHERE id=$maxId");
    ConversationRecorder::inbound(['message_id'=>'sol-'.$change]+$turn);
    $input=ConversationRecorder::solInputId(-9001001);
    erCheck('Sol input ready before '.$change, $input!==null && ConversationRecorder::solTurnCurrent(-9001001,$input));
    if ($change==='reentry') ConversationRecorder::eventForConversation($maxId,'channel_post_entry');
    elseif ($change==='newer message') $pdo->exec("INSERT INTO messages(conversation_id,direction,sender_type) VALUES($maxId,'inbound','customer')");
    elseif ($change==='nested turn') ConversationRecorder::inbound(['message_id'=>'nested']+$turn);
    else $pdo->exec("UPDATE conversations SET $change WHERE id=$maxId");
    erCheck('Sol rejects a stale result after '.$change,
        !ConversationRecorder::solTurnCurrent(-9001001,$input) && !ConversationRecorder::solPrediction(-9001001,$score,$input));
}
$pdo->exec("DELETE FROM messages WHERE external_message_id='sol-1'");
erCheck('Sol never retains a deleted input', (int)$pdo->query('SELECT COUNT(*) FROM sol_dialogue_assessments')->fetchColumn()===0);
$pdo->exec('DROP TABLE sol_dialogue_assessments');
$pdo->exec("UPDATE conversations SET source_id=NULL WHERE id=$maxId");
$input=ConversationRecorder::solInputId(-9001001);
erCheck('shadow write failure cannot prevent this reply',
    !ConversationRecorder::solPrediction(-9001001,$score,$input)&&ConversationRecorder::solTurnCurrent(-9001001,$input));
erCheck('invalid scoped ingress clears the last native input',
    !ConversationRecorder::inboundForProject('!', $turn) && ConversationRecorder::solInputId(-9001001)===null);
foreach (['forward'=>['linked_message'=>['type'=>'forward']], 'bot'=>['raw'=>['message'=>['sender'=>['is_bot'=>true]]]],
    'preview'=>['text'=>'','attachments'=>[['type'=>'image']]], 'command'=>['text'=>'/start hotel']] as $reason=>$updates) {
    erCheck('Sol ignores '.$reason, ConversationRecorder::inbound(['message_id'=>'skip-'.$reason]+$updates+$turn)
        && ConversationRecorder::solInputId(-9001001)===null);
}
$pdo->exec("UPDATE conversations SET status='manager',manager_id=77,source_id=11 WHERE id=$maxId");
$dispatch->setValue(null,null);

$web=WebsiteIncomingAdapter::fromPayload(['action'=>'start','message_id'=>'web-entry-1','attribution'=>['region_id'=>'00054']],'synthetic-web-session',9001003);
$web['source_key']='web:fixture';ConversationRecorder::inbound($web);
erCheck('website starts use the shared geography contract',ConversationEntryRegionService::forChat(9001003,'website',null,$pdo)['yandex_region_id']==='54');
$destinationOnly=WebsiteIncomingAdapter::fromPayload(['action'=>'start','message_id'=>'web-destination-only','region'=>'213'],'synthetic-other-session',9001005);
erCheck('a website destination region is never promoted to advertising origin',ConversationEntryRegionService::candidate($destinationOnly)===null);
$scoped=['platform'=>'max','type'=>'bot_started','source_key'=>'max:other','delivery_key'=>'generic-entry-1',
    'entry_attribution'=>['region_id'=>'39'],'user'=>['chat_id'=>-9001004,'external_user_id'=>9001004]];
$scopedId=null;$duplicate=null;
erCheck('explicit project entry captures geography in its authorized project',ConversationRecorder::inboundForProject('other',$scoped,$scopedId,$duplicate));
erCheck('generic recorder entry is isolated from the global project',ConversationEntryRegionService::forChat(-9001004,'max','other',$pdo)['yandex_region_id']==='39'&&ConversationEntryRegionService::forChat(-9001004,'max',null,$pdo)===null);

MaxSearchApi::$traffic['-9001001']=['region_id'=>'00022'];
ConversationAttributionService::syncByChat('max',-9001001);
erCheck('later legacy traffic synchronization also canonicalizes its region',erRow($pdo,$maxId)['attribution_region']==='22');
foreach (['invalid','0','-22','',str_repeat('9',21)] as $invalid) {
    MaxSearchApi::$traffic['-9001001']=['region_id'=>$invalid];
    ConversationAttributionService::syncByChat('max',-9001001);
}
erCheck('invalid legacy region cannot erase the canonical projection',erRow($pdo,$maxId)['attribution_region']==='22');
MaxSearchApi::$traffic['-9001001']=['region_id'=>'99999999999999999999'];
ConversationAttributionService::syncByChat('max',-9001001);
erCheck('legacy synchronization preserves a valid unknown region',erRow($pdo,$maxId)['attribution_region']==='99999999999999999999');
erCheck('legacy region synchronization leaves assigned manager and source unchanged',array_intersect_key(erRow($pdo,$maxId),array_flip(array_keys($protected)))===$protected);

$pdo->exec("CREATE TRIGGER reject_entry_region BEFORE INSERT ON conversation_events WHEN NEW.event_type='entry_region_observed' BEGIN SELECT RAISE(ABORT,'fixture-rejected'); END");
$beforeFailure=erRow($pdo,$maxId);$eventsBefore=erCount($pdo);
erCheck('failed event persistence reports failure',!ConversationEntryRegionService::record($maxId,'anytour',erMax('54','failed-entry'),$pdo,1800000003));
erCheck('region projection and provenance roll back together',erRow($pdo,$maxId)===$beforeFailure&&erCount($pdo)===$eventsBefore&&!$pdo->inTransaction());
$pdo->beginTransaction();
erCheck('capture failure is isolated inside an existing transaction',!ConversationEntryRegionService::record($maxId,'anytour',erMax('54','failed-outer-entry'),$pdo,1800000004)&&$pdo->inTransaction());
erCheck('savepoint protects caller-owned changes and original geography',erRow($pdo,$maxId)===$beforeFailure);
$pdo->rollBack();$pdo->exec('DROP TRIGGER reject_entry_region');
$pdo->exec("UPDATE conversations SET status='closed' WHERE id=".$maxId);
erCheck('closed conversations cannot accept entry reattribution',!ConversationEntryRegionService::record($maxId,'anytour',erMax('54','closed-entry'),$pdo));
erCheck('closed conversation geography is unavailable to new suggestions',ConversationEntryRegionService::forChat(-9001001,'max',null,$pdo)===null);

echo $passed." entry-region checks passed\n";

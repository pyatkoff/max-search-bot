<?php
declare(strict_types=1);
// Only the production state machine is loaded. SQL, feeds, registry, journal,
// provider, token checks and scheduling are local fixtures. No network or files written.
if (PHP_SAPI!=='cli') exit(1);
const PRICE_TG_ADS_ENABLED=true;
const PRICE_SEPARATE_VERIFY=true;
const FICTIONAL_TV=42;
const FICTIONAL_PUB=902;
const INSTALLED_TEST='local-bundle';

function faultAssert(bool $ok,string $why):void {
    if(!$ok)throw new LogicException($why);
}
$dir=__DIR__;
$file=$dir.'/telegram-delivery.php';
$source=file_get_contents($file);
$begin=strpos($source,'final class TelegramDelivery');
faultAssert($begin!==false,'No delivery class');
$source=substr($source,$begin);
faultAssert(!preg_match('/\b(require|include)(_once)?\b|\bcurl_\w+\s*\(/',$source),'Unexpected I/O dependency');
// Bundle verification must refer to the real code under test, not eval()'s virtual filename.
eval('declare(strict_types=1);'.str_replace('__FILE__',var_export($file,true),$source));
$driver=file_get_contents($dir.'/monitor-price-delivery.php');
$begin=strpos($driver,'function delivery_telegram_blocked(');
$end=strpos($driver,"\n}",$begin);
faultAssert($begin!==false&&$end!==false,'No shared rate limiter');
eval('declare(strict_types=1);'.substr($driver,$begin,$end-$begin+2));

final class Probe {
    public static string $fault;
    public static array $durable,$evidence;
    public static int $edits,$registered,$pace;
    public static string $phase;
    public static function reset(string $fault):void {
        self::$fault=$fault;
        self::$phase='idle';
        self::$edits=self::$registered=self::$pace=0;
        self::$durable=self::$evidence=[];
    }
    public static function snapshot():array {
        return ['generatedAt'=>gmdate('Y-m-d\TH:i:s\Z'),'revision'=>hash('sha256','prices'),'maxRevision'=>hash('sha256','max')];
    }
    public static function state():array {
        global $file;
        return ['nightly_cycle'=>['state'=>'started','native_receipt_sha256'=>hash('sha256','receipt'),
            'verify_bundle'=>hash_file('sha256',$file)],'telegram_ads'=>[
            'scope'=>TelegramDeliveryRoutes::digest(),'pending'=>[],'held'=>[],'baseline'=>[FICTIONAL_TV=>'pin'],
            'previous'=>[],'confirmed'=>[],'waiting'=>[FICTIONAL_TV]]];
    }
    public static function call(array &$state,array &$out,$lock):void {
        $permit=static function(?array &$permit):int {
            if(Probe::$fault==='permit_throws')throw new RuntimeException('hook_native_authority');
            $permit=['telegram_ads'=>Probe::$fault!=='permit_lost'];
            return time()+600;
        };
        $pace=static function(bool $sent,?int $at=null):void {if($sent){++Probe::$pace;return;}
            faultAssert(Probe::$phase==='channel','cooldown must overlap channel checks');
            if(Probe::$fault==='pace_failed')throw new RuntimeException('pacing_failed');
            Probe::$phase='spaced';
        };
        $out['minima_sha256']=hash('sha256','minimum');
        $out['vitrine_generation']=hash('sha256','generation');
        TelegramDelivery::run($state,$lock,$out,$permit,INSTALLED_TEST,
            ['receipt_sha256'=>$state['nightly_cycle']['native_receipt_sha256']],$pace,time()+300,[]);
    }
}

function hook_append($lock,array $state):void {
    faultAssert(is_resource($lock),'lost lock');
    $p=$state['telegram_ads']['pending'][FICTIONAL_TV]??null;
    $stage=isset($p['registered'])?'registered':(isset($p['evidence'])?'evidence':($p?'intent':'queue'));
    if(Probe::$fault==='journal_'.$stage)throw new RuntimeException('hook_journal_write_failed');
    // Do not let a PHP reference in $state modify the saved checkpoint.
    Probe::$durable=json_decode(json_encode($state,JSON_THROW_ON_ERROR),true,64,JSON_THROW_ON_ERROR);
}
function monitor_price_live_mode():string {return 'both';}
function hook_runtime():string {return Probe::$fault==='runtime_drift'?'foreign':INSTALLED_TEST;}
function hook_need(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function tg279Need(bool $ok,string $why):void {hook_need($ok,'tg279_'.$why);}
function tg279Epoch(string $time):int {return strtotime($time);}
function hook_read(string $path,int $bound):string {return 'fixture';}
function delivery_reason(Throwable $e):string {return $e->getMessage();}
function hook_route_feeds(array &$feeds,int $until,array &$proofs):array {
    if(Probe::$fault==='public_xml')throw new RuntimeException('hook_route_feed_unavailable_stop');
    $snap=Probe::snapshot();
    foreach(['telegram','all','max']as $tag){
        $file='hotel-posts-'.$tag.'.xml';
        $proofs[$file]=['snapshot'=>$snap,'template'=>hash('sha256','fixture'),'telegram'=>$snap['revision'],
            'max'=>$snap['maxRevision'],'mode'=>'both'];
        $feeds['local'][$file]=$feeds['public'][$file]=['tg_'.FICTIONAL_TV=>TelegramDeliveryRoutes::URL];
    }
    if(Probe::$fault==='route_drift')$feeds['public']['hotel-posts-all.xml']['tg_'.FICTIONAL_TV]='wrong';
    if(Probe::$fault==='template_drift')$proofs['hotel-posts-telegram.xml']['template']='wrong';
    return $feeds;
}
final class ConversationDb {public static function connection():object {return new stdClass();}}
final class ChannelPostRegistryService {public function __construct(object $db){}}
final class HotelOfferFeed {
    public static function snapshot(...$args):array {
        if(Probe::$fault==='source_timeout')throw new RuntimeException('hotel_feed_source');
        return Probe::snapshot();
    }
    public static function render(...$args):string {return 'fixture';}
}
function v2_data_db():object{return new stdClass();}
function price_vitrine_db_snapshot($db,$ids,$now):array{
    faultAssert($ids===[FICTIONAL_TV],'scope');
    return ['generation'=>hash('sha256','generation'),'entries'=>[FICTIONAL_TV=>['tv'=>FICTIONAL_TV]]];
}
function price_vitrine_telegram_item($tv,$entry,$public,$date,$now):array{
    faultAssert($tv===FICTIONAL_TV && $entry['tv']===$tv,'ready identity');
    return $public;
}
final class TelegramDeliveryRoutes {
    public const URL='https://t.me/fixture/202';
    public static function additional():array {
        return [FICTIONAL_TV=>['tv'=>FICTIONAL_TV,'mid'=>202,'cid'=>6,'url'=>self::URL,'publication'=>FICTIONAL_PUB]];
    }
    public static function digest():string {return hash('sha256','scope');}
    public static function projection(string $raw,string $revision):array {
        return [FICTIONAL_TV=>['id'=>'tg_'.FICTIONAL_TV,'url'=>self::URL,'block'=>'price','price'=>120000,'revision'=>$revision]];
    }
    public static function reconcile(array $snap,array $tg,array $all,array $ads,array $state,int $now):array {
        $pending=array_keys($ads['pending']);
        $waiting=$pending?[]:[FICTIONAL_TV];
        $fresh=$waiting?[FICTIONAL_TV=>['offers'=>[['price'=>120000]]]]:[];
        return compact('waiting','pending','fresh')+['done'=>[],'empty'=>[],'held'=>[],'unchanged'=>[],'unread'=>[]];
    }
    public static function order(array $queue,array $activity,array $deltas):array {return $queue;}
}
final class TelegramPricePreview {
    public static function plan(...$args):array {
        return ['hash'=>hash('sha256','plan'),'tv'=>FICTIONAL_TV,'publication_id'=>FICTIONAL_PUB,
            'version_id'=>1,'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+450)];
    }
}
final class TelegramDeliveryStore {
    public static function records(...$args):array {
        return [FICTIONAL_TV=>[['publication_id'=>FICTIONAL_PUB,'version_id'=>1+Probe::$registered,'snapshot_json'=>'{}']]];
    }
    public static function observed(...$args):int {throw new RuntimeException('no matching native event');}
    public static function checkChannel(...$args):void {Probe::$phase='channel';}
    public static function page(array $s):string {
        if(!Probe::$edits)faultAssert(Probe::$phase==='spaced','page read before cooldown');
        if(Probe::$fault==='public_page'||Probe::$fault==='readback'&&Probe::$registered>0)
            throw new RuntimeException('public_telegram_unavailable');
        return 'html';
    }
    public static function assertCurrent(...$args):void {
        if(Probe::$fault===(Probe::$edits?'post_race':'pre_race')) throw new RuntimeException('tg279_telegram_changed');
    }
    public static function edit(array $s,array $plan):array {
        if(Probe::$fault==='plan_identity')throw new RuntimeException('tg279_telegram_plan_identity');
        ++Probe::$edits;
        faultAssert(Probe::$edits===1,'duplicate edit');
        $intent=Probe::$durable['telegram_ads']['pending'][FICTIONAL_TV]??[];
        faultAssert(($intent['plan']??null)===$plan['hash']&&$intent['url']===$s['url'],'no durable intent before edit');
        return match(Probe::$fault){
            'throw_timeout'=>throw new RuntimeException('telegram_transport_timeout'),
            'timeout'=>['http'=>0,'transport_error'=>true,'data'=>[]],
            'http400'=>['http'=>400,'data'=>['ok'=>false,'error_code'=>400]],
            'http429'=>['http'=>429,'data'=>['ok'=>false,'error_code'=>429,'parameters'=>['retry_after'=>73]]],
            'code429'=>['http'=>200,'data'=>['ok'=>false,'error_code'=>429]],
            default=>['http'=>200,'transport_error'=>false,'data'=>['ok'=>true,'result'=>['message_id'=>202]]],
        };
    }
    public static function evidence(array $intent,?array $write=null):array {
        if(Probe::$fault==='evidence_failure')throw new RuntimeException('tg279_telegram_durability');
        if($write!==null)Probe::$evidence=$write;
        return [hash('sha256',json_encode(Probe::$evidence,JSON_THROW_ON_ERROR)),Probe::$evidence];
    }
    public static function checkedMessage(array $s,array $plan,array $reply):array {
        tg279Need(($reply['http']??0)===200&&($reply['data']['ok']??false)===true,'telegram_response_unverified');
        return $reply['data']['result'];
    }
    public static function register($registry,array $spec,array $row,array $plan,array $reply,int $at):int {
        self::checkedMessage($spec,$plan,$reply);
        if(Probe::$fault==='register')throw new RuntimeException('tg279_telegram_registration');
        ++Probe::$registered;
        return 2;
    }
}
function tg259Confirm(...$args):array {return ['state'=>'verified'];}

function faultCase(string $name,int $edits,int $registered,?string $fatal=null):void {
    Probe::reset($name);
    $lock=fopen('php://memory','r+b');
    $state=Probe::state();
    $out=[];
    $start=time();
    $error=null;
    try{Probe::call($state,$out,$lock);}catch(Throwable $e){$error=$e;}
    try{
        faultAssert(Probe::$edits===$edits,'edits='.Probe::$edits);
        faultAssert(Probe::$registered===$registered,'registrations='.Probe::$registered);
        if($fatal!==null){
            faultAssert($error instanceof RuntimeException&&$error->getMessage()===$fatal,'missing fatal '.$fatal);
            if($edits)faultAssert(isset(Probe::$durable['telegram_ads']['pending'][FICTIONAL_TV]),'lost prior pending');
            return;
        }
        if($error!==null)throw $error;
        faultAssert(Probe::$pace===$edits,'missing pacing');
        $p=$state['telegram_ads']['pending'][FICTIONAL_TV]??null;
        $saved=Probe::$durable['telegram_ads']['pending'][FICTIONAL_TV]??null;
        faultAssert(($p!==null)===(bool)$edits && ($saved!==null)===(bool)$edits,'intent mismatch');
        faultAssert(isset($p['registered'])===(bool)$registered&&isset($saved['registered'])===(bool)$registered,'registration lost');
        if(str_contains($name,'429')){
            $delay=($name==='http429'?73:60);
            faultAssert(($state['telegram_retry_until']??0)>=$start+$delay
                && Probe::$durable['telegram_retry_until']===$state['telegram_retry_until']
                && !empty($out['channel_delivery']['telegram']['rate_limited']),'rate limit lost');
        }
        // Model the caller's terminal append only if the real run() returned normally.
        $state['nightly_cycle']['state']='budget_exhausted';
        hook_append($lock,$state);
        $state=Probe::$durable;
        if(!$edits)return;
        if($name==='readback'){
            TelegramDelivery::verify($state,$lock,$out,time()+300);
            faultAssert(($state['telegram_ads']['pending'][FICTIONAL_TV]['registered']??null)===2
                && empty($state['telegram_ads']['confirmed']),'stale read incorrectly confirmed');
        }
        // A new cycle under a fresh receipt must never send a pending edit again.
        $state['nightly_cycle']['state']='started';
        $state['nightly_cycle']['native_receipt_sha256']=hash('sha256','next receipt');
        // Expiring a global cooldown cannot clear the per-publication barrier.
        if(isset($state['telegram_retry_until']))$state['telegram_retry_until']=time()-1;
        Probe::call($state,$out,$lock);
        faultAssert(Probe::$edits===1 && Probe::$registered===$registered,'retry');
        faultAssert(isset($state['telegram_ads']['pending'][FICTIONAL_TV]),'lost pending');
    }finally{fclose($lock);}
}
$cases=[
    'ok'=>[1,1],'readback'=>[1,1],'public_xml'=>[0,0],'public_page'=>[0,0],'source_timeout'=>[0,0],
    'pre_race'=>[0,0],'post_race'=>[1,0],'throw_timeout'=>[1,0],'timeout'=>[1,0],'http400'=>[1,0],
    'http429'=>[1,0],'code429'=>[1,0],'register'=>[1,0],
    'journal_queue'=>[0,0,'hook_journal_write_failed'],'journal_intent'=>[0,0,'hook_journal_write_failed'],
    'journal_evidence'=>[1,0,'hook_journal_write_failed'],'journal_registered'=>[1,1,'hook_journal_write_failed'],
    'pace_failed'=>[0,0,'pacing_failed'],
    'permit_throws'=>[0,0,'hook_native_authority'],'permit_lost'=>[0,0,'tg279_telegram_approval'],
    'runtime_drift'=>[0,0,'tg279_telegram_approval'],
    'template_drift'=>[0,0,'tg279_telegram_template'],'route_drift'=>[0,0,'tg279_telegram_route'],
    'plan_identity'=>[0,0,'tg279_telegram_plan_identity'],'evidence_failure'=>[1,0,'tg279_telegram_durability'],
];
$failures=[];
foreach($cases as $name=>$args){
    try{faultCase($name,...$args);}
    catch(Throwable $e){$failures[]=$name.': '.$e->getMessage();}
}
if($failures)throw new LogicException(implode(PHP_EOL,$failures));
echo count($cases)." delivery scenarios passed, no external I/O\n";

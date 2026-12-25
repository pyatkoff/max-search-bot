<?php
declare(strict_types=1);
// No database, transport, publisher, editor, live time or storage.
namespace TelegramPreflightTest;
use RuntimeException;
use LogicException;
if(PHP_SAPI!=='cli')exit(1);
function check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
function hook_need(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function time():int{return $GLOBALS['inspectTime'];}
function hook_load_telegram_reader():void{}
function sleep(int $seconds):int{
    global $inspectTime,$fault,$events;
    check($seconds===61,'backoff changed');
    $events[]='pause';
    $inspectTime+=$seconds;
    $fault=match($fault){'transient'=>'normal','changed_after_wait'=>'photo',default=>$fault};
    return 0;
}
function monitor_price_operation($p):string{return 'fixture';}
function hook_journal($op){return null;}
function delivery_newer($mark,$price):bool{return true;}
function delivery_queue_snapshot($snapshot,$price):array{return [$snapshot,$price];}
function monitor_hook_draft($template,$price):string{return 'target';}
function hook_context($row,$registry,$preloaded,$onlyTelegram,&$journal):array{
    $journal=$GLOBALS['proof']??null;
    check($onlyTelegram,'paired preflight');
    return ['telegram'=>$GLOBALS['publication']];
}
function hook_runtime():string{return 'runtime';}
function hook_append($lock,$state):void{
    check(($GLOBALS['simulateChild']??false) && isset($state['telegram_pending'][8987]),'unexpected append');
}
function monitor_price_time($value):int{return strtotime($value);}
function delivery_queue_observation($s,$id,$now):void{check($id===8987 && $now===time(),'late check');}
function delivery_mark($price):array{return $price;}
function delivery_edit_once($tv,$registry,&$state,$lock,&$out,$until,$edit):void{$edit();}
const HOOK_EDITOR_B64='Zml4dHVyZQ==';
function hook_child($code,$constants):array{
    global $intent,$events;
    check($code==='fixture' && $constants['APPROVED_PRICE_PARENT_PACING']===$constants['APPROVED_PRICE_TELEGRAM_MANIFEST']
        && $constants['APPROVED_PRICE_PARENT_PACING']===hash('sha256',base64_decode($constants['MANIFEST_BASE64'],true)),
        'wrong pacing owner');
    $events[]='editor';
    if($intent==='error')throw new RuntimeException('fixture failure');
    return [];
}
class HookRouteMismatch extends RuntimeException{function __construct($detail){parent::__construct('route_mismatch_hold');}}
class ConversationDb{static function connection(){return null;}}
class ChannelPostRegistryService{
    function publication($id):array{
        global $publication,$fault,$inspectTime;
        check($id===7,'wrong registry publication');
        if($fault==='cutoff')$inspectTime=1185;
        $now=$publication;
        if($fault==='version')$now['version_id']++;
        if($fault==='photo')$now['snapshot']['attachments'][0]['file_unique_id']='unknown';
        return $now;
    }
}
class ChannelPostButtonTransport{public static function buttonUrl($p):string{return 'button';}}
class PromotedHotelPriceWriter{
    static function publicBytes(string $url):string{
        global $fault,$reads,$visible;
        check($url==='https://t.me/s/any_toour/1020','wrong GET');
        $reads++;
        if(in_array($fault,['transient','permanent','changed_after_wait'],true))throw new RuntimeException('public_http_read_failed');
        $date=$fault==='route'?'https://t.me/any_toour/999':'https://t.me/any_toour/1020';
        $body=$fault==='body'?'third':$visible;
        $button=$fault==='button'?'other':'button';
        $post='<article data-post="any_toour/1020"><a class="tgme_widget_message_date" href="'.$date.'"></a>'.
            '<div class="tgme_widget_message_text">'.$body.'</div>'.
            ($fault==='image'?'':'<a class="tgme_widget_message_photo_wrap"></a>').
            '<a class="tgme_widget_message_inline_button" href="'.$button.'">✈️ Узнать стоимость тура</a></article>';
        return $fault==='duplicate'?$post.$post:$post;
    }
}
foreach(['monitor-price-after-collection.php'=>['hook_attempt_photo','hook_route_telegram_url','hook_route_provider_url',
        'hook_route_check','hook_attempt_telegram_caption','hook_attempt_post_readback'],
    'monitor-price-delivery.php'=>['delivery_same_telegram_offer','delivery_telegram']] as $file=>$functions){
    $driver=file_get_contents(__DIR__.'/'.$file);
    foreach($functions as $name){
        $offset=strpos($driver,'function '.$name.'(');
        check($offset!==false,$name);
        eval('namespace '.__NAMESPACE__.'; use Closure; use DOMDocument; use DOMXPath; use RuntimeException; '.
            substr($driver,$offset,strpos($driver,"\n}",$offset)-$offset+2));
    }
}
$url='https://t.me/any_toour/1020';
$publication=['project_key'=>'anytour','platform'=>'telegram','state'=>'sent','publication_id'=>7,
    'version_id'=>11,'external_message_id'=>'1020','snapshot'=>['post_url'=>$url,'text'=>'old',
    'attachments'=>[['type'=>'image','provider'=>'telegram','file_unique_id'=>'A']]]];
$row=['tourvisor_hotel_id'=>8987,'posts'=>['telegram'=>$url],'templates'=>['telegram'=>'template'],
    'original_text_sha256'=>hash('sha256','old'),'feed_binding'=>[]];
$price=['record_id'=>str_repeat('c',64)];
foreach(['normal'=>'telegram_permit_expired','route'=>'route_mismatch_hold','duplicate'=>'hook_route_telegram_unavailable',
    'body'=>'telegram_original_changed','image'=>'hook_attempt_telegram_read_invalid','button'=>'hook_attempt_telegram_read_invalid',
    'version'=>'telegram_original_changed','photo'=>'hook_attempt_post_identity_changed','cutoff'=>'hook_route_deadline'] as $fault=>$reason){
    $visible='old';$reads=$permits=0;$inspectTime=1000;$state=$out=[];
    $permit=static function()use(&$permits){++$permits;return time()+15;};
    try{
        delivery_telegram($row,[],$price,$state,null,'runtime',[],$permit,$out,1200);
        throw new LogicException('no preflight rejection');
    }catch(RuntimeException $e){check($e->getMessage()===$reason,'unexpected rejection: '.$e->getMessage());}
    check($reads===(in_array($fault,['photo','cutoff'],true)?0:1),'duplicate Telegram preflight GET');
    check(!$state && $permits===($fault==='normal'?1:0),'unexpected permit or state');
}
// Original preflight response is never reused as evidence after an edit.
$fault='normal';$inspectTime=1000;$reads=0;
$plan=['publication_id'=>7,'version_id'=>11,'mid'=>'1020','url'=>$url,'button'=>'button',
    'photo'=>['telegram','A'],'old'=>hash('sha256','old'),'target'=>hash('sha256','target')];
$read=static fn($version,$until)=>hook_attempt_post_readback(new ChannelPostRegistryService(),
    'telegram',$plan,$price['record_id'],$version,$until);
check($read(null,1200)==='old' && $reads===1,'old');
$publication['snapshot']['text']='target';
$publication['snapshot']['metadata']['monitor_price_record_id']=$price['record_id'];
$publication['version_id']=12;
check($read(12,null)==='stale_public' && $reads===2,'first public lag');
$visible='target';
check($read(12,null)==='target' && $reads===3,'late read was cached');
echo "Telegram preflight checks passed (one GET, independent public confirmation, no writes)\n";

// A recent matching caption never asks for an edit permit, advances the
// old confirmation or incurs the editor cooldown.
$old=['price'=>150000,'record_id'=>$price['record_id'],'observed_at'=>gmdate('c',900)];
$price=['price'=>150000,'record_id'=>str_repeat('d',64),'observed_at'=>gmdate('c',950)];
$proof=['monitor_snapshot'=>['observationWindowHours'=>36],'posts'=>[['state'=>'confirmed','receipt'=>['platform'=>'telegram','version_id'=>12,
    'price_link_verified'=>true,'price_link_url'=>'button','monitor_price'=>$old]]]];
$state=$initial=['telegram_confirmed'=>[8987=>$old]];
$inspectTime=1000;$out=[];$deferred=[];
$never=static fn()=>throw new LogicException('unexpected I/O or pacing');
delivery_telegram($row,[],$price,$state,null,'runtime',[],$never,$out,1200,null,$deferred,$never);
check($state===$initial && $reads===3 && $out===['channel_delivery'=>['telegram'=>['unchanged_terms'=>[8987]]]],
    'timestamp counted as delivery');

// Pacing starts even on failure. Expiration during the previous cooldown
// prevents the next provider read, permit, intent and child.
$simulateChild=true;
$row+=['hotel_id'=>1,'key'=>'key','logical_id'=>'logical'];
$receipt=['receipt_sha256'=>str_repeat('e',64)];
$visible=$publication['snapshot']['text']='old';
foreach(['ok','error','cutoff'] as $intent){
    $inspectTime=1000;$events=$state=$out=[];
    $pace=static function(bool $done)use(&$events,&$inspectTime,$intent){
        $events[]=$done?'finish':'wait';
        if($intent==='cutoff')$inspectTime=1185;
    };
    $permit=static function()use(&$events){$events[]='permit';return 1200;};
    try{
        delivery_telegram($row,[],$price,$state,null,'runtime',$receipt,$permit,$out,1200,null,$deferred,$pace);
        check($intent==='ok','failed to stop');
    }catch(RuntimeException $e){
        check($e->getMessage()===($intent==='cutoff'?'hook_route_deadline':'fixture failure'),'wrong stop');
    }
    check($events===($intent==='cutoff'?['wait']:['wait','permit','editor','finish']),'unsafe pacing order');
    check(isset($state['telegram_pending'][8987])===($intent!=='cutoff'),'incorrect intent');
}
echo "Telegram skip, cooldown, failure and cutoff checks passed\n";

foreach(['transient','permanent','changed_after_wait','late','spent'] as $problem){
    $inspectTime=1000;$intent='ok';$events=$state=$out=[];$reads=0;
    $fault=in_array($problem,['late','spent'],true)?'permanent':$problem;
    if($problem==='spent')$out['channel_delivery']['telegram']['read_pause']=true;
    $pace=static function(bool $done)use(&$events){$events[]=$done?'finish':'wait';};
    try{
        delivery_telegram($row,[],$price,$state,null,'runtime',$receipt,$permit,$out,$problem==='late'?1095:1200,null,$deferred,$pace);
        check($problem==='transient' && $reads===2 && $events===['wait','pause','permit','editor','finish']
            && $out['channel_delivery']['telegram']['read_recovered']===8987,'recovery phase');
    }catch(RuntimeException $e){
        $wait=in_array($problem,['permanent','changed_after_wait'],true);
        check($problem!=='transient' && !$state && $events===($wait?['wait','pause']:['wait'])
            && $reads===($problem==='permanent'?2:1)
            && $e->getMessage()===($problem==='changed_after_wait'?'hook_attempt_post_identity_changed':'public_http_read_failed'),
            'preflight refusal '.$problem);
    }
}
echo "Bounded public read recovery and no replay OK\n";

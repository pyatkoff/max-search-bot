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
function monitor_price_operation($p):string{return 'fixture';}
function hook_journal($op){return null;}
function delivery_newer($mark,$price):bool{return true;}
function delivery_queue_snapshot($snapshot,$price):array{return [$snapshot,$price];}
function monitor_hook_draft($template,$price):string{return 'target';}
function hook_context($row,$registry,$preloaded,$onlyTelegram):array{
    check($onlyTelegram,'paired preflight');
    return ['telegram'=>$GLOBALS['publication']];
}
function hook_runtime():string{return 'runtime';}
function hook_append($lock,$state):void{throw new LogicException('unexpected journal append');}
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
    'monitor-price-delivery.php'=>['delivery_telegram']] as $file=>$functions){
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

<?php
declare(strict_types=1);
// Full feed fixtures, actual signed route tables and time/operation predicates. No calls out.
require_once __DIR__.'/test-telegram-delivery-routes.php';
require_once __DIR__.'/monitor-price-contract.php';
require_once __DIR__.'/monitor-price-telegram-ads19.php';
require_once __DIR__.'/monitor-price-delivery.php';
$checks=0;
function copyScopeCheck(bool $ok,string $why):void{
    if(!$ok)throw new LogicException('max only '.$why);
    $GLOBALS['checks']++;
}
$eligible=0;
foreach(TelegramCopyRoster::all() as $tv=>$s){
    if(isset($s['hold']))continue;
    $route=monitor_hook_telegram_redirect($tv);
    copyScopeCheck($route && $route[0]!==$s['url'] && $route[1]===$s['url'],'copy binding');
    $eligible++;
}
copyScopeCheck($eligible===204,'scope');
$state=['holds'=>[$copy=>['reason'=>'unconfirmed_provider_attempt_unchanged',
    'operation'=>'commercial-monitor-price-h'.$copy.'-'.str_repeat('f',64)]],
    'nightly_cycle'=>['state'=>'started','native_receipt_sha256'=>hash('sha256','current receipt')]];
$offer=$r['fresh'][$copy]['offers'][0];
$price=tg279Price($copy,$offer,$date,$now);
$proof=['at'=>tg279Epoch($price['observed_at'])-1,'origin'=>monitor_hook_telegram_redirect($copy)[0],
    'hold_hash'=>tg279Hash($state['holds'][$copy]),'receipt'=>$state['nightly_cycle']['native_receipt_sha256'],
    'minimum'=>['tourvisor_hotel_id'=>$copy,'record_id'=>$price['record_id'],
        'observed_at'=>$price['observed_at'],'price'=>$offer['price']]];
$check=static function($state,$proof,$ads,$want=false)use($snap,$feed,$copy,$now){
    $before=serialize([$state,$ads]);
    $pass=TelegramDeliveryRoutes::reconcile($snap,$feed,$feed,$ads,$state,$now,$proof===null?[]:[$copy=>$proof]);
    copyScopeCheck(in_array($copy,$pass['waiting'],true)===$want && isset($pass['fresh'][$copy])===$want,'eligibility');
    copyScopeCheck(serialize([$state,$ads])===$before,'state must remain unchanged');
};
$check($state,$proof,$old); // no extra grant
define('PRICE_TG_ADS_ENABLED',true);
$check($state,null,$old);
$check($state,$proof,$old,true);
$check($state+['telegram_confirmed'=>[$copy=>['url'=>$proof['origin']]]],$proof,$old,true);
foreach(['pending','feed_batch','xml_pending','tv'.$copy.'_hold']as $key)$check($state+[$key=>[]],$proof,$old);
foreach(['telegram_pending','telegram_verify']as $key)$check($state+[$key=>[$copy=>[]]],$proof,$old);
foreach(['pending','held']as $key){$x=$old;$x[$key][$copy]='blocked';$check($state,$proof,$x);}
foreach(['receipt'=>'','hold_hash'=>'','at'=>null,'origin'=>'https://t.me/any_toour/999999']as $key=>$v)
    $check($state,[$key=>$v]+$proof,$old);
$check($state,['at'=>$proof['at']+1]+$proof,$old);
foreach(['price'=>1,'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$now-400),'record_id'=>str_repeat('a',64),
    'tourvisor_hotel_id'=>$first]as $key=>$v){
    $x=$proof;$x['minimum'][$key]=$v;$check($state,$x,$old);
}
$x=$state;$x['holds'][$copy]['operation']=monitor_price_operation($proof['minimum']);
$check($x,['hold_hash'=>tg279Hash($x['holds'][$copy])]+$proof,$old);
$x=$state;$x['holds'][$copy]['reason']='partial_write_or_readback_unavailable';
$check($x,['hold_hash'=>tg279Hash($x['holds'][$copy])]+$proof,$old);
$x=$state;$x['completed'][$copy]=$state['holds'][$copy];$check($x,$proof,$old);
$x=$state;$x['nightly_cycle']['state']='completed';$check($x,$proof,$old);
$x=$state;$x['holds'][$first]=$state['holds'][$copy];
$test=TelegramDeliveryRoutes::reconcile($snap,$feed,$feed,$old,$x,$now,[$first=>$proof]);
copyScopeCheck(in_array($first,$test['held'],true),'no main targets');
$test=TelegramDeliveryRoutes::reconcile($new,$updated,$updated,$old,$state,$now,[$copy=>$proof]);
copyScopeCheck(in_array($copy,$test['held'],true),'changed observation');
echo "Copy-only admission: $checks checks, $eligible exact redirects, no writes\n";

$original=$proof['origin'];
$minimum=$proof['minimum'];
$rc=['existing_message_reused'=>true,'body_photo_button_verified'=>true,'platform'=>'telegram',
    'version_id'=>2,'previous_version_id'=>1,'publication_id'=>144,'message_id'=>basename($original),
    'post_url'=>$original,'monitor_price'=>$minimum];
$child=['operation'=>monitor_price_operation($minimum),'complete'=>true,
    'posts'=>[['state'=>'confirmed','receipt'=>$rc]]];
$state['telegram_confirmed'][$copy]=$minimum;
$pin=static fn($ch,$st)=>TelegramDeliveryRoutes::originalProof(TelegramCopyRoster::all()[$copy],$st,$original,$minimum,$ch);
copyScopeCheck($pin($child,$state)===tg279Hash($child),'independent original');
foreach(['existing_message_reused'=>false,'body_photo_button_verified'=>false,'platform'=>'max',
    'version_id'=>1,'post_url'=>TelegramCopyRoster::all()[$copy]['url'],'message_id'=>'0',
    'monitor_price'=>['price'=>1]+$minimum]as $key=>$v){
    $bad=$child;$bad['posts'][0]['receipt'][$key]=$v;
    copyScopeCheck($pin($bad,$state)===null,'original mismatch '.$key);
}
foreach(['complete'=>false,'terminal'=>[],'operation'=>'other','posts'=>[]] as $key=>$v)
    copyScopeCheck($pin([$key=>$v]+$child,$state)===null,'unresolved '.$key);
foreach(['telegram_pending','telegram_verify']as $key)
    copyScopeCheck($pin($child,$state+[$key=>[$copy=>[]]])===null,'pending '.$key);
unset($state['telegram_confirmed'][$copy]);
copyScopeCheck($pin($child,$state)===null,'missing original mark');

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

// A legacy XML redirect is a distinct registered copy, never a native edit.
require_once __DIR__.'/monitor-price-hook-contract.php';
function hook_journal(string $op):?array{return $GLOBALS['copyChildren'][$op]??null;}
class ConversationDb {public static function connection():object{return new stdClass;}}
class ChannelPostRegistryService {
    public function publication(int $id):?array{return $GLOBALS['copyPosts'][$id]??null;}
}
$roster=array_column(json_decode(gzdecode(file_get_contents(__DIR__.'/monitor-price-expanded-roster-20261111.json.gz')),
    true,512,JSON_THROW_ON_ERROR)['rows'],null,'tourvisor_hotel_id');
$legacyCount=0;
foreach(TelegramCopyRoster::all() as $tv=>$s){
    if($s['group']!=='legacy')continue;
    $legacyCount++;
    $row=$roster[$tv];
    $bound=monitor_hook_apply_telegram_redirect($row);
    $binding=$bound['feed_binding'];
    $route=static fn(array $r)=>monitor_hook_apply_telegram_redirect($r);
    $hist=['format'=>'anytour-hotel-monitor-prices-v1','identityNamespace'=>'tourvisor','source'=>'scheduled_monitor',
        'observationWindowHours'=>36,'supplierRequests'=>0,'writes'=>0,
        'timeBasis'=>'database-relative; stored observation timezone is not asserted',
        'sourceUrl'=>'https://anytoour.ru/data/hotel-monitor-prices-read-v1.php',
        'scope'=>['tourvisorHotelIds'=>[$tv],'departureId'=>1,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB',
            'nightsFrom'=>5,'nightsTo'=>14,'dateFrom'=>'2026-12-24','dateTo'=>'2027-12-31'],
        'generatedAt'=>gmdate('Y-m-d\TH:i:s\Z',$now),
        'item'=>['tourvisorHotelId'=>$tv,'state'=>'observed','offers'=>[tg259TestOffer($tv,$now,55500.0)]]];
    $price=monitor_price_observation($hist,$tv,$now);
    $op=monitor_price_operation($price);
    $text=monitor_hook_draft($row['templates']['max'],$price);
    $plan=['platform'=>'max','message_id'=>'10','publication_id'=>1,'text'=>$text,'monitor_price'=>$price,
        'post_url'=>$row['posts']['max']];
    $entry=['plan'=>$plan,'provider_write_attempts'=>1,'state'=>'text_edit_returned','provider_edit_returned'=>true,
        'max_edit_ack'=>'rejected','edit_request_start_ms'=>$now*1000];
    $child=$copyChildren[$op]=['operation'=>$op,'manifest_hash'=>str_repeat('a',64),'feed_binding'=>$binding,
        'monitor_snapshot'=>$hist,'posts'=>[$entry],'configs'=>[]];
    $hold=['reason'=>'unconfirmed_provider_attempt_unchanged','operation'=>$op,'created_at'=>gmdate('c',$now+1),
        'evidence_sha256'=>monitor_hook_attempt_evidence_hash($child),'readback'=>['binding'=>$binding,
            'manifest_hash'=>$child['manifest_hash'],'posts'=>['max'=>['publication_id'=>1,'mid'=>'10',
                'url'=>$row['posts']['max'],'target'=>hash('sha256',$text)]]]];
    $rc=['collection_started_at'=>gmdate('c',$now+1800)];
    $prior=['state'=>'verified','platform'=>'telegram','url'=>$s['url'],'new_version'=>4,'at'=>$now*1000,
        'record_id'=>hash('sha256','old copy'),'next_hash'=>hash('sha256','copy '.$tv),
        'tv'=>$tv,'mid'=>$s['mid'],'publication_id'=>$s['publication']];
    $pub=$copyPosts[$s['publication']]=['publication_id'=>$s['publication'],'channel_id'=>'-1001845835645',
        'state'=>'sent','platform'=>'telegram','project_key'=>'anytour','version_id'=>4,'external_message_id'=>$s['mid'],
        'snapshot'=>['post_url'=>$s['url'],'text'=>'copy '.$tv,'metadata'=>['hotel_catalog_id'=>$tv]]];
    $state=['holds'=>[$tv=>$hold],'telegram_ads'=>['scope'=>TelegramDeliveryRoutes::digest(),'confirmed'=>[$tv=>$prior]]];
    $gate=null;
    copyScopeCheck(delivery_legacy_scope($state,$row,$rc,$route,$gate)===null
        && $gate==='legacy_binding_unverified','native stays held');
    $f=static function($st,$r,$w,$fn)use($gate){
        $before=serialize([$st,$r,$w]);
        $at=delivery_legacy_copy_scope($st,$r,$w,$fn,$gate);
        copyScopeCheck(serialize([$st,$r,$w])===$before,'no mutations');
        return $at;
    };
    copyScopeCheck($f($state,$row,$rc,$route)===$now+1,'exact held copy');
    foreach(['telegram_pending','telegram_verify','pending','xml_pending','feed_batch','tv'.$tv.'_hold']as $key)
        copyScopeCheck($f($state+[$key=>[$tv=>[]]],$row,$rc,$route)===null,'pending');
    foreach(['pending','held']as $key){
        $bad=$state;$bad['telegram_ads'][$key][$tv]=true;
        copyScopeCheck($f($bad,$row,$rc,$route)===null,'ads pending');
    }
    foreach(['reason'=>'partial_write_or_readback_unavailable','evidence_sha256'=>'','readback'=>[]]as $key=>$v){
        $bad=$state;$bad['holds'][$tv][$key]=$v;
        copyScopeCheck($f($bad,$row,$rc,$route)===null,'uncertain');
    }
    foreach(['new_version'=>3,'url'=>$row['posts']['telegram'],'tv'=>1,'mid'=>2,'publication_id'=>5,'next_hash'=>'']as $key=>$v){
        $bad=$state;$bad['telegram_ads']['confirmed'][$tv][$key]=$v;
        copyScopeCheck($f($bad,$row,$rc,$route)===null,'prior mismatch');
    }
    foreach(['version_id'=>5,'platform'=>'max','external_message_id'=>0,'channel_id'=>10,'snapshot'=>[]]as $key=>$v){
        $copyPosts[$s['publication']]=[$key=>$v]+$pub;
        copyScopeCheck($f($state,$row,$rc,$route)===null,'registry mismatch');
    }
    $copyPosts[$s['publication']]=$pub;
    copyScopeCheck($f($state,$row,['collection_started_at'=>$hold['created_at']],$route)===null,'old cycle');
    copyScopeCheck($f($state,$row,$rc,static fn($r)=>$r)===null,'old XML');
    $bad=$row;$bad['feed_binding']['destinations']['max']='other';
    copyScopeCheck($f($state,$bad,$rc,$route)===null,'other binding drift');
    $copyChildren[$op]['posts'][0]['max_edit_ack']='accepted';
    $bad=$state;$bad['holds'][$tv]['evidence_sha256']=monitor_hook_attempt_evidence_hash($copyChildren[$op]);
    copyScopeCheck($f($bad,$row,$rc,$route)===null,'non-refusal');
    $copyChildren[$op]=$child;
    $tg=$entry;$tg['plan']['platform']='telegram';$tg['plan']['post_url']=$row['posts']['telegram'];
    $copyChildren[$op]['posts'][]=$tg;
    $bad=$state;$bad['holds'][$tv]['evidence_sha256']=monitor_hook_attempt_evidence_hash($copyChildren[$op]);
    copyScopeCheck($f($bad,$row,$rc,$route)===null,'uncertain Telegram attempt');
}
copyScopeCheck($legacyCount===6,'legacy group');
echo "Six signed legacy copies, native gate unchanged, $checks checks, no writes\n";

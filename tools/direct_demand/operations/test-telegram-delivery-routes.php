<?php
declare(strict_types=1);
// No configuration, network, or SQL. Simulate a full pair of feeds and multiple releases.
require_once __DIR__.'/telegram-delivery.php';
require_once __DIR__.'/monitor-price-contract.php';
require_once __DIR__.'/test-telegram-anytour.php';
function routesTest(bool $ok):void{if(!$ok)throw new LogicException('route assertion');}
function routesDeny(Closure $attempt):void{
    try{$attempt();}catch(RuntimeException $e){return;}
    throw new LogicException('invalid route accepted');
}
$grant='PRICE_NATIVE_TELEGRAM '.TelegramDeliveryRoutes::digest();
$owner=['login'=>'pyatkoff','id'=>226193297];
routesTest(TelegramDeliveryRoutes::granted(['body'=>"text\n".$grant,'user'=>$owner]));
routesTest(!TelegramDeliveryRoutes::granted(['body'=>'PRICE_NATIVE_POLICY {}','user'=>$owner]));
foreach([$grant.'0',$grant."\n".$grant,'PRICE_NATIVE_TELEGRAM *']as $wrong)
    routesDeny(fn()=>TelegramDeliveryRoutes::granted(['body'=>$wrong,'user'=>$owner]));
routesDeny(fn()=>TelegramDeliveryRoutes::granted(['body'=>$grant,'user'=>['id'=>1]+$owner]));
$rev=hash('sha256','source');
$now=strtotime('2026-12-23T09:00:00Z');$date=gmdate('Y-m-d\TH:i:s\Z',$now);
$scope=TelegramDeliveryRoutes::additional();
$routes=TelegramDeliveryRoutes::all();
$adverts=TelegramPriceRoster::all();
$ids=array_slice(array_keys(array_diff_key($adverts,monitor_price_owner_excluded())),0,4);
$ids[]=array_key_first(array_filter(TelegramCopyRoster::all(),fn($i)=>!isset($i['hold'])&&!$i['previous_price']&&!isset(monitor_price_owner_excluded()[$i['tv']])));
[$first,$second,$third,$fourth,$copy]=$ids;
$make=static function(int $base)use($ids,$routes,$date,$rev,$now){
    $snap=['generatedAt'=>$date,'revision'=>$rev,'items'=>[]];
    $xml='<yml_catalog><shop><offers>';
    foreach($routes as $tv=>$url){
        $line='';$offers=[];$state='no_fresh_observation';
        if(in_array($tv,$ids,true)){
            $offers[]=tg259TestOffer($tv,$now,$base+0.25);
            $state='observed';
            $text=tg279Price($tv,$offers[0],$date,$now)['block'];
            $line='<price>'.($base+0.25).'</price>';
        }
        $desc=$offers?"Test\n\n".$text."\n\nУзнать стоимость тура":'Test';
        $xml.='<offer id="tg_'.$tv.'"><url>'.$url.'</url>'.$line.'<description>'
            .htmlspecialchars($desc,ENT_QUOTES|ENT_XML1,'UTF-8').'</description></offer>';
        $snap['items'][]=['tourvisorHotelId'=>$tv,'state'=>$state,'offers'=>$offers];
    }
    return [$snap,$xml.'</offers></shop></yml_catalog>'];
};
[$snap,$xml]=$make(31500);
$feed=TelegramDeliveryRoutes::projection($xml,$rev);
$old=['waiting'=>[$third,$first],'held'=>[$fourth=>'unresolved'],'pending'=>[$second=>['at'=>1]]];
$r=TelegramDeliveryRoutes::reconcile($snap,$feed,$feed,$old,[],$now);
$filteredXml=preg_replace_callback('~<offer id="tg_([1-9][0-9]*)">.*?</offer>~s',static fn($m)=>isset(monitor_price_previous_excluded()[(int)$m[1]])?'':$m[0],$xml);
$filtered=TelegramDeliveryRoutes::projection($filteredXml,$rev);
routesTest(count($filtered)===1348 && !array_intersect_key($filtered,monitor_price_previous_excluded()));
$filteredResult=TelegramDeliveryRoutes::reconcile($snap,$filtered,$filtered,$old,[],$now);
routesTest($filteredResult===$r);
routesDeny(fn()=>TelegramDeliveryRoutes::projection(preg_replace('~<offer id="tg_'.$first.'">.*?</offer>~s','',$filteredXml),$rev));
routesTest(!array_intersect_key($r['fresh'],monitor_price_owner_excluded())&&count(monitor_price_owner_excluded())===293);
routesTest(hash('sha256',json_encode(array_keys(monitor_price_owner_excluded()),JSON_THROW_ON_ERROR))
    ==='e47ec1cfe45bbb902a52eb2d0540137dbaa8f55072399db3bcfe24132f3034cb');
$unknown=$snap;
$blankId=array_key_first(array_filter($scope,fn($spec)=>!isset($spec['hold'])&&!in_array($spec['tv'],$ids,true)&&!isset(monitor_price_owner_excluded()[$spec['tv']])));
foreach($unknown['items'] as &$item)if($item['tourvisorHotelId']===$blankId)$item['state']='unread';unset($item);
$unknownResult=TelegramDeliveryRoutes::reconcile($unknown,$feed,$feed,$old,[],$now);
routesTest($unknownResult['unread']===[$blankId]&&!in_array($blankId,$unknownResult['empty'],true)&&!in_array($blankId,$unknownResult['waiting'],true));
routesTest($unknownResult['waiting']===$r['waiting']&&$unknownResult['held']===$r['held']);

routesTest($r['waiting']===[$third,$first,$copy] && $r['pending']===[$second]
    && in_array($fourth,$r['held'],true) && count($r['held'])===15);
[$new,$xml2]=$make(21500);
$updated=TelegramDeliveryRoutes::projection($xml2,$rev);
$r2=TelegramDeliveryRoutes::reconcile($new,$updated,$updated,$old,[],$now);
routesTest($r['waiting']===$r2['waiting']&&$r2['fresh'][$first]['offers'][0]['price']===21500.25);
routesDeny(fn()=>TelegramDeliveryRoutes::reconcile($new,$updated,$feed,$old,[],$now));
routesDeny(fn()=>TelegramDeliveryRoutes::reconcile($new,$updated,$updated,['waiting'=>[$first,$first]]+$old,[],$now));
routesDeny(fn()=>TelegramDeliveryRoutes::reconcile($new,$updated,$updated,['waiting'=>[228]]+$old,[],$now));
routesDeny(fn()=>TelegramDeliveryRoutes::projection(str_replace('id="tg_'.$first.'"','id="tg_'.$second.'"',$xml),$rev));
routesDeny(fn()=>TelegramDeliveryRoutes::projection(str_replace($routes[$first].'</url>',$routes[$second].'</url>',$xml),$rev));
routesDeny(fn()=>TelegramDeliveryRoutes::projection('<!DOCTYPE x>'.$xml,$rev));
routesDeny(fn()=>TelegramDeliveryRoutes::projection(str_replace('<offer id="tg_228">','<offer id="tg_228"><price>2</price>',$xml),$rev));
$mark=['tv'=>$first,'mid'=>$adverts[$first]['mid'],'state'=>'confirmed',
    'record_id'=>$r['fresh'][$first]['offers'][0]['recordId'],'terms_sha256'=>hash('sha256',$feed[$first]['block'])];
$old['confirmed'][$first]=$mark;
$r3=TelegramDeliveryRoutes::reconcile($snap,$feed,$feed,$old,['telegram_pending'=>[$copy=>[]]],$now);
routesTest($r3['done']===[$first]&&$r3['waiting']===[$third]&&in_array($copy,$r3['held'],true));
$old['confirmed'][$first]['mid']++;
$r4=TelegramDeliveryRoutes::reconcile($snap,$feed,$feed,$old,[],$now);
routesTest(!$r4['done'] && in_array($first,$r4['held'],true));

$next=tg279Price($first,$snap['items'][array_search($first,array_column($snap['items'],'tourvisorHotelId'),true)]['offers'][0],$date,$now);
$oldAt=$now-7200;
$stamp=static fn(int $at):string=>(new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y, H:i');
$prior=$mark;
$prior['observed_at']=gmdate('Y-m-d\\TH:i:s\\Z',$oldAt);
$prior['record_id']=hash('sha256','older-observation');
$prior['terms_sha256']=hash('sha256',str_replace($stamp(tg279Epoch($next['observed_at'])),$stamp($oldAt),$next['block']));
$old['confirmed'][$first]=$prior;
$unchanged=TelegramDeliveryRoutes::reconcile($snap,$feed,$feed,$old,[],$now);
routesTest($unchanged['unchanged']===[$first] && $unchanged['done']===[] && !in_array($first,$unchanged['waiting'],true) && $old['confirmed'][$first]===$prior);
$refresh=TelegramDeliveryRoutes::reconcile($snap,$feed,$feed,$old,[],$now,[],[],true);
routesTest($refresh['clocks']===[$first=>$oldAt] && in_array($first,$refresh['waiting'],true) && $old['confirmed'][$first]===$prior);
$batch=array_combine(range(1,20),range(101,120));
$slots=TelegramDeliveryRoutes::clockTurns($batch,[17=>90,18=>40,19=>20,20=>10,77=>0]);
routesTest(array_keys($slots)===[1,2,3,4,20,5,6,7,8,19,9,10,11,12,18,13,14,15,16,17]);
$fixed=TelegramDeliveryRoutes::clockTurns($batch,[17=>1,18=>2,20=>0],[5=>true,20=>true]);
routesTest(array_keys($fixed)[4]===5 && array_keys($fixed)[5]===17 && array_keys($fixed)[19]===20);
ksort($fixed);routesTest($fixed===$batch);
routesTest(TelegramDeliveryRoutes::clockTurns($batch,[])===$batch);
// A fresh selection may refer to an older observation. Keep the verified caption
// only when its entire commercial block still matches. Never renew the mark.
$reselected=$snap;
$index=array_search($first,array_column($snap['items'],'tourvisorHotelId'),true);
$reselected['items'][$index]['offers'][0]['ageSecondsAtExport']=$now-$oldAt+14*3600;
$earlier=tg279Price($first,$reselected['items'][$index]['offers'][0],$date,$now);
$earlierFeed=$feed;
$earlierFeed[$first]['block']=$earlier['block'];
$back=TelegramDeliveryRoutes::reconcile($reselected,$earlierFeed,$earlierFeed,$old,[],$now);
routesTest($back['unchanged']===[$first] && !in_array($first,$back['waiting'],true) && $old['confirmed'][$first]===$prior);
$reverse=TelegramDeliveryRoutes::reconcile($reselected,$earlierFeed,$earlierFeed,$old,[],$now,[],[],true);
routesTest($reverse['clocks']===[] && $reverse['unchanged']===[$first]);
$retry=TelegramDeliveryRoutes::reconcile($reselected,$earlierFeed,$earlierFeed,$old,[],$now,[],[$first=>true]);
routesTest(in_array($first,$retry['waiting'],true));
foreach(['5 ночей'=>'6 ночей','03.01.2027'=>'04.01.2027','31 500'=>'31 501','Всё включено'=>'Завтраки'] as $from=>$to){
    $other=$earlier;$other['block']=str_replace($from,$to,$earlier['block']);
    routesTest($other!==$earlier && !TelegramDeliveryRoutes::sameFreshTerms($adverts[$first],$prior,$other,$now));
}
routesTest(!TelegramDeliveryRoutes::sameFreshTerms($adverts[$first],$prior,$earlier,$oldAt+86400));
routesTest(!TelegramDeliveryRoutes::sameFreshTerms($adverts[$first],$prior,$earlier,$oldAt-1));
$changed=TelegramDeliveryRoutes::reconcile($new,$updated,$updated,$old,[],$now);
routesTest(in_array($first,$changed['waiting'],true) && !in_array($first,$changed['unchanged'],true));
$refused=TelegramDeliveryRoutes::reconcile($snap,$feed,$feed,$old,[],$now,[],[$first=>true]);
routesTest(in_array($first,$refused['waiting'],true) && !in_array($first,$refused['unchanged'],true));
foreach(['🍽 Всё включено'=>'🍽 Завтраки','5 ночей'=>'6 ночей','03.01.2027'=>'04.01.2027','deluxe <room> & view'=>'standard'] as $from=>$to){
    $other=$next;$other['block']=str_replace($from,$to,$next['block']);
    routesTest($other['block']!==$next['block'] && !TelegramDeliveryRoutes::sameFreshTerms($adverts[$first],$prior,$other,$now));
}
routesTest(!TelegramDeliveryRoutes::sameFreshTerms($adverts[$first],$prior,$next,$oldAt+86400));
routesTest(!TelegramDeliveryRoutes::sameFreshTerms($adverts[$first],array_replace($prior,['mid'=>0]),$next,$now));
routesTest(!TelegramDeliveryRoutes::sameFreshTerms($adverts[$first],array_replace($prior,['terms_sha256'=>str_repeat('0',64)]),$next,$now));
echo "Unchanged visible terms skip, price and itinerary changes update, stale and refused receipts remain guarded OK\\n";

$queue=array_fill_keys(range(1,151),true);
$order=TelegramDeliveryRoutes::order($queue,[151=>true,999=>true,139=>true],[48=>20,6=>50]);
routesTest(array_slice(array_keys($order),0,4)===[1,6,151,2] && count($order)===151 && !array_diff_key($queue,$order));
echo "1589 destinations, two revisions, drift, coalescing, activity, denials, no provider calls OK\n";

$directRoster=[
    ['tourvisor_hotel_id'=>106,'posts'=>['telegram'=>'https://t.me/any_toour/928']],
    ['tourvisor_hotel_id'=>129,'posts'=>['telegram'=>'https://t.me/any_toour/131']],
    ['tourvisor_hotel_id'=>228,'posts'=>['telegram'=>'https://t.me/any_toour/34']],
];
routesTest(TelegramDeliveryRoutes::adRoute(106,'https://t.me/anytour/928'));
routesTest(!TelegramDeliveryRoutes::adRoute(106,'https://t.me/any_toour/928'));
routesTest(!TelegramDeliveryRoutes::adRoute(228,'https://t.me/any_toour/34'));
routesTest(TelegramDeliveryRoutes::primaryActivity([106=>true,129=>true,228=>true],$directRoster)===[129=>true]);

// The scheduled ad editor must use the ready observation, including its
// expiry. A more recent XML export cannot prolong the observation's life.
require_once __DIR__.'/monitor-price-contract.php';
require_once __DIR__.'/monitor-price-vitrine-adapter-v2.php';
(static function(array $q,string $generated,int $now):void {
    $tv=array_key_first($q['fresh']);
    $public=$q['fresh'][$tv];
    $item=$public;
    $before=$now-40;
    $item['offers'][0]['ageSecondsAtExport']-=40;
    $item['offers'][0]['expiresAt']=gmdate('Y-m-d\TH:i:s\Z',$before+900);
    $s=['format'=>'anytour-hotel-monitor-prices-v1','identityNamespace'=>'tourvisor','source'=>'scheduled_monitor',
        'observationWindowHours'=>36,'supplierRequests'=>0,'writes'=>0,
        'timeBasis'=>'database-relative; stored observation timezone is not asserted',
        'sourceUrl'=>'https://anytoour.ru/data/hotel-monitor-prices-read-v1.php',
        'scope'=>['tourvisorHotelIds'=>[$tv],'departureId'=>1,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB',
            'nightsFrom'=>5,'nightsTo'=>14,'dateFrom'=>'2026-12-24','dateTo'=>'2027-12-31'],
        'generatedAt'=>gmdate('Y-m-d\TH:i:s\Z',$before),'item'=>$item];
    $row=['snapshot'=>$s,'minimum'=>monitor_price_observation($s,$tv,$now)];
    $check=static fn($entry,$xml)=>price_vitrine_telegram_item($tv,$entry,$xml,$generated,$now);
    $ready=$check($row,$public);
    routesTest($ready['offers'][0]['expiresAt']===$item['offers'][0]['expiresAt']);
    routesTest($ready['offers'][0]['ageSecondsAtExport']===$public['offers'][0]['ageSecondsAtExport']);
    routesTest(tg279Price($tv,$ready['offers'][0],$generated,$now)['block']===
        tg279Price($tv,$public['offers'][0],$generated,$now)['block']);
    $early=$public;$early['offers'][0]['expiresAt']=gmdate('Y-m-d\TH:i:s\Z',$now+123);
    routesTest($check($row,$early)===$early);
    foreach([null,['deferred'=>'no_fresh_observation'],['held'=>true]] as $none)routesDeny(fn()=>$check($none,$public));
    foreach(['observationId','tourId','recordId','roomType','departureDate','observedAtRaw','price','ageSecondsAtExport'] as $field){
        $bad=$public;$bad['offers'][0][$field]=is_numeric($bad['offers'][0][$field])?$bad['offers'][0][$field]+1:'bad';
        routesDeny(fn()=>$check($row,$bad));
    }
    $wrong=$row;$wrong['minimum']['price']++;
    routesDeny(fn()=>$check($wrong,$public));
    $wrong=$row;$wrong['snapshot']['item']['tourvisorHotelId']++;
    routesDeny(fn()=>$check($wrong,$public));
    $wrong=$row;$wrong['snapshot']['item']['offers'][0]['expiresAt']=gmdate('Y-m-d\TH:i:s\Z',$now-1);
    routesDeny(fn()=>$check($wrong,$public));
    $wrong=$public;$wrong['offers'][]=$wrong['offers'][0];
    routesDeny(fn()=>$check($row,$wrong));
    echo "READY ad price matched both feeds without extending expiry; 15 negative cases refused\n";
})($r2,$date,$now);

// Simulate the single approved renderer transition. The templates and grants never move.
$previous=TelegramDeliveryRoutes::all();
$recovered=[132=>[1793,78],236=>[1074,1110],240=>[501,22],358=>[328,65],393=>[1083,85],497=>[1057,597],1260=>[288,548],1273=>[1098,355],1589=>[1089,1106],2458=>[1272,686],2493=>[1797,661],2522=>[1120,1049],2794=>[768,1056],3405=>[1760,158],4181=>[1798,555],17595=>[862,455],26844=>[799,1048],43676=>[1800,642],43689=>[884,878],61760=>[1714,373],64918=>[1020,1046],70030=>[982,517],70048=>[1795,523],73082=>[588,1025],73974=>[1801,207],118475=>[1780,194]];
$nextXml=$filteredXml;
foreach($recovered as $tv=>[$missing,$source]){
    $before='https://t.me/anytour/'.$missing;$after='https://t.me/any_toour/'.$source;
    routesTest($previous[$tv]===$before && !TelegramDeliveryRoutes::adRoute($tv,$after));
    $nextXml=str_replace('<url>'.$before.'</url>','<url>'.$after.'</url>',$nextXml,$count);
    routesTest($count===1);
}
routesDeny(fn()=>TelegramDeliveryRoutes::projection($nextXml,$rev));
define('PRICE_TG_ORIGINALS',$recovered);
$publicMap=TelegramDeliveryRoutes::publicMap();
routesTest(array_keys(array_diff_assoc($publicMap,$previous))===array_keys($recovered)
    && TelegramDeliveryRoutes::all()===$previous && $grant==='PRICE_NATIVE_TELEGRAM '.TelegramDeliveryRoutes::digest());
$nextFeed=TelegramDeliveryRoutes::projection($nextXml,$rev);
routesDeny(fn()=>TelegramDeliveryRoutes::projection($filteredXml,$rev));
routesDeny(fn()=>TelegramDeliveryRoutes::projection(str_replace('/any_toour/78</url>','/any_toour/661</url>',$nextXml),$rev));
$queue=TelegramDeliveryRoutes::reconcile($snap,$nextFeed,$nextFeed,$old,[],$now);
foreach($recovered as $tv=>[$missing,$source]){
    routesTest(TelegramDeliveryRoutes::adRoute($tv,'https://t.me/any_toour/'.$source)
        && !TelegramDeliveryRoutes::adRoute($tv,$previous[$tv]) && in_array($tv,$queue['held'],true)
        && !in_array($tv,$queue['waiting'],true) && !isset($queue['fresh'][$tv]));
}
$pending=$old;$pending['pending'][132]=['at'=>1];
$queue=TelegramDeliveryRoutes::reconcile($snap,$nextFeed,$nextFeed,$pending,[],$now);
routesTest(in_array(132,$queue['pending'],true) && !in_array(132,$queue['held'],true));
echo "26 originals accepted in both public projections. Grants, prior intents and local map preserved.\n";

// Only five of the eight mismatched IDs were still public. Keep their legitimate destinations.
$paused=[228,516,877,1554,1654];
$pauseXml=static function(array $ids)use($nextXml):string{
    return preg_replace_callback('~<offer id="tg_([1-9][0-9]*)">.*?</offer>~s',
        static fn($m)=>in_array((int)$m[1],$ids,true)?'':$m[0],$nextXml);
};
$cleanXml=$pauseXml($paused);
routesDeny(fn()=>TelegramDeliveryRoutes::projection($cleanXml,$rev));
$beforePause=TelegramDeliveryRoutes::reconcile($snap,$nextFeed,$nextFeed,$pending,[],$now);
define('PRICE_TG_HIDE_CONFLICTS',true);
$cleanFeed=TelegramDeliveryRoutes::projection($cleanXml,$rev);
routesTest(count($cleanFeed)===1343 && $cleanFeed===array_diff_key($nextFeed,array_flip($paused))
    && !array_intersect_key($cleanFeed,array_flip(TelegramPriceRoster::CONFLICTS))
    && count(array_unique(array_column($cleanFeed,'url')))===1343);
routesTest(TelegramDeliveryRoutes::reconcile($snap,$cleanFeed,$cleanFeed,$pending,[],$now)===$beforePause
    && TelegramDeliveryRoutes::all()===$previous && TelegramDeliveryRoutes::publicMap()===$publicMap
    && $grant==='PRICE_NATIVE_TELEGRAM '.TelegramDeliveryRoutes::digest());
routesDeny(fn()=>TelegramDeliveryRoutes::projection($nextXml,$rev));
routesDeny(fn()=>TelegramDeliveryRoutes::projection($pauseXml([...$paused,$first]),$rev));
routesDeny(fn()=>TelegramDeliveryRoutes::reconcile($snap,$cleanFeed,$nextFeed,$pending,[],$now));
routesDeny(fn()=>TelegramDeliveryRoutes::reconcile($snap,$nextFeed,$nextFeed,$pending,[],$now));
$fullFeed=$nextFeed+$feed;
routesDeny(fn()=>TelegramDeliveryRoutes::reconcile($snap,$fullFeed,$fullFeed,$pending,[],$now));
foreach($paused as $tv){
    $wrong=array_diff($paused,[$tv]);
    routesDeny(fn()=>TelegramDeliveryRoutes::projection($pauseXml($wrong),$rev));
    routesDeny(fn()=>TelegramDeliveryRoutes::projection($pauseXml([...$wrong,$first]),$rev));
    $swap=$cleanFeed;unset($swap[$first]);$swap[$tv]=$nextFeed[$tv];
    routesDeny(fn()=>TelegramDeliveryRoutes::reconcile($snap,$swap,$swap,$pending,[],$now));
}
echo "Exact 1343 Telegram rows accepted, five conflicts removed, grants and queues unchanged.\n";
// Downstream copy tests use both observations with this same public release.
$feed=$cleanFeed;
$nextXml2=preg_replace_callback('~<offer id="tg_([1-9][0-9]*)">.*?</offer>~s',
    static fn($m)=>isset($cleanFeed[$m[1]])?str_replace($previous[$m[1]],$publicMap[$m[1]],$m[0]):'',$xml2);
$updated=TelegramDeliveryRoutes::projection($nextXml2,$rev);
routesTest($feed[$first]['price']===31500.25 && $updated[$first]['price']===21500.25);

// This flag is immutable for one process. Do not leak it into tests importing the old projection fixture.
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){
    $added=array_keys(array_diff_key(monitor_price_excluded47(),monitor_price_previous_excluded()));
    routesTest(count($added)===47&&hash('sha256',json_encode($added,JSON_THROW_ON_ERROR))==='14e10e5def0fcd5b286ae26b8d6a0754d8d255ada9db44bff0c0b9a9f3228b22');
    $next47=$pauseXml(array_values(array_unique([...$paused,...$added])));
    routesDeny(fn()=>TelegramDeliveryRoutes::projection($next47,$rev));
    define('PRICE_TG_EXCLUSION47',true);
    $feed47=TelegramDeliveryRoutes::projection($next47,$rev);
    routesTest(count($feed47)===1297 && $feed47===array_diff_key($cleanFeed,array_flip($added)));
    routesDeny(fn()=>TelegramDeliveryRoutes::projection($cleanXml,$rev));
    routesDeny(fn()=>TelegramDeliveryRoutes::projection($pauseXml([...$paused,...$added,$first]),$rev));
    routesTest(!array_intersect_key(TelegramDeliveryRoutes::reconcile($snap,$feed47,$feed47,$pending,[],$now)['fresh'],monitor_price_owner_excluded()));
    $five=[2803,22940,24744,28668,109335];
    routesTest(array_keys(array_diff_key(monitor_price_owner_excluded(),monitor_price_excluded47()))===$five);
    $active5=$pauseXml([...$paused,...$added,...$five]);
    routesDeny(fn()=>TelegramDeliveryRoutes::projection($active5,$rev));
    // Stale waiting IDs must not cause another attempt in either renderer mode.
    $stale=$pending;
    $stale['waiting']=array_values(array_unique([...$pending['waiting'],2803,28668,109335]));
    $legacyQueue=TelegramDeliveryRoutes::reconcile($snap,$feed47,$feed47,$stale,[],$now);
    routesTest(!array_intersect([...$legacyQueue['empty'],...$legacyQueue['waiting']],$five));
    $return=$snap;
    foreach($return['items'] as &$item)if(in_array($item['tourvisorHotelId'],$five,true)){
        $item['state']='observed';
        $item['offers']=[tg259TestOffer($item['tourvisorHotelId'],$now,31500.25)];
    }
    unset($item);
    routesTest(TelegramDeliveryRoutes::reconcile($return,$feed47,$feed47,$stale,[],$now)===$legacyQueue);
    define('PRICE_TG_EXCLUSION5',true);
    $feed5=TelegramDeliveryRoutes::projection($active5,$rev);
    routesTest(count($feed5)===1292 && $feed5===array_diff_key($feed47,array_flip($five)));
    routesDeny(fn()=>TelegramDeliveryRoutes::projection($next47,$rev));
    routesDeny(fn()=>TelegramDeliveryRoutes::reconcile($snap,$feed47,$feed5,$stale,[],$now));
    routesTest(TelegramDeliveryRoutes::reconcile($snap,$feed5,$feed5,$stale,[],$now)===$legacyQueue);
    routesTest(TelegramDeliveryRoutes::reconcile($return,$feed5,$feed5,$stale,[],$now)===$legacyQueue);
    foreach($five as $tv){
        $wrong=array_diff($five,[$tv]);
        routesDeny(fn()=>TelegramDeliveryRoutes::projection($pauseXml([...$paused,...$added,...$wrong,$first]),$rev));
        routesTest(isset($routes[$tv]) && !isset($legacyQueue['fresh'][$tv]));
    }
    routesTest(TelegramDeliveryRoutes::all()===$previous && $grant==='PRICE_NATIVE_TELEGRAM '.TelegramDeliveryRoutes::digest());
    echo "Verified 1297 and 1292 Telegram route projections, five archived IDs never queued.\n";
}

(static function():void {
    $time=strtotime('2027-01-01T12:36:00Z');
    $earlier=$time-7200;
    $caption="✈️ Вылет 21.01.2027 · 5 ночей\n🍽 Завтраки\nЦена найдена мониторингом 01.01.2027, 13:36 МСК. Стоимость и наличие могут измениться.";
    $clock=str_replace('13:36','15:36',$caption);
    $prior=['amount'=>100000,'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$earlier),'terms_sha256'=>hash('sha256',$caption)];
    $expired=array_replace($prior,['observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$time-129600)]);
    $scores=[
        1=>TelegramDelivery::urgency($prior,100000,$clock,$time),
        2=>TelegramDelivery::urgency($prior,100000,str_replace('21.01.','22.01.',$clock),$time),
        3=>TelegramDelivery::urgency($prior,104000,$clock,$time),
        4=>TelegramDelivery::urgency($expired,102000,$clock,$time),
    ];
    routesTest($scores[1]===0.0 && $scores[1]<$scores[2] && $scores[2]<$scores[3] && $scores[3]<$scores[4]);
    foreach([10,6] as $channel){
        $q=TelegramDelivery::queues([7,1,6,5,2,3,4],array_fill_keys(range(1,7),['cid'=>$channel]),[],array_filter($scores));
        routesTest(array_keys($q[$channel])===[7,4,1,3,6,2,5]);
    }
})();
echo "Both ad queues reserve the first FIFO turn and prioritize expiry, prices and changed terms OK\n";

(static function():void {
    $time=strtotime('2027-01-01T19:31:00Z');
    $old=[104497=>271315,111420=>253642,111554=>241830,111709=>229041,115740=>250178,142309=>254441];
    $new=[104497=>296626,111420=>271937,111554=>255418,111709=>237478,115740=>266963,142309=>273091];
    $scores=[];
    foreach($old as $id=>$price){
        $scores[$id]=TelegramDelivery::urgency(['amount'=>$price,'observed_at'=>'2026-12-31T07:26:00Z'],$new[$id],'',$time);
    }
    $waiting=array_merge([2997,4317,4372,4394],array_keys($old),[1421,1451,4270,50261]);
    foreach([6,10] as $cid){
        $scope=array_fill_keys($waiting,['cid'=>$cid]);
        foreach([1421,1451,4270,50261] as $copy)$scope[$copy]['previous_price']=true;
        $q=TelegramDelivery::queues($waiting,$scope,[4317=>true,4372=>true],$scores)[$cid];
        $order=TelegramDelivery::expiryTurns($q,$scores+[999=>999],[]);
        routesTest(array_slice(array_keys($order),0,4)===[array_key_first($q),104497,142309,111420]);
        routesTest(count($order)===count($q) && !array_diff_assoc($q,$order));
        routesTest(!isset($scores[array_keys($order)[4]]));
    }
    $q=[9=>'start',8=>'normal',7=>'withdraw',6=>'recover',5=>'newer',4=>'older'];
    $ordered=TelegramDelivery::expiryTurns($q,[8=>2,7=>99,6=>99,5=>3,4=>4],[7=>null,6=>true]);
    routesTest(array_keys($ordered)===[9,4,7,6,5,8] && !array_diff_assoc($ordered,$q));
    routesTest(TelegramDelivery::expiryTurns($q,[],[])===$q);
    routesTest(array_keys(TelegramDelivery::expiryTurns([1=>1,2=>2,3=>3],[1=>4,2=>3,3=>3],[]))===[1,2,3]);
})();
echo "Simultaneous expirations, reserved turns and stable ties OK\n";

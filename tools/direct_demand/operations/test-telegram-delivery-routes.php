<?php
declare(strict_types=1);
// No configuration, network, or SQL. Simulate a full pair of feeds and multiple releases.
require_once __DIR__.'/telegram-delivery.php';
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
$ids=array_slice(array_keys($adverts),0,4);
$ids[]=array_key_first(array_filter(TelegramCopyRoster::all(),fn($i)=>!isset($i['hold'])&&!$i['previous_price']));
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

<?php
declare(strict_types=1);
// No database, channel transport, supplier or editor.
require_once __DIR__.'/monitor-price-hook-contract.php';
require_once __DIR__.'/monitor-price-delivery.php';
function queue_check(bool $ok,string $why):void { if(!$ok)throw new LogicException($why); }
function hook_need(bool $ok,string $why):void { monitor_price_require($ok,$why); }
function hook_measure(array &$out,string $key,Closure $read):array {
    queue_check($key==='monitor_read','unexpected I/O');
    return $read();
}
function hook_snapshots(array $rows,DateTimeImmutable $day,Closure $read,bool $defer):array {
    global $reads;
    $ids=array_column($rows,'tourvisor_hotel_id');
    queue_check(count($ids)<=25 && $defer,'batch policy changed');
    $reads[]=$ids;
    return array_fill_keys($ids,['item'=>['state'=>'no_fresh_observation']]);
}
$base=json_decode(gzdecode(file_get_contents(__DIR__.'/monitor-price-expanded-roster-20261111.json.gz')),true,64,JSON_THROW_ON_ERROR)['rows'];
$extra=json_decode(file_get_contents(__DIR__.'/monitor-price-feed55-approved-20261208.json'),true,64,JSON_THROW_ON_ERROR)['rows'];
$full=array_merge($base,$extra);
$ids=array_column($full,'tourvisor_hotel_id');
queue_check(count($base)===1000 && count($full)===1043 && count(array_unique($ids))===1043,'wrong fixture');
$receipt=['collector_run_id'=>'A','receipt_sha256'=>str_repeat('a',64),'deadline'=>time()+1800,
    'collection_started_at'=>'2026-12-20T15:00:00+00:00'];
$cycle=['state'=>'started','collector_run_id'=>'A','native_receipt_sha256'=>$receipt['receipt_sha256']];
foreach(['full','baseline','held','unknown_extension','cutoff','changed_receipt'] as $case){
    $rows=$case==='baseline'?$base:$full;
    $state=['nightly_cycle'=>$cycle,'delivery_scanned'=>[$ids[0]=>['at'=>'2026-12-19T13:00:00+00:00']]];
    $reads=[];
    $out=['scanned_pairs'=>0,'held_pairs'=>0,'held_ids'=>[]];
    if(!in_array($case,['baseline','unknown_extension'],true))$out['feed55_admitted_pairs']=43;
    if($case==='held')$state['holds'][$ids[0]]=['reason'=>'pending'];
    $policy=monitor_hook_pass_policy(true,count($rows),time());
    queue_check($policy['pair_limit']===1000,'normal write ceiling changed');
    if($case==='cutoff')$policy['admit_until']=time();
    if($case==='changed_receipt')$state['nightly_cycle']['native_receipt_sha256']=str_repeat('c',64);
    try{
        hook_deliver_channels($rows,new DateTimeImmutable(),$policy,$state,null,'',$receipt,
            fn()=>throw new LogicException('permit requested'),$out,
        static fn($wanted)=>delivery_select_minima($wanted,hook_snapshots($wanted,new DateTimeImmutable(),static fn($url)=>throw new LogicException('no network'),true)));
        queue_check(!in_array($case,['changed_receipt','unknown_extension'],true),'unexpected admission');
    }catch(RuntimeException $e){
        queue_check(!$reads && $e->getMessage()===match($case){
            'changed_receipt'=>'hook_native_receipt_changed','unknown_extension'=>'hook_feed55_scope_changed_stop',
            default=>null},'unexpected refusal');
        continue;
    }
    if($case==='cutoff'){
        queue_check(!$reads && $out['scanned_pairs']===0 && $out['bounded_pass_stopped'],'deadline ignored');
        continue;
    }
    $seen=array_merge(...$reads);
    $expected=array_column($rows,'tourvisor_hotel_id');
    if($case==='held')array_shift($expected);
    $last=end($seen);
    sort($expected);sort($seen);
    queue_check($out['scanned_pairs']===count($rows) && $seen===$expected,'roster truncated or duplicated');
    queue_check($case==='held'? $out['held_ids']===[$ids[0]] : $last===$ids[0],'hold or rotation changed');
    queue_check(!$out['bounded_pass_stopped'] && !$out['channel_delivery']['max']['post_writes'],'unsafe exit');
}
echo "Registered 1043, 1000, hold, cutoff, changed receipt and FEED55 checks passed\n";

$out=[];
$selected=[];
foreach(array_chunk(array_fill_keys($ids,true),25,true) as $batch){
    $selected+=delivery_admit_batch($batch,1000-count($selected),$out);
}
queue_check(array_keys($selected)===array_slice($ids,0,1000) && $out['bounded_pass_stopped'] &&
    array_column($out['deferred'],'tourvisor_hotel_id')===array_slice($ids,1000),'write limit changed');
$out=[];
queue_check(delivery_admit_batch([1=>'x',2=>'y'],0,$out)===[] && count($out['deferred'])===2,'overflow');
$ids=[11,12,13,14,15,16,17,18,19,4078,4095,55721];
$receipt=['receipt_sha256'=>str_repeat('a',64),'collection_started_at'=>'2026-12-20T15:00:00+00:00'];
$state=['telegram_checked'=>array_flip($ids)];
$queue=[];
foreach($ids as $id){
    $price=['record_id'=>hash('sha256','id'.$id),'price'=>10000+$id,'observed_at'=>'2026-12-19T15:22:00Z'];
    $queue[$id]=[['tourvisor_hotel_id'=>$id],['test'=>true],$price];
}
$queue=array_reverse($queue,true);
queue_check(array_keys(delivery_order_telegram($queue,$state,$receipt))===$ids,'oldest-first changed');
$state['telegram_pending'][4078]=['receipt_sha256'=>str_repeat('b',64)];
foreach([4095,55721] as $tv){
    $state['xml_confirmed'][$tv]=$queue[$tv][2]+['at'=>'2026-12-20T01:33:47+00:00'];
    $state['telegram_confirmed'][$tv]=['record_id'=>hash('sha256','prior'.$tv),'observed_at'=>'2026-12-19T10:13:00Z'];
}
$entries=$queue;
$ordered=delivery_order_telegram($queue,$state,$receipt);
queue_check(count($ordered)===count($entries),'queue changed size');
foreach($entries as $tv=>$data)queue_check(($ordered[$tv]??null)===$data,'changed binding');
queue_check(array_slice(array_keys($ordered),0,5)===[4078,4095,11,55721,12],'budget stranded previous reads and confirmed XML');
queue_check(array_values(array_intersect(array_keys($ordered),range(11,19)))===range(11,19),'normal rotation bypassed');
foreach(['at','record_id','observed_at','price','newer_telegram','invalid_telegram','already_confirmed'] as $fault){
    $bad=$state;
    if($fault==='already_confirmed')$bad['telegram_confirmed'][4095]=$bad['xml_confirmed'][4095];
    elseif($fault==='newer_telegram')$bad['telegram_confirmed'][4095]['observed_at']='2026-12-19T15:22:01Z';
    elseif($fault==='invalid_telegram')$bad['telegram_confirmed'][4095]['observed_at']='unreadable-time';
    else $bad['xml_confirmed'][4095][$fault]=$fault==='at'?$receipt['collection_started_at']:'changed';
    queue_check(array_keys(delivery_order_telegram($queue,$bad,$receipt))[1]===55721,'invalid evidence promoted');
}
foreach([null,'bad',$receipt['receipt_sha256']] as $source){
    $bad=$state;
    $bad['telegram_pending'][4078]['receipt_sha256']=$source;
    queue_check(array_keys(delivery_order_telegram($queue,$bad,$receipt))[0]===4095,'unverified prior promoted');
}
queue_check(array_keys(delivery_order_telegram($queue,$state,[]))===$ids,'invalid cycle changed rank');
$resume=$state;
$resume['telegram_pending'][12]=['receipt_sha256'=>str_repeat('c',64)];
$resume['telegram_pending'][15]=['receipt_sha256'=>'invalid'];
$baseline=delivery_order_telegram($queue,$resume,$receipt);
$resume['telegram_waiting_ids']=[19,18,55721,4078,99999999,15];
$ranked=delivery_order_telegram($queue,$resume,$receipt);
$pending=array_keys($resume['telegram_pending']);
foreach($pending as $tv)queue_check(array_search($tv,array_keys($ranked),true)===array_search($tv,array_keys($baseline),true),'moved pending slot');
$free=array_values(array_diff(array_keys($baseline),$pending));
$expected=array_merge([55721,18,19],array_diff($free,[55721,18,19]));
queue_check(array_values(array_diff(array_keys($ranked),$pending))===$expected,'tail rank or ordinary rotation');
foreach($entries as $tv=>$data)queue_check($ranked[$tv]===$data,'tail changed current binding');
queue_check(count($ranked)===count($entries),'tail admitted a missing ID');
foreach([null,[],[19,19],[19,0],[19,'18'],[19,[]],['a'=>19],range(1,1001),'19'] as $badTail){
    $resume['telegram_waiting_ids']=$badTail;
    queue_check(delivery_order_telegram($queue,$resume,$receipt)===$baseline,'malformed tail changed order');
}
// An XML comparison is only a same-receipt scheduling hint. Move an amount
// or terms change ahead of a timestamp refresh without skipping any TVID.
(function()use($queue,$receipt,$resume){
    $deadline=strtotime('2026-12-20T15:00:00+00:00');
    $stamp=static fn($time)=>"Цена найдена мониторингом $time МСК. Стоимость и наличие могут измениться.";
    $offer=static fn($id,$text)=>'<offer id="tg_'.$id.'"><url>https://t.me/feed/'.$id.'</url><price>100</price><currencyId>RUB</currencyId><description>'.$text.'</description></offer>';
    $old="Цена 100 ₽\nЗавтраки\n";
    $body=$proofs=$marks=[];
    foreach([11,12,13,14,15,16,17,18,19,4078,4095,55721] as $id){
        $body[$id]=$offer($id,$old.$stamp('19.12.2026, 12:00'));
        $terms=match($id){
            14,18,4078=>"Цена 200 ₽\nЗавтраки\n",
            16,19,4095=>"Цена 100 ₽\nВсё включено\n",
            default=>$old};
        $marks[$id]=['price'=>in_array($id,[14,18,4078],true)?200:100];
        $proofs[$id]=['binding'=>['tourvisor_hotel_id'=>$id,'offer_ids'=>['telegram'=>'tg_'.$id],
            'destinations'=>['telegram'=>'https://t.me/feed/'.$id]],
            'descriptions'=>['telegram'=>$terms.$stamp('20.12.2026, 17:59')]];
    }
    $xml=static fn($offers)=>'<yml_catalog>'.implode('',$offers).'</yml_catalog>';
    $turns=delivery_xml_turns($xml($body),$proofs,$marks,$deadline);
    queue_check(count($turns)===count($body) && $turns[11]==='refresh'
        && $turns[14]==='changed' && $turns[16]==='changed','XML delta classification');
    $resume['telegram_waiting_ids']=[11,17,55721,4078,99999999,15];
    $prior=delivery_order_telegram($queue,$resume,$receipt);
    $ranked=delivery_order_telegram($queue,$resume,$receipt,$turns);
    $fixed=[11,17,55721,4078,12,15,4095];
    foreach($fixed as $id)queue_check(array_search($id,array_keys($ranked),true)===array_search($id,array_keys($prior),true),
        'pending, previous XML or tail slot moved');
    queue_check(array_values(array_diff(array_keys($ranked),$fixed))===[14,16,18,19,13],'unstable change priority');
    queue_check(count($ranked)===count($queue),'lost turn');
    foreach($queue as $id=>$item)queue_check($ranked[$id]===$item,'changed observation');
    $partial=delivery_order_telegram($queue,$resume,$receipt,[13=>'refresh',16=>'changed',99999999=>'changed']);
    $expected=array_map(static fn($id)=>match($id){13=>16,16=>13,default=>$id},array_keys($prior));
    queue_check(array_keys($partial)===$expected,'unconfirmed or missing row moved');
    queue_check(delivery_order_telegram($queue,$resume,$receipt,[])===$prior,'absent hints changed order');
    $wrong=$proofs;
    $wrong[11]['binding']['destinations']['telegram']='https://t.me/feed/12';
    queue_check(!isset(delivery_xml_turns($xml($body),$wrong,$marks,$deadline)[11]),'foreign route');
    $wrong[11]['binding']['offer_ids']['telegram']='tg_12';
    queue_check(!delivery_xml_turns($xml($body),$wrong,$marks,$deadline),'foreign TVID');
    foreach(['19.12.2026, 07:00','19.12.2026, 06:00','20.12.2026, 19:01','31.11.2026, 09:00'] as $date){
        $body[11]=$offer(11,$old.$stamp($date));
        queue_check(!isset(delivery_xml_turns($xml($body),$proofs,$marks,$deadline)[11]),'expiry, boundary or invalid date');
    }
    $body[11]=$offer(11,$old.$stamp('19.12.2026, 07:01'));
    queue_check(delivery_xml_turns($xml($body),$proofs,$marks,$deadline)[11]==='refresh','fresh boundary');
    $body[11]=str_replace('<price>100</price>','<price>90</price>',$body[11]);
    queue_check(delivery_xml_turns($xml($body),$proofs,$marks,$deadline)[11]==='changed','XML amount differs');
    $body[11]=$offer(11,'unparseable');
    queue_check(!isset(delivery_xml_turns($xml($body),$proofs,$marks,$deadline)[11]),'unrecognized time');
    queue_check(!delivery_xml_turns('<!DOCTYPE fake>'.$xml($body),$proofs,$marks,$deadline),'DTD accepted');
})();
$state['telegram_pending'][4095]=['receipt_sha256'=>str_repeat('c',64)];
queue_check(array_slice(array_keys(delivery_order_telegram($queue,$state,$receipt)),0,4)===[4078,55721,11,4095],'same ID in two queues');
echo "Price queue ordering passed, prior-only turns, exact XML, oldest-first rotation, zero writes\n";

// Virtual monotonic time. Preflight and readback use the interval between
// edits. Interrupted waits are retried and the final lock is never freed early.
$clockNs=0;$sleeps=[];
$pace=delivery_telegram_pacer(
    static function()use(&$clockNs){return $clockNs;},
    static function(int $us)use(&$clockNs,&$sleeps){
        $sleeps[]=$us;
        $clockNs+=count($sleeps)===1?100000000:$us*1000;
    }
);
$pace(false);
queue_check(!$sleeps,'delay before first change');
$pace(true);
$clockNs+=1200000001;
$pace(false);
queue_check($sleeps===[2000000,1900000] && $clockNs>=3200000000,'short or duplicate wait');
$pace(true);
$clockNs+=4500000000;
$pace(false);
queue_check(count($sleeps)===2,'redundant pause after slow checks');
$pace(true);
$pace(false);
queue_check($sleeps===[2000000,1900000,3200000],'last edit lost cooldown');
echo "Telegram pacing passed (residual wait, interrupted sleep, slow checks, final release)\n";

// Exercise the actual editor branch with an intercepted sleep. The normal
// editor and the legacy paired monitor must retain their own cooldown.
(function(){
    $source=file_get_contents(__DIR__.'/update-commercial-price-20261104-remaining1.php');
    $start=strpos($source,'$parentPaces=');
    $end=strpos($source,"\n    }",$start);
    $pacing=str_replace('usleep(','$wait(',substr($source,$start,$end-$start),$count);
    queue_check($count===1,'missing editor cooldown');
    define('APPROVED_PRICE_PARENT_PACING',str_repeat('a',64));
    define('APPROVED_MANIFEST_SHA256',APPROVED_PRICE_PARENT_PACING);
    foreach([[true,true,'telegram',0],[true,false,'telegram',3200000],[false,false,'max',3200000]] as
        [$monitorMode,$telegramDelivery,$platform,$expected]){
        $slept=0;
        $wait=static function($us)use(&$slept){$slept+=$us;};
        eval($pacing);
        queue_check($slept===$expected,'wrong cooldown owner');
    }
})();

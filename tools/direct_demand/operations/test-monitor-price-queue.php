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
    $active=array_values(array_filter(array_column($rows,'tourvisor_hotel_id'),static fn($tv)=>!isset(monitor_price_owner_excluded()[$tv])));
    queue_check(count($active)<count($rows)&&count($active)>0,'fixture no longer exercises owner exclusion');
    $pivot=$active[0];
    $state=['nightly_cycle'=>$cycle,'delivery_scanned'=>[$pivot=>['at'=>'2026-12-19T13:00:00+00:00']]];
    $reads=[];
    $out=['scanned_pairs'=>0,'held_pairs'=>0,'held_ids'=>[]];
    if(!in_array($case,['baseline','unknown_extension'],true))$out['feed55_admitted_pairs']=43;
    if($case==='held')$state['holds'][$pivot]=['reason'=>'pending'];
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
    $expected=$active;
    if($case==='held')array_shift($expected);
    queue_check(!array_filter($seen,static fn($tv)=>isset(monitor_price_owner_excluded()[$tv])),'excluded ID read');
    $last=end($seen);
    sort($expected);sort($seen);
    queue_check($out['scanned_pairs']===count($rows) && $seen===$expected,'roster truncated or duplicated');
    queue_check($case==='held'? $out['held_ids']===[$pivot] : $last===$pivot,'hold or rotation changed');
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
$pace(true,$clockNs-1100000000);
$pace(false);
queue_check(end($sleeps)===2100000,'successful API time not credited');
$n=count($sleeps);
$pace(true,$clockNs-4000000000);
$pace(false);
queue_check(count($sleeps)===$n,'extra sleep after long edit');
foreach([null,0,-1,$clockNs+99999999999] as $bad){
    $pace(true,$bad);
    $pace(false);
    queue_check(end($sleeps)===3200000,'failure or invalid stamp reduced cooldown');
}
echo "Telegram pacing passed (residual wait, interrupted sleep, slow checks, final release)\n";

// Test the real parent pacer under load. A stable run may gain at most
// 150 ms, never a burst. A failed edit restarts the conservative ramp.
$starts=[];
for($i=1;$i<=50;$i++){
    $start=$starts[]=$clockNs;
    $clockNs+=170000000;
    $pace(true,$start);
    $pace(false);
    queue_check($clockNs-$start===3200000000-50000000*min(3,intdiv($i,5)),'adaptive spacing');
}
foreach(array_slice($starts,20) as $i=>$at)
    queue_check($at-$starts[$i]>60000000000,'too many edits per minute');
$pace(true,null);
$pace(false);
queue_check(end($sleeps)===3200000,'failure must reset cooldown');
$pace(true,$clockNs);
$pace(false);
queue_check(end($sleeps)===3200000,'error must reset success streak');
echo "Adaptive Telegram cooldown passed (50 edits, rate cap, failure reset)\n";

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

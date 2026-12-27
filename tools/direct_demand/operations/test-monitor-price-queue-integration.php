<?php
declare(strict_types=1);
// Exercise the production pass in memory. Only the two channel boundaries and the
// local export are fixtures. No journal, credentials, subprocess or live endpoint.
namespace PriceQueueIntegration;
use DateTimeImmutable;
use LogicException;
use RuntimeException;
if(PHP_SAPI!=='cli')exit(1);
require_once __DIR__.'/monitor-price-hook-contract.php';

function check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
function hook_need(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function time():int{return $GLOBALS['queueClock'];}
function hook_measure(&$out,$name,$fn):mixed{
    check($name==='monitor_read','unexpected I/O');
    return $fn();
}
function v2_data_db():object{return new \stdClass();}
function price_vitrine_db_snapshot(object $db,array $ids,int $now):array {
    $rows=array_map(static fn($id)=>['tourvisor_hotel_id'=>$id],$ids);
    $snapshots=hook_snapshots($rows,new DateTimeImmutable(),static fn($url)=>throw new LogicException('no network'),true);
    return ['generation'=>str_repeat('f',64),'source_epoch'=>$now,'entries'=>delivery_select_minima($rows,$snapshots)];
}
function hook_snapshots($rows,$today,$read,$defer):array{
    global $requests,$case,$visits;
    $ids=array_column($rows,'tourvisor_hotel_id');
    check($defer && count($ids)>0 && count($ids)<=25,'unexpected export size');
    $requests[]=$ids;
    if(count($requests)===2){
        if($case==='slow')$GLOBALS['queueClock']+=30;
        if($case==='cutoff')$GLOBALS['queueClock']+=750;
        if($case==='elapsed')$GLOBALS['queueClock']+=620;
    }
    $reload=!empty($visits);
    if($reload && $case==='failed' && $ids[0]===20)throw new RuntimeException('hook_http_read_failed');
    $base=['departureId'=>1,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB'];
    $scope=$base+['tourvisorHotelIds'=>$ids,'nightsFrom'=>5,'nightsTo'=>14,'dateFrom'=>'2026-12-21','dateTo'=>'2027-01-31'];
    $snapshots=[];
    foreach($ids as $tv){
        if($case==='partial' && $tv===2){
            $snapshots[$tv]=['item'=>['state'=>'no_fresh_observation']];
            continue;
        }
        // Only these five exports lose the 15-second reserve before the queue reaches them.
        $ttl=!$reload && in_array($tv,[20,22,25,26,27],true)?20:900;
        $offer=$base+['tourvisorHotelId'=>$tv,'price'=>100000+$tv,'tourId'=>'t'.$tv,'recordId'=>hash('sha256','id'.$tv),
            'nights'=>7,'roomType'=>'standard','mealId'=>2,'departureDate'=>'2027-01-15','source'=>'scheduled_monitor',
            'currentPriceVerified'=>false,'fullPackagePriceVerified'=>false,'availabilityVerified'=>false,
            'fuelIncluded'=>null,'priceKind'=>'listing_observation','ageSecondsAtExport'=>time()-START+60,
            'expiresAt'=>gmdate('c',time()+$ttl)];
        if($reload && $case==='changed' && $tv===22)$offer['price']++;
        $snapshots[$tv]=['format'=>'anytour-hotel-monitor-prices-v1','identityNamespace'=>'tourvisor',
            'observationWindowHours'=>36,'supplierRequests'=>0,'writes'=>0,'source'=>'scheduled_monitor',
            'timeBasis'=>'database-relative; stored observation timezone is not asserted',
            'sourceUrl'=>'https://anytoour.ru/data/hotel-monitor-prices-read-v1.php','scope'=>$scope,
            'generatedAt'=>gmdate('c',time()),'item'=>['tourvisorHotelId'=>$tv,'state'=>'observed','offers'=>[$offer]]];
    }
    return $snapshots;
}
// Synthetic 1..1043 IDs have no HOTEL mapping. The independent HOTEL suite
// exercises the pinned routes in the generated bundle.
function delivery_hotel_xml_scope():array{return [];}
function delivery_xml($batch):void{
    global $xml,$xmlCalls,$case;
    $xmlCalls[]=array_keys($batch);
    if($case==='blocked')throw new RuntimeException('xml_unavailable');
    check(count($batch)<=25,'oversized XML batch');
    foreach($batch as $tv=>[$row,$snapshot,$price]){
        check($row['tourvisor_hotel_id']===$tv && $price===monitor_price_observation($snapshot,$tv,time()),'XML identity');
        $xml[]=$tv;
    }
}
function delivery_telegram($row,$snapshot,$price,&$state,$lock,$installed,$receipt,$permit,&$out,$until,$reload):void{
    global $visits,$case,$telegram,$queueClock;
    $tv=$row['tourvisor_hotel_id'];
    $visits[]=$tv;
    if($tv===20)$queueClock=START+6;
    if($case==='deadline' && $tv===20)$queueClock=$until-15;
    [$fresh,$current]=delivery_queue_snapshot($snapshot,$price,$tv,$reload);
    check($current['tourvisor_hotel_id']===$tv && $current['record_id']===$price['record_id'],'Telegram identity');
    $telegram[]=$tv;
    if($case==='budget' && count($visits)===27)$queueClock=$until-15;
}

// Load the actual functions in this namespace so the pass cannot reach a real writer.
$driver=file_get_contents(__DIR__.'/monitor-price-delivery.php');
foreach(['delivery_reason','delivery_guard','delivery_held','delivery_newer','delivery_public_lag',
    'delivery_queue_observation','delivery_queue_snapshot','delivery_source_epoch','delivery_order_telegram','delivery_resume_fifo','delivery_finish_turn','delivery_telegram_pacer','delivery_telegram_blocked','delivery_admit_batch','delivery_xml_batches',
    'delivery_route_reader','delivery_select_minima','hook_deliver_channels'] as $name){
    $start=strpos($driver,'function '.$name.'(');
    check($start!==false,$name);
    $end=strpos($driver,"\n}",$start);
    check($end!==false,'incomplete function');
    eval('namespace '.__NAMESPACE__.'; use Closure; use DateTimeImmutable; use Throwable; use RuntimeException; use TypeError; '.
        substr($driver,$start,$end-$start+2));
}
const START=1797787200;
$ids=range(1,1043); // Synthetic fixture rows cannot collide with the owner exclusion list.
foreach($ids as &$fixtureId)if(isset(monitor_price_owner_excluded()[$fixtureId]))$fixtureId+=200000;unset($fixtureId);sort($ids);
$rows=array_map(static fn($id)=>['tourvisor_hotel_id'=>$id],array_reverse($ids));
$policy=monitor_hook_pass_policy(true,count($rows),START);
check($policy['pair_limit']===1000,'normal write limit changed');
$sha=str_repeat('a',64);
$receipt=['receipt_sha256'=>$sha,'collector_run_id'=>'A','deadline'=>START+1800,'collection_started_at'=>gmdate('c',START-900)];
foreach(['full','partial','budget','deadline','failed','changed'] as $case){
    $visits=$xml=$telegram=$requests=$xmlCalls=[];
    $queueClock=START;
    $state=['nightly_cycle'=>['state'=>'started','collector_run_id'=>'A','native_receipt_sha256'=>$sha]];
    $out=['scanned_pairs'=>0,'feed55_admitted_pairs'=>43];
    hook_deliver_channels($rows,new DateTimeImmutable('@'.START),$policy,$state,null,'',$receipt,
        fn()=>throw new LogicException('permit requested'),$out,
        static fn($wanted)=>delivery_select_minima($wanted,hook_snapshots($wanted,new DateTimeImmutable(),static fn($url)=>throw new LogicException('no network'),true)));
    $cd=$out['channel_delivery'];
    $fresh=$case==='partial'?array_values(array_diff($ids,[2])):$ids;
    $admitted=array_slice($fresh,0,1000);
    $excess=array_slice($fresh,1000);
    $limited=array_filter($out['deferred'],static fn($r)=>$r['reason']==='delivery_pair_limit');
    check($out['scanned_pairs']===1043 && array_slice($requests,0,42)===array_chunk($ids,25),'scan gaps or duplicates');
    check($xml===$admitted && $cd['source_records']===1000,'XML write ceiling or queue membership');
    check($out['bounded_pass_stopped'] && array_column($limited,'tourvisor_hotel_id')===$excess,'overflow accounting');
    check(array_keys($state['delivery_scanned'])===array_values(array_diff($ids,$excess)),'incorrect rotation marks');
    $next=monitor_hook_order($rows,$state['delivery_scanned']);
    check(array_column(array_slice($next,0,count($excess)),'tourvisor_hotel_id')===$excess,'overflow starved');
    $count=match($case){'budget'=>27,'deadline'=>20,default=>1000};
    $expected=array_slice($admitted,0,$count);
    check($visits===$expected && array_keys($state['telegram_checked'])===$expected,'duplicate or missing Telegram visit');
    check($cd['telegram_checked_records']===$count && $cd['telegram_waiting_ids']===array_slice($admitted,$count),
        'waiting IDs contain checked or unadmitted pairs');
    check(($state['telegram_waiting_ids']??[])===$cd['telegram_waiting_ids'],'changed terminal tail');
    if($case==='budget')$carry=$state['telegram_waiting_ids'];
    $blocked=match($case){'failed'=>[20,22,25],'changed'=>[22],'deadline'=>[20],default=>[]};
    check(array_keys($cd['telegram']['held']??[])===$blocked,'incorrect refresh failure accounting');
    check($telegram===array_values(array_diff($expected,$blocked)) && !$cd['max']['post_writes'],'unsafe admission');
    $tail=match($case){
        'deadline'=>[],
        'partial'=>[range(20,26),range(27,51)],
        default=>[range(20,25),range(26,50)]
    };
    check(array_slice($requests,42)===$tail && $out['snapshot_reads']===42+count($tail),
        'reloaded a consumed row, repeated a failed group or read past cutoff');
}
echo "Queue integration passed (1043 scanned, 1000 ceiling, waiting IDs, suffix, expiry and failure, no writes)\n";
// Owner-approved exclusion skips actual targeted ID before the source read,
// and neither XML nor Telegram may receive it; two active siblings still finish.
$case='full';$queueClock=START;$visits=$xml=$telegram=$requests=$xmlCalls=[];
$state=['nightly_cycle'=>['state'=>'started','collector_run_id'=>'A','native_receipt_sha256'=>$sha]];
$out=['scanned_pairs'=>0];
$cold=array_key_first(monitor_price_owner_excluded());
hook_deliver_channels([['tourvisor_hotel_id'=>1],['tourvisor_hotel_id'=>$cold],['tourvisor_hotel_id'=>2]],
    new DateTimeImmutable('@'.START),$policy,$state,null,'',$receipt,
    fn()=>throw new LogicException('permit requested'),$out,
    static fn($wanted)=>delivery_select_minima($wanted,hook_snapshots($wanted,new DateTimeImmutable(),static fn($url)=>throw new LogicException('no network'),true)));
check($out['scanned_pairs']===3&&$requests===[[1,2]]&&$xml===[1,2]&&$telegram===[1,2]&&!in_array($cold,$visits,true),'owner exclusion no delivery or source read');


// The old terminal row has no hint. A later one survives the journal reader and
// replay gate. A new admission set can drop, reorder or add TVIDs.
$previous=monitor_hook_nightly_gate([],START,gmdate('c',START-900),'100')['cycle'];
$previous['state']='budget_exhausted';
$stream=fopen('php://memory','w+');
foreach([['nightly_cycle'=>$previous],['nightly_cycle'=>$previous,'telegram_waiting_ids'=>$carry]] as $line)
    fwrite($stream,json_encode($line,JSON_THROW_ON_ERROR)."\n");
$history=monitor_hook_read_history($stream);
fclose($stream);
$state=$history['state'];
check($state['telegram_waiting_ids']===$carry && $history['pin']['lines']===2,'journal dropped tail');
$repeat=monitor_hook_nightly_gate($state,START,gmdate('c',START-900),'100',$history['attempted_runs']);
check(!$repeat['due'] && $repeat['reason']==='collector_cycle_already_attempted','replay gate lost');
$state['nightly_cycle']=monitor_hook_nightly_gate($state,START,gmdate('c',START-800),'101',$history['attempted_runs'])['cycle'];
$state['nightly_cycle']['native_receipt_sha256']=$sha;
$nextReceipt=array_replace($receipt,['collector_run_id'=>'101','collection_started_at'=>gmdate('c',START-800)]);
$case='full';$queueClock=START;
$visits=$xml=$telegram=$requests=$xmlCalls=[];
$scope=array_merge(range(101,110),range(300001,300010)); // New admission IDs outside every prior synthetic row.
$selection=array_map(static fn($id)=>['tourvisor_hotel_id'=>$id],$scope);
$state['telegram_checked']=array_fill_keys(range(101,110),START-100);
$out=['scanned_pairs'=>0];
hook_deliver_channels($selection,new DateTimeImmutable('@'.START),$policy,$state,null,'',$nextReceipt,
    fn()=>throw new LogicException('permit requested'),$out,
    static fn($wanted)=>delivery_select_minima($wanted,hook_snapshots($wanted,new DateTimeImmutable(),static fn($url)=>throw new LogicException('no network'),true)));
check($visits===$scope && $telegram===$scope && $xml===$scope && !isset($state['telegram_waiting_ids']),'tail resume or clearing');

// Exercise the same pass with sparse XML deltas. The Telegram queue must retain
// every source record, even when no XML publication is due or a writer stops.
foreach(['unchanged','sparse','tight','slow','blocked','cutoff','full_plus_one','elapsed'] as $case){
    $visits=$xml=$telegram=$requests=$xmlCalls=[];
    $queueClock=START;
    $state=['nightly_cycle'=>['state'=>'started','collector_run_id'=>'A','native_receipt_sha256'=>$sha]];
    $out=['scanned_pairs'=>0];
    $changes=match($case){
        'unchanged'=>[],
        'tight'=>[20,30,51,76],
        'full_plus_one'=>array_merge(range(101,114),range(126,137),[151,176]),
        default=>[101,126,151,176]
    };
    $scope=$case==='tight'?range(1,100):range(101,200);
    foreach(array_diff($scope,$changes) as $tv)$state['xml_confirmed'][$tv]=['record_id'=>hash('sha256','id'.$tv)];
    $selection=array_map(static fn($id)=>['tourvisor_hotel_id'=>$id],$scope);
    hook_deliver_channels($selection,new DateTimeImmutable('@'.START),monitor_hook_pass_policy(true,100,START),
        $state,null,'',$receipt,fn()=>throw new LogicException('permit requested'),$out,
        static fn($wanted)=>delivery_select_minima($wanted,hook_snapshots($wanted,new DateTimeImmutable(),static fn($url)=>throw new LogicException('no network'),true)));
    $cd=$out['channel_delivery'];
    $expected=match($case){
        'unchanged'=>[],
        'tight'=>[[20],[30,51,76]],
        'slow'=>[[101],[126,151,176]],
        'blocked'=>[[101,126,151]],
        'cutoff'=>[],
        'elapsed'=>[[101],[126],[151],[176]],
        'full_plus_one'=>[range(101,114),array_merge(range(126,137),[151,176])],
        default=>[[101,126,151],[176]]
    };
    check($xmlCalls===$expected,'unexpected XML grouping '.$case);
    $waiting=match($case){'cutoff'=>[101,126],'blocked'=>[176],default=>[]};
    check(($cd['xml_waiting_ids']??[])===$waiting,'incorrect XML backlog '.$case);
    check(($cd['xml']['held']??[])===($case==='blocked'?[101=>'xml_unavailable']:[]),'incorrect XML hold');
    $seen=$case==='cutoff'?array_slice($scope,0,50):$scope;
    check($visits===$seen && $telegram===$seen && !$cd['max']['post_writes'],'sibling changed '.$case);
    check($out['scanned_pairs']===count($seen) && !empty($out['bounded_pass_stopped'])===($case==='cutoff'),'wrong status');
}
echo "XML sparse groups passed (newer only, TTL, capacity, cutoff, failure and Telegram independence)\n";

// Drive the actual locked-pass queue with a local snapshot fixture and no editor.
namespace ExportTailTest;
use RuntimeException;
use LogicException;
use DateTimeImmutable;
if(PHP_SAPI!=='cli')exit(1);
function check(bool $value,string $error):void{if(!$value)throw new LogicException($error);}
function hook_need(bool $value,string $error):void{if(!$value)throw new RuntimeException($error);}
function time():int{return $GLOBALS['queueClock'];}
function sleep(int $seconds):int{
    global $queueClock,$sleeps;
    $sleeps[]=$seconds;
    $queueClock+=$seconds;
    return 0;
}
function hook_measure(&$out,$name,$fn):mixed{check(in_array($name,['monitor_read','telegram_tail_wait'],true),'unexpected operation');return $fn();}
function monitor_hook_fixed_child_error(string $message):string{return $message;}
function monitor_price_time($v):int{return $v;}
function monitor_hook_preflight_utc_time($v):?int{return null;}
function monitor_hook_order($rows,$state):array{return $rows;}
function delivery_hotel_xml_scope():array{return [3=>['blocked'=>false]];}
function monitor_hook_known_failure($row,$price):?string{return null;}
function monitor_price_observation($snapshot,$tv,$now):array{return ['record_id'=>'r'.$tv];}
function delivery_newer($mark,$price):bool{return true;}
function v2_data_db():object{return new \stdClass();}
function price_vitrine_db_snapshot(object $db,array $ids,int $now):array {
    $rows=array_map(static fn($id)=>['tourvisor_hotel_id'=>$id],$ids);
    $snapshots=hook_snapshots($rows,new DateTimeImmutable(),static fn($url)=>throw new LogicException('no network'),true);
    return ['generation'=>str_repeat('f',64),'source_epoch'=>$now,'entries'=>delivery_select_minima($rows,$snapshots)];
}
function hook_snapshots($rows,$date,$read,$defer):array{
    global $requests,$case;
    $ids=array_column($rows,'tourvisor_hotel_id');
    $requests[]=$ids;
    if(count($requests)===3 && $case==='fail')throw new RuntimeException('hook_http_read_failed');
    return array_combine($ids,array_map(static fn($id)=>['id'=>$id,'item'=>['offers'=>[['expiresAt'=>2000]]]],$ids));
}
function delivery_queue_snapshot($export,$offer,$tv,$reload):array{
    return [$reload($tv),$offer];
}
function delivery_xml($batch):void{
    global $xmlChecks;
    if(isset($batch[3]))$xmlChecks[]=$batch[3][1]['id'];
}
function delivery_public_lag(&$deferred,&$state,$lock,&$out,$receipt,$until):void{
    if(time()+45>=$until)return;
    if(str_starts_with($GLOBALS['case'],'tail_')){
        if(!isset($deferred[3]) || time()<$deferred[3][0])return;
        unset($deferred[3],$state['telegram_pending'][3]);
    }elseif(count($GLOBALS['visits'])!==24)return;
    $state['telegram_confirmed'][3]=['record_id'=>'r3'];
    $out['channel_delivery']['telegram']['confirmed_after_lag'][]=3;
}
function delivery_telegram($row,$snapshot,$price,&$state,$lock,$installed,$receipt,$permit,&$out,$until,$reload,&$deferred):void{
    global $visits,$case,$checked,$queueClock;
    $id=$row['tourvisor_hotel_id'];
    $visits[]=$id;
    if(str_starts_with($case,'tail_')){
        if($id===3){
            $deferred[3]=[time()+60,'pin'];
            $state['telegram_pending'][3]=['until'=>$case==='tail_short'?time()+105:$until,
                'receipt_sha256'=>$receipt['receipt_sha256']];
        }
        if($id===4)$queueClock+=$case==='tail_budget'?185:25;
        if($id===5 && $case==='tail_split'){
            $state['telegram_pending'][3]['until']=1110;
            $state['telegram_pending'][5]=['until'=>$until,'receipt_sha256'=>$receipt['receipt_sha256']];
            $deferred[5]=[time()+60,'pin'];
        }
        return;
    }
    if($case==='prior_turn' && isset($state['telegram_pending'][$id])){
        if($id===2)throw new RuntimeException('telegram_child_unresolved');
        unset($state['telegram_pending'][$id]);
        $out['channel_delivery']['telegram']['held'][$id]='telegram_prior_only';
        return;
    }
    if(!in_array($id,[20,22,25,26,27],true))return;
    if($case==='timeout' && $id===20)$queueClock=$until-15;
    $checked[]=$reload($id)['id'];
}
$source=file_get_contents(__DIR__.'/monitor-price-delivery.php');
foreach(['delivery_reason','delivery_guard','delivery_held','delivery_hotel_ready','delivery_admit_batch','delivery_xml_batches','delivery_source_epoch','delivery_order_telegram','delivery_resume_fifo','delivery_finish_turn','delivery_telegram_pacer','delivery_telegram_blocked','delivery_route_reader','delivery_select_minima','hook_deliver_channels'] as $name){
    $start=strpos($source,'function '.$name.'(');
    check($start!==false,$name);
    eval('namespace '.__NAMESPACE__.'; use DateTimeImmutable; use RuntimeException; use Throwable; use Closure; '.
        substr($source,$start,strpos($source,"\n}",$start)-$start+2));
}
$rows=array_map(static fn(int $id)=>['tourvisor_hotel_id'=>$id],range(1,27));
$policy=['pair_limit'=>27,'admit_until'=>1200];
$sha=str_repeat('b',64);
$receipt=['receipt_sha256'=>$sha,'collector_run_id'=>'A','deadline'=>1500];
foreach(['ok','fail','timeout','wrong_source'] as $case){
    $visits=$requests=$xmlChecks=$checked=[];
    $queueClock=1000;
    $out=['scanned_pairs'=>0];
    $state=['nightly_cycle'=>['native_receipt_sha256'=>$case==='wrong_source'?'changed':$sha,
        'collector_run_id'=>'A','state'=>'started']];
    try{
        hook_deliver_channels($rows,new DateTimeImmutable(),$policy,$state,null,'',$receipt,
            fn()=>throw new LogicException('permit requested'),$out,
        static fn($wanted)=>delivery_select_minima($wanted,hook_snapshots($wanted,new DateTimeImmutable(),static fn($url)=>throw new LogicException('no network'),true)));
        check($case!=='wrong_source','source bypass');
    }catch(RuntimeException $e){
        check($case==='wrong_source' && $e->getMessage()==='hook_native_receipt_changed' && !$requests,'unexpected rejection');
        continue;
    }
    check(array_slice($requests,0,2)===[range(1,25),[26,27]],'initial scan changed');
    if($case==='timeout'){
        check(count($requests)===2 && !$checked && !empty($out['bounded_pass_stopped']),'deadline bypass');
        continue;
    }
    check($visits===range(1,27),'queue changed');
    check(array_slice($requests,2)===[[3,20,21,22,23,24,25],[26,27]],'refresh repeated consumed rows');
    check($out['snapshot_reads']===4,'group reloaded');
    if($case==='fail'){
        check($checked===[26,27] && !$xmlChecks && isset($out['channel_delivery']['xml']['held'][3]),'failed read reused');
    }else{
        check($checked===[20,22,25,26,27] && $xmlChecks===[3],'late XML lost');
    }
}
foreach(['tail_ready','tail_short','tail_budget','tail_split'] as $case){
    $sleeps=$visits=$requests=$xmlChecks=[];
    $queueClock=1000;
    $out=['scanned_pairs'=>0];
    $state=['nightly_cycle'=>['native_receipt_sha256'=>$sha,'collector_run_id'=>'A','state'=>'started']];
    hook_deliver_channels(array_slice($rows,0,5),new DateTimeImmutable(),$policy,$state,null,'',$receipt,
        fn()=>throw new LogicException('permit requested'),$out,
        static fn($wanted)=>delivery_select_minima($wanted,hook_snapshots($wanted,new DateTimeImmutable(),fn()=>null,true)));
    $ready=in_array($case,['tail_ready','tail_split'],true);
    if($case==='tail_split')check(isset($state['telegram_pending'][5]),'late permit was not preserved');
    check($sleeps===($ready?[35]:[]),'tail delay '.$case);
    check($visits===($case==='tail_budget'?range(1,4):range(1,5)),'replayed editor '.$case);
    check($xmlChecks===($ready?[3]:[]) && isset($state['telegram_pending'][3])!==$ready,'tail hotel '.$case);
    check($out['channel_delivery']['telegram_waiting_ids']===($case==='tail_budget'?[5]:[]),'missed queue '.$case);
}
echo "Queue suffix checks passed (no attempts, one refresh per group, late XML preserved)\n";

// A prior-only visit settles a different record. Keep the current offer's
// original turn, but still rotate an unresolved child so it cannot starve peers.
$case='prior_turn';
$visits=$requests=$xmlChecks=$checked=[];
$queueClock=1000;
$out=['scanned_pairs'=>0];
$state=['nightly_cycle'=>['native_receipt_sha256'=>$sha,'collector_run_id'=>'A','state'=>'started'],
    'telegram_checked'=>[1=>400,2=>500,4=>300],
    'telegram_pending'=>[1=>['operation'=>'old'],2=>['operation'=>'held'],4=>['operation'=>'first']]];
$subset=[$rows[0],$rows[1],$rows[3],$rows[4]];
$permit=fn()=>throw new LogicException('permit requested');
hook_deliver_channels($subset,new DateTimeImmutable(),$policy,$state,null,'',$receipt,$permit,$out,
        static fn($wanted)=>delivery_select_minima($wanted,hook_snapshots($wanted,new DateTimeImmutable(),static fn($url)=>throw new LogicException('no network'),true)));
check($visits===[5,4,1,2] && $out['channel_delivery']['telegram_checked_records']===4,
    'an original-only visit must still consume exactly one turn');
check($state['telegram_pending']===[2=>['operation'=>'held']] && $state['telegram_checked'][2]===1000,
    'unresolved child lost or permanently first');
check($state['telegram_checked'][1]===400 && $state['telegram_checked'][4]===300,
    'checking a prior post moved the current offer to the back');
$visits=$requests=[];
$queueClock=1050;
$out=['scanned_pairs'=>0];
hook_deliver_channels($subset,new DateTimeImmutable(),$policy,$state,null,'',$receipt,$permit,$out,
        static fn($wanted)=>delivery_select_minima($wanted,hook_snapshots($wanted,new DateTimeImmutable(),static fn($url)=>throw new LogicException('no network'),true)));
check($visits===[4,1,2,5] && $state['telegram_checked'][1]===1050 && $state['telegram_checked'][4]===1050,
    'a current offer did not get its next turn');
check($state['telegram_pending']===[2=>['operation'=>'held']] && !$out['channel_delivery']['max']['post_writes'],
    'held child or sibling changed');
echo "Previous Telegram receipts keep the current offer in order\n";
$fifoArgs=[$receipt,$policy,$subset,$permit];
require __DIR__.'/test-monitor-price-minima.php';
[$receipt,$policy,$subset,$permit]=$fifoArgs;

// A real pass in separate mode checkpoints before any edit and leaves
// the previous child intact. A provider cooldown survives a new process.
function hook_append($lock,$state):void {$GLOBALS['checkpoints'][]=$state;}
define('PRICE_SEPARATE_VERIFY',true);
$visits=$requests=$checkpoints=[];
$queueClock=1050;
$case='prior_turn';
$state=['nightly_cycle'=>['state'=>'started','collector_run_id'=>'A','native_receipt_sha256'=>$receipt['receipt_sha256']],
    'telegram_waiting_ids'=>[5,4,2,1],'telegram_pending'=>[2=>['operation'=>'held']],'telegram_retry_until'=>1060];
foreach([1050,1061] as $at){
    $queueClock=$at;
    $out=['scanned_pairs'=>0];
    hook_deliver_channels($subset,new DateTimeImmutable(),$policy,$state,null,'',$receipt,$permit,$out,
        static fn($wanted)=>delivery_select_minima($wanted,hook_snapshots($wanted,new DateTimeImmutable(),static fn($url)=>throw new LogicException('no network'),true)));
    check($state['telegram_pending']===[2=>['operation'=>'held']],'publisher touched pending');
    if($at===1050)check(!$visits && $state['telegram_waiting_ids']===[5,4,2,1],'lost cooldown');
}
check(count($checkpoints)===2 && $visits===[5,4,1] && $state['telegram_waiting_ids']===[2],'separate FIFO');
echo "Independent FIFO and pending isolation OK\n";

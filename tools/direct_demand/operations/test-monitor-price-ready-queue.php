<?php
declare(strict_types=1);
// Actual common queue in an inert namespace. It may read its pinned READY
// entries and existing per-post pending marks, but cannot call a provider.
namespace PriceReadyQueue;
use DateTimeImmutable;
use LogicException;
use RuntimeException;
use Closure;
use Throwable;
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/monitor-price-hook-contract.php';
require __DIR__.'/monitor-price-ready-pass.php';
define('PRICE_SEPARATE_VERIFY',true);
function check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
function hook_need(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function time():int{return $GLOBALS['ready_clock'];}
function hash_file($algorithm,$path):string{return str_repeat('a',64);}
function monitor_price_live_mode():string{return 'both';}
function monitor_price_live_max():bool{return true;}
function hook_route_feeds(array &$feeds,int $until,?array &$evidence=null):array{$feeds=['fixture'=>true];$evidence=['fixture'=>true];return $feeds;}
function delivery_live_catalogue($evidence,$receipt,&$out,$cutoff):array{return ['fixture'=>true];}
function delivery_route_reader(int $cutoff,?array $feeds=[],array $ads=[]):Closure{return static fn($row)=>$row;}
function delivery_hotel_xml_scope():array{return [];}
function delivery_live_match($id,$row,$offer,$liveOffers,$liveFeeds,$state,&$out,$cutoff):void{
    check($offer['tourvisor_hotel_id']===$id,'wrong XML identity');
    $out['channel_delivery']['xml']['confirmed'][]=$id;
}
function hook_append($lock,$state):void{$GLOBALS['ready_appends'][]=$state;}
function delivery_telegram($row,$snapshot,$price,&$state,$lock,$installed,$receipt,$permit,&$out,$until,$reload):void{
    check($reload===null&&$receipt['kind']==='ready-generation-v2','live reload or native receipt');
    check($price===monitor_price_observation($snapshot,$row['tourvisor_hotel_id'],time()),'changed observation');
    $GLOBALS['ready_visits'][]=$row['tourvisor_hotel_id'];
}
function hook_measure(&$out,$name,$fn):mixed{throw new LogicException('unexpected fresh read');}
$driver=file_get_contents(__DIR__.'/monitor-price-delivery.php');
foreach(['delivery_reason','delivery_guard','delivery_held','delivery_source_epoch','delivery_order_telegram','delivery_resume_fifo',
    'delivery_finish_turn','delivery_telegram_pacer','delivery_telegram_blocked','delivery_admit_batch','delivery_xml_batches','hook_deliver_channels'] as $name){
    $start=strpos($driver,'function '.$name.'(');check($start!==false,$name);
    $end=strpos($driver,"\n}",$start);check($end!==false,'incomplete function');
    eval('namespace '.__NAMESPACE__.'; use Closure; use DateTimeImmutable; use Throwable; use RuntimeException; use TypeError; '.substr($driver,$start,$end-$start+2));
}
$hotels=array_slice(json_decode(file_get_contents(__DIR__.'/monitor-price-six-20261111-handoff.json'),true)['hotels'],0,3);
$now=strtotime($hotels[0]['source']['generatedAt']);$GLOBALS['ready_clock']=$now;
$ids=[];$entries=[];$roster=[];
foreach($hotels as $h){$id=(int)$h['tourvisorHotelId'];$ids[]=$id;$snapshot=$h['source'];
    $entries[$id]=['snapshot'=>$snapshot,'minimum'=>monitor_price_observation($snapshot,$id,$now)];
    $roster[]=['tourvisor_hotel_id'=>$id];}
$plan=price_ready_pass_prepare($ids,$now,$now+900,fn()=>['generation'=>str_repeat('b',64),'source_epoch'=>$now,'entries'=>$entries]);
$receipt=$plan['receipt'];$bundle=str_repeat('a',64);
$pending=['operation'=>'prior'];
$state=['schema'=>1,'pending'=>null,'nightly_cycle'=>['state'=>'started','collector_run_id'=>'old'],
    'telegram_pending'=>[$ids[0]=>$pending]];
$state=price_ready_pass_begin($state,$receipt,$bundle,$now);
$out=['scanned_pairs'=>0,'held_pairs'=>0,'held_ids'=>[]];$lock=tmpfile();
$GLOBALS['ready_visits']=$GLOBALS['ready_appends']=[];
$calc=static fn($rows)=>array_intersect_key($entries,array_fill_keys(array_column($rows,'tourvisor_hotel_id'),true));
$permit=fn()=>throw new LogicException('provider attempted');
hook_deliver_channels($roster,new DateTimeImmutable(),['pair_limit'=>3,'admit_until'=>$receipt['admit_until']],$state,$lock,'fixture',$receipt,$permit,$out,$calc,$entries);
$visited=$GLOBALS['ready_visits'];sort($visited);$expected=array_slice($ids,1);sort($expected);
check($visited===$expected&&$state['telegram_pending'][$ids[0]]===$pending
    &&$state['nightly_cycle']===['state'=>'started','collector_run_id'=>'old']
    &&$out['scanned_pairs']===3&&count($out['channel_delivery']['xml']['confirmed'])===3
    &&$out['channel_delivery']['max']['post_writes']===0,'READY queue did not isolate prior route');
check(count($GLOBALS['ready_appends'])===1,'unexpected append');
$bad=$receipt;$bad['generation']=str_repeat('c',64);
try{hook_deliver_channels($roster,new DateTimeImmutable(),['pair_limit'=>3,'admit_until'=>$receipt['admit_until']],
    $state,$lock,'fixture',$bad,$permit,$out,$calc,$entries);throw new LogicException('forged READY accepted');}
catch(RuntimeException $e){check($e->getMessage()==='hook_ready_receipt_changed','wrong reject');}
try{delivery_guard(static fn()=>throw new RuntimeException('ready_pass_policy_expired'),$out,'telegram',$ids[1]);throw new LogicException('revoked grant treated as local hold');}
catch(RuntimeException $e){check($e->getMessage()==='ready_pass_policy_expired','wrong revocation result');}
fclose($lock);
echo "Actual READY queue skipped a pending address, processed independent peers, and refused forged receipt; no native receipt or provider calls\n";

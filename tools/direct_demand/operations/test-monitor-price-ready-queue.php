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
function delivery_live_catalogue($evidence,$receipt,&$out,$cutoff):array{
    if(!empty($GLOBALS['fixture_missing_xml']))throw new RuntimeException('fixture_unavailable');
    return ['fixture'=>true];
}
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
// An idle, completed queue must explicitly report its zero counts. The
// consumer cannot infer those counts from absent fields in a partial run.
check($out['channel_delivery']['telegram']===['existing'=>[],'unchanged_terms'=>[],'held'=>[]],
    'missing empty primary counters');
check(!isset($out['telegram_ads']),'disabled ad channel reported results');
final class ConversationDb {public static function connection():object{return new \stdClass();}}
final class TelegramDeliveryStore {public static function activity(object $db):array{return [];}}
final class TelegramDelivery {
    public static array $summary=[];
    public static function run(&$state,$lock,&$out,...$unused):void{
        if(array_key_exists('held_fixture',self::$summary)){
            $out['channel_delivery']['telegram']['held']=self::$summary['held_fixture'];
            unset(self::$summary['held_fixture']);
        }
        $out['telegram_ads']+=self::$summary;
    }
}
define('PRICE_TG_ADS_ENABLED',true);
$run=function(array $summary,bool $stop=false,bool $empty=false)use($roster,$receipt,$state,$lock,$permit,$calc,$entries):array{
    TelegramDelivery::$summary=$summary;
    $result=['scanned_pairs'=>0,'held_pairs'=>0,'held_ids'=>[]];
    $copy=$state;
    $policy=['pair_limit'=>3,'admit_until'=>$stop?time():$receipt['admit_until']];
    $read=$empty?static fn($rows)=>array_fill_keys(array_column($rows,'tourvisor_hotel_id'),['deferred'=>'no_fresh_observation']):$calc;
    hook_deliver_channels($roster,new DateTimeImmutable(),$policy,$copy,$lock,'fixture',$receipt,$permit,$result,$read,$entries);
    check($copy['telegram_pending']===$state['telegram_pending'],'pending mutated by reporting');
    return $result;
};
$idle=['waiting'=>0,'pending'=>4,'revision'=>str_repeat('c',64)];
$quiet=$run($idle);
$withoutOffers=$run($idle,false,true);
check($withoutOffers['channel_delivery']['xml']['confirmed']===[] && count($withoutOffers['deferred'])===3,
    'explicit no-offer observations must not become confirmations');
$unavailable=$run(['registered'=>null]+$idle);
check(array_key_exists('registered',$unavailable['telegram_ads']) && $unavailable['telegram_ads']['registered']===null,
    'explicit unknown overwritten');
check($quiet['telegram_ads']['registered']===[] && $quiet['telegram_ads']['pending']===4,
    'idle queue dropped prior pending or lacks explicit zero');
check($quiet['channel_delivery']['xml']['confirmed']===$out['channel_delivery']['xml']['confirmed'],
    'nonempty XML results overwritten');
$active=$run(['registered'=>[61,102]]+$idle);
check($active['telegram_ads']['registered']===[61,102],'registration details overwritten');
foreach([['waiting'=>1,'pending'=>4],['feed_unavailable'=>true]+$idle,['ready_unavailable'=>true]+$idle,
    ['source_unavailable'=>true]+$idle,['unresolved'=>[61]]+$idle] as $partial){
    $result=$run($partial);
    check(!array_key_exists('registered',$result['telegram_ads']),'unavailable counted as empty');
}
$nullHeld=$run(['held_fixture'=>null]+$idle);
check(array_key_exists('held',$nullHeld['channel_delivery']['telegram'])
    && $nullHeld['channel_delivery']['telegram']['held']===null,'unknown hold rewritten');
$busyHeld=$run(['held_fixture'=>[61=>'telegram_readback_pending']]+$idle);
check($busyHeld['channel_delivery']['telegram']['held']===[61=>'telegram_readback_pending'],'pending hold rewritten');
$stopped=$run($idle,true);
check(!array_key_exists('held',$stopped['channel_delivery']['telegram']),'interruption hidden');
check($stopped['bounded_pass_stopped'] && !isset($stopped['telegram_ads']['registered'])
    && !isset($stopped['channel_delivery']['telegram']['existing']),'incomplete counted as empty');
$GLOBALS['fixture_missing_xml']=true;
$unreadXml=$run($idle);
unset($GLOBALS['fixture_missing_xml']);
check(!empty($unreadXml['channel_delivery']['xml']['held'])
    && !array_key_exists('confirmed',$unreadXml['channel_delivery']['xml'])
    && !array_key_exists('held',$unreadXml['channel_delivery']['telegram']),'source failure counted as empty');
// The READY CLI forwards the channel report as produced, even on a partial run.
$cli=file_get_contents(__DIR__.'/monitor-price-after-collection.php');
$begin=strpos($cli,'function hook_ready_cli(');
check($begin!==false,'missing READY CLI');
$end=strpos($cli,"\n}",$begin);
check($end!==false,'missing READY CLI end');
$ready=substr($cli,$begin,$end-$begin);
$call=strpos($ready,'hook_deliver_channels(');
check($call!==false,'missing delivery call');
$tail=substr($ready,$call);
check(!str_contains($tail,"\$out['channel_delivery']") && !str_contains($tail,"\$out['telegram_ads']"),
    'READY CLI must not replace unknown counts after delivery');
$bad=$receipt;$bad['generation']=str_repeat('c',64);
try{hook_deliver_channels($roster,new DateTimeImmutable(),['pair_limit'=>3,'admit_until'=>$receipt['admit_until']],
    $state,$lock,'fixture',$bad,$permit,$out,$calc,$entries);throw new LogicException('forged READY accepted');}
catch(RuntimeException $e){check($e->getMessage()==='hook_ready_receipt_changed','wrong reject');}
try{delivery_guard(static fn()=>throw new RuntimeException('ready_pass_policy_expired'),$out,'telegram',$ids[1]);throw new LogicException('revoked grant treated as local hold');}
catch(RuntimeException $e){check($e->getMessage()==='ready_pass_policy_expired','wrong revocation result');}
fclose($lock);
echo "Actual READY queue skipped a pending address, processed independent peers, and refused forged receipt; no native receipt or provider calls\n";

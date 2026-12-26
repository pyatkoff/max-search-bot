<?php
declare(strict_types=1);
require_once __DIR__.'/telegram-delivery-routes.php';
// No production entry point, database, external reads or provider writes. Only
// a temporary journal, the real preparation functions and in-memory boundaries.
if(PHP_SAPI!=='cli')exit(1);
require_once __DIR__.'/monitor-price-hook-contract.php';
require_once __DIR__.'/monitor-price-vitrine-adapter-v2.php';
require_once __DIR__.'/monitor-price-expiry.php';
require_once __DIR__.'/monitor-price-native-policy.php';
require_once __DIR__.'/monitor-price-journal-preparation.php';
function hook_need(bool $ok,string $why):void{monitor_price_require($ok,$why);}
function refuse_minima(Closure $attempt,string $expected):void {
    try{$attempt();}catch(RuntimeException $e){
        if($e->getMessage()!==$expected)throw $e;
        return;
    }
    throw new LogicException('Expected refusal '.$expected);
}
function hook_native_receipt(string $expected,int $at,bool $standing,?string &$raw,bool $vitrine=false):array {
    hook_need($standing&&$vitrine,'wrong_mode');
    $raw=$GLOBALS['sourceReceipt'];
    return monitor_hook_standalone_receipt($raw,$expected,$at);
}
function hook_runtime():string{return 'fixture';}
function hook_read(string $path,int $limit):string{return $GLOBALS['sourceReceipt'];}
function v2_data_db():object{return new stdClass();}
function fixture_vitrine_snapshot(object $db,array $ids,int $now):array {
    global $sample,$hotelId;
    $entries=array_fill_keys($ids,['deferred'=>'no_fresh_observation']);
    $snapshot=$sample;$snapshot['item']['offers']=[$sample['item']['offers'][0]];
    $entries[$hotelId]=['snapshot'=>$snapshot,'minimum'=>monitor_price_observation($snapshot,$hotelId,$now)];
    return ['generation'=>str_repeat('f',64),'source_epoch'=>$now-1,'entries'=>$entries];
}
function hook_native_authority(string $name):array {
    global $authorityRequests,$revoked,$authorities;
    $authorityRequests[]=$name;
    if($revoked && $name==='handoff' && count($authorityRequests)>3)return [];
    return $authorities[$name];
}
function hook_retained_source(string $url):string {
    global $readBatches,$sample,$hotelId,$transport;
    parse_str(parse_url($url,PHP_URL_QUERY),$query);
    $ids=array_map('intval',$query['tourvisorHotelIds']);
    $readBatches[]=$ids;
    hook_need($ids && count($ids)<=25 && $query['departureId']==='1','unexpected_batch');
    if(isset($transport) && ($override=$transport($ids))!==null)return $override;
    $payload=$sample;
    unset($payload['item']);
    $payload['scope']['tourvisorHotelIds']=$ids;
    foreach(['dateFrom','dateTo'] as $date)$payload['scope'][$date]=$query[$date];
    $payload['ok']=true;
    foreach($ids as $id)$payload['items'][]=$id===$hotelId ? $sample['item']
        : ['tourvisorHotelId'=>$id,'state'=>'no_fresh_observation'];
    return json_encode($payload,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
}
function delivery_xml(array $batch,$state,$lock,$installed,$receipt,Closure $permit):void{
    $permit();
    foreach($batch as $tv=>[$row,$snapshot,$price])$GLOBALS['testXml'][$tv]=$price;
}
function delivery_telegram($row,$snapshot,$price,$state,$lock,$installed,$receipt,Closure $permit):void{
    $permit();
    $GLOBALS['testTg'][$row['tourvisor_hotel_id']]=$price;
}
function delivery_hotel_xml_scope():array{return [];}
$driver=file_get_contents(__DIR__.'/monitor-price-after-collection.php');
$begin=strpos($driver,'function hook_snapshot_batch(');
eval(substr($driver,$begin,strpos($driver,'function hook_output_and_exit(',$begin)-$begin));
$begin=strpos($driver,'function hook_native_require_window(');
eval(substr($driver,$begin,strpos($driver,"\n}",$begin)-$begin+2));
$delivery=file_get_contents(__DIR__.'/monitor-price-delivery.php');
foreach(['delivery_xml','delivery_telegram','delivery_hotel_xml_scope'] as $name){
    $delivery=str_replace('function '.$name.'(','function fixture_unused_'.$name.'(',$delivery);
}
eval(substr($delivery,strpos($delivery,'function delivery_reason(')));
$dir=sys_get_temp_dir().'/test-minima-'.bin2hex(random_bytes(12));
mkdir($dir,0700);
$before=umask(0077);
$journal=$dir.'/monitor-price-after-collection-v1.jsonl';
$module=file_get_contents(__DIR__.'/monitor-price-minima.php');
$module=str_replace(["'/var/www/anytoour/data/channel-post-operations/monitor-price-after-collection-v1.jsonl'",'__FILE__','price_vitrine_db_snapshot(v2_data_db()'],
    [var_export($journal,true),var_export(__FILE__,true),'fixture_vitrine_snapshot(v2_data_db()'],$module);
hook_need(!str_contains($module,'/var/www/anytoour/data/channel-post-operations/'),'fixture_path_changed');
// Advance the clock only in the calculator, without sleeping or changing
// validation, permit or publication time in the integration fixture.
function minima_fixture_time():int{return $GLOBALS['minimaClock']??time();}
$begin=strpos($module,'function price_minima_calculate(');
$end=strpos($module,'function price_minima_read(',$begin);
$module=substr_replace($module,preg_replace('/\btime\(\)/','minima_fixture_time()',substr($module,$begin,$end-$begin)),
    $begin,$end-$begin);
eval(substr($module,strpos($module,'function price_minima_roster(')));
define('HOOK_ROSTER_GZIP_B64',base64_encode(file_get_contents(__DIR__.'/monitor-price-expanded-roster-20261111.json.gz')));
define('HOOK_ROSTER_COUNT',1000);
$scope=file_get_contents(__DIR__.'/monitor-price-feed55-approved-20261208.json');
define('HOOK_FEED55_SCOPE_B64',base64_encode(gzencode($scope)));
define('HOOK_FEED55_SCOPE_SHA256',hash('sha256',$scope));
try{
    $initial=json_encode(['schema'=>1,'pending'=>null,'completed'=>[],'holds'=>[66860=>[],68661=>[]]])."\n";
    file_put_contents($journal,$initial);
    $now=time();
    $finished=$now-5;
    $sourceReceipt=json_encode(['started_at'=>gmdate('c',$finished-1323),'finished_at'=>gmdate('c',$finished),
        'state'=>'collected','result'=>['processed'=>100,'logical_processed'=>100,'failed'=>0,'partial'=>0,
        'observations_written'=>470],'price_gaps'=>[],'exit'=>0])."\n";
    $hash=hash('sha256',$sourceReceipt);
    $workflow=str_repeat('b',40);
    $policy='PRICE_NATIVE_POLICY '.json_encode(['state'=>'active','scope'=>'price-1000-and-baseline-85',
        'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',$now+3600)]);
    $authorities=['main'=>['object'=>['sha'=>$workflow]],'feed'=>['body'=>'{"state":"FEED55_PERMIT_NONE"}'],
        'handoff'=>['user'=>['login'=>'pyatkoff','id'=>226193297],'body'=>$policy."\nPRICE_NATIVE_FEED55 ".HOOK_FEED55_SCOPE_SHA256]];
    $args=['fixture','--prepare-minima',$hash,$workflow,hash('sha256',$policy)];
    $binding=['workflow_sha'=>$workflow,'standing_policy_sha256'=>$args[4],'bundle_sha256'=>hash_file('sha256',__FILE__),
        'receipt_sha256'=>$hash,'receipt_cutoff'=>$now+1500];
    $receipt=monitor_hook_standalone_receipt($sourceReceipt,$hash,$now);
    $target=price_minima_path($journal,$hash);
    $sample=json_decode(file_get_contents(__DIR__.'/monitor-price-six-20261111-handoff.json'),true)['hotels'][0]['source'];
    $hotelId=$sample['item']['tourvisorHotelId'];
    $sample['generatedAt']=gmdate('c',$now);
    $sample['observationWindowHours']=36;
    $day=new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow'));
    foreach($sample['item']['offers'] as &$offer){
        $offer['departureDate']=$day->modify('+1 day')->format('Y-m-d');
        $offer['expiresAt']=gmdate('c',$now+90);
        $offer['ageSecondsAtExport']=10;
    }
    unset($offer);
    // A slow first batch used to consume the remaining window with its
    // subgroups. The final two healthy batches must be attempted first.
    $fair=static function(int $count,int $failures,int $budget)use($day,$receipt,$now){
        global $readBatches,$transport,$minimaClock;
        $readBatches=[];
        $minimaClock=$now;
        $ids=range(120000,120000+$count-1);
        $rows=array_map(static fn($id)=>['tourvisor_hotel_id'=>$id],$ids);
        $transport=static function($batch)use($failures){
            global $minimaClock;
            if(count($batch)===25 && $batch[0]<120000+25*$failures){
                $minimaClock+=12;
                throw new RuntimeException('hook_http_read_failed');
            }
            $minimaClock+=11;
        };
        $result=price_minima_calculate($rows,['completed'=>[]],$receipt,$day,$now+$budget);
        hook_need(array_keys($result['entries'])===$ids && $result['offers']===0
            && count(array_filter($result['entries'],static fn($e)=>$e===null))===$result['unread'],'lost_archive_rows');
        return $result;
    };
    $fairResult=$fair(75,1,49);
    hook_need($readBatches===array_chunk(range(120000,120074),25) && $fairResult['unread']===25
        && $fairResult['entries'][120000]===null && $fairResult['entries'][120074]===['deferred'=>'no_fresh_observation']
        && $minimaClock===$now+34,'first_batch_starved_tail');
    // Simulated slow reads across the production roster size. 42 primary
    // requests take 466 s. Only two smaller reads fit the 15 s reserve.
    $fairResult=$fair(1043,4,498);
    hook_need($readBatches===[...array_chunk(range(120000,121042),25),range(120000,120004),range(120005,120009)]
        && $minimaClock===$now+488 && $fairResult['unread']===90 && $fairResult['entries'][120010]===null
        && $fairResult['entries'][120009]===['deferred'=>'no_fresh_observation']
        && $fairResult['entries'][121042]===['deferred'=>'no_fresh_observation'],'archive_budget_or_order_changed');
    unset($minimaClock,$transport);
    // One bad hotel must not strand four neighbours. The last singleton
    // fails on its own and is never retried. A held row is never requested.
    $ids=range($hotelId,$hotelId+25);
    $probe=array_map(static fn($id)=>['tourvisor_hotel_id'=>$id],[...$ids,66860]);
    $calculate=static fn($cutoff)=>price_minima_calculate($probe,['completed'=>[],'holds'=>[66860=>[]]],$receipt,$day,$cutoff);
    $transport=static function($batch)use($ids){
        if(in_array($ids[2],$batch,true) || $batch===[$ids[25]])throw new RuntimeException('hook_http_read_failed');
    };
    $readBatches=[];
    $partial=$calculate($now+120);
    $normal=[array_slice($ids,0,25),[$ids[25]],...array_chunk(array_slice($ids,0,25),5)];
    hook_need($readBatches===[...$normal,...array_chunk(array_slice($ids,0,5),1)]
        && array_keys($partial['entries'])===[66860,...$ids] && $partial['unread']===2 && $partial['offers']===1
        && $partial['entries'][$hotelId]['minimum']===monitor_price_observation($sample,$hotelId,$now)
        && $partial['entries'][$ids[1]]===['deferred'=>'no_fresh_observation']
        && $partial['entries'][$ids[2]]===null && $partial['entries'][$ids[25]]===null,'partial_archive_read');
    $readBatches=[];
    hook_need($calculate($now+30)['unread']===6 && $readBatches===$normal,'spent_handoff_reserve');
    $readBatches=[];
    $transport=static function($batch){
        if(count($batch)>1)throw new RuntimeException('hook_http_read_failed');
    };
    hook_need($calculate($now+120)['unread']===15 && count($readBatches)===count($normal)+10,'unbounded_archive_reads');
    $readBatches=[];
    $transport=static fn()=>throw new RuntimeException('hook_http_read_failed');
    refuse_minima(fn()=>$calculate($now+120),'price_minima_no_source');
    hook_need($readBatches===$normal,'retried_total_outage');
    $readBatches=[];
    $transport=static fn()=>'{"ok":true,"items":[]}';
    refuse_minima(fn()=>$calculate($now+120),'hook_monitor_identity_missing');
    hook_need(count($readBatches)===1,'retried_integrity_error');
    unset($transport);
    $authorityRequests=$readBatches=[];
    $revoked=false;
    refuse_minima(fn()=>price_minima_prepare(array_slice($args,0,4),$now),'hook_argument_invalid');
    refuse_minima(fn()=>price_minima_prepare($args,$finished+600),'hook_native_writer_start_elapsed');
    refuse_minima(fn()=>price_minima_prepare($args,$now),'price_minima_journal_not_ready');
    hook_need($readBatches===[] && !file_exists($target),'cold_journal_in_calculation');
    $lock=fopen($journal,'rb');
    flock($lock,LOCK_SH);
    monitor_hook_prepare_history($lock,$journal,$binding['bundle_sha256']);
    refuse_minima(fn()=>price_minima_prepare($args,$now),'hook_already_running');
    flock($lock,LOCK_UN);
    $authorityRequests=[];
    $revoked=true;
    refuse_minima(fn()=>price_minima_prepare($args,$now),'hook_native_permit_changed_stop');
    hook_need(!file_exists($target),'revoked_snapshot');
    $revoked=false;
    $authorityRequests=$readBatches=[];
    $ready=price_minima_prepare($args,$now);
    hook_need($authorityRequests===['main','feed','handoff','main','feed','handoff'] && $ready['records']===1043
        && $ready['offers']===1 && !$ready['unread'] && $readBatches===[]
        && json_decode(file_get_contents($target),true)['vitrine_generation']===str_repeat('f',64),'bad_minima');
    $sha=$ready['snapshot_sha256'];
    $saved=$sourceReceipt;$sourceReceipt='a later collection receipt';
    hook_need(price_minima_read_retained_receipt($hash,$sha)===$saved,'later collector changed prepared receipt');
    $sourceReceipt=$saved;
    refuse_minima(fn()=>price_minima_prepare($args,$now),'price_minima_exists_or_oversize');
    flock($lock,LOCK_EX);
    $history=monitor_hook_prepared_history($lock,$journal,$binding['bundle_sha256']);
    $open=static fn($h,$b,$ok,$s)=>price_minima_open($journal,$lock,$h,$b,$receipt,$ok,$s);
    $attempted=$history;
    $attempted['attempted_runs']['run:'.$receipt['collector_run_id']]=true;
    refuse_minima(fn()=>$open($attempted,$binding,true,$sha),'price_minima_not_due');
    // A previous pending parent can still reach the original recovery code.
    // The writer's normal gate stays closed until that code proves its outcome.
    $pending=$history;
    $pending['state']['pending']=['operation'=>'prior'];
    $pendingGate=monitor_hook_nightly_gate($pending['state'],time(),$receipt['collection_started_at'],$receipt['collector_run_id'],[],$receipt);
    hook_need($pendingGate['blocked'] && !$pendingGate['due'],'unexpected_prior_grant');
    $contextFor=static fn($h)=>price_minima_context($receipt,$binding,$h,price_minima_roster(true)[0],
        monitor_hook_journal_generation($lock,$journal),new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow')),time());
    $contextFor($pending);
    $pending['attempted_runs']=$attempted['attempted_runs'];
    refuse_minima(fn()=>$contextFor($pending),'price_minima_not_due');
    $pending['attempted_runs']=[];
    $pending['state']['nightly_cycle']=['collector_run_id'=>$receipt['collector_run_id']];
    refuse_minima(fn()=>$contextFor($pending),'price_minima_not_due');
    refuse_minima(fn()=>$open($history,$binding,true,str_repeat('1',64)),'price_minima_changed');
    refuse_minima(fn()=>$open($history,$binding,false,$sha),'price_minima_stale_or_changed');
    foreach(['workflow_sha','bundle_sha256','standing_policy_sha256'] as $key){
        $changed=$binding;
        $changed[$key]=str_repeat('c',strlen($binding[$key]));
        refuse_minima(fn()=>$open($history,$changed,true,$sha),'price_minima_stale_or_changed');
    }
    $doc=json_decode(file_get_contents($target),true);
    [$rows]=price_minima_roster(true);
    $changed=$doc;
    $changed['entries'][$hotelId]['minimum']['price']++;
    refuse_minima(fn()=>price_minima_validate($changed,$doc['context'],$rows,time()),'price_minima_changed');
    refuse_minima(fn()=>price_minima_validate($doc,$doc['context'],$rows,$finished+600),'price_minima_stale_or_changed');
    $stale=price_minima_validate($doc,$doc['context'],$rows,$now+90);
    hook_need($stale($rows)[$hotelId]===['deferred'=>'monitor_price_expired'],'stale_export_accepted');
    $authorityRequests=[];
    $permit=static fn()=>hook_native_require_window($binding,'hook_native_authority');
    $permit();
    $prepared=$open($history,$binding,true,$sha);
    $state=$history['state'];
    $state['nightly_cycle']=monitor_hook_nightly_gate($state,time(),$receipt['collection_started_at'],$receipt['collector_run_id'],[],$receipt)['cycle'];
    $out=['scanned_pairs'=>0,'held_pairs'=>0,'feed55_admitted_pairs'=>43];
    $testTg=$testXml=[];
    hook_deliver_channels($rows,new DateTimeImmutable(),monitor_hook_pass_policy(true,count($rows),$now),$state,
        $lock,'fixture',$receipt,$permit,$out,$prepared);
    hook_need($testXml===$testTg && $testTg===[$hotelId=>monitor_price_observation($sample,$hotelId,time())]
        && count($authorityRequests)===9 && $readBatches===[] && $out['scanned_pairs']===1043
        && $out['held_pairs']===2 && $out['channel_delivery']['max']['post_writes']===0,'delivery_handoff');
    hook_need(file_get_contents($journal)===$initial,'calculation_changed_journal');
    file_put_contents($journal,"\n",FILE_APPEND);
    refuse_minima(fn()=>$open($history,$binding,true,$sha),'price_minima_stale_or_changed');
    unlink($target);
    refuse_minima(fn()=>$open($history,$binding,true,$sha),'price_minima_missing');
    echo "Independent minima passed (1043 records, two permits, replay, expiry, SHA, lock and drift, no live writes)\n";
}finally{
    if(isset($lock) && is_resource($lock))fclose($lock);
    foreach(glob($dir.'/*') as $file)unlink($file);
    rmdir($dir);
    umask($before);
}


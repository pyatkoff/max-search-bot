<?php
declare(strict_types=1);
// No production entry point, database, external reads or provider writes. Only
// a temporary journal, the real preparation functions and in-memory boundaries.
if(PHP_SAPI!=='cli')exit(1);
require_once __DIR__.'/monitor-price-hook-contract.php';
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
function hook_native_receipt(string $expected,int $at,bool $standing,?string &$raw):array {
    hook_need($standing,'wrong_mode');
    $raw=$GLOBALS['sourceReceipt'];
    return monitor_hook_standalone_receipt($raw,$expected,$at);
}
function hook_runtime():string{return 'fixture';}
function hook_read(string $path,int $limit):string{return $GLOBALS['sourceReceipt'];}
function v2_data_db():object{
    return new class {
        public function query(string $sql):self{
            hook_need(str_starts_with($sql,'SELECT IS_USED_LOCK('),'unexpected_query');
            return $this;
        }
        public function fetchColumn():int{return 1;}
    };
}
function hook_native_authority(string $name):array {
    global $authorityRequests,$revoked,$authorities;
    $authorityRequests[]=$name;
    if($revoked && $name==='handoff' && count($authorityRequests)>3)return [];
    return $authorities[$name];
}
function hook_snapshots(array $rows,DateTimeImmutable $day,Closure $read,bool $defer):array{
    global $readBatches,$sample,$hotelId;
    $ids=array_column($rows,'tourvisor_hotel_id');
    $readBatches[]=$ids;
    hook_need($defer && count($ids)<=25,'unexpected_batch');
    $entries=array_fill_keys($ids,['item'=>['state'=>'no_fresh_observation']]);
    if(isset($entries[$hotelId]))$entries[$hotelId]=$sample;
    return $entries;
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
$module=str_replace(["'/var/www/anytoour/data/channel-post-operations/monitor-price-after-collection-v1.jsonl'",'__FILE__'],
    [var_export($journal,true),var_export(__FILE__,true)],$module);
hook_need(!str_contains($module,'/var/www/anytoour/data/channel-post-operations/'),'fixture_path_changed');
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
    foreach($sample['item']['offers'] as &$offer){
        $offer['expiresAt']=gmdate('c',$now+90);
        $offer['ageSecondsAtExport']=10;
    }
    unset($offer);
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
        && $ready['offers']===1 && !$ready['unread'] && count($readBatches)===42,'bad_minima');
    $sha=$ready['snapshot_sha256'];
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
        && count($authorityRequests)===9 && count($readBatches)===42 && $out['scanned_pairs']===1043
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

<?php
declare(strict_types=1);
namespace Tv1582ContinuationFixture;

use DateTimeImmutable;
use RuntimeException;
use Throwable;

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/monitor-price-hook-contract.php';

// Real orchestrator, feed-transition code, journal append and re-admission block.
// Isolate their application, provider and private-receipt dependencies from production.
const CLOCK=1796157600;
const CURRENT_RUN='49000000001';
const RECORD='090be3192ced4be979d94452c63d3243001b8f871e49b24dc7704d79ccd6d943';
const CHILD_BEFORE="fixture private child prefix\n";
const CHILD_DONE="fixture private child prefix\nfixture verified Telegram receipt\n";
const NAMES=['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml'];
$driver=file_get_contents(__DIR__.'/monitor-price-after-collection.php');
$recovery=file_get_contents(__DIR__.'/monitor-price-tv1582-recovery.php');
function section(string $source,string $start,string $stop):string {
    $at=strpos($source,$start);$end=$stop===''?strlen($source):strpos($source,$stop,$at===false?0:$at+strlen($start));
    if(substr_count($source,$start)!==1||$at===false||$end===false)throw new RuntimeException('fixture_source_changed_'.$start);
    return substr($source,$at,$end-$at);
}
function load_fixture_code(string $source):void {
    eval('namespace '.__NAMESPACE__.'; use DateTimeImmutable; use DateTimeZone; use RuntimeException; use Throwable; '.$source);
}
load_fixture_code(section($recovery,'function monitor_tv1582_saved_snapshot','function monitor_tv1582_feed_before'));
load_fixture_code(section($recovery,'function monitor_tv1582_finish_pending',''));
load_fixture_code(section($driver,'function hook_finish_feed', '$inspect=getenv('));
load_fixture_code(section($driver,'function hook_verify_public_feed','/** Read the same retained minima'));
load_fixture_code(section(file_get_contents(__DIR__.'/monitor-price-journal-preparation.php'),'final class MonitorJournalWriter',''));
load_fixture_code(section($driver,'function hook_append(', 'function hook_get('));
load_fixture_code(section($driver,'function hook_measure(', 'function hook_read('));
$gate=section($driver,'$attemptedRuns=$history[',"}\n    if(\$state['pending']!==null)");
load_fixture_code('function ordinary_admission(array &$state,$lock,array $history,array &$out):array { $startedAt=CLOCK;$installed=hook_runtime();$native=false;$nativeReceipt=null;$collectionStartedAt=getenv(\'ANYTOUR_MONITOR_COLLECTION_STARTED_AT\');$collectorRunId=getenv(\'ANYTOUR_MONITOR_COLLECTOR_RUN_ID\');'.$gate.'return $nightGate;}');

function time():int {return CLOCK;}
function gmdate(string $format,?int $timestamp=null):string {return \gmdate($format,$timestamp??CLOCK);}
function getenv(string $name) {
    return ['ANYTOUR_MONITOR_COLLECTOR_RUN_ID'=>CURRENT_RUN,'ANYTOUR_MONITOR_COLLECTION_STARTED_AT'=>gmdate('c',CLOCK-45)][$name]??false;
}
function getcwd():string {global $root;return $root;}
function hook_need(bool $ok,string $reason):void {if(!$ok)throw new RuntimeException($reason);}
function hook_output_and_exit(array $out,$lock):void {throw new RuntimeException('gate:'.$out['skipped']);}
function hook_runtime():string {return 'fixture-installation';}
final class ConversationDb { public static function connection():bool{return true;} }
final class ChannelPostRegistryService { public function __construct(bool $connected){hook_need($connected,'fixture_db');} }
function monitor_tv1582_child_evidence(string $raw):array {
    // The production 4-line private preimage never lives in this repository.
    // The fixture accepts exactly these two synthetic snapshots, never approximated native receipts.
    foreach([CHILD_BEFORE=>false,CHILD_DONE=>true] as $fixture=>$complete)
        if(hash_equals(hash('sha256',$fixture),hash('sha256',$raw)))return ['operation'=>MONITOR_TV1582_OPERATION,'complete'=>$complete,'posts'=>['max:voyage-belek'=>[]]];
    throw new RuntimeException('tv1582_tg_outcome_unresolved_stop');
}
function monitor_tv1582_retained_child_hash(string $raw):string {
    hook_need($raw===CHILD_BEFORE,'fixture_wrong_child');
    return 'faf19be49c5659c9c4aaa53f17ab47956b3e2c8033f39f29bc35153d51c3a059';
}
function monitor_tv1582_verify_partial(array $child,ChannelPostRegistryService $registry):void {
    global $f;$f['native_reads']=($f['native_reads']??0)+1;
    hook_need($f['scenario']!=='changed_native_unavailable','tv1582_superseded_max_read_failed_stop');
}
function hook_journal(string $operation):array {
    global $f;hook_need($operation===MONITOR_TV1582_OPERATION,'fixture_op');
    return monitor_tv1582_child_evidence($f['child']);
}
function hook_read(string $path,int $limit=10000000):string {
    global $f;
    if($path==='/var/www/anytoour/data/channel-post-operations/'.MONITOR_TV1582_OPERATION.'/receipt.jsonl')return $f['child'];
    $name=basename($path);hook_need($path===getcwd().'/feed/'.$name&&in_array($name,NAMES,true),'fixture_bad_path');
    $f['reads']['local'][$name]=1+($f['reads']['local'][$name]??0);
    return $f['local'][$name];
}
function hook_get(string $url):string {
    global $f;$name=basename($url);
    hook_need($url==='https://app.anytoour.ru/feed/'.$name&&in_array($name,NAMES,true),'fixture_bad_url');
    $f['reads']['public'][$name]=1+($f['reads']['public'][$name]??0);
    return $f['public'][$name];
}
function monitor_tv1582_feed_before(string $name,string $raw):void {hook_need($raw==='before-'.$name,'fixture_old_xml_mismatch');}
function monitor_tv1582_telegram_before():void {global $f;$f['tg_preflight']++;}
function monitor_tv1582_original_manifest(array $row,array $child,$registry,int $now):string {
    hook_need($row['tourvisor_hotel_id']===1582&&!$child['complete']&&$registry instanceof ChannelPostRegistryService,'fixture_manifest');
    return 'fixture-only manifest';
}
function hook_snapshots(array $rows,DateTimeImmutable $today):array {
    global $f;$f['exports']++;
    hook_need(array_column($rows,'tourvisor_hotel_id')===[1582],'fixture_scope');
    $offer=['price'=>132270,'recordId'=>RECORD,'tourvisorHotelId'=>1582,'tourId'=>'fixture-tour','searchId'=>'14304471041',
        'departureDate'=>'2026-12-06','departureId'=>1,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB','nights'=>6,
        'roomType'=>'fixture room','mealId'=>7,'currentPriceVerified'=>false,'fullPackagePriceVerified'=>false,
        'availabilityVerified'=>false,'fuelIncluded'=>null,'source'=>'scheduled_monitor','priceKind'=>'listing_observation',
        'ageSecondsAtExport'=>60,'expiresAt'=>gmdate('c',CLOCK+300)];
    if(in_array($f['scenario'],['changed','changed_native_unavailable'],true))$offer['recordId']=str_repeat('1',64);
    if($f['scenario']==='stale')$offer['ageSecondsAtExport']=36*3600;
    if($f['scenario']==='changed_after_tg'&&$f['exports']===2)$offer['price']=132271;
    return [1582=>['format'=>'anytour-hotel-monitor-prices-v1','identityNamespace'=>'tourvisor','source'=>'scheduled_monitor',
        'observationWindowHours'=>36,'supplierRequests'=>0,'writes'=>0,'timeBasis'=>'database-relative; stored observation timezone is not asserted',
        'sourceUrl'=>'https://anytoour.ru/data/hotel-monitor-prices-read-v1.php','generatedAt'=>gmdate('c'),
        'scope'=>['tourvisorHotelIds'=>[1582],'departureId'=>1,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB',
            'nightsFrom'=>5,'nightsTo'=>14,'dateFrom'=>'2026-12-01','dateTo'=>'2026-12-31'],
        'item'=>['tourvisorHotelId'=>1582,'state'=>'observed','offers'=>[$offer]]]];
}
function hook_prepare_feed(array $journal,string $installed):array {
    global $f;$f['prepare']++;hook_need($journal['complete']&&$installed===hook_runtime(),'fixture_prep');
    $files=[];foreach(NAMES as $name){
        $after='after-'.$name;
        $files[]=['name'=>$name,'sha256'=>hash('sha256',$after),'bytes'=>strlen($after),'rows'=>1000,
            'expected_previous_sha256'=>hash('sha256','before-'.$name),'content_base64'=>base64_encode($after)];
    }
    return ['operation'=>monitor_hook_feed_operation(MONITOR_TV1582_OPERATION,gmdate('Ymd')),'files'=>$files];
}
function hook_child(string $source,array $headers,?array &$failure=null):array {
    global $f;
    if($source==='fixture editor'){
        hook_need($headers['APPROVED_TV1582_MAX_RECOVERY']===true&&$headers['APPROVED_UPDATE_OPERATION']===MONITOR_TV1582_OPERATION
            &&$headers['APPROVED_MANIFEST_SHA256']===hash('sha256','fixture-only manifest')
            &&base64_decode($headers['MANIFEST_BASE64'],true)==='fixture-only manifest'
            &&isset($headers['APPROVED_TV1582_FRESH_SNAPSHOT_B64']),'fixture_editor_identity');
        $f['editor']++;$f['child']=$f['scenario']==='uncertain'?'fixture tg unknown':CHILD_DONE;
    }else{
        hook_need($source==='fixture writer','fixture_wrong_child');
        $raw=base64_decode($headers['PUBLIC_STATIC_FEED_INPUT_B64'],true);
        hook_need(hash('sha256',$raw)===$headers['PUBLIC_STATIC_FEED_INPUT_SHA256'],'fixture_feed_digest');
        $input=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        hook_need($input['operation']===$headers['PUBLIC_STATIC_FEED_OPERATION']&&array_column($input['files'],'name')===NAMES,'fixture_feed_identity');
        $f['writer']++;
        foreach($input['files'] as $file){
            $name=$file['name'];$f['local'][$name]=base64_decode($file['content_base64'],true);
            if($f['scenario']!=='public_lags')$f['public'][$name]=$f['local'][$name];
        }
    }
    return ['ok'=>true];
}
define(__NAMESPACE__.'\HOOK_ROSTER_GZIP_B64',base64_encode(gzencode(json_encode(['rows'=>[['tourvisor_hotel_id'=>1582]]]))));
define(__NAMESPACE__.'\HOOK_EDITOR_B64',base64_encode('fixture editor'));
define(__NAMESPACE__.'\HOOK_WRITER_B64',base64_encode('fixture writer'));

function initial(string $scenario):array {
    global $f;
    $xml=[];foreach(NAMES as $name)$xml[$name]='before-'.$name;
    $f=['scenario'=>$scenario,'child'=>CHILD_BEFORE,'editor'=>0,'writer'=>0,'prepare'=>0,'exports'=>0,'tg_preflight'=>0,
        'local'=>$xml,'public'=>$xml,'reads'=>[]];
    $original=strtotime('2026-12-01T02:00:46Z');
    $state=['schema'=>1,'completed'=>[42=>['original'=>true]],'pending'=>['phase'=>'post_started','operation'=>MONITOR_TV1582_OPERATION,
        'tourvisor_hotel_id'=>1582,'child_failure'=>['exit_code'=>2,'error'=>'max_read_failed']],
        'nightly_cycle'=>monitor_hook_nightly_gate([],$original+60,gmdate('c',$original),MONITOR_TV1582_RUN)['cycle']];
    $lock=tmpfile();hook_need(flock($lock,LOCK_EX|LOCK_NB),'fixture_lock');
    hook_append($lock,$state);
    $history=['state'=>$state,'attempted_runs'=>['run:'.MONITOR_TV1582_RUN=>true],'trailing_blank_lines'=>0,
        'tv1582'=>monitor_tv1582_start_history($state)];
    // The production global hash is covered by dedicated history fixtures; use only this file's cursor here.
    $history['tv1582']['offset']=ftell($lock);
    return [$state,$lock,$history,['updated_pairs'=>0,'scanned_pairs'=>0]];
}
function appended_states($lock):array {
    rewind($lock);$lines=explode("\n",rtrim(stream_get_contents($lock),"\n"));return array_map(static fn($l)=>json_decode($l,true,64,JSON_THROW_ON_ERROR),$lines);
}
function stopped(callable $call,string $reason):void {
    try{$call();}catch(Throwable $e){hook_need($e->getMessage()===$reason,'expected '.$reason.' got '.$e->getMessage());return;}
    throw new RuntimeException('expected stop '.$reason);
}

$root=sys_get_temp_dir().'/tv1582-continuation-'.bin2hex(random_bytes(8));
mkdir($root,0700);mkdir($root.'/services',0700);
file_put_contents($root.'/config.php','<?php // Inert test config.');
file_put_contents($root.'/services/ChannelPostRuntime.php','<?php // Inert test runtime.');
try{
    [$state,$lock,$history,$out]=initial('ok');
    $admission=ordinary_admission($state,$lock,$history,$out);
    $states=appended_states($lock);
    hook_need($admission['due']===true && $state['nightly_cycle']['collector_run_id']===CURRENT_RUN && $state['nightly_cycle']['state']==='started','fixture_new_cycle');
    hook_need(count($states)===5 && $states[1]['pending']['phase']==='feed_started' && $states[2]['pending']===null
        && $states[3]['nightly_cycle']['state']==='interrupted_reconciled' && $states[3]['nightly_cycle']['collector_run_id']===MONITOR_TV1582_RUN,'fixture_history');
    hook_need($f['editor']===1 && $f['writer']===1 && $f['prepare']===1 && $f['exports']===2 && $f['tg_preflight']===1,'fixture_effect_count');
    foreach(NAMES as $name)foreach(['local','public'] as $surface)hook_need($f['reads'][$surface][$name]===3,'fixture_independent_readback_missing');
    hook_need($out['updated_pairs']===0 && $out['scanned_pairs']===0 && $out['reconciled_prior_collector']['recovered_pairs']===1
        && $out['reconciled_prior_collector']['max_edit_attempts']===0 && $state['completed'][42]===['original'=>true],'fixture_counter_ownership');
    fclose($lock);

    [$state,$lock,$history,$out]=initial('public_lags');
    stopped(function()use(&$state,$lock,$history,&$out){ordinary_admission($state,$lock,$history,$out);},'hook_public_feed_readback_pending');
    $history=monitor_tv1582_history_after($lock,$history);
    hook_need(monitor_tv1582_history_stage($history)==='feed_started' && $f['writer']===1,'fixture_resume_stage');
    $f['public']=$f['local'];$f['reads']=[];
    ordinary_admission($state,$lock,$history,$out);
    hook_need($f['editor']===1 && $f['writer']===1 && $f['prepare']===1 && count(appended_states($lock))===5,'fixture_replayed_write');
    foreach(NAMES as $name)foreach(['local','public'] as $surface)hook_need($f['reads'][$surface][$name]===2,'fixture_resumed_readback_missing');
    fclose($lock);

    [$state,$lock,$history,$out]=initial('changed');
    $originalPending=$state['pending'];
    $admission=ordinary_admission($state,$lock,$history,$out);
    $states=appended_states($lock);
    hook_need($admission['due']===true && count($states)===3 && $states[1]['nightly_cycle']['state']==='interrupted_superseded'
        && $state['tv1582_hold']['pending']===$originalPending && $state['pending']===null
        && $state['nightly_cycle']['collector_run_id']===CURRENT_RUN && !isset($state['completed'][1582]),'fixture_superseded_hold');
    hook_need($f['native_reads']===1 && $f['editor']===0 && $f['writer']===0 && $out['updated_pairs']===0,'fixture_superseded_effects');
    fclose($lock);

    foreach(['changed_native_unavailable'=>'tv1582_superseded_max_read_failed_stop','stale'=>'monitor_price_expired','changed_after_tg'=>'tv1582_latest_minimum_changed_stop',
        'uncertain'=>'tv1582_tg_outcome_unresolved_stop'] as $scenario=>$reason){
        [$state,$lock,$history,$out]=initial($scenario);
        stopped(function()use(&$state,$lock,$history,&$out){ordinary_admission($state,$lock,$history,$out);},$reason);
        hook_need($f['writer']===0 && $f['editor']===(in_array($scenario,['uncertain','changed_after_tg'],true)?1:0)
            && count(appended_states($lock))===1 && !isset($out['reconciled_prior_collector']),'fixture_wrote_after_stop');
        if($scenario==='uncertain'){
            stopped(function()use(&$state,$lock,$history,&$out){ordinary_admission($state,$lock,$history,$out);},$reason);
            hook_need($f['editor']===1 && $f['writer']===0,'fixture_uncertain_tg_replayed');
        }
        fclose($lock);
    }
}finally{
    unlink($root.'/config.php');unlink($root.'/services/ChannelPostRuntime.php');rmdir($root.'/services');rmdir($root);
}
echo "TV1582 continuation: 7 scenarios passed (isolated children, provider, saved export, application and XML)\n";

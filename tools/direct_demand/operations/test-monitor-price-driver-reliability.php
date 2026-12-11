<?php
declare(strict_types=1);
namespace MonitorDriverReliabilityFixture;

use DateTimeImmutable;
use RuntimeException;
use Throwable;

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/monitor-price-hook-contract.php';
// Exercise source-extracted driver functions/blocks. Never include its main,
// application config, transport, child process, database or production paths.
$driver=(string)file_get_contents(__DIR__.'/monitor-price-after-collection.php');
$editor=(string)file_get_contents(__DIR__.'/update-commercial-price-20261104-remaining1.php');
$inspector=(string)file_get_contents(__DIR__.'/inspect-monitor-price-pending-20261116.php');
$contract=(string)file_get_contents(__DIR__.'/monitor-price-hook-contract.php');
$cases=0;$fixture=[];
function check(bool $ok,string $name):void { global $cases;if(!$ok)throw new RuntimeException($name);$cases++; }
function reject(callable $call,string $reason):void {
    $actual=null;try{$call();}catch(Throwable $e){$actual=$e->getMessage();}
    check($actual===$reason,'expected_'.$reason.'_got_'.($actual??'success'));
}
function source_function(string $source,string $name):string {
    check(preg_match('/^function '.preg_quote($name,'/').'\(/m',$source,$match,PREG_OFFSET_CAPTURE)===1,'function_missing_'.$name);
    $tokens=token_get_all('<?php '.substr($source,$match[0][1]));$body='';$depth=0;$opened=false;
    foreach(array_slice($tokens,1) as $token){
        $text=is_array($token)?$token[1]:$token;$body.=$text;
        if($token==='{'||(is_array($token)&&in_array($token[0],[T_CURLY_OPEN,T_DOLLAR_OPEN_CURLY_BRACES],true))){$depth++;$opened=true;}
        elseif($token==='}'&&--$depth===0&&$opened)return $body;
    }
    throw new RuntimeException('function_unclosed_'.$name);
}
function source_between(string $source,string $start,string $end):string {
    check(substr_count($source,$start)===1,'block_start_not_unique');
    $from=strpos($source,$start);$to=strpos($source,$end,$from+strlen($start));
    check($to!==false,'block_end_missing');return substr($source,$from,$to-$from);
}
function define_source(string $source):void {
    eval('namespace '.__NAMESPACE__.'; use DateTimeImmutable; use RuntimeException; use Throwable; '.$source);
}
function monitor_price_require(bool $ok,string $reason):void { if(!$ok)throw new RuntimeException($reason); }
function v2_hmp_request(array $request,string $today):array {
    check($request['dateFrom']>$today && $request['dateFrom']<=$request['dateTo'],'retained_source_requires_a_future_departure');
    return $request;
}
function reset_fixture(array $replies=[]):void {
    global $fixture;
    $stat=['dev'=>1,'ino'=>2,'size'=>123,'mtime'=>5,'ctime'=>6];
    $fixture=['replies'=>$replies,'events'=>[],'appends'=>[],'fstat_calls'=>0,'lstat_calls'=>0,
        'opened'=>$stat,'after'=>$stat,'named'=>$stat,'named_after'=>$stat,'clock'=>1000,'ticks'=>0,'reads'=>[],
        'history'=>['state'=>['schema'=>1,'pending'=>null,'completed'=>[7=>['operation'=>'retained']]],
            'attempted_runs'=>['run:123'=>true],'pin'=>['sha256'=>str_repeat('e',64),'bytes'=>123,'lines'=>2],'trailing_blank_lines'=>0]];
}
// These namespace doubles are the only I/O boundaries used by extracted code.
function exec(string $command,?array &$output=null,?int &$status=null):string|false {
    global $fixture;$fixture['events'][]='git:'.$command;
    check(str_starts_with($command,'GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false -c core.untrackedCache=false '),'git_read_not_readonly');
    $reply=array_shift($fixture['replies']);check(is_array($reply),'unexpected_git_execution');
    check(str_contains($command,$reply['command']),'unexpected_git_command');
    $output=$reply['lines'];$status=$reply['status'];return $output?end($output):'';
}
function fopen(string $path,string $mode){
    global $fixture;check($path==='fixture://journal','unexpected_file_open');
    $fixture['events'][]='open:'.$mode;return \fopen('php://temp','w+b');
}
function flock($handle,int $mode):bool { global $fixture;$fixture['events'][]='lock:'.$mode;return true; }
function fclose($handle):bool { global $fixture;$fixture['events'][]='close';return \fclose($handle); }
function is_link(string $path):bool { return false; }
function clearstatcache(bool $clear=false,string $path=''):void {}
function fstat($handle):array { global $fixture;return ++$fixture['fstat_calls']===1?$fixture['opened']:$fixture['after']; }
function lstat(string $path):array { global $fixture;return ++$fixture['lstat_calls']===1?$fixture['named']:$fixture['named_after']; }
function time():int { global $fixture;return $fixture['clock']; }
function sleep(int $seconds):int { global $fixture;$fixture['clock']+=$seconds;return 0; }
function hrtime(bool $number=false):int|array { global $fixture;return ++$fixture['ticks']*1000000; }
function monitor_hook_read_history($handle):array { global $fixture;$fixture['events'][]='history';return $fixture['history']; }
function hook_append($handle,array $state):void { global $fixture;$fixture['events'][]='append';$fixture['appends'][]=$state; }
function hook_snapshots(array $rows,DateTimeImmutable $today,?callable $callback=null,bool $deferUnavailable=false):array {
    global $fixture;$ids=array_column($rows,'tourvisor_hotel_id');$fixture['reads'][]=$ids;$read=count($fixture['reads']);
    $fixture['events'][]='source:'.$ids[0];
    $fixture['clock']+=$fixture['read_advance'][$read]??0;
    if (isset($fixture['read_error'][$read])) throw new RuntimeException($fixture['read_error'][$read]);
    $snapshots=array_fill_keys($ids,['read'=>$read]);
    foreach ($fixture['unavailable']??[] as $id) {
        if (array_key_exists($id,$snapshots)) {
            check($deferUnavailable,'unavailable_source_outside_native');
            $snapshots[$id]=null;
        }
    }
    return $snapshots;
}
function hook_journal(string $operation):array {
    global $fixture;
    return $fixture['attempt_journals'][$operation]??['operation'=>$operation,'complete'=>true];
}
function hook_attempt_readback(array $artifact,string $operation,?int $deadline):array {
    global $fixture;
    $fixture['events'][]='readback:'.$operation;
    return $fixture['attempt_readback'];
}
function hook_get(string $url,int $max=4000000,int $timeout=40):string {
    global $fixture;
    check($url==='https://app.anytoour.ru/feed/hotel-posts-all.xml'&&$max===4000000,'unexpected_fixture_public_read');
    $fixture['public_timeouts'][]=$timeout;
    $body=array_shift($fixture['public_responses']);
    if($body===null){$fixture['clock']+=$timeout;throw new RuntimeException('hook_http_read_failed');}
    return $body;
}
function monitor_hook_apply_abandonment(array $state,array $journal):?array { return null; }
function hook_prepare_feed(array $journal,string $installed):array {
    return ['operation'=>'fixture-feed','files'=>[['name'=>'fixture.xml','sha256'=>str_repeat('b',64),'bytes'=>1,'rows'=>1,'expected_previous_sha256'=>str_repeat('c',64)]]];
}
function hook_child(string $source,array $constants,?array &$failure=null):array {
    check($source==='fixture-writer','unexpected_child_source');
    $failure=['exit_code'=>2,'error'=>'fixture_failure'];throw new RuntimeException('hook_child_failed_read_original_journal');
}

$pins=[];foreach(range(1,23) as $id)$pins['fixture-'.$id.'.php']=sha1('fixture-'.$id);
define(__NAMESPACE__.'\HOOK_ACCEPTED_BASE',str_repeat('a',40));
define(__NAMESPACE__.'\HOOK_RUNTIME_PINS_B64',base64_encode(json_encode($pins,JSON_THROW_ON_ERROR)));
define(__NAMESPACE__.'\HOOK_WRITER_B64',base64_encode('fixture-writer'));
foreach(['hook_need','hook_git','hook_runtime','hook_measure','hook_phase_metrics','hook_finish_feed','hook_verify_public_feed'] as $name)define_source(source_function($driver,$name));
foreach(['need','read_git'] as $name)define_source(source_function($inspector,$name));
define_source(source_function($editor,'monitorEditorVerifyPublishingSurface'));
foreach(['monitor_hook_order','monitor_hook_can_start_pair','monitor_hook_snapshot_refresh_due'] as $name)define_source(source_function($contract,$name));
function runtime_replies(string $head):array {
    global $pins;
    return [['command'=>"'rev-parse' 'HEAD'",'lines'=>[$head],'status'=>0],
        ['command'=>"'status' '--porcelain' '--untracked-files=no'",'lines'=>[],'status'=>0],
        ['command'=>"'merge-base' '--is-ancestor'",'lines'=>[],'status'=>0],
        ['command'=>"'hash-object' '--'",'lines'=>array_values($pins),'status'=>0]];
}
// Public retry can reconcile a transient timeout. It never invokes a write or
// accepts a different hash, and the original writer's cutoff stays binding.
$feedUrl='https://app.anytoour.ru/feed/hotel-posts-all.xml';
$feedHash=hash('sha256','confirmed bytes');
reset_fixture();$fixture['public_responses']=[null,'confirmed bytes'];
hook_verify_public_feed($feedUrl,$feedHash,1060);
check($fixture['public_timeouts']===[12,12]&&time()===1013,'transient_public_read_not_retried');
reset_fixture();$fixture['public_responses']=['different bytes','confirmed bytes'];
reject(fn()=>hook_verify_public_feed($feedUrl,$feedHash,1060),'hook_public_feed_readback_pending');
check($fixture['public_timeouts']===[12],'mismatched_public_hash_retried');
reset_fixture();$fixture['public_responses']=[null,'confirmed bytes'];
reject(fn()=>hook_verify_public_feed($feedUrl,$feedHash,1004),'hook_public_feed_readback_pending');
check($fixture['public_timeouts']===[3]&&time()===1003,'public_read_crossed_writer_cutoff');
reset_fixture();$fixture['public_responses']=[null,null,null,'confirmed bytes'];
reject(fn()=>hook_verify_public_feed($feedUrl,$feedHash,1060),'hook_public_feed_readback_pending');
check($fixture['public_timeouts']===[12,12,12]&&time()===1039,'public_read_exceeded_three_attempts');

// Git failure with empty output cannot become a clean runtime. Batch comparison
// must retain all 23 pins in their original order and propagate process errors.
$head=str_repeat('d',40);reset_fixture(runtime_replies($head));
check(hook_runtime()===$head&&$fixture['replies']===[],'runtime_success_changed');
check(str_contains(end($fixture['events']),"'fixture-1.php'")&&str_contains(end($fixture['events']),"'fixture-23.php'"),'pin_arguments_missing');
foreach(['empty_failure','dirty','ancestor','hash_failure','hash_missing','hash_reordered','hash_changed'] as $bad){
    $replies=runtime_replies($head);$reason='hook_publishing_surface_changed';
    if($bad==='empty_failure'){$replies[1]['status']=128;$reason='hook_runtime_git_failed';}
    if($bad==='dirty'){$replies[1]['lines']=[' M tracked.php'];$reason='hook_runtime_changed';}
    if($bad==='ancestor'){$replies[2]['status']=1;$reason='hook_runtime_not_accepted_descendant';}
    if($bad==='hash_failure'){$replies[3]['status']=128;$replies[3]['lines']=[];}
    if($bad==='hash_missing')array_pop($replies[3]['lines']);
    if($bad==='hash_reordered')$replies[3]['lines']=array_reverse($replies[3]['lines']);
    if($bad==='hash_changed')$replies[3]['lines'][0]=str_repeat('0',40);
    reset_fixture($replies);reject(fn()=>hook_runtime(),$reason);
}

// Every editor invocation still verifies its whole installed surface before
// loading the application. No pin or earlier editor proof is reused.
$editorCall=strpos($editor,'    monitorEditorVerifyPublishingSurface($accepted);');
check($editorCall!==false&&$editorCall<strpos($editor,"require getcwd().'/config.php';"),'editor_pin_check_moved_past_config');
reset_fixture([['command'=>'hash-object --','lines'=>array_values($pins),'status'=>0]]);
monitorEditorVerifyPublishingSurface($pins);
check(count($fixture['events'])===1&&$fixture['replies']===[],'editor_hash_read_not_batched');
check(str_contains($fixture['events'][0],implode(' ',array_map('escapeshellarg',array_keys($pins)))),'editor_pin_arguments_changed');
foreach(['failed','missing','reordered','changed','extra'] as $bad){
    $lines=array_values($pins);$status=0;
    if($bad==='failed')$status=128;
    if($bad==='missing')array_pop($lines);
    if($bad==='reordered')$lines=array_reverse($lines);
    if($bad==='changed')$lines[0]=str_repeat('0',40);
    if($bad==='extra')$lines[]=str_repeat('0',40);
    $fixture['replies']=[['command'=>'hash-object --','lines'=>$lines,'status'=>$status]];
    reject(fn()=>monitorEditorVerifyPublishingSurface($pins),'publishing_surface_changed');
}

// Run the real lock/history/init block, with only a memory stream and finite stat
// records. In particular, a post-lock source change must precede every append.
$initial=source_between($driver,'    $installed=hook_measure(',"\n    \$private=");
$history=source_between($driver,"    \$history=['state'=>null",'    if(!$inspect)hook_reconcile_channel_preflight');
define_source('function run_history_fixture(bool $inspect=false,bool $existed=true,bool $nightly=false):array { $out=[];$path="fixture://journal";$lock=null;$native=false;try {'
    .$initial.$history.'return ["state"=>$state,"history"=>$history,"out"=>$out];}finally{if(is_resource($lock))\\fclose($lock);}}');
reset_fixture(array_merge(runtime_replies($head),runtime_replies($head)));
$saved=$fixture['history'];$result=run_history_fixture();
check($result['history']===$saved&&$result['state']===$saved['state']&&$result['out']['journal_read']===$saved['pin'],'history_projection_changed');
check($fixture['appends']===[],'existing_history_appended');
$gitEvents=array_keys(array_filter($fixture['events'],static fn(string $event)=>str_starts_with($event,'git:')));
$lockedAt=array_search('lock:'.(LOCK_EX|LOCK_NB),$fixture['events'],true);$readAt=array_search('history',$fixture['events'],true);
check(count($gitEvents)===8&&is_int($lockedAt)&&is_int($readAt)&&$gitEvents[3]<$lockedAt
    &&$lockedAt<$gitEvents[4]&&$gitEvents[7]<$readAt,'runtime_recheck_not_between_lock_and_history');
check($result['out']['timings_ms']===['runtime_validation'=>2,'journal_read'=>1],'stage_timings_not_accumulated');
reset_fixture(array_merge(runtime_replies($head),runtime_replies(str_repeat('f',40))));
reject(fn()=>run_history_fixture(),'hook_runtime_changed');
check(!in_array('history',$fixture['events'],true)&&$fixture['appends']===[],'source_change_reached_history_or_append');
reset_fixture(array_merge(runtime_replies($head),runtime_replies($head)));$fixture['named']['ino']=99;
reject(fn()=>run_history_fixture(),'hook_journal_identity_changed_stop');
check(!in_array('history',$fixture['events'],true)&&$fixture['appends']===[],'wrong_inode_reached_history_or_append');
reset_fixture(array_merge(runtime_replies($head),runtime_replies($head)));$fixture['after']['size']++;
reject(fn()=>run_history_fixture(),'hook_journal_changed_stop');check($fixture['appends']===[],'changed_journal_appended');
reset_fixture(array_merge(runtime_replies($head),runtime_replies($head)));
$fixture['history']=['state'=>null,'attempted_runs'=>[],'pin'=>['sha256'=>hash('sha256',''),'bytes'=>0,'lines'=>0],'trailing_blank_lines'=>0];
$result=run_history_fixture(false,false);
check(count($fixture['appends'])===1&&end($fixture['events'])==='append','new_state_not_appended_after_checks');
reset_fixture(array_merge(runtime_replies($head),runtime_replies($head)));run_history_fixture(true);
check(in_array('open:rb',$fixture['events'],true)&&in_array('lock:'.(LOCK_SH|LOCK_NB),$fixture['events'],true)
    &&in_array('close',$fixture['events'],true)&&$fixture['appends']===[],'inspection_lock_or_readonly_changed');
reset_fixture(array_merge(runtime_replies($head),runtime_replies($head)));$fixture['history']['trailing_blank_lines']=1;
reject(fn()=>run_history_fixture(),'hook_journal_trailing_blank_stop');check($fixture['appends']===[],'trailing_blank_history_appended');
reset_fixture(array_merge(runtime_replies($head),runtime_replies($head)));$fixture['history']['trailing_blank_lines']=1;
run_history_fixture(true);check($fixture['appends']===[],'trailing_blank_inspection_wrote');

// The same pending history permits collection mode to inspect its state under lock.
foreach ([false,true] as $nightly) {
    reset_fixture(array_merge(runtime_replies($head),runtime_replies($head)));
    $fixture['history']['state']['nightly_cycle']=['collector_run_id'=>MONITOR_TV1582_RUN,'state'=>'started'];
    if ($nightly) {
        $result=run_history_fixture(false,true,true);
        check($result['state']===$fixture['history']['state'],'scheduled_history_changed_before_reconciliation');
    } else {
        reject(fn()=>run_history_fixture(),'tv1582_regular_collector_required');
    }
    check($fixture['appends']===[],'tv1582_history_gate_appended');
}

// Inspector's actual runtime projection distinguishes failed Git from clean and
// refuses a HEAD change within the observation, without config or app loading.
$runtime=source_between($inspector,"    \$out['runtime']=['head'=>null",'    $out[\'ok\'] = true;');
define_source('function run_inspector_fixture():array {$out=[];try {'.$runtime.'}catch(Throwable $e){$out["error"]=$e->getMessage();}return $out;}');
foreach(['stable','status_failed','head_changed'] as $mode){
    $replies=[['command'=>"'rev-parse' 'HEAD'",'lines'=>[$head],'status'=>0],
        ['command'=>"'status' '--porcelain' '--untracked-files=no'",'lines'=>[],'status'=>$mode==='status_failed'?128:0],
        ['command'=>"'rev-parse' 'HEAD'",'lines'=>[$mode==='head_changed'?str_repeat('f',40):$head],'status'=>0]];
    reset_fixture($replies);$result=run_inspector_fixture();
    if($mode==='stable')check($result['runtime']===['head'=>$head,'tracked_clean'=>true,'git_checked'=>true],'inspector_stable_rejected');
    else check($result['runtime']===['head'=>null,'tracked_clean'=>null,'git_checked'=>false]
        &&$result['error']===($mode==='status_failed'?'runtime_git_failed':'runtime_head_changed'),'inspector_failure_became_clean');
}

// Run the actual foreach/refresh prefix over an initially sparse-key roster.
// The production ordering function reindexes it; refresh must include current.
$reserve=source_between($driver,'    // Keep at least 90 seconds', "\n    \$snapshotsFetchedAt=time();");
$initialRead=source_between($driver,"\n    \$snapshotsFetchedAt=time();",'    foreach($roster as');
$scanMarker="        \$out['scanned_pairs']++;";
$loop=source_between($driver,'    foreach($roster as',$scanMarker).$scanMarker;
define_source('function run_refresh_fixture(int $admitUntil):array {global $fixture;
    $roster=monitor_hook_order([9=>["tourvisor_hotel_id"=>30],7=>["tourvisor_hotel_id"=>10],42=>["tourvisor_hotel_id"=>20]],[]);
    $native=false;$inspect=false;$nightly=true;$policy=["admit_until"=>$admitUntil,"pair_limit"=>100];$today=new DateTimeImmutable("@0");
    $out=["updated_pairs"=>0,"scanned_pairs"=>0];$processed=[];'.$reserve.$initialRead.$loop.'
        $tv=$row["tourvisor_hotel_id"];check(isset($snapshots[$tv]),"current_snapshot_omitted");
        $processed[$tv]=$snapshots[$tv]["read"];$fixture["clock"]+=700;
    }return ["out"=>$out,"processed"=>$processed];}');
reset_fixture();$result=run_refresh_fixture(4000);
check($fixture['reads']===[[10,20,30],[20,30],[30]],'refresh_revisited_prefix_or_omitted_current');
check($result['processed']===[10=>1,20=>2,30=>3]&&$result['out']['snapshot_reads']===3&&$result['out']['scanned_pairs']===3,'refresh_processed_wrong_snapshot');
reset_fixture();$fixture['read_advance'][2]=400;$result=run_refresh_fixture(2000);
check($fixture['reads']===[[10,20,30],[20,30]]&&$result['processed']===[10=>1]
    &&$result['out']['scanned_pairs']===1&&$result['out']['bounded_pass_stopped']===true,'refresh_overran_budget_or_counted_unscanned_current');

// Drive the native read/hold prefix and its actual cycle terminal using independent
// completed-pair journal fixtures. No post editor or external source is invoked.
$nativeLoop=source_between($driver,'    foreach($roster as','            $snapshot=$snapshots[$tv];');
$terminal=source_between($driver,"    if(\$nightly){\n        \$state['nightly_cycle']['state']=", "    if (\$native) {\n        // The original primary cycle");
define_source('function run_native_batch_fixture(int $count,int $admitUntil,array $held=[]):array {global $fixture;
    $native=true;$nightly=true;$inspect=false;$startedAt=time();$lock=null;$today=new DateTimeImmutable("@0");
    $roster=array_map(static fn(int $id):array=>["tourvisor_hotel_id"=>$id],range(1,$count));
    foreach(array_keys($held) as $id)$roster[]=["tourvisor_hotel_id"=>$id];
    $policy=["admit_until"=>$admitUntil,"pair_limit"=>100];$out=["updated_pairs"=>0,"unchanged_pairs"=>0,"eligible_pairs"=>0,"held_pairs"=>0,"scanned_pairs"=>0,"deferred"=>[]];
    $state=["pending"=>null,"completed"=>[],"nightly_cycle"=>["state"=>"started"]];
    foreach($held as $id=>$hold)$state["tv".$id."_hold"]=$hold;'.$reserve.$initialRead.$nativeLoop.'
            $fixture["events"][]="complete:".$tv;$state["completed"][$tv]=["operation"=>"original-".$tv];$out["updated_pairs"]++;
            hook_append($lock,$state);$fixture["clock"]+=$fixture["after_pair"][$tv]??0;
        }catch(Throwable $e){throw $e;}
    }'.$terminal.'return compact("state","out","policy","promotedCutoff");}');
$promoted=source_between($driver,"    if (\$native) {\n        // The original primary cycle", "    \$out['ok']=true;\$out['installed_sha']");
function hook_native_promoted($lock,string $root,string $installed,\Closure $checkWindow,array &$out):void {
    global $fixture;
    check(end($fixture['appends'])['nightly_cycle']['state']==='budget_exhausted','promoted_before_primary_terminal');
    $checkWindow();
    $fixture['events'][]='promoted';
}
define_source('function run_promoted_reserve_fixture(array $input):array {
    ["state"=>$state,"out"=>$out,"policy"=>$policy,"promotedCutoff"=>$promotedCutoff]=$input;
    $native=true;
    $lock=null;$root="fixture";$installed="fixture";
    $checkWindow=static function ():void {};
    '.$promoted.'return $out;}');
// Isolate the scan counter from the separately tested original TV630 child proof.
function monitor_hook_tv630_original_child(array $child):bool {
    return $child===['operation'=>monitor_hook_tv630_proof()['operation'],'fixture_checked'=>true];
}
reset_fixture();
$holds=[630=>monitor_hook_tv630_proof(),1582=>['operation'=>MONITOR_TV1582_OPERATION]];
$op=$holds[630]['operation'];
$fixture['attempt_journals'][$op]=['operation'=>$op,'fixture_checked'=>true];
$heldResult=run_native_batch_fixture(10,2000,$holds);
check($heldResult['out']['held_pairs']===2&&$heldResult['out']['held_ids']===[630,1582]
    &&$heldResult['out']['updated_pairs']===10&&$heldResult['state']['nightly_cycle']['held_pairs']===2,'changed_persistent_holds');
reset_fixture();$fixture['unavailable']=range(26,30);$result=run_native_batch_fixture(51,2000);
check($fixture['reads']===[range(1,25),range(26,50),[51]],'native_batch_changed_order_or_size');
check(array_search('complete:25',$fixture['events'],true)<array_search('source:26',$fixture['events'],true),'native_first_pairs_waited_for_second_source_batch');
check($result['out']['updated_pairs']===46 && $result['out']['source_unread_ids']===range(26,30)
    && array_column($result['out']['deferred'],'tourvisor_hotel_id')===range(26,30),'native_source_unread_ids_or_completed_count_wrong');
$expected=array_values(array_diff(range(1,51),range(26,30)));
check(array_keys($result['state']['completed'])===$expected && $result['state']['pending']===null
    && $result['state']['nightly_cycle']['source_unread_ids']===range(26,30) && end($fixture['appends'])===$result['state'],
    'later_source_failure_lost_confirmed_independent_operations');
reset_fixture();$fixture['read_advance'][2]=1000;$result=run_native_batch_fixture(51,2000);
check($fixture['reads']===[range(1,25),range(26,50)] && array_keys($result['state']['completed'])===range(1,25)
    && $result['out']['scanned_pairs']===25 && $result['state']['nightly_cycle']['state']==='budget_exhausted',
    'native_read_crossing_deadline_admitted_more_pairs');
reset_fixture();$result=run_native_batch_fixture(51,1000);
check($fixture['reads']===[] && $result['out']['updated_pairs']===0 && $result['out']['scanned_pairs']===0,'already_expired_window_read_source');
reset_fixture();$fixture['after_pair']=[1=>215];
$result=run_native_batch_fixture(51,1300);
check(array_keys($result['state']['completed'])===[1] && $result['out']['scanned_pairs']===1
    && $result['out']['promoted_reserved_seconds']===90 && $result['state']['nightly_cycle']['remaining_unscanned_pairs']===50,
    'primary_backlog_consumed_promoted_reserve_or_lost_confirmed_progress');
$delivery=run_promoted_reserve_fixture($result);
check(end($fixture['events'])==='promoted' && $delivery['primary_yielded_for_promoted']===true
    && $delivery['primary_cycle_completed']===false,'reserved_time_did_not_reach_promoted_writer');
$result['out']['admission_stop_reason']='hook_native_permit_changed_stop';
check(!isset(run_promoted_reserve_fixture($result)['primary_yielded_for_promoted']),
    'revoked_permit_admitted_promoted_writer');
unset($result['out']['admission_stop_reason']);
$result['out']['primary_stopped_for_feed_flush']=true;
$fixture['clock']=1200;
check(run_promoted_reserve_fixture($result)['primary_yielded_for_promoted']===true,
    'early_final_flush_left_promoted_reserve_unused');
unset($result['out']['primary_stopped_for_feed_flush']);
$fixture['clock']=1270;
check(!isset(run_promoted_reserve_fixture($result)['primary_yielded_for_promoted']),
    'promoted_admitted_without_time_left');
reset_fixture();$fixture['after_pair']=[1=>301];
$result=run_native_batch_fixture(51,1300);
check(!isset(run_promoted_reserve_fixture($result)['primary_yielded_for_promoted']),
    'inflight_pair_crossing_full_cutoff_admitted_promoted_writer');
reset_fixture();$fixture['after_pair']=[1=>150];
$result=run_native_batch_fixture(51,1179);
check($result['out']['promoted_reserved_seconds']===0 && array_key_exists(2,$result['state']['completed']),
    'short_handoff_removed_primary_time');
reset_fixture();$fixture['read_error'][2]='hook_native_deadline_elapsed';$result=run_native_batch_fixture(51,2000);
check(array_keys($result['state']['completed'])===range(1,25) && $result['state']['nightly_cycle']['state']==='budget_exhausted',
    'deadline_during_transport_retry_lost_completed_pairs');
reset_fixture();$fixture['after_pair'][1]=601;$result=run_native_batch_fixture(27,3000);
check($fixture['reads']===[range(1,25),range(2,26),[27]] && $result['out']['updated_pairs']===27,
    'native_expired_snapshot_reused_or_revisited_finished_pair');

// A real hook_finish_feed failure path tests the new timing closure's reference
// capture: the child failure must remain pending and recorded, never completed.
reset_fixture();$out=[];$state=['pending'=>['operation'=>'fixture-post','tourvisor_hotel_id'=>7,'phase'=>'post_started'],'completed'=>[]];
reject(function()use(&$state,&$out,$head){hook_finish_feed($state,null,$head,$out);},'hook_child_failed_read_original_journal');
check(($state['pending']['child_failure']??null)===['exit_code'=>2,'error'=>'fixture_failure']&&$state['completed']===[],'timing_closure_lost_child_failure');
check(count($fixture['appends'])===2&&end($fixture['appends'])===$state,'feed_failure_not_journaled');
check(($out['timings_ms']['feed_prepare']??null)===1&&($out['timings_ms']['feed_write']??null)===1
    &&!isset($out['timings_ms']['feed_readback']),'failed_stage_timing_lost_or_readback_started');
// The two production sites define overlapping constants. Exercise the exact
// native entry function with inert site roots and an in-memory lock owner.
$native=source_function($driver,'hook_native_receipt');
$dbRoot=sys_get_temp_dir().'/price-db-order-'.bin2hex(random_bytes(8));
mkdir($dbRoot,0700);mkdir($dbRoot.'/app',0700);mkdir($dbRoot.'/app/services',0700);mkdir($dbRoot.'/private',0700);
$cwd=getcwd();$ns='PriceNativeDatabaseOrderFixture';
$prefix='namespace '.$ns.'; ';
$put=static fn(string $name,string $code)=>file_put_contents($dbRoot.'/'.$name,'<?php '.$prefix.$code);
$put('app/config.php', <<<'CODE'
$GLOBALS['orderEvents'][]='app_config';
if(!defined('FIXTURE_PRICE_REGISTRY_OWNER'))define('FIXTURE_PRICE_REGISTRY_OWNER','app');
CODE);
$put('app/services/ChannelPostRuntime.php', <<<'CODE'
class ConversationDb {
    public static function connection():void {
        $GLOBALS['orderEvents'][]='registry';
        if(FIXTURE_PRICE_REGISTRY_OWNER!=='app')throw new \PDOException('fixture wrong account');
    }
}
CODE);
$put('data.php', <<<'CODE'
$GLOBALS['orderEvents'][]='data_config';
if(!defined('FIXTURE_PRICE_REGISTRY_OWNER'))define('FIXTURE_PRICE_REGISTRY_OWNER','data');
function v2_data_db():object {
    static $owner;
    return $owner??=new class {
        public bool $held=false;
        public function query(string $sql):object {
            if($sql!=="SELECT GET_LOCK('anytour_top500_monthly_v1',0)")throw new \RuntimeException('unexpected_sql');
            $GLOBALS['orderEvents'][]='collector_lock';$this->held=true;
            return new class { public function fetchColumn():int{return 1;} };
        }
    };
}
CODE);
$native=str_replace(["'/var/www/anytoour/data/hotel-price-monitor'","'/var/www/anytoour/data/www/app.anytoour.ru'",
    "'/var/www/anytoour/data/www/anytoour.ru/data/db-v1.php'"],array_map(static fn($s)=>var_export($dbRoot.'/'.$s,true),
    ['private','app','data.php']),$native);
define('HOOK_ACCEPTED_BASE','fixture');define('HOOK_RUNTIME_PINS_B64','fixture');
eval($prefix.'use RuntimeException; use PDOException; '.<<<'CODE'
function hook_need(bool $ok,string $reason):void{if(!$ok)throw new RuntimeException($reason);}
function hook_runtime():string{
    $GLOBALS['orderEvents'][]='runtime';
    hook_need($GLOBALS['runtimeAccepted'],'hook_runtime_changed');return 'fixture';
}
function hook_read(string $path,int $limit):string{
    hook_need(v2_data_db()->held&&basename($path)==='last-collection.json','fixture_unlocked_receipt');
    $GLOBALS['orderEvents'][]='read_original';return 'fixture';
}
function monitor_hook_native_receipt(string $raw,string $sha,int $now):array{return [$raw,$sha,$now];}
CODE
.$native);
try {
    $GLOBALS['orderEvents']=[];$GLOBALS['runtimeAccepted']=false;
    reject(fn()=>\PriceNativeDatabaseOrderFixture\hook_native_receipt('pin',3),'hook_runtime_changed');
    check($GLOBALS['orderEvents']===['runtime']&&!defined('FIXTURE_PRICE_REGISTRY_OWNER'),'runtime_rejection_loaded_site_configuration');
    $GLOBALS['orderEvents']=[];$GLOBALS['runtimeAccepted']=true;
    $result=\PriceNativeDatabaseOrderFixture\hook_native_receipt('pin',3);
    check($result===['fixture','pin',3]&&$GLOBALS['orderEvents']===['runtime','app_config','registry','data_config','collector_lock','read_original'],
        'native_registry_bound_after_site_configuration');
    check(\PriceNativeDatabaseOrderFixture\v2_data_db()->held,'collector_lock_lost_before_publication');
} finally {
    chdir($cwd);unlink($dbRoot.'/data.php');unlink($dbRoot.'/app/config.php');unlink($dbRoot.'/app/services/ChannelPostRuntime.php');
    rmdir($dbRoot.'/app/services');rmdir($dbRoot.'/app');rmdir($dbRoot.'/private');rmdir($dbRoot);
}
$attemptDriver=source_function($driver,'hook_resolve_local_attempt');
define_source($attemptDriver);
$hotel=901;
$record=str_repeat('8',64);
$operation='commercial-monitor-price-h'.$hotel.'-'.$record;
$binding=['tourvisor_hotel_id'=>$hotel,'posts'=>['max'=>'original-max','telegram'=>'original-telegram']];
$child=['operation'=>$operation,'manifest_hash'=>str_repeat('9',64),'configs'=>[],'feed_binding'=>$binding,
    'posts'=>['max:hotel'=>['state'=>'text_edit_returned','provider_write_attempts'=>1,'edit_request_start_ms'=>900,
        'plan'=>['platform'=>'max','post_url'=>'original-max','monitor_price'=>['tourvisor_hotel_id'=>$hotel,'record_id'=>$record]]]]];
$original=['pending'=>['tourvisor_hotel_id'=>$hotel,'operation'=>$operation,'phase'=>'post_started',
    'attempt_readback'=>['manifest_hash'=>$child['manifest_hash'],'binding'=>$binding]],'holds'=>[],'completed'=>[]];
$feeds=array_fill_keys(['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml'],'old');
$continue=source_between($driver,"        if (\$localOutcome!==null && \$localOutcome!=='complete')", "        \$out['updated_pairs']++;");
$held=source_between($driver,"        if(isset(\$state['holds'][\$tv])){", "        try{\n            if (\$native && \$snapshots[\$tv]===null)");
foreach (['old'=>'unconfirmed_provider_attempt_unchanged','target'=>'partial_write_or_readback_unavailable'] as $maxState=>$reason) {
    $head=str_repeat('e',40);
    reset_fixture(array_merge(runtime_replies($head),runtime_replies($head)));
    $fixture['attempt_journals'][$operation]=$child;
    $fixture['attempt_readback']=[['max'=>$maxState,'telegram'=>'old'],$feeds];
    $state=$original;
    $lock=null;
    $out=['held_pairs'=>0,'held_ids'=>[],'deferred'=>[]];
    $writes=[];
    eval('namespace '.__NAMESPACE__.'; foreach ([$hotel,902] as $tv) {
        $localOutcome=$tv===$hotel?hook_resolve_local_attempt($state,$lock,$head,null,null):null;'
        .$continue.'$writes[]=$tv;}');
    check($writes===[902] && $state['pending']===null && $state['holds'][$hotel]['reason']===$reason,
        'address_failure_does_not_stop_next_pair');
    check($fixture['attempt_journals'][$operation]===$child && $out['held_ids']===[$hotel],
        'original_provider_intent_unchanged');
    $state=json_decode(json_encode($fixture['appends'][0],JSON_THROW_ON_ERROR),true,64,JSON_THROW_ON_ERROR);
    $native=false;
    $writes=[];
    eval('namespace '.__NAMESPACE__.'; foreach ([$hotel,903] as $tv) {'.$held.'$writes[]=$tv;}');
    check($writes===[903] && $state['holds'][$hotel]['reason']===$reason,
        'restart_skips_any_provider_write_for_held_hotel');
}

// Exercise the real child scope and snapshot receipt without opening a database.
$localScope=source_between($driver,"        \$now=(string)\$pdo->query('SELECT NOW()')->fetchColumn();",'        $statement=$pdo->prepare(');
define_source(source_function($driver,'hook_snapshot_batch'));
foreach ([
    ['2026-12-08','2026-12-09','2026-12-10','2027-11-30'],
    ['2026-12-31','2027-01-01','2027-01-02','2027-11-30'],
] as [$startDay,$midnightDay,$tomorrow,$lastDay]) {
    $passDay=new DateTimeImmutable($startDay,new \DateTimeZone('Europe/Moscow'));
    foreach ([[$startDay.' 23:59:59',$midnightDay],[$midnightDay.' 00:00:00',$tomorrow]] as [$clock,$expectedFrom]) {
        $read=static function(string $url)use($localScope,$lastDay,$midnightDay,$clock,$expectedFrom):string {
            parse_str(parse_url($url,PHP_URL_QUERY),$request);
            check($request['dateFrom']===$midnightDay && $request['dateTo']===$lastDay,'retained_source_pass_horizon_shifted');
            $pdo=new class($clock) {
                public function __construct(private string $clock) {}
                public function query(string $sql):self { check($sql==='SELECT NOW()','unexpected_source_clock_query');return $this; }
                public function fetchColumn():string { return $this->clock; }
            };
            eval('namespace '.__NAMESPACE__.'; use DateTimeImmutable; use DateTimeZone; '.$localScope);
            check($scope['dateFrom']===$expectedFrom && $scope['dateTo']===$lastDay,'retained_source_database_day_diverged');
            return json_encode(['ok'=>true,'scope'=>$scope,'items'=>[['tourvisorHotelId'=>236]]],JSON_THROW_ON_ERROR);
        };
        $snapshot=hook_snapshot_batch([236],$passDay,$read)[236];
        parse_str(parse_url($snapshot['sourceUrl'],PHP_URL_QUERY),$recordedScope);
        check($recordedScope===$snapshot['scope'],'retained_source_receipt_binds_the_effective_scope');
    }
}
// Drive the real MAX request builder and reject another MID, chat or incomplete response.
final class ChannelPostApiTransport {
    public static array $reply=[];
    public static function buttonRequest(...$args):array {
        check($args===['max','GET','/messages/mid.123',[],null],'route_not_exact_max_read');
        return self::$reply;
    }
}
define_source(source_function($driver,'hook_route_provider_url'));
$publication=['channel_id'=>'-11','external_message_id'=>'mid.123'];
$reply=['http'=>200,'transport_error'=>false,'data'=>['body'=>['mid'=>'mid.123'],
    'recipient'=>['chat_id'=>-11,'chat_type'=>'channel'],'url'=>'https://max.ru/example/123']];
ChannelPostApiTransport::$reply=$reply;
check(hook_route_provider_url('max',$publication)===$reply['data']['url'],'wrong_max_route');
foreach([['body','mid','mid.456'],['recipient','chat_id',-12],['recipient','chat_type','dialog']] as [$k,$field,$value]){
    ChannelPostApiTransport::$reply=$reply;
    ChannelPostApiTransport::$reply['data'][$k][$field]=$value;
    reject(fn()=>hook_route_provider_url('max',$publication),'hook_route_max_identity');
}
foreach([401,403,429] as $code){
    ChannelPostApiTransport::$reply=['http'=>$code,'transport_error'=>false,'data'=>[]];
    reject(fn()=>hook_route_provider_url('max',$publication),'hook_route_provider_blocked_stop');
}
ChannelPostApiTransport::$reply=['http'=>0,'transport_error'=>true,'data'=>null];
reject(fn()=>hook_route_provider_url('max',$publication),'hook_route_max_unavailable');
reject(fn()=>hook_route_provider_url('telegram',['snapshot'=>['post_url'=>'https://t.me/anytour/18'],
    'external_message_id'=>'17']),'hook_route_telegram_identity');
echo 'MONITOR_PRICE_DRIVER_RELIABILITY_OK cases='.$cases."\n";

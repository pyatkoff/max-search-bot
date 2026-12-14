<?php
declare(strict_types=1);
require_once __DIR__.'/monitor-price-hook-contract.php';
require_once __DIR__.'/monitor-price-native-policy.php';
$checks=0;
function check(bool $ok,string $case):void {global $checks;if(!$ok)throw new RuntimeException($case);$checks++;}
function rejects(callable $fn,string $reason):void {
    try{$fn();}catch(RuntimeException $e){check($e->getMessage()===$reason,'wrong rejection: '.$reason);return;}
    throw new RuntimeException('accepted: '.$reason);
}
function instant(string $date):int {return (int)strtotime($date);}
define('HOOK_FEED55_SCOPE_SHA256',hash_file('sha256',__DIR__.'/monitor-price-feed55-approved-20261208.json'));
$feed55Grant='PRICE_NATIVE_FEED55 '.HOOK_FEED55_SCOPE_SHA256;
check(!monitor_hook_feed55_approved(['body'=>'standing authorization only']),'base authorization does not include FEED55');
check(monitor_hook_feed55_approved(['body'=>"existing authorization\n".$feed55Grant]),'exact FEED55 scope enabled');
rejects(fn()=>monitor_hook_feed55_approved(['body'=>$feed55Grant."\n".$feed55Grant]),'hook_feed55_scope_changed_stop');
rejects(fn()=>monitor_hook_feed55_approved(['body'=>'PRICE_NATIVE_FEED55 '.str_repeat('f',64)]),'hook_feed55_scope_changed_stop');
check(monitor_hook_pass_policy(true,1043,0)['pair_limit']===1000,'extension keeps the existing normal write ceiling');
rejects(fn()=>monitor_hook_pass_policy(false,1043,0),'hook_roster_scope_changed');
rejects(fn()=>monitor_hook_pass_policy(true,1044,0),'hook_roster_scope_changed');
$now=instant('2026-11-11T21:20:00Z');$collection='2026-11-11T21:00:00Z';$run='43205530035';
$gate=monitor_hook_nightly_gate([],$now,$collection,$run);
check($gate['due']&&$gate['night_date']==='2026-11-12'&&$gate['cycle']['state']==='started','Moscow midnight starts one cycle, not UTC date');
check($gate['cycle']['collector_run_id']===$run&&$gate['cycle']['collection_started_at']==='2026-11-11T21:00:00+00:00','original collection identity retained');
$day=monitor_hook_nightly_gate([],instant('2026-11-12T08:20:00Z'),'2026-11-12T08:00:00Z',$run);
check($day['due']&&!$day['blocked']&&$day['cycle']['state']==='started','day collector receives the same saved-price maintenance');
$late=monitor_hook_nightly_gate([],instant('2026-11-12T03:25:00Z'),'2026-11-12T02:59:59Z',$run);
check($late['due'],'night collection finishing after six remains night work');
$end=monitor_hook_nightly_gate([],instant('2026-11-12T03:25:00Z'),'2026-11-12T03:00:00Z',$run);
check($end['due'],'six oclock is not a publication boundary');
rejects(fn()=>monitor_hook_nightly_gate([],$now,'2026-11-11T20:19:59Z',$run),'hook_nightly_collection_time_invalid');
rejects(fn()=>monitor_hook_nightly_gate([],$now,'2026-11-11T21:21:01Z',$run),'hook_nightly_collection_time_invalid');
rejects(fn()=>monitor_hook_nightly_gate([],$now,$collection,null),'hook_nightly_collector_run_invalid');
$state=['schema'=>1,'completed'=>[249=>['operation'=>'retained']],'holds'=>[1142=>['operation'=>'retained-hold']],'pending'=>null,'nightly_cycle'=>$gate['cycle']];
$before=$state;
$again=monitor_hook_nightly_gate($state,$now,$collection,$run);
check(!$again['due']&&$again['blocked'],'started original cannot automatically repeat');
check($state===$before,'admission preserves existing successes and holds');
$state['nightly_cycle']['state']='completed';
check(monitor_hook_nightly_gate($state,$now,$collection,'43205530036')['due'],'new collector in the same Moscow day is admitted');
$same=monitor_hook_nightly_gate($state,$now,$collection,$run);
check(!$same['due']&&!$same['blocked']&&$same['reason']==='collector_cycle_already_attempted','completed original collector cannot repeat');
$changedTime=monitor_hook_nightly_gate($state,$now,'2026-11-11T21:10:00Z',$run);
check(!$changedTime['due'],'changed timestamp cannot replay the same collector');
$state['nightly_cycle']['state']='budget_exhausted';
$partial=monitor_hook_nightly_gate($state,$now,$collection,$run);
check(!$partial['due']&&!$partial['blocked']&&$partial['cycle']['state']==='budget_exhausted','partial original is not a completed full sweep or fresh budget');
check(monitor_hook_nightly_gate($state,$now,'2026-11-11T21:10:00Z','43205530036')['due'],'new collector can continue after a bounded terminal pass');
$next=monitor_hook_nightly_gate($state,instant('2026-11-12T21:20:00Z'),'2026-11-12T21:00:00Z','43205530037');
check($next['due']&&$next['night_date']==='2026-11-13','next night receives its own budget');
$pending=$state;$pending['pending']=['operation'=>'unknown-original','phase'=>'post_started'];
$blocked=monitor_hook_nightly_gate($pending,instant('2026-11-12T21:20:00Z'),'2026-11-12T21:00:00Z','43205530037');
check(!$blocked['due']&&$blocked['blocked']&&$blocked['reason']==='hook_pending_operation_requires_reconciliation','unknown original stops without replay or new cycle');
$unfinished=$state;$unfinished['nightly_cycle']['state']='started';
$blocked=monitor_hook_nightly_gate($unfinished,instant('2026-11-12T21:20:00Z'),'2026-11-12T21:00:00Z','43205530037');
check(!$blocked['due']&&$blocked['blocked']&&$blocked['cycle']===$unfinished['nightly_cycle'],'yesterday unfinished original remains blocked');
$future=$state;$future['nightly_cycle']['night_date']='2026-11-13';
rejects(fn()=>monitor_hook_nightly_gate($future,$now,$collection,$run),'hook_nightly_clock_moved_back');
rejects(fn()=>monitor_hook_nightly_gate($state,$now,'2026-11-11T20:59:59Z','43205530036'),'hook_nightly_clock_moved_back');
$lines=[json_encode(['schema'=>1,'pending'=>null,'completed'=>[]],JSON_THROW_ON_ERROR),json_encode($before,JSON_THROW_ON_ERROR),json_encode($state,JSON_THROW_ON_ERROR)];
$seen=monitor_hook_attempted_collector_runs($lines);
check(count($seen)===1&&isset($seen['run:'.$run]),'original append-only journal supplies replay history without a second store');
$newer=$state;$newer['nightly_cycle']=$day['cycle'];$newer['nightly_cycle']['collector_run_id']='43205530036';$newer['nightly_cycle']['state']='completed';
$lines[]=json_encode($newer,JSON_THROW_ON_ERROR);$seen=monitor_hook_attempted_collector_runs($lines);
$old=monitor_hook_nightly_gate($newer,instant('2026-11-12T08:20:00Z'),'2026-11-12T08:15:00Z',$run,$seen);
check(!$old['due']&&!$old['blocked']&&$old['reason']==='collector_cycle_already_attempted','older original remains rejected after a newer collector even with a new timestamp');
$nextDay=monitor_hook_nightly_gate($newer,instant('2026-11-12T08:30:00Z'),'2026-11-12T08:25:00Z','43205530037',$seen);
check($nextDay['due'],'new later daytime collector is admitted');
$large=$state;$large['nightly_cycle']['collector_run_id']='99999999999999999999';
$largeSeen=monitor_hook_attempted_collector_runs([json_encode($large,JSON_THROW_ON_ERROR)]);
check(isset($largeSeen['run:99999999999999999999']),'run identity never relies on PHP integer range or numeric ordering');
rejects(fn()=>monitor_hook_attempted_collector_runs(['{broken}']),'hook_nightly_history_invalid');
$invalid=$state;$invalid['nightly_cycle']['collector_run_id']='';
rejects(fn()=>monitor_hook_attempted_collector_runs([json_encode($invalid,JSON_THROW_ON_ERROR)]),'hook_nightly_history_invalid');
rejects(fn()=>monitor_hook_nightly_gate($invalid,$now,$collection,'43205530036'),'hook_nightly_cycle_invalid');
// The stream and original line API must keep the same run set and exact last state.
function policy_history_fixture(string $raw):array {
    $stream=fopen('php://temp','w+');
    try{fwrite($stream,$raw);return monitor_hook_read_history($stream);}
    finally{fclose($stream);}
}
$records=[...$lines,json_encode($large,JSON_THROW_ON_ERROR),...$lines];
$raw=implode("\n",$records)."\n\n";
$history=policy_history_fixture($raw);
check($history['attempted_runs']===($seen+$largeSeen),'stream keeps prior, repeated and oversized run IDs');
check($history['state']===$newer&&$history['trailing_blank_lines']===1,'last state survives trailing blank');
check($history['pin']===['sha256'=>hash('sha256',$raw),'bytes'=>strlen($raw),'lines'=>count($records)+1],'pin covers every byte');
check(policy_history_fixture('')['state']===null,'empty history has no state');
foreach(['null','false','1','{broken}',json_encode($invalid,JSON_THROW_ON_ERROR)] as $badLine){
    rejects(fn()=>policy_history_fixture($badLine."\n".$records[0]."\n"),'hook_nightly_history_invalid');
}
rejects(fn()=>policy_history_fixture($raw."{}\n"),'hook_nightly_history_invalid');
rejects(fn()=>policy_history_fixture($records[0]),'hook_journal_incomplete_stop');
$snapshot=$state;monitor_hook_nightly_gate($state,$now,$collection,'43205530038',$seen);
check($state===$snapshot,'legacy completed map holds and original cycle remain byte-for-byte untouched by admission');
// Synthetic state shapes exercise the pure transition; runtime hashes actual journals under lock.
$proof=monitor_hook_cycle_recovery_proof();$legacyState=$state;
$legacyState['nightly_cycle']=['night_date'=>'2026-11-13','state'=>'started','collector_run_id'=>$proof['collector_run_id'],
    'collection_started_at'=>'2026-11-13T00:20:00+00:00','started_at'=>'2026-11-13T00:35:00+00:00','budget_seconds'=>1800,'finish_reserve_seconds'=>300];
$legacyState['completed'][112914]=['operation'=>$proof['operation'],'feed_operation'=>$proof['feed_operation'],'at'=>'2026-11-13T02:31:07+00:00'];
$child=['operation'=>$proof['operation'],'complete'=>true];$closeAt=instant('2026-11-13T08:00:00Z');$legacyBefore=$legacyState;
$closed=monitor_hook_close_reconciled_cycle($legacyState,$proof['global'],$proof['child'],$child,$closeAt);
check($closed!==null&&monitor_hook_reconciled_cycle_valid($closed['nightly_cycle']),'exact accepted recovery closes only the interrupted metadata');
check($closed['nightly_cycle']['state']==='interrupted_reconciled'&&!isset($closed['nightly_cycle']['finished_at']),'failed partial sweep is never relabelled completed');
check(array_diff_key($closed,['nightly_cycle'=>true])===array_diff_key($legacyState,['nightly_cycle'=>true]),'completed hotels holds and pending are preserved exactly');
check($legacyState===$legacyBefore,'pure closeout never mutates its original input');
check(monitor_hook_close_reconciled_cycle($closed,[],[],[],0)===null,'already closed original needs no second metadata append or old-prefix replay');
$closedRuns=monitor_hook_attempted_collector_runs([json_encode($legacyState,JSON_THROW_ON_ERROR),json_encode($closed,JSON_THROW_ON_ERROR)]);
check(monitor_hook_nightly_gate($closed,$closeAt,'2026-11-13T07:50:00Z','43394479904',$closedRuns)['due'],'new daytime collector follows exact interrupted recovery');
check(!monitor_hook_nightly_gate($closed,$closeAt,'2026-11-13T07:50:00Z',$proof['collector_run_id'],$closedRuns)['due'],'reconciled original collector itself remains non-repeatable');
foreach(['sha256','bytes','lines'] as $field){
    $bad=$proof['global'];$bad[$field]=$field==='sha256'?str_repeat('0',64):$bad[$field]+1;
    rejects(fn()=>monitor_hook_close_reconciled_cycle($legacyState,$bad,$proof['child'],$child,$closeAt),'hook_cycle_recovery_prefix_changed');
    $bad=$proof['child'];$bad[$field]=$field==='sha256'?str_repeat('0',64):$bad[$field]+1;
    rejects(fn()=>monitor_hook_close_reconciled_cycle($legacyState,$proof['global'],$bad,$child,$closeAt),'hook_cycle_recovery_prefix_changed');
}
$bad=$legacyState;$bad['pending']=['operation'=>'unknown'];
rejects(fn()=>monitor_hook_close_reconciled_cycle($bad,$proof['global'],$proof['child'],$child,$closeAt),'hook_cycle_recovery_not_terminal');
$badChild=$child;$badChild['complete']=false;
rejects(fn()=>monitor_hook_close_reconciled_cycle($legacyState,$proof['global'],$proof['child'],$badChild,$closeAt),'hook_cycle_recovery_not_terminal');
foreach(['operation','feed_operation'] as $field){$bad=$legacyState;$bad['completed'][112914][$field]='different';
    rejects(fn()=>monitor_hook_close_reconciled_cycle($bad,$proof['global'],$proof['child'],$child,$closeAt),'hook_cycle_recovery_not_terminal');}
rejects(fn()=>monitor_hook_close_reconciled_cycle($legacyState,$proof['global'],$proof['child'],$child,instant('2026-11-13T02:31:06Z')),'hook_cycle_recovery_clock_invalid');
$other=$legacyState;$other['nightly_cycle']['collector_run_id']='43336135924';
check(monitor_hook_close_reconciled_cycle($other,[],[],[],0)===null,'unrelated unfinished collector has no recovery exception');
$forged=$closed;unset($forged['nightly_cycle']['recovery']);
rejects(fn()=>monitor_hook_nightly_gate($forged,$closeAt,'2026-11-13T07:50:00Z','43394479904'),'hook_nightly_cycle_invalid');
rejects(fn()=>monitor_hook_attempted_collector_runs([json_encode($forged,JSON_THROW_ON_ERROR)]),'hook_nightly_history_invalid');
$forged=$closed;$forged['nightly_cycle']['recovery']['recovery_result_sha256']=str_repeat('0',64);
check(!monitor_hook_reconciled_cycle_valid($forged['nightly_cycle']),'different recovery proof cannot create a general terminal bypass');
$raw="{\"schema\":1}\n";$pin=monitor_hook_cycle_journal_pin($raw);
check($pin===['sha256'=>hash('sha256',$raw),'bytes'=>strlen($raw),'lines'=>1],'actual bytes produce the full journal CAS');
rejects(fn()=>monitor_hook_cycle_journal_pin(rtrim($raw,"\n")),'hook_cycle_recovery_journal_incomplete');

// A typed global preflight failure is a terminal attempt, not completion or a fresh budget.
$channelFailure=monitor_hook_child_failure(2,['error'=>'provider_channel_preflight_unavailable',
    'channel_preflight'=>monitor_price_channel_preflight('max',['state'=>'unknown','reason'=>'provider_read_failed',
        'receipt'=>['request_count'=>1,'write_attempts'=>0,'http_results'=>[['operation'=>'bot_identity','http'=>503,'transport_error'=>false]]]])]);
$channelOperation='commercial-monitor-price-h42-'.str_repeat('a',64);$channelState=$before;
$channelState['pending']=['tourvisor_hotel_id'=>42,'operation'=>$channelOperation,'phase'=>'post_started','at'=>gmdate('c',$now+1),
    'collector_cycle'=>monitor_hook_preflight_cycle_identity($channelState['nightly_cycle']),'child_failure'=>$channelFailure,
    'preflight_progress'=>monitor_hook_preflight_progress(['updated_pairs'=>2,'unchanged_pairs'=>3,'eligible_pairs'=>3,'held_pairs'=>0,'scanned_pairs'=>12],604,$now,$now+2)];
$channelChild=['operation'=>$channelOperation,'posts'=>[],'configs'=>[],'feed_binding'=>['tourvisor_hotel_id'=>42],
    '_terminal_journal_sha256'=>str_repeat('b',64),'terminal'=>['state'=>'abandoned_before_write','reason'=>'channel_preflight_blocked_before_write',
        'prior_sha256'=>str_repeat('c',64),'prior_bytes'=>1234,'prior_lines'=>1,'recorded_at'=>gmdate('c',$now+3),
        'preflight_error'=>$channelFailure['error'],'child_exit_code'=>2,'channel_preflight'=>$channelFailure['channel_preflight']]];
$channelClosed=monitor_hook_close_channel_preflight($channelState,$channelChild,$now+4);
check($channelClosed!==null&&monitor_hook_preflight_cycle_valid($channelClosed['nightly_cycle'])
    &&$channelClosed['nightly_cycle']['state']==='preflight_blocked'&&!isset($channelClosed['nightly_cycle']['finished_at']),'channel failure is never full sweep completion');
check($channelClosed['pending']===null&&$channelClosed['completed']===$channelState['completed']&&$channelClosed['holds']===$channelState['holds'],
    'channel close preserves every success and hold');
$channelSeen=monitor_hook_attempted_collector_runs([json_encode($channelState,JSON_THROW_ON_ERROR),json_encode($channelClosed,JSON_THROW_ON_ERROR)]);
$old=monitor_hook_nightly_gate($channelClosed,$now+5,$collection,$run,$channelSeen);
check(!$old['due']&&!$old['blocked']&&$old['reason']==='collector_cycle_already_attempted','preflight blocked original cannot replay');
check(monitor_hook_nightly_gate($channelClosed,$now+5,$collection,'43205530036',$channelSeen)['due'],'new original collector is admissible after typed no-write stop');
check($channelClosed['nightly_cycle']['remaining_unscanned_pairs']===592&&$channelClosed['nightly_cycle']['updated_pairs']===2
    &&$channelClosed['nightly_cycle']['duration_seconds']===2,'preflight closure retains measured progress from before terminal');
foreach(['missing_proof','collector','error','http','remaining','time'] as $bad){
    $changed=$channelClosed;
    if($bad==='missing_proof')unset($changed['nightly_cycle']['preflight_block']);
    if($bad==='collector')$changed['nightly_cycle']['collector_run_id']='43205530036';
    if($bad==='error')$changed['nightly_cycle']['preflight_error']='provider_channel_rights_changed';
    if($bad==='http')$changed['nightly_cycle']['preflight_block']['child_failure']['channel_preflight']['http_results'][0]['http']=null;
    if($bad==='remaining')$changed['nightly_cycle']['remaining_unscanned_pairs']=0;
    if($bad==='time')$changed['nightly_cycle']['preflight_block']['closed_at']=gmdate('c',$now);
    rejects(fn()=>monitor_hook_nightly_gate($changed,$now+5,$collection,'43205530036'),'hook_nightly_cycle_invalid');
    rejects(fn()=>monitor_hook_attempted_collector_runs([json_encode($changed,JSON_THROW_ON_ERROR)]),'hook_nightly_history_invalid');
}

// Exact TV512 recovery uses the original accepted receipt and adds only cycle bookkeeping.
$expiredProof=monitor_hook_expired_cycle_recovery_proof();
$expiredState=['schema'=>1,'pending'=>null,'completed'=>[],'holds'=>[1142=>['operation'=>'retained-hold']],
    'nightly_cycle'=>['night_date'=>'2026-11-14','state'=>'started','collector_run_id'=>'43520564593',
        'collection_started_at'=>'2026-11-13T22:37:16+00:00','started_at'=>'2026-11-13T23:01:57+00:00','budget_seconds'=>1800,'finish_reserve_seconds'=>300]];
foreach(range(1000,1370) as $id)$expiredState['completed'][$id]=['operation'=>'retained-'.$id];
$expiredChild=['operation'=>$expiredProof['operation'],'posts'=>[],'configs'=>[],'feed_binding'=>['tourvisor_hotel_id'=>512],
    'terminal'=>$expiredProof['terminal'],'_terminal_journal_sha256'=>$expiredProof['child']['sha256']];
$expiredAt=instant('2026-11-14T01:00:00Z');$expiredBefore=$expiredState;
$expiredClosed=monitor_hook_close_expired_reconciled_cycle($expiredState,$expiredProof['global'],$expiredProof['child'],$expiredChild,$expiredAt);
check($expiredClosed!==null&&monitor_hook_expired_reconciled_cycle_valid($expiredClosed['nightly_cycle'])
    &&$expiredClosed['nightly_cycle']['state']==='interrupted_reconciled'&&!isset($expiredClosed['nightly_cycle']['finished_at']),'accepted no-write retirement closes exact interrupted cycle');
check(array_diff_key($expiredClosed,['nightly_cycle'=>true])===array_diff_key($expiredBefore,['nightly_cycle'=>true])
    &&$expiredState===$expiredBefore&&!isset($expiredClosed['holds'][512]),'phase2 preserves pending completed receipts and unrelated holds');
check(monitor_hook_close_expired_reconciled_cycle($expiredClosed,[],[],[],0)===null,'phase2 cannot append twice');
$expiredSeen=monitor_hook_attempted_collector_runs([json_encode($expiredBefore,JSON_THROW_ON_ERROR),json_encode($expiredClosed,JSON_THROW_ON_ERROR)]);
check(monitor_hook_nightly_gate($expiredClosed,$expiredAt,'2026-11-14T00:55:00Z','900000003',$expiredSeen)['due'],'new collector follows accepted TV512 recovery');
check(!monitor_hook_nightly_gate($expiredClosed,$expiredAt,'2026-11-14T00:55:00Z',$expiredProof['collector_run_id'],$expiredSeen)['due'],'original TV512 failed collector stays consumed');
foreach(['sha256','bytes','lines'] as $field){
    $bad=$expiredProof['global'];$bad[$field]=$field==='sha256'?str_repeat('0',64):$bad[$field]+1;
    rejects(fn()=>monitor_hook_close_expired_reconciled_cycle($expiredState,$bad,$expiredProof['child'],$expiredChild,$expiredAt),'hook_expired_cycle_recovery_prefix_changed');
    $bad=$expiredProof['child'];$bad[$field]=$field==='sha256'?str_repeat('0',64):$bad[$field]+1;
    rejects(fn()=>monitor_hook_close_expired_reconciled_cycle($expiredState,$expiredProof['global'],$bad,$expiredChild,$expiredAt),'hook_expired_cycle_recovery_prefix_changed');
}
foreach(['pending','hold','completed','cycle','post_intent','complete','terminal','child_hash'] as $bad){
    $changed=$expiredState;$child=$expiredChild;
    if($bad==='pending')$changed['pending']=['operation'=>'unknown'];
    if($bad==='hold')$changed['holds'][512]=[];
    if($bad==='completed')array_pop($changed['completed']);
    if($bad==='cycle')$changed['nightly_cycle']['collection_started_at']='2026-11-13T22:37:17+00:00';
    if($bad==='post_intent')$child['posts']=['max:fixture'=>['state'=>'edit_started']];
    if($bad==='complete')$child['complete']=true;
    if($bad==='terminal')$child['terminal']['readback_evidence_sha256']=str_repeat('0',64);
    if($bad==='child_hash')$child['_terminal_journal_sha256']=str_repeat('0',64);
    rejects(fn()=>monitor_hook_close_expired_reconciled_cycle($changed,$expiredProof['global'],$expiredProof['child'],$child,$expiredAt),'hook_expired_cycle_recovery_not_terminal');
}
rejects(fn()=>monitor_hook_close_expired_reconciled_cycle($expiredState,$expiredProof['global'],$expiredProof['child'],$expiredChild,
    instant('2026-11-14T00:52:26Z')),'hook_expired_cycle_recovery_clock_invalid');
$changed=$expiredClosed;$changed['nightly_cycle']['recovery']['recovery_run_id']='900000004';
rejects(fn()=>monitor_hook_nightly_gate($changed,$expiredAt,'2026-11-14T00:55:00Z','900000003'),'hook_nightly_cycle_invalid');
rejects(fn()=>monitor_hook_attempted_collector_runs([json_encode($changed,JSON_THROW_ON_ERROR)]),'hook_nightly_history_invalid');
check(monitor_hook_cycle_recovery_proof()===$proof,'prior successful recovery proof remains unchanged');
$driver=file_get_contents(__DIR__.'/monitor-price-after-collection.php');
$phase2Start=strpos($driver,"    if(!".'$inspect){'."\n        ".'$expiredRecovery=monitor_hook_expired_cycle_recovery_proof();');
$phase2End=strpos($driver,"    if(".'$nightly){',$phase2Start===false?0:$phase2Start);
$admission=strpos($driver,'$nightGate=monitor_hook_nightly_gate($state,');
check($phase2Start!==false&&$phase2End!==false&&$admission!==false&&$phase2Start<$phase2End&&$phase2End<$admission,
    'phase2 runs in ordinary standalone maintenance before nightly admission');
check(str_contains(substr($driver,$phase2Start,$phase2End-$phase2Start),"'recovery_run_id'=>".'$expiredRecovery[\'recovery_run_id\']'),
    'phase2 exposes actual recovery identity for the native result gate');
$night=monitor_hook_pass_policy(true,481,1000);
check($night['pair_limit']===481&&$night['budget_seconds']===1800&&$night['finish_reserve_seconds']===300,'whole catalogue admitted within one maintenance budget');
check(monitor_hook_can_start_pair($night,1300,30),'night cycle continues beyond old thirty pair limit');
check(monitor_hook_can_start_pair($night,2499,200),'work admitted before finish reserve');
check(!monitor_hook_can_start_pair($night,2500,200),'new pair not started during finish reserve');
check(!monitor_hook_can_start_pair($night,1200,481),'scope cannot exceed roster');
$legacy=monitor_hook_pass_policy(false,481,1000);
check(monitor_hook_can_start_pair($legacy,1479,29)&&!monitor_hook_can_start_pair($legacy,1479,30)
    &&!monitor_hook_can_start_pair($legacy,1480,1),'legacy manual limit and deadline retained');
check(!monitor_hook_snapshot_refresh_due(1000,1599)&&monitor_hook_snapshot_refresh_due(1000,1600),'saved export refreshed before fifteen minute expiry');
check(monitor_hook_can_start_pair($night,1300,31)&&!monitor_hook_can_start_pair($night,2501,31),'budget rechecked after saved export read');
$nativeStart='2026-12-03T14:45:01+00:00';
$nativeFinish='2026-12-03T15:06:50+00:00';
$nativeNow=instant('2026-12-03T15:07:05Z');
$nativeRow=['started_at'=>$nativeStart,'finished_at'=>$nativeFinish,'state'=>'collected',
    'result'=>['processed'=>100,'logical_processed'=>164,'failed'=>0,'partial'=>2,'observations_written'=>62900],
    'price_gaps'=>null,'exit'=>0];
$encodeNative=static fn(array $row):string=>json_encode($row,JSON_THROW_ON_ERROR)."\n";
$parseNative=static function(array $row,int $at)use($encodeNative):array{
    $raw=$encodeNative($row);return monitor_hook_native_receipt($raw,hash('sha256',$raw),$at);
};
$proof=$parseNative($nativeRow,$nativeNow);
$nativeRun=$proof['collector_run_id'];
check($nativeRun===monitor_hook_native_cycle_id($nativeStart)
    &&$proof['deadline']===instant('2026-12-03T15:15:01Z')
    &&$proof['finished_at']===$nativeFinish,'native identity and deadline come from the actual original timer start');
$nativeGate=monitor_hook_nightly_gate([],$nativeNow,$nativeStart,$nativeRun,[],$proof);
check($nativeGate['due']&&$nativeGate['cycle']['native_receipt_sha256']===$proof['receipt_sha256'],
    'native receipt digest is preserved in the same writer journal');
check(monitor_hook_preflight_cycle_identity_valid(monitor_hook_preflight_cycle_identity($nativeGate['cycle'])),
    'native cycle is compatible with confirmed no-write receipts');
rejects(fn()=>monitor_hook_nightly_gate([],$nativeNow,$nativeStart,$nativeRun),'hook_nightly_collector_run_invalid');
rejects(fn()=>monitor_hook_nightly_gate([],$nativeNow,$nativeStart,$run,[],$proof),'hook_native_receipt_invalid');
$nativeDone=$nativeGate['cycle'];$nativeDone['state']='budget_exhausted';
$used=monitor_hook_attempted_collector_runs([json_encode(['nightly_cycle'=>$nativeDone],JSON_THROW_ON_ERROR)."\n"]);
check(isset($used['run:'.$nativeRun]),'original native pass is indexed in the existing journal');
check(!monitor_hook_nightly_gate(['nightly_cycle'=>$nativeDone],$nativeNow,$nativeStart,$nativeRun,$used,$proof)['due'],
    'native cycle replay denied even after a terminal pass');
check(monitor_hook_nightly_gate(['nightly_cycle'=>$nativeDone],$nativeNow,$nativeFinish,$run)['due'],
    'new scheduled execution can follow a terminal native pass');
rejects(fn()=>$parseNative($nativeRow,instant('2026-12-03T15:10:01Z')),'hook_native_deadline_elapsed');
rejects(fn()=>$parseNative($nativeRow,instant('2026-12-03T15:06:49Z')),'hook_native_time_invalid');
rejects(fn()=>monitor_hook_native_receipt($encodeNative($nativeRow),str_repeat('0',64),$nativeNow),'hook_native_receipt_changed');
$emptyNative=$nativeRow;$emptyNative['result']['observations_written']=0;
rejects(fn()=>$parseNative($emptyNative,$nativeNow),'hook_native_not_collected');
$highNative=$nativeRow;$highNative['result']['processed']=101;
rejects(fn()=>$parseNative($highNative,$nativeNow),'hook_native_not_collected');
$busyNative=$nativeRow;$busyNative['state']='busy';
rejects(fn()=>$parseNative($busyNative,$nativeNow),'hook_native_not_collected');
$partialNative=$nativeRow;$partialNative['state']='partial';$partialNative['exit']=2;$partialNative['result']['failed']=3;
check($parseNative($partialNative,$nativeNow)['collector_run_id']===$nativeRun,'same original retains its identity when its receipt digest differs');
$slowNative=$nativeRow;$slowNative['finished_at']='2026-12-03T15:10:04+00:00';
rejects(fn()=>$parseNative($slowNative,instant('2026-12-03T15:10:04Z')),'hook_native_deadline_elapsed');
$writerStart = instant('2026-12-03T15:12:00Z');
$nativeRaw = $encodeNative($nativeRow);
$nativeDigest = hash('sha256', $nativeRaw);
$separate = monitor_hook_standalone_receipt($nativeRaw, $nativeDigest, $writerStart);
check($separate['deadline'] === $writerStart + 1800 && $separate['collection_deadline'] === $proof['deadline']
    && $separate['collector_run_id'] === $nativeRun && $separate['receipt_sha256'] === $nativeDigest,
    'separate writer gets a new budget but retains the original replay identity');
check(monitor_hook_nightly_gate([], $writerStart, $nativeStart, $nativeRun, [], $separate)['due'],
    'a recently completed source remains admissible after the combined cycle cutoff');
check(!monitor_hook_nightly_gate(['nightly_cycle'=>$nativeDone], $writerStart, $nativeStart, $nativeRun, $used, $separate)['due'],
    'separate writer cannot replay a journaled source');
rejects(fn()=>monitor_hook_standalone_receipt($nativeRaw, $nativeDigest, instant($nativeFinish)+600), 'hook_native_writer_start_elapsed');
rejects(fn()=>monitor_hook_standalone_receipt($nativeRaw, $nativeDigest, instant($nativeFinish)-1), 'hook_native_time_invalid');
rejects(fn()=>monitor_hook_standalone_receipt($nativeRaw, str_repeat('0',64), $writerStart), 'hook_native_receipt_changed');
$binding=['receipt_sha256'=>$proof['receipt_sha256'],'workflow_sha'=>str_repeat('a',40),
    'bundle_sha256'=>str_repeat('b',64),'app_sha'=>str_repeat('c',40),'handoff_updated_at'=>'2026-12-03T15:07:01Z'];
$content=['updated_at'=>'2026-12-03T15:07:00Z'];$feed=['body'=>'{"state":"FEED55_PERMIT_NONE"}'];
$main=['object'=>['sha'=>$binding['workflow_sha']]];
$permit=array_intersect_key($binding,array_flip(['receipt_sha256','workflow_sha','bundle_sha256','app_sha']))
    +['purpose'=>'native-top500-price','content_issue_updated_at'=>$content['updated_at'],'expires_at'=>'2026-12-03T15:10:00Z'];
$makeHandoff=static fn(array $p):array=>['user'=>['login'=>'pyatkoff'],'updated_at'=>$binding['handoff_updated_at'],
    'body'=>"Current handoff\nPRICE_NATIVE_WINDOW ".json_encode($p,JSON_THROW_ON_ERROR)."\n"];
$handoff=$makeHandoff($permit);$writes=0;
$dispatch=static function(array $h,array $c,array $f,array $m,int $now)use($binding,&$writes):int{
    $expiry=monitor_hook_native_permit($h,$c,$f,$m,$binding,$now);
    ++$writes;
    return $expiry;
};
rejects(fn()=>$dispatch(array_replace($handoff,['updated_at'=>'2026-12-03T15:07:02Z']),$content,$feed,$main,$nativeNow),
    'hook_native_permit_changed_stop');
rejects(fn()=>$dispatch($handoff,['updated_at'=>'2026-12-03T15:07:03Z'],$feed,$main,$nativeNow),'hook_native_permit_changed_stop');
rejects(fn()=>$dispatch($handoff,$content,['body'=>'{"state":"HELD"}'],$main,$nativeNow),'hook_native_permit_changed_stop');
rejects(fn()=>$dispatch($handoff,$content,$feed,['object'=>['sha'=>str_repeat('0',40)]],$nativeNow),'hook_native_permit_changed_stop');
foreach(['purpose','receipt_sha256','workflow_sha','bundle_sha256','app_sha'] as $field){
    rejects(fn()=>$dispatch($makeHandoff(array_replace($permit,[$field=>'different'])),$content,$feed,$main,$nativeNow),
        'hook_native_permit_changed_stop');
}
rejects(fn()=>$dispatch($handoff,$content,$feed,$main,instant('2026-12-03T15:10:00Z')),'hook_native_permit_expired_stop');
check($writes===0,'changed, revoked, misbound and expired leases call no editor');
check($dispatch($handoff,$content,$feed,$main,$nativeNow)===instant('2026-12-03T15:10:00Z')&&$writes===1,
    'valid operation and versions reach the editor once in the fixture');

$encodePolicy=static fn(array $p):string=>'PRICE_NATIVE_POLICY '.json_encode($p,JSON_THROW_ON_ERROR);
$policy=['state'=>'active','scope'=>'price-1000-and-baseline-85','expires_at'=>'2026-12-04T15:10:00Z'];
$line=$encodePolicy($policy);
$owner=['login'=>'pyatkoff','id'=>226193297];
$standing=['user'=>$owner,'body'=>"Earlier coordination\n".$line."\nA note added by the owner\n",
    'updated_at'=>'2026-12-03T15:07:04Z'];
$standingBinding=$binding+['standing_policy_sha256'=>hash('sha256',$line),'receipt_cutoff'=>$proof['deadline']-300];
check(monitor_hook_native_standing_permit($standing,$feed,$main,$standingBinding,$nativeNow)===$proof['deadline']-300,
    'unchanged owner policy survives notes; the exact server receipt imposes its own cutoff');
$revoked=$standing;
$revoked['body'].=$encodePolicy(array_replace($policy,['state'=>'revoked']))."\n";
foreach ([$revoked,array_replace($standing,['user'=>['login'=>'pyatkoff','id'=>1]]),
          array_replace($standing,['body'=>"Latest policy deleted\n"])] as $changed) {
    rejects(fn()=>monitor_hook_native_standing_permit($changed,$feed,$main,$standingBinding,$nativeNow),
        'hook_native_permit_changed_stop');
}
foreach ([$policy+['promoted_targets_blob'=>str_repeat('a',40)],array_replace($policy,['scope'=>'all-promoted']),
          array_replace($policy,['state'=>'revoked'])] as $broader) {
    $different=$encodePolicy($broader);
    rejects(fn()=>monitor_hook_native_standing_permit(array_replace($standing,['body'=>$different]),$feed,$main,
        array_replace($standingBinding,['standing_policy_sha256'=>hash('sha256',$different)]),$nativeNow),
        'hook_native_permit_changed_stop');
}
rejects(fn()=>monitor_hook_native_standing_permit($standing,['body'=>'{"state":"HELD"}'],$main,$standingBinding,$nativeNow),
    'hook_native_permit_changed_stop');
rejects(fn()=>monitor_hook_native_standing_permit($standing,$feed,['object'=>['sha'=>str_repeat('0',40)]],$standingBinding,$nativeNow),
    'hook_native_permit_changed_stop');
rejects(fn()=>monitor_hook_native_standing_permit($standing,$feed,$main,$standingBinding,$standingBinding['receipt_cutoff']),
    'hook_native_permit_expired_stop');
$shortPolicy=$encodePolicy(array_replace($policy,['expires_at'=>gmdate('Y-m-d\TH:i:s\Z',$nativeNow+1)]));
$shortBinding=array_replace($standingBinding,['standing_policy_sha256'=>hash('sha256',$shortPolicy)]);
check(monitor_hook_native_standing_permit(array_replace($standing,['body'=>$shortPolicy]),$feed,$main,$shortBinding,$nativeNow)
    ===$nativeNow+1,'owner expiry can close before the native cutoff');
rejects(fn()=>monitor_hook_native_standing_permit(array_replace($standing,['body'=>$shortPolicy]),$feed,$main,$shortBinding,$nativeNow+1),
    'hook_native_permit_expired_stop');
$tv109Proof=monitor_hook_tv109_recovery_proof();
$tv109Original=['night_date'=>'2026-12-07','state'=>'started','collector_run_id'=>$tv109Proof['collector_run_id'],
    'native_receipt_sha256'=>$tv109Proof['native_receipt_sha256'],'collection_started_at'=>$tv109Proof['collection_started_at'],
    'started_at'=>'2026-12-07T12:38:04+00:00','budget_seconds'=>1800,'finish_reserve_seconds'=>300];
$tv109Operation='commercial-monitor-price-h109-'.str_repeat('c',64);
$tv109Feed=monitor_hook_feed_operation($tv109Operation,'20261207');
$tv109Files=[];
foreach ($tv109Proof['files'] as $name=>$hash) $tv109Files[]=['name'=>$name,'sha256'=>$hash,'bytes'=>4000];
$tv109State=['schema'=>1,'nightly_cycle'=>$tv109Original,'completed'=>[111=>['operation'=>'retained']],
    'holds'=>[1582=>['operation'=>'retained-hold']],'pending'=>['tourvisor_hotel_id'=>109,'operation'=>$tv109Operation,
        'feed_operation'=>$tv109Feed,'at'=>'2026-12-07T12:59:32+00:00','phase'=>'feed_started',
        'collector_cycle'=>monitor_hook_preflight_cycle_identity($tv109Original),'files'=>$tv109Files]];
$tv109Time=instant('2026-12-07T14:09:16Z');
check(monitor_hook_tv109_pending_files($tv109State,$tv109Proof['journal'])===$tv109Files,'only the frozen TV109 feed readback is selected');
$tv109Closed=monitor_hook_close_tv109_feed($tv109State,$tv109Proof['journal'],array_reverse($tv109Proof['files'],true),$tv109Time);
check($tv109Closed['pending']===null && $tv109Closed['completed'][109]===['operation'=>$tv109Operation,
    'at'=>gmdate('c',$tv109Time),'feed_operation'=>$tv109Feed],'one terminal snapshot records TV109 without replay');
check($tv109Closed['holds']===$tv109State['holds'] && $tv109Closed['completed'][111]===$tv109State['completed'][111]
    && monitor_hook_tv109_recovered_cycle_valid($tv109Closed['nightly_cycle']),'the previous queue and holds survive closure');
check(isset(monitor_hook_attempted_collector_runs([json_encode($tv109Closed,JSON_THROW_ON_ERROR)])['run:'.$tv109Proof['collector_run_id']]),
    'original collector remains spent after recovery');
check(monitor_hook_tv109_pending_files($tv109Closed,$tv109Proof['journal'])===null,'the terminal journal is not appended a second time');
rejects(fn()=>monitor_hook_close_tv109_feed($tv109State,array_replace($tv109Proof['journal'],['lines'=>19977]),
    $tv109Proof['files'],$tv109Time),'hook_tv109_pending_changed_stop');
rejects(fn()=>monitor_hook_close_tv109_feed($tv109State,$tv109Proof['journal'],
    array_diff_key($tv109Proof['files'],['hotel-posts-all.xml'=>true]),$tv109Time),'hook_tv109_feed_evidence_changed_stop');
$tv109Edited=$tv109State;
$tv109Edited['pending']['phase']='post_started';
rejects(fn()=>monitor_hook_close_tv109_feed($tv109Edited,$tv109Proof['journal'],$tv109Proof['files'],$tv109Time),
    'hook_tv109_pending_changed_stop');
$tv109Edited=$tv109State;
$tv109Edited['pending']['files'][1]=$tv109Edited['pending']['files'][0];
rejects(fn()=>monitor_hook_tv109_pending_files($tv109Edited,$tv109Proof['journal']),'hook_tv109_feed_evidence_changed_stop');
rejects(fn()=>monitor_hook_close_tv109_feed($tv109State,$tv109Proof['journal'],$tv109Proof['files'],$tv109Time-600),
    'hook_tv109_recovery_clock_invalid');

$tv95159Proof=monitor_hook_tv95159_recovery_proof();
$tv95159Original=['night_date'=>'2026-12-08','state'=>'started','collector_run_id'=>$tv95159Proof['collector_run_id'],
    'native_receipt_sha256'=>$tv95159Proof['native_receipt_sha256'],'collection_started_at'=>$tv95159Proof['collection_started_at'],
    'started_at'=>'2026-12-08T03:37:44+00:00','budget_seconds'=>1800,'finish_reserve_seconds'=>300];
$tv95159Operation=$tv95159Proof['operation'];
$tv95159Feed=monitor_hook_feed_operation($tv95159Operation,'20261208');
$tv95159Files=[];
foreach ($tv95159Proof['files'] as $name=>$hash) $tv95159Files[]=['name'=>$name,'sha256'=>$hash,'bytes'=>4000];
$tv95159State=['schema'=>1,'nightly_cycle'=>$tv95159Original,'completed'=>[111=>['operation'=>'retained']],
    'holds'=>[1582=>['operation'=>'retained-hold']],'pending'=>['tourvisor_hotel_id'=>95159,'operation'=>$tv95159Operation,
        'feed_operation'=>$tv95159Feed,'at'=>'2026-12-08T03:42:15+00:00','phase'=>'feed_started',
        'collector_cycle'=>monitor_hook_preflight_cycle_identity($tv95159Original),'files'=>$tv95159Files]];
$tv95159Time=instant('2026-12-08T03:53:00Z');
check(monitor_hook_tv95159_pending_files($tv95159State,$tv95159Proof['journal_tail'])===$tv95159Files,'only the frozen TV95159 feed readback is selected');
$tv95159Closed=monitor_hook_close_tv95159_feed($tv95159State,$tv95159Proof['journal_tail'],array_reverse($tv95159Proof['files'],true),$tv95159Time);
check($tv95159Closed['pending']===null && $tv95159Closed['completed'][95159]===['operation'=>$tv95159Operation,
    'at'=>gmdate('c',$tv95159Time),'feed_operation'=>$tv95159Feed],'one terminal snapshot records TV95159 without replay');
check($tv95159Closed['holds']===$tv95159State['holds'] && $tv95159Closed['completed'][111]===$tv95159State['completed'][111]
    && monitor_hook_tv95159_recovered_cycle_valid($tv95159Closed['nightly_cycle']),'the previous queue and holds survive closure');
check(isset(monitor_hook_attempted_collector_runs([json_encode($tv95159Closed,JSON_THROW_ON_ERROR)])['run:'.$tv95159Proof['collector_run_id']]),
    'original collector remains spent after recovery');
check(monitor_hook_tv95159_pending_files($tv95159Closed,$tv95159Proof['journal_tail'])===null,'the terminal journal is not appended a second time');
rejects(fn()=>monitor_hook_close_tv95159_feed($tv95159State,str_repeat('0',64),
    $tv95159Proof['files'],$tv95159Time),'hook_tv95159_pending_changed_stop');
rejects(fn()=>monitor_hook_close_tv95159_feed($tv95159State,$tv95159Proof['journal_tail'],
    array_diff_key($tv95159Proof['files'],['hotel-posts-all.xml'=>true]),$tv95159Time),'hook_tv95159_feed_evidence_changed_stop');
$tv95159Edited=$tv95159State;
$tv95159Edited['pending']['phase']='post_started';
rejects(fn()=>monitor_hook_close_tv95159_feed($tv95159Edited,$tv95159Proof['journal_tail'],$tv95159Proof['files'],$tv95159Time),
    'hook_tv95159_pending_changed_stop');
$tv95159Edited=$tv95159State;
$tv95159Edited['pending']['files'][1]=$tv95159Edited['pending']['files'][0];
rejects(fn()=>monitor_hook_tv95159_pending_files($tv95159Edited,$tv95159Proof['journal_tail']),'hook_tv95159_feed_evidence_changed_stop');
rejects(fn()=>monitor_hook_close_tv95159_feed($tv95159State,$tv95159Proof['journal_tail'],$tv95159Proof['files'],$tv95159Time-600),
    'hook_tv95159_recovery_clock_invalid');

$tv630Proof=monitor_hook_tv630_proof();
$tv630Original=['state'=>'started','night_date'=>'2026-12-08','started_at'=>'2026-12-08T05:05:39+00:00',
    'collector_run_id'=>$tv630Proof['collector_run_id'],'collection_started_at'=>$tv630Proof['collection_started_at'],
    'native_receipt_sha256'=>$tv630Proof['native_receipt_sha256']];
check(monitor_hook_tv630_original_cycle($tv630Original),'TV630 source receipt is recognized exactly');
$tv630Wrong=$tv630Original;
$tv630Wrong['native_receipt_sha256']=str_repeat('0',64);
check(!monitor_hook_tv630_original_cycle($tv630Wrong),'other source receipt cannot install hold');
$tv630Closed=$tv630Original;
$tv630Closed['state']='interrupted_address_held';
$tv630Closed['address_hold']=$tv630Proof;
$tv630Closed['reconciled_at']='2026-12-08T06:34:50+00:00';
$tv630State=['schema'=>1,'pending'=>null,'completed'=>[800=>['operation'=>'retained']],
    'nightly_cycle'=>$tv630Closed,'tv630_hold'=>$tv630Proof];
$tv630Runs=monitor_hook_attempted_collector_runs([json_encode($tv630State,JSON_THROW_ON_ERROR)]);
check(isset($tv630Runs['run:'.$tv630Proof['collector_run_id']]),'held address keeps original collector replay protection');
$tv630NextAt=instant('2026-12-08T06:35:00Z');
$tv630NextStart='2026-12-08T06:15:01+00:00';
$tv630NextId=monitor_hook_native_cycle_id($tv630NextStart);
$tv630NextReceipt=['collector_run_id'=>$tv630NextId,'collection_started_at'=>$tv630NextStart,'deadline'=>$tv630NextAt+1801,'receipt_sha256'=>str_repeat('b',64)];
check(monitor_hook_nightly_gate($tv630State,$tv630NextAt,$tv630NextStart,$tv630NextId,$tv630Runs,$tv630NextReceipt)['due'],
    'the next fresh collector may continue independent addresses');
$tv630Invalid=$tv630Closed;
$tv630Invalid['address_hold']['readback_run_id']=0;
check(!monitor_hook_tv630_held_cycle_valid($tv630Invalid),'other readback cannot validate address hold');
check(!monitor_hook_tv630_original_child(['operation'=>$tv630Proof['operation'],'posts'=>[], 'configs'=>[]]),
    'child with missing MAX attempt cannot be moved into address hold');


echo json_encode(['ok'=>true,'nightly_policy_cases'=>$checks,'supplier_calls'=>0,'post_writes'=>0,'journal_writes'=>0],JSON_THROW_ON_ERROR),PHP_EOL;



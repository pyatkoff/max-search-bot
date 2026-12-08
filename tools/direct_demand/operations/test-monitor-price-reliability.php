<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
// Pure contracts and temporary local streams; no driver, runtime or provider is loaded.
require_once __DIR__.'/monitor-price-hook-contract.php';
$checks=0;
function reliability_check(bool $ok,string $name):void {
    global $checks;if(!$ok)throw new RuntimeException($name);$checks++;
}
function reliability_reject(callable $run,string $expected):void {
    try{$run();}catch(RuntimeException $e){reliability_check($e->getMessage()===$expected,'wrong_failure:'.$e->getMessage());return;}
    throw new RuntimeException('not_rejected:'.$expected);
}
function reliability_line(array $state):string {
    return json_encode($state,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
}
function reliability_read(string $raw):array {
    $stream=fopen('php://temp','w+b');monitor_price_require(is_resource($stream),'fixture_stream_unavailable');
    try{
        monitor_price_require(fwrite($stream,$raw)===strlen($raw),'fixture_write_failed');
        // The writer left the cursor at EOF: the reader must authenticate the whole prefix.
        $result=monitor_hook_read_history($stream);
        reliability_check(is_resource($stream)&&ftell($stream)===strlen($raw),'reader_closed_or_partly_read_stream');
        return $result;
    }finally{fclose($stream);}
}

$now=strtotime('2026-11-16T10:00:00Z');
$first=['schema'=>1,'pending'=>null,'completed'=>[],
    'nightly_cycle'=>monitor_hook_nightly_gate([],$now,gmdate('c',$now),'900000101')['cycle']];
$first['nightly_cycle']['state']='completed';
$last=$first;$last['nightly_cycle']=monitor_hook_nightly_gate([],$now+60,gmdate('c',$now+60),'900000102')['cycle'];
$last['nightly_cycle']['state']='completed';$last['completed']=[1236=>['operation'=>'fixture-confirmed','at'=>gmdate('c',$now+60)]];
$withoutCycle=['schema'=>1,'pending'=>null,'completed'=>[]];
$raw=reliability_line($first).reliability_line($withoutCycle).reliability_line($last);
$read=reliability_read($raw);
reliability_check($read['state']===$last&&$read['trailing_blank_lines']===0,'last_state_changed');
reliability_check($read['pin']===monitor_hook_cycle_journal_pin($raw),'stream_changed_historical_pin');
reliability_check($read['attempted_runs']===['run:900000101'=>true,'run:900000102'=>true],'old_attempted_collector_lost');
$replay=monitor_hook_nightly_gate($read['state'],$now+120,gmdate('c',$now+120),'900000101',$read['attempted_runs']);
reliability_check(!$replay['due']&&!$replay['blocked']&&$replay['reason']==='collector_cycle_already_attempted','old_collector_replayed_after_newer_cycle');
reliability_check(monitor_hook_nightly_gate($read['state'],$now+120,gmdate('c',$now+120),'900000103',$read['attempted_runs'])['due'],'fresh_collector_incorrectly_blocked');
$legacy=$withoutCycle;$legacy['nightly_cycle']=['state'=>'interrupted_reconciled','collector_run_id'=>'43336135923',
    'night_date'=>'2026-11-13','recovery'=>monitor_hook_cycle_recovery_proof(),'reconciled_at'=>'2026-11-13T02:31:07+00:00'];
$legacyRaw=reliability_line($legacy).$raw;$legacyRead=reliability_read($legacyRaw);
reliability_check(isset($legacyRead['attempted_runs']['run:43336135923'])&&$legacyRead['pin']===monitor_hook_cycle_journal_pin($legacyRaw),'legacy_recovery_history_changed');
$empty=reliability_read('');
reliability_check($empty===['state'=>null,'attempted_runs'=>[],
    'pin'=>['sha256'=>hash('sha256',''),'bytes'=>0,'lines'=>0],'trailing_blank_lines'=>0],'empty_stream_changed');
$blankRaw=$raw."\n\n";$blank=reliability_read($blankRaw);
reliability_check($blank['state']===$last&&$blank['attempted_runs']===$read['attempted_runs']&&$blank['trailing_blank_lines']===2
    &&$blank['pin']===monitor_hook_cycle_journal_pin($blankRaw),'terminal_blank_bytes_trimmed');
$crlfRaw=rtrim(reliability_line($withoutCycle),"\n")."\r\n";$crlf=reliability_read($crlfRaw);
reliability_check($crlf['state']===$withoutCycle&&$crlf['pin']===monitor_hook_cycle_journal_pin($crlfRaw),'valid_crlf_pin_changed');
foreach(["{broken}\n".$raw,"null\n".$raw,"\n".$raw,$blankRaw.reliability_line($first),$raw." \n",$raw."\r\n","\n\n"] as $invalid){
    reliability_reject(static fn()=>reliability_read($invalid),'hook_nightly_history_invalid');
}
$badCycle=$first;$badCycle['nightly_cycle']['collector_run_id']='00012';
reliability_reject(static fn()=>reliability_read(reliability_line($badCycle).$raw),'hook_nightly_history_invalid');
$badRecovery=$legacy;$badRecovery['nightly_cycle']['recovery']['recovery_run_id']='999999999';
reliability_reject(static fn()=>reliability_read(reliability_line($badRecovery).$raw),'hook_nightly_history_invalid');
reliability_reject(static fn()=>reliability_read(substr($raw,0,-1)),'hook_journal_incomplete_stop');
reliability_reject(static fn()=>monitor_hook_read_history(null),'hook_journal_read_failed');

// Exceed the old inspection cap without ever constructing the full journal string.
$large=fopen('php://temp/maxmemory:1048576','w+b');monitor_price_require(is_resource($large),'large_fixture_stream_unavailable');
try{
    $largeState=$last;$largeState['fixture_padding']=str_repeat('x',524288);$largeLine=reliability_line($largeState);
    $expectedHash=hash_init('sha256');$largeBytes=0;$largeLines=201;
    for($i=0;$i<$largeLines;$i++){
        monitor_price_require(fwrite($large,$largeLine)===strlen($largeLine),'large_fixture_write_failed');
        hash_update($expectedHash,$largeLine);$largeBytes+=strlen($largeLine);
    }
    $largeRead=monitor_hook_read_history($large);
    reliability_check($largeBytes>100000000&&$largeRead['state']===$largeState
        &&$largeRead['pin']===['sha256'=>hash_final($expectedHash),'bytes'=>$largeBytes,'lines'=>$largeLines]
        &&$largeRead['attempted_runs']===['run:900000102'=>true]&&$largeRead['trailing_blank_lines']===0,'large_history_changed_or_rejected');
}finally{fclose($large);}

$out=['ok'=>true,'mode'=>'existing_monitor_post_feed_hook','roster_pairs'=>3,'scanned_pairs'=>3,'remaining_unscanned_pairs'=>0,
    'updated_pairs'=>2,'unchanged_pairs'=>1,'held_pairs'=>0,'deferred'=>[],'nightly_cycle_completed'=>true];
$originalOut=$out;$summary=monitor_hook_result_summary($out);
reliability_check($summary===['result_status'=>'completed','scan_complete'=>true,'all_pairs_applied_or_unchanged'=>true,'no_fresh_observation_pairs'=>0]
    &&$out===$originalOut,'complete_summary_or_legacy_outcome_changed');
$unchanged=$out;$unchanged['updated_pairs']=0;$unchanged['unchanged_pairs']=3;
reliability_check(monitor_hook_result_summary($unchanged)['result_status']==='completed','all_unchanged_not_complete');
$noFresh=$out;$noFresh['updated_pairs']=1;$noFresh['deferred']=[['tourvisor_hotel_id'=>1236,'reason'=>'no_fresh_observation']];
reliability_check(monitor_hook_result_summary($noFresh)===['result_status'=>'partial','scan_complete'=>true,
    'all_pairs_applied_or_unchanged'=>false,'no_fresh_observation_pairs'=>1]&&$noFresh['nightly_cycle_completed']===true,'no_fresh_promoted_to_complete');
$held=$out;$held['unchanged_pairs']=0;$held['held_pairs']=1;$held['deferred']=[['reason'=>'abandoned_before_write']];
reliability_check(monitor_hook_result_summary($held)===['result_status'=>'partial','scan_complete'=>true,
    'all_pairs_applied_or_unchanged'=>false,'no_fresh_observation_pairs'=>0],'held_pair_promoted_to_complete');
$budget=$out;$budget['scanned_pairs']=2;$budget['remaining_unscanned_pairs']=1;$budget['unchanged_pairs']=0;
$budget['bounded_pass_stopped']=true;$budget['nightly_cycle_completed']=false;
reliability_check(monitor_hook_result_summary($budget)['result_status']==='partial'&&monitor_hook_result_summary($budget)['scan_complete']===false,'budget_stop_promoted_to_complete');
$blocked=$out;$blocked['ok']=false;$blocked['error']='hook_feed_outcome_unresolved_stop';
reliability_check(monitor_hook_result_summary($blocked)===['result_status'=>'blocked','scan_complete'=>true,
    'all_pairs_applied_or_unchanged'=>false,'no_fresh_observation_pairs'=>0],'failure_promoted_to_complete');
$skip=['ok'=>true,'skipped'=>'collector_cycle_already_attempted','scanned_pairs'=>0,'deferred'=>[]];
reliability_check(monitor_hook_result_summary($skip)===['result_status'=>'skipped','scan_complete'=>null,
    'all_pairs_applied_or_unchanged'=>null,'no_fresh_observation_pairs'=>0],'skipped_pass_claimed_scan');
$skip['ok']=false;$skip['skipped']='hook_pending_operation_requires_reconciliation';
reliability_check(monitor_hook_result_summary($skip)['result_status']==='blocked'&&monitor_hook_result_summary($skip)['scan_complete']===null,'blocked_admission_reported_as_skip');
$inspect=$out;$inspect['mode']='read_only_hook_inspection';$inspect['updated_pairs']=0;$inspect['unchanged_pairs']=0;
reliability_check(monitor_hook_result_summary($inspect)===['result_status'=>'inspected','scan_complete'=>true,
    'all_pairs_applied_or_unchanged'=>null,'no_fresh_observation_pairs'=>0],'inspection_claimed_application');
$unknown=$out;unset($unknown['roster_pairs']);
reliability_check(monitor_hook_result_summary($unknown)['result_status']==='partial'&&monitor_hook_result_summary($unknown)['scan_complete']===null,'unknown_scope_claimed_completion');
$negative=$out;$negative['updated_pairs']=-1;$negative['unchanged_pairs']=4;
reliability_check(monitor_hook_result_summary($negative)['result_status']==='partial','invalid_counts_claimed_completion');
$missing=$out;unset($missing['held_pairs']);
reliability_check(monitor_hook_result_summary($missing)['result_status']==='partial','missing_hold_count_became_zero');
$attemptId=901;
$attemptRecord=str_repeat('a',64);
$attemptOp='commercial-monitor-price-h'.$attemptId.'-'.$attemptRecord;
$attemptBinding=['tourvisor_hotel_id'=>$attemptId,'posts'=>['max'=>'max-post','telegram'=>'telegram-post']];
$attemptChild=['operation'=>$attemptOp,'manifest_hash'=>str_repeat('b',64),'configs'=>[],
    'feed_binding'=>$attemptBinding,'posts'=>['max:hotel'=>['state'=>'text_edit_returned','provider_write_attempts'=>1,
        'edit_request_start_ms'=>1234,'plan'=>['platform'=>'max','post_url'=>'max-post','monitor_price'=>[
            'tourvisor_hotel_id'=>$attemptId,'record_id'=>$attemptRecord]]]]];
$attemptParent=['schema'=>1,'completed'=>[899=>['operation'=>'kept']],'holds'=>[],
    'pending'=>['tourvisor_hotel_id'=>$attemptId,'operation'=>$attemptOp,'phase'=>'post_started',
        'attempt_readback'=>['manifest_hash'=>$attemptChild['manifest_hash'],'binding'=>$attemptBinding]]];
$oldPosts=['max'=>'old','telegram'=>'old'];
$oldFeeds=array_fill_keys(['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml'],'old');
$unmodified=monitor_hook_apply_attempt_readback($attemptParent,$attemptChild,$oldPosts,$oldFeeds,1700000000);
$hold=$unmodified['holds'][$attemptId];
reliability_check($unmodified['pending']===null && $unmodified['completed']===$attemptParent['completed']
    && $hold['recheck_after_cycles']===2
    && monitor_hook_hold_reason($attemptId,$hold,$attemptChild)==='unconfirmed_provider_attempt_unchanged','unchanged_attempt_held');
$mixed=monitor_hook_apply_attempt_readback($attemptParent,$attemptChild,['max'=>'target','telegram'=>'old'],$oldFeeds,1700000000);
reliability_check($mixed['pending']===null && $mixed['holds'][$attemptId]['reason']==='partial_write_or_readback_unavailable'
    && !isset($mixed['holds'][$attemptId]['recheck_after_cycles']),'partial_attempt_held');
$unread=monitor_hook_apply_attempt_readback($attemptParent,$attemptChild,['max'=>'unavailable','telegram'=>'old'],$oldFeeds,1700000000);
reliability_check($unread['holds'][$attemptId]['reason']==='partial_write_or_readback_unavailable','unread_attempt_held');
$cycleStart=1699999900;
$cycle=monitor_hook_nightly_gate([],1700000000,gmdate('c',$cycleStart),'40101')['cycle'];
$interrupted=$attemptParent;
$interrupted['nightly_cycle']=$cycle;
$interrupted['pending']['collector_cycle']=monitor_hook_preflight_cycle_identity($cycle);
$recovered=monitor_hook_apply_attempt_readback($interrupted,$attemptChild,$oldPosts,$oldFeeds,1700000010);
$recovered=monitor_hook_close_interrupted_attempt($recovered,$interrupted['pending'],$attemptChild,$hold['reason'],1700000010);
$attempted=monitor_hook_attempted_collector_runs([reliability_line($recovered)]);
reliability_check(isset($attempted['run:40101']) && monitor_hook_nightly_gate($recovered,1700000300,
    gmdate('c',1700000200),'40102',$attempted)['due'],'interrupted_cycle_admits_only_next_collector');
reliability_check(!monitor_hook_nightly_gate($recovered,1700000300,gmdate('c',$cycleStart),'40101',$attempted)['due'],
    'interrupted_cycle_does_not_readmit_original_collector');
reliability_check(!monitor_hook_attempt_recheck_due($hold,'4001') && !monitor_hook_attempt_recheck_due($hold,'4001')
    && monitor_hook_attempt_recheck_due($hold,'4002'),'only_two_distinct_cycles_trigger_readonly');
reliability_check(isset($unmodified['holds'][$attemptId]),'recheck_does_not_remove_hold');
$badAttempt=$attemptChild;
$badAttempt['posts']['max:hotel']['provider_write_attempts']=2;
reliability_reject(fn()=>monitor_hook_hold_reason($attemptId,$hold,$badAttempt),'hook_attempt_evidence_invalid_stop');
reliability_check(monitor_hook_local_attempt_failure('post_started','hook_child_failed_read_original_journal',
    ['exit_code'=>2,'error'=>'max_content_edit_readback_mismatch']),'address_error_admitted');
foreach (['hook_runtime_changed','channel_preflight_blocked_before_write','hook_native_deadline_elapsed','hook_journal_changed_stop'] as $systemError) {
    reliability_check(!monitor_hook_local_attempt_failure('post_started','hook_child_failed_read_original_journal',
        ['exit_code'=>2,'error'=>$systemError]) && !monitor_hook_local_attempt_failure('feed_started',$systemError,null),'system_stop_preserved');
}
$attemptParent['pending']['phase']='feed_started';
$attemptParent['pending']['feed_operation']='original-feed';
$attemptChild['complete']=true;
$attemptChild['posts']['telegram:hotel']=['provider_write_attempts'=>1,'edit_request_start_ms'=>1235,'plan'=>[
    'platform'=>'telegram','post_url'=>'telegram-post','monitor_price'=>['tourvisor_hotel_id'=>$attemptId,'record_id'=>$attemptRecord]]];
$finished=monitor_hook_apply_attempt_readback($attemptParent,$attemptChild,array_fill_keys(array_keys($oldPosts),'target'),
    array_fill_keys(array_keys($oldFeeds),'target'),1700000000);
reliability_check($finished['pending']===null && $finished['holds']===[]
    && $finished['completed'][$attemptId]['feed_operation']==='original-feed','exact_five_surface_readback_complete');
echo 'MONITOR_PRICE_RELIABILITY_OK checks='.$checks.' history_bytes='.$largeBytes." local_fixture_only=1 production_writes=0\n";

<?php
declare(strict_types=1);
require_once __DIR__.'/monitor-price-hook-contract.php';

$checks=0;
function tv1582_history_check(bool $ok):void {
    global $checks;
    if(!$ok)throw new RuntimeException('history test failed '.($checks+1));
    ++$checks;
}
function tv1582_history_reject(callable $fn,string $reason):void {
    try{$fn();}catch(RuntimeException $e){tv1582_history_check($e->getMessage()===$reason);return;}
    throw new RuntimeException('expected '.$reason);
}
function tv1582_test_line(array $state):string {return json_encode($state,JSON_THROW_ON_ERROR)."\n";}

$at=strtotime('2026-12-01T02:00:46Z');
$cycle=monitor_hook_nightly_gate([],$at+71,gmdate('c',$at),MONITOR_TV1582_RUN)['cycle'];
$state=['schema'=>1,'pending'=>['phase'=>'post_started','operation'=>MONITOR_TV1582_OPERATION,
    'tourvisor_hotel_id'=>1582,'child_failure'=>['exit_code'=>2,'error'=>'max_read_failed']],
    'completed'=>[42=>['prior'=>'unrelated']], 'holds'=>[12=>['at'=>'unrelated']], 'nightly_cycle'=>$cycle];
$track=monitor_tv1582_start_history($state); // Pure state transition fixture; real admission uses the full pinned byte stream.
tv1582_history_check($track['stage']==='post_started');
$bad=$state;$bad['pending']['tourvisor_hotel_id']=42;
tv1582_history_reject(fn()=>monitor_tv1582_start_history($bad),'hook_tv1582_original_pending_changed');
$small=fopen('php://temp','w+');fwrite($small,tv1582_test_line($state));
$ordinary=monitor_hook_read_history($small);
tv1582_history_check(monitor_tv1582_history_stage($ordinary)===null);
tv1582_history_check(isset($ordinary['attempted_runs']['run:'.MONITOR_TV1582_RUN]));

$files=[];
foreach(['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml'] as $name){
    $files[]=['name'=>$name,'sha256'=>hash('sha256',$name),'bytes'=>1729,'rows'=>1000,'expected_previous_sha256'=>hash('sha256','before-'.$name)];
}
$feed=$state;
$feed['pending']['phase']='feed_started';
$feed['pending']['feed_operation']=monitor_hook_feed_operation(MONITOR_TV1582_OPERATION,'20261201');
$feed['pending']['files']=$files;
$started=monitor_tv1582_advance_history($track,$feed);
tv1582_history_check($started['stage']==='feed_started');
$bad=$feed;unset($bad['holds'][12]);
tv1582_history_reject(fn()=>monitor_tv1582_advance_history($track,$bad),'hook_tv1582_unrelated_state_changed');
$bad=$feed;$bad['pending']['feed_operation']=monitor_hook_feed_operation('wrong','20261201');
tv1582_history_reject(fn()=>monitor_tv1582_advance_history($track,$bad),'hook_tv1582_feed_start_changed');
$bad=$feed;$bad['pending']['files'][1]['name']='other.xml';
tv1582_history_reject(fn()=>monitor_tv1582_advance_history($track,$bad),'hook_tv1582_feed_files_changed');

$bad=$feed;$bad['pending']['child_failure']=['exit_code'=>2,'error'=>'feed_write_failed'];
$feedFailed=monitor_tv1582_advance_history($started,$bad);
tv1582_history_check($feedFailed['stage']==='feed_started' && $feedFailed['feed_failure_seen']);
tv1582_history_reject(fn()=>monitor_tv1582_advance_history($feedFailed,$bad),'hook_tv1582_feed_failure_changed');
$done=$feed;
$done['completed'][1582]=['operation'=>MONITOR_TV1582_OPERATION,'at'=>gmdate('c',$at+60000),'feed_operation'=>$feed['pending']['feed_operation']];
$done['pending']=null;
$completed=monitor_tv1582_advance_history($started,$done);
tv1582_history_check(monitor_tv1582_advance_history($feedFailed,$done)['stage']==='feed_completed');
tv1582_history_reject(fn()=>monitor_tv1582_advance_history($track,$done),'hook_tv1582_feed_start_changed');
$bad=$done;$bad['completed'][1582]['feed_operation']='wrong';
tv1582_history_reject(fn()=>monitor_tv1582_advance_history($started,$bad),'hook_tv1582_completion_changed');

$history=['state'=>$state,'pin'=>$ordinary['pin'],'trailing_blank_lines'=>0,'tv1582'=>$track];
$history['tv1582']['offset']=strlen(tv1582_test_line($state)); // Match physical offset in this in-memory fixture.
fseek($small,0,SEEK_END);fwrite($small,tv1582_test_line($feed).tv1582_test_line($done));
$history=monitor_tv1582_history_after($small,$history);
tv1582_history_check(monitor_tv1582_history_stage($history)==='feed_completed' && $history['pin']===$ordinary['pin']);
tv1582_history_check(monitor_tv1582_history_files($history)===$files);
$hashes=array_column($files,'sha256','name');
$bad=$hashes;array_pop($bad);
tv1582_history_reject(fn()=>monitor_tv1582_close_cycle($history,$at+60060,$bad),'hook_tv1582_feed_readback_changed');
tv1582_history_reject(fn()=>monitor_tv1582_close_cycle($history,$at+59999,$hashes),'hook_tv1582_completion_unverified');
$closed=monitor_tv1582_close_cycle($history,$at+60060,array_reverse($hashes,true));
tv1582_history_check($closed['nightly_cycle']['state']==='interrupted_reconciled' && monitor_tv1582_cycle_valid($closed['nightly_cycle']));
tv1582_history_check(monitor_tv1582_advance_history($completed,$closed)['stage']==='closed');
tv1582_history_check($closed['completed']===$done['completed'] && $closed['holds']===$done['holds']);
$gate=monitor_hook_nightly_gate($closed,$at+60100,gmdate('c',$at+60080),'46723587368',['run:'.MONITOR_TV1582_RUN=>true]);
tv1582_history_check($gate['due']===true);
$replay=monitor_hook_nightly_gate($closed,$at+60100,gmdate('c',$at+60080),MONITOR_TV1582_RUN,['run:'.MONITOR_TV1582_RUN=>true]);
tv1582_history_check(!$replay['due'] && $replay['reason']==='collector_cycle_already_attempted');
fseek($small,0,SEEK_END);fwrite($small,tv1582_test_line($closed));
tv1582_history_reject(fn()=>monitor_hook_read_history($small),'hook_nightly_history_invalid'); // A lookalike suffix lacks the physical original prefix.
$bad=$closed;$bad['nightly_cycle']['recovery']['feed_sha256']['hotel-posts-max.xml']=str_repeat('0',64);
tv1582_history_reject(fn()=>monitor_tv1582_advance_history($completed,$bad),'hook_tv1582_unrelated_state_changed');
$bad=$closed;$bad['nightly_cycle']['collector_run_id']='1234';
tv1582_history_check(!monitor_tv1582_cycle_valid($bad['nightly_cycle']));
$proof=['replacement_record'=>str_repeat('a',64),
    'child_sha256'=>'faf19be49c5659c9c4aaa53f17ab47956b3e2c8033f39f29bc35153d51c3a059',
    'max_version'=>19357,'telegram_version'=>18662];
$held=monitor_tv1582_hold_superseded($track,$proof,$at+60060);
tv1582_history_check($held['pending']===null && $held['tv1582_hold']['pending']===$state['pending']);
tv1582_history_check($held['completed']===$state['completed'] && $held['holds']===$state['holds']);
tv1582_history_check(monitor_tv1582_advance_history($track,$held)['stage']==='closed');
tv1582_history_check(monitor_hook_nightly_gate($held,$at+60100,gmdate('c',$at+60080),'50000000000')['due']);
tv1582_history_check(!monitor_hook_nightly_gate($held,$at+60100,gmdate('c',$at+60080),MONITOR_TV1582_RUN)['due']);
tv1582_history_reject(fn()=>monitor_tv1582_hold_superseded($started,$proof,$at+60060),'hook_tv1582_superseded_proof_invalid');
foreach(['child_sha256'=>str_repeat('c',64),'telegram_version'=>18663,'replacement_record'=>substr(MONITOR_TV1582_OPERATION,-64)] as $key=>$unexpected){
    tv1582_history_reject(fn()=>monitor_tv1582_hold_superseded($track,array_replace($proof,[$key=>$unexpected]),$at+60060),'hook_tv1582_superseded_proof_invalid');
}
$bad=$held;
$bad['completed'][1582]=['operation'=>MONITOR_TV1582_OPERATION];
tv1582_history_reject(fn()=>monitor_tv1582_advance_history($track,$bad),'hook_tv1582_unrelated_state_changed');
$unanchored=fopen('php://temp','w+');fwrite($unanchored,tv1582_test_line($held));
tv1582_history_reject(fn()=>monitor_hook_read_history($unanchored),'hook_nightly_history_invalid');
fclose($unanchored);
fclose($small);
echo "TV1582 history: $checks checks passed\n";

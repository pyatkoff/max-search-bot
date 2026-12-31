<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
// Pure contracts and temporary local streams; no driver, runtime or provider is loaded.
require_once __DIR__.'/monitor-price-hook-contract.php';
require_once __DIR__.'/../../../integrations/ChannelPostIncomingAdapter.php';
$driverSource=file_get_contents(__DIR__.'/monitor-price-after-collection.php');
$incidentStart=strpos($driverSource,'/** Preserve the accepted caption');
$incidentEnd=strpos($driverSource,'function hook_reconcile_button_hold(',$incidentStart);
// Bind the TV66860 branch to synthetic identifiers only in this fixture.
$fixture66860='commercial-monitor-price-h66860-'.str_repeat('b',64);
$fixture66860Pin=hash('sha256',str_repeat('c',64).'|'.$fixture66860);
$driverSource=str_replace('10c97f2011de1f4763060305d62440b701b7823bc7ba531226d8f545d9b9a77d',$fixture66860Pin,$driverSource);
$fixture68661='commercial-monitor-price-h68661-'.str_repeat('6',64);
$pin68661=hash('sha256',str_repeat('7',64).'|'.$fixture68661);
$driverSource=str_replace('5a103f186a8dc05bc8bf80bfc8cfefa0a3017132f98cc039a80119e203bc0354',$pin68661,$driverSource);
eval(substr($driverSource,$incidentStart,$incidentEnd-$incidentStart));
$checks=0;
$attempt=['plan'=>['platform'=>'max'],'provider_edit_returned'=>false,'provider_write_attempts'=>1,'state'=>'text_edit_returned'];
$summary=static fn(array $post)=>monitor_price_max_attempt_summary(['posts'=>[$post]]);
foreach ([0,403,429,503] as $status) {
    $safe=['http_code'=>$status,'category'=>'temporary'];
    reliability_check($summary($attempt+['max_edit_failure'=>$safe+['message'=>'private']])===$safe,'bounded_transport_status');
}
$unknown=['http_code'=>null,'category'=>'unknown'];
reliability_check($summary($attempt)===$unknown && $summary($attempt+['max_edit_failure'=>['http_code'=>200,'category'=>'private']])===$unknown,'legacy_or_unknown_transport');
$returned=['provider_edit_returned'=>true]+$attempt;
foreach ([[true,'accepted'],[false,'rejected'],['true','unknown'],[1,'unknown'],[null,'unknown']] as [$flag,$ack]) {
    $observed=monitor_price_max_ack(['success'=>$flag,'message'=>'private']);
    reliability_check($observed===$ack && $summary($returned+['max_edit_ack'=>$observed])===['http_class'=>'2xx','ack'=>$ack],'max_business_result');
}
reliability_check(monitor_price_max_ack(true)==='unknown' && monitor_price_max_ack([])==='unknown'
    && $summary($returned)===['http_class'=>'2xx','ack'=>'unknown']
    && $summary($returned+['max_edit_ack'=>'private'])===$summary($returned),'never_infer_ack_from_http');
foreach ([['state'=>'confirmed'],['state'=>'edit_started'],['plan'=>['platform'=>'telegram']],['provider_write_attempts'=>2]] as $override) {
    reliability_check($summary($override+$attempt)===null,'unrelated_transport');
}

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
$mixed=[$first,$first,$withoutCycle,$last,$withoutCycle];
$mixedLines=array_map('reliability_line',$mixed);
$mixedRead=reliability_read(implode('',$mixedLines)."\n");
reliability_check($mixedRead['state']===$withoutCycle && $mixedRead['trailing_blank_lines']===1
    && $mixedRead['attempted_runs']===$read['attempted_runs']
    && $mixedRead['attempted_runs']===monitor_hook_attempted_collector_runs($mixedLines),'history_replay_changed');
foreach(["{\n","null\n","false\n"] as $invalidLine){
    reliability_reject(static fn()=>reliability_read($raw.$invalidLine.$raw),'hook_nightly_history_invalid');
}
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
$telegramStart='2026-12-11T02:30:02+00:00';
$telegramRun=monitor_hook_native_cycle_id($telegramStart);
$telegramOperation='commercial-monitor-price-h2591-a791a7471d91f67b290d8698c363d96c8d574d29831fb4775009bed6d2eeba56';
$telegramBinding=['tourvisor_hotel_id'=>2591,'posts'=>[
    'max'=>'https://max.ru/channel_anytour/AaHp6rt9fyg','telegram'=>'https://t.me/any_toour/775']];
$telegramCycle=['night_date'=>'2026-12-11','collector_run_id'=>$telegramRun,'collection_started_at'=>$telegramStart,
    'started_at'=>'2026-12-11T02:57:30+00:00','state'=>'started',
    'native_receipt_sha256'=>'7ea916ace289cd36b918b5db929f6bd567ef7c6b82b9a1d6b3849ddff037973b'];
$telegramPending=['operation'=>$telegramOperation,'tourvisor_hotel_id'=>2591,'phase'=>'post_started','defer_feed'=>true,
    'at'=>'2026-12-11T03:02:55+00:00','collector_cycle'=>monitor_hook_preflight_cycle_identity($telegramCycle),
    'child_failure'=>['exit_code'=>2,'error'=>'telegram_button_outcome_not_confirmed']];
$telegramChild=['operation'=>$telegramOperation,'manifest_hash'=>str_repeat('d',64),'configs'=>[],
    'feed_binding'=>$telegramBinding,'posts'=>[]];
$telegramArtifact=['binding'=>$telegramBinding,'manifest_hash'=>$telegramChild['manifest_hash'],'posts'=>[]];
$telegramButton='https://t.me/anyru_bot?start=p_testpricefixture';
foreach (['max'=>['mid.max-fixture',89,'max-photo'],'telegram'=>['775',90,'telegram-photo']] as $platform=>[$mid,$publication,$photo]) {
    $target='price text for '.$platform;
    $telegramArtifact['posts'][$platform]=['publication_id'=>$publication,'version_id'=>100,'mid'=>$mid,
        'url'=>$telegramBinding['posts'][$platform],'target'=>hash('sha256',$target),'button'=>$telegramButton,'photo'=>[$platform,$photo]];
    $telegramChild['posts'][$platform.':commercial-hotel-2591-v1']=['provider_write_attempts'=>1,
        'edit_request_start_ms'=>1796958176000,'plan'=>['platform'=>$platform,'logical_id'=>'commercial-hotel-2591-v1',
            'message_id'=>$mid,'publication_id'=>$publication,'old_version_id'=>100,'post_url'=>$telegramBinding['posts'][$platform],
            'text'=>$target,'photo_signature'=>$platform.':'.$photo,'price_link'=>['url'=>$telegramButton],
            'monitor_price'=>['tourvisor_hotel_id'=>2591,'record_id'=>substr($telegramOperation,-64)]]];
}
$maxAttempt=&$telegramChild['posts']['max:commercial-hotel-2591-v1'];
$maxAttempt['state']='confirmed';
$maxAttempt['receipt']=['state'=>'sent','platform'=>'max','body_photo_button_verified'=>true,'price_link_verified'=>true,
    'message_id'=>'mid.max-fixture','publication_id'=>89,'previous_version_id'=>100,'version_id'=>101];
unset($maxAttempt);
$telegramAttempt=&$telegramChild['posts']['telegram:commercial-hotel-2591-v1'];
$telegramAttempt['state']='provider_response_recorded';
$telegramEntity=['type'=>'text_link','offset'=>0,'length'=>5,'url'=>$telegramButton];
$telegramAttempt['plan']['price_link']['telegram_entities']=[$telegramEntity];
$telegramAttempt['provider_response']=['http'=>200,'data'=>['ok'=>true,'result'=>['message_id'=>775,
    'chat'=>['id'=>-1002262666616,'username'=>'any_toour','type'=>'channel'],'caption'=>'price text for telegram',
    'photo'=>[['width'=>800,'height'=>500,'file_id'=>'fixture-photo','file_unique_id'=>'telegram-photo']],
    'reply_markup'=>['inline_keyboard'=>[[['text'=>'✈️ Узнать стоимость тура','url'=>$telegramButton]]]],
    'caption_entities'=>[$telegramEntity]]]];
$telegramAttempt['button_result']=['state'=>'requires_attention','reason'=>'provider_read_failed','publication_id'=>90,'version_id'=>101,'reconcile_only'=>false,
    'receipt'=>['write_attempts'=>0]];
unset($telegramAttempt);
$telegramPending['attempt_readback']=$telegramArtifact;
$telegramState=['schema'=>1,'pending'=>$telegramPending,'nightly_cycle'=>$telegramCycle,'holds'=>[],
    'completed'=>[800=>['operation'=>'earlier record']],
    'feed_batch'=>['cycle'=>$telegramPending['collector_cycle'],'started'=>null,'pairs'=>array_fill_keys([77625,50869,51238,43236,2810],['confirmed fixture'])]];
$telegramNow=strtotime('2026-12-11T04:20:00Z');
$telegramHold=monitor_hook_hold_telegram_button_attempt($telegramState,$telegramChild,$telegramNow);
reliability_check($telegramHold['pending']===null && $telegramHold['feed_batch']===$telegramState['feed_batch']
    && $telegramHold['completed']===$telegramState['completed'],'telegram_prewrite_read_failure_retains_the_five_confirmed_siblings');
$telegramAddressHold=$telegramHold['holds'][2591];
reliability_check(monitor_hook_hold_reason(2591,$telegramAddressHold,$telegramChild)==='partial_write_or_readback_unavailable'
    && !monitor_hook_attempt_recheck_due($telegramAddressHold,'later-cycle'),'telegram_durable_hold_never_auto_rechecks_or_replays');
reliability_check($telegramHold['nightly_cycle']['attempt_recovery']['post_writes']===0
    && $telegramHold['nightly_cycle']['attempt_recovery']['feed_writes']===0,'telegram_original_cycle_closes_without_any_external_write');
$sameCycle=monitor_hook_attempted_collector_runs([reliability_line($telegramHold)]);
$sameNative=['collection_started_at'=>$telegramStart,'collector_run_id'=>$telegramRun,'deadline'=>strtotime('2026-12-11T03:04:59Z')];
$newStart='2026-12-11T04:00:02+00:00';
$newRun=monitor_hook_native_cycle_id($newStart);
$newNative=['collection_started_at'=>$newStart,'collector_run_id'=>$newRun,'deadline'=>strtotime('2026-12-11T04:31:00Z'),
    'receipt_sha256'=>str_repeat('f',64)];
reliability_check(isset($sameCycle['run:'.$telegramRun]) && !monitor_hook_nightly_gate($telegramHold,
    strtotime('2026-12-11T02:59:00Z'),$telegramStart,$telegramRun,$sameCycle,$sameNative)['due']
    && monitor_hook_nightly_gate($telegramHold,$telegramNow,$newStart,$newRun,$sameCycle,$newNative)['due'],
    'only_a_distinct_native_cycle_can_continue');
foreach ([
    static function(array &$state,array &$child):void { $state['nightly_cycle']['native_receipt_sha256']=str_repeat('e',64); },
    static function(array &$state,array &$child):void { $state['pending']['phase']='feed_started'; },
    static function(array &$state,array &$child):void { $state['feed_batch']['pairs'][2591]=[]; },
    static function(array &$state,array &$child):void { $state['feed_batch']['started']=['operation'=>'possibly written']; },
    static function(array &$state,array &$child):void { $child['complete']=true; },
    static function(array &$state,array &$child):void { unset($child['posts']['telegram:commercial-hotel-2591-v1']); },
    static function(array &$state,array &$child):void { $child['posts']['telegram:commercial-hotel-2591-v1']['button_result']['state']='sent'; },
    static function(array &$state,array &$child):void { $child['posts']['telegram:commercial-hotel-2591-v1']['button_result']['receipt']['write_attempts']=1; },
    static function(array &$state,array &$child):void { $child['posts']['telegram:commercial-hotel-2591-v1']['button_result']['reason']='edit_outcome_unknown'; },
    static function(array &$state,array &$child):void { unset($state['feed_batch']['pairs'][2810]); },
    static function(array &$state,array &$child):void { $state['pending']['operation']='different-original'; },
    static function(array &$state,array &$child):void { $child['posts']['telegram:commercial-hotel-2591-v1']['provider_response']['data']['result']['message_id']=774; },
    static function(array &$state,array &$child):void { $child['posts']['telegram:commercial-hotel-2591-v1']['provider_response']['data']['result']['photo'][0]['file_unique_id']='other'; },
    static function(array &$state,array &$child):void { unset($child['posts']['telegram:commercial-hotel-2591-v1']['provider_response']['data']['result']['reply_markup']); },
    static function(array &$state,array &$child):void { unset($child['posts']['telegram:commercial-hotel-2591-v1']['provider_response']['data']['result']['caption_entities']); },
    static function(array &$state,array &$child):void { $child['posts']['telegram:commercial-hotel-2591-v1']['button_result']['version_id']=100; },
    static function(array &$state,array &$child):void { $child['posts']['telegram:commercial-hotel-2591-v1']['plan']['old_version_id']=99; },
] as $mutateTelegram) {
    $foreignState=$telegramState;$foreignChild=$telegramChild;
    $mutateTelegram($foreignState,$foreignChild);
    reliability_reject(fn()=>monitor_hook_hold_telegram_button_attempt($foreignState,$foreignChild,$telegramNow),
        'hook_telegram_button_evidence_changed_stop');
}

// The next incident has no feed batch. An accepted caption is not a verified button edit.
$emptyCase=$telegramState;
unset($emptyCase['feed_batch']);
$start66860='2026-12-14T05:30:02+00:00';
$emptyCase['nightly_cycle']=['night_date'=>'2026-12-14','collector_run_id'=>monitor_hook_native_cycle_id($start66860),
    'collection_started_at'=>$start66860,'started_at'=>'2026-12-14T05:55:57+00:00','state'=>'started',
    'native_receipt_sha256'=>str_repeat('c',64)];
$pending66860=&$emptyCase['pending'];
$pending66860['collector_cycle']=monitor_hook_preflight_cycle_identity($emptyCase['nightly_cycle']);
$pending66860['at']='2026-12-14T06:08:53+00:00';
$pending66860['operation']=$fixture66860;
$pending66860['tourvisor_hotel_id']=66860;
$binding66860=['tourvisor_hotel_id'=>66860,'posts'=>[
    'max'=>'https://max.ru/channel_anytour/AaHqRG4QLAY','telegram'=>'https://t.me/any_toour/827']];
$pending66860['attempt_readback']['binding']=$binding66860;
$child66860=$telegramChild;
$child66860['operation']=$fixture66860;
$child66860['feed_binding']=$binding66860;
$child66860['posts']=[];
foreach ($binding66860['posts'] as $platform=>$url) {
    $item=$telegramChild['posts'][$platform.':commercial-hotel-2591-v1'];
    $item['plan']['logical_id']='commercial-hotel-66860-v1';
    $item['plan']['monitor_price']['tourvisor_hotel_id']=66860;
    $item['plan']['monitor_price']['record_id']=substr($fixture66860,-64);
    $item['plan']['post_url']=$pending66860['attempt_readback']['posts'][$platform]['url']=$url;
    if ($platform==='telegram') {
        $item['plan']['message_id']=$pending66860['attempt_readback']['posts'][$platform]['mid']='827';
        $item['provider_response']['data']['result']['message_id']=827;
    }
    $child66860['posts'][$platform.':commercial-hotel-66860-v1']=$item;
}
unset($pending66860);
$now66860=strtotime('2026-12-14T07:20:00Z');
reliability_check(monitor_hook_telegram_button_pending($emptyCase),'tv66860_exact_incident_recognized');
$held66860=monitor_hook_hold_telegram_button_attempt($emptyCase,$child66860,$now66860);
reliability_check($held66860['pending']===null && !isset($held66860['feed_batch'])
    && $held66860['completed']===$emptyCase['completed']
    && $held66860['nightly_cycle']['attempt_recovery']['post_writes']===0
    && $held66860['nightly_cycle']['attempt_recovery']['feed_writes']===0
    && monitor_hook_hold_reason(66860,$held66860['holds'][66860],$child66860)==='partial_write_or_readback_unavailable'
    && !monitor_hook_attempt_recheck_due($held66860['holds'][66860],'later-cycle'),'tv66860_hold_only');
foreach ([
    static function(&$s,&$c){$s['pending']['operation'].='x';},
    static function(&$s,&$c){$s['nightly_cycle']['native_receipt_sha256']=str_repeat('a',64);},
    static function(&$s,&$c){$s['feed_batch']=['pairs'=>[],'started'=>null];},
    static function(&$s,&$c){$s['pending']['feed_operation']='unknown';},
    static function(&$s,&$c){$c['posts']['telegram:commercial-hotel-66860-v1']['button_result']['receipt']['write_attempts']=1;},
    static function(&$s,&$c){$c['posts']['telegram:commercial-hotel-66860-v1']['provider_response']['data']['result']['message_id']=775;},
    static function(&$s,&$c){$c['posts']['max:commercial-hotel-66860-v1']['state']='edit_started';},
] as $mutate) {
    $s=$emptyCase;$c=$child66860;
    $mutate($s,$c);
    reliability_reject(fn()=>monitor_hook_hold_telegram_button_attempt($s,$c,$now66860),'hook_telegram_button_evidence_changed_stop');
}

// Test the driver's two locks and original file checks against a temporary child receipt.
// One MAX edit returned. No Telegram edit or button write followed.
$maxStart='2026-12-15T01:00:01+00:00';
$maxRun=monitor_hook_native_cycle_id($maxStart);
$maxCase=$emptyCase;
$maxCase['nightly_cycle']=['night_date'=>'2026-12-15','collector_run_id'=>$maxRun,'collection_started_at'=>$maxStart,
    'started_at'=>'2026-12-15T01:24:44+00:00','state'=>'started','native_receipt_sha256'=>str_repeat('7',64)];
$maxCase['pending']['collector_cycle']=$maxIdentity=monitor_hook_preflight_cycle_identity($maxCase['nightly_cycle']);
$maxCase['pending']['at']='2026-12-15T01:26:06+00:00';
$maxCase['pending']['operation']=$fixture68661;
$maxCase['pending']['tourvisor_hotel_id']=68661;
$maxCase['pending']['child_failure']['error']='max_button_outcome_not_confirmed';
$maxCase['feed_batch']=['cycle'=>$maxIdentity,'started'=>null,
    'pairs'=>array_fill_keys([4074,108167,4091,54193,4078,4095,23766,41149,55721],['confirmed fixture'])];
$maxCase['holds'][66860]=$held66860['holds'][66860];
$maxUrl='https://max.ru/channel_anytour/AaHR2BwWCmU';
$maxChild=$child66860;
$maxChild['operation']=$fixture68661;
$maxChild['feed_binding']=$maxCase['pending']['attempt_readback']['binding']=['tourvisor_hotel_id'=>68661,
    'posts'=>['max'=>$maxUrl,'telegram'=>'https://t.me/any_toour/588']];
$maxKey='max:commercial-hotel-68661-v1';
$record=$maxChild['monitor_snapshot']['item']['offers'][0]['recordId']=substr($fixture68661,-64);
$maxChild['posts']=[$maxKey=>['state'=>'text_edit_returned','provider_edit_returned'=>true,
    'provider_write_attempts'=>1,'edit_request_start_ms'=>1797297966000,
    'plan'=>['platform'=>'max','post_url'=>$maxUrl,'monitor_price'=>['tourvisor_hotel_id'=>68661,'record_id'=>$record]],
    'button_result'=>['state'=>'requires_attention','reason'=>'provider_read_failed','reconcile_only'=>false,
        'receipt'=>['request_count'=>2,'write_attempts'=>0]]]];
$maxNow=strtotime('2026-12-15T02:51:00Z');
$heldMax=monitor_hook_hold_max_button_attempt($maxCase,$maxChild,$maxNow);
reliability_check($heldMax['pending']===null && $heldMax['completed']===$maxCase['completed']
    && $heldMax['holds'][66860]===$maxCase['holds'][66860] && $heldMax['feed_batch']===$maxCase['feed_batch']
    && $heldMax['nightly_cycle']['attempt_recovery']['post_writes']===0
    && $heldMax['nightly_cycle']['attempt_recovery']['feed_writes']===0
    && monitor_hook_hold_reason(68661,$heldMax['holds'][68661],$maxChild)==='partial_write_or_readback_unavailable'
    && !monitor_hook_attempt_recheck_due($heldMax['holds'][68661],'later'),'max_hold_only_no_retry');
$seen=monitor_hook_attempted_collector_runs([reliability_line($heldMax)]);
$laterStart='2026-12-15T02:30:01+00:00';
$laterRun=monitor_hook_native_cycle_id($laterStart);
$laterReceipt=['collection_started_at'=>$laterStart,'collector_run_id'=>$laterRun,'deadline'=>strtotime($laterStart)+1800,
    'receipt_sha256'=>str_repeat('8',64)];
reliability_check(isset($seen['run:'.$maxRun]) && monitor_hook_nightly_gate($heldMax,$maxNow,$laterStart,$laterRun,$seen,$laterReceipt)['due'],
    'max_later_cycle_can_check_prior_feed');
foreach ([
    static function(&$s,&$c){$s['pending']['operation'].='a';},
    static function(&$s,&$c){$s['nightly_cycle']['native_receipt_sha256']=str_repeat('3',64);},
    static function(&$s,&$c){unset($s['feed_batch']['pairs'][4074]);},
    static function(&$s,&$c){$s['feed_batch']['started']=[];},
    static function(&$s,&$c){$s['pending']['feed_operation']='unexpected';},
    static function(&$s,&$c){$c['posts']['telegram']=[];},
    static function(&$s,&$c,$k){$c['posts'][$k]['provider_edit_returned']=false;},
    static function(&$s,&$c,$k){$c['posts'][$k]['button_result']['receipt']['write_attempts']=1;},
    static function(&$s,&$c,$k){$c['posts'][$k]['button_result']['reason']='other';},
    static function(&$s,&$c,$k){$c['posts'][$k]['provider_write_attempts']=2;},
    static function(&$s,&$c){$c['complete']=true;},
] as $mutate){
    $s=$maxCase;$c=$maxChild;$mutate($s,$c,$maxKey);
    reliability_reject(fn()=>monitor_hook_hold_max_button_attempt($s,$c,$maxNow),'hook_max_button_evidence_changed_stop');
}
$maxBytes=reliability_line($maxChild);
$maxProof=hash('sha256',hash('sha256',reliability_line($maxCase)).'|'.$fixture68661.'|'.hash('sha256',$maxBytes));
$root=sys_get_temp_dir().'/telegram-price-fixture-'.bin2hex(random_bytes(6));
$dir=$root.'/'.$telegramOperation;
reliability_check(mkdir($dir,0700,true),'telegram_fixture_directory');
$receipt=$dir.'/receipt.jsonl';
$bytes=reliability_line($telegramChild);
$bytes66860=reliability_line($child66860);
$proof66860=hash('sha256',$fixture66860.'|'.hash('sha256',$bytes66860));
file_put_contents($receipt,$bytes);
$driver=str_replace('e23f91e4cf0610b4dfab4ed4e1d6422d67fff01036b2b5a8e44e1b18390f2dce',$maxProof,file_get_contents(__DIR__.'/monitor-price-after-collection.php'));
$from=strpos($driver,'function hook_reconcile_button_hold(');
$to=strpos($driver,'function hook_can_recover_interrupted_attempt(',$from);
eval('namespace TelegramPriceHoldFixture;'
    .' function hook_need(bool $ok,string $reason):void { if (!$ok) throw new \\RuntimeException($reason); }'
    .' function hook_git(array $args,string $error):string { return "1b8f343c521af8a359e5c5a4f4c4e5f5938f8d6b"; }'
    .' function hook_runtime():string { return "fixture-app"; }'
    .' function hook_append($lock,array $state):void { $GLOBALS["telegramPriceAppends"][]=$state; }'
    .str_replace(['/var/www/anytoour/data/channel-post-operations','5e82812a2164b28a8fd558da078b2e0b1bbdf0812d1a638da59605f2a607edb6','4f41aaca1dc78b36352921264c307a616604f74f061b8c7c0b6fbc455c1d6b75'],
        [$root,hash('sha256',$bytes),$proof66860],substr($driver,$from,$to-$from)));
$cwd=getcwd();
chdir(__DIR__.'/../../..');
$active=fopen($receipt,'rb');
try{
    $GLOBALS['telegramPriceAppends']=[];
    $state=$telegramState;
    reliability_check(flock($active,LOCK_EX|LOCK_NB),'telegram_original_writer_fixture_is_active');
    $apply=static function(callable $permit)use(&$state):void {
        TelegramPriceHoldFixture\hook_reconcile_button_hold($state,null,'fixture-app',$permit);
    };
    reliability_reject(fn()=>$apply(static function():void { throw new RuntimeException('unexpected_permit_read'); }),
        'hook_telegram_button_receipt_busy_stop');
    flock($active,LOCK_UN);
    file_put_contents($receipt,$bytes."\n");
    reliability_reject(fn()=>$apply(static function():void { throw new RuntimeException('unexpected_permit_read'); }),
        'hook_telegram_button_evidence_changed_stop');
    file_put_contents($receipt,$bytes);
    reliability_reject(fn()=>$apply(static function():void { throw new RuntimeException('fixture_permit_revoked'); }),
        'fixture_permit_revoked');
    reliability_check($state===$telegramState && $GLOBALS['telegramPriceAppends']===[],'no_hold_when_writer_busy_or_permit_revoked');
    $apply(static function()use($active):void {
        reliability_check(!flock($active,LOCK_EX|LOCK_NB),'original_child_locked_during_permit');
    });
    reliability_check($GLOBALS['telegramPriceAppends']===[$state] && $state['pending']===null && file_get_contents($receipt)===$bytes
        && $state['feed_batch']===$telegramState['feed_batch'],'driver_appends_only_the_global_hold_and_preserves_siblings');

    $dir66860=$root.'/'.$fixture66860;
    reliability_check(mkdir($dir66860,0700),'prepare_empty_batch_case');
    $file66860=$dir66860.'/receipt.jsonl';
    try {
        $GLOBALS['telegramPriceAppends']=[];
        $state=$emptyCase;
        file_put_contents($file66860,$bytes66860."\n");
        reliability_reject(fn()=>$apply(static function(){throw new RuntimeException('unexpected_permit_read');}),
            'hook_telegram_button_evidence_changed_stop');
        file_put_contents($file66860,$bytes66860);
        reliability_reject(fn()=>$apply(static function(){throw new RuntimeException('fixture_permit_revoked');}),
            'fixture_permit_revoked');
        reliability_check($state===$emptyCase && !$GLOBALS['telegramPriceAppends'],'tv66860_unchanged_on_error');
        $apply(static function(){});
        reliability_check($GLOBALS['telegramPriceAppends']===[$state] && file_get_contents($file66860)===$bytes66860
            && $state['pending']===null && !isset($state['feed_batch']) && isset($state['holds'][66860]),
            'tv66860_one_hold_original_unchanged');
        reliability_reject(fn()=>$apply(static function(){throw new RuntimeException('unexpected_permit_read');}),
            'hook_telegram_button_evidence_changed_stop');
        reliability_check($GLOBALS['telegramPriceAppends']===[$state],'tv66860_no_second_append');
    } finally {
        unlink($file66860);
        rmdir($dir66860);
    }

    $dirMax=$root.'/'.$fixture68661;
    reliability_check(mkdir($dirMax,0700),'prepare_max_case');
    $fileMax=$dirMax.'/receipt.jsonl';
    try {
        $state=$maxCase;
        $GLOBALS['telegramPriceAppends']=[];
        $permitMax=static function():void {};
        file_put_contents($fileMax,$maxBytes."\n");
        reliability_reject(fn()=>$apply($permitMax),'hook_max_button_evidence_changed_stop');
        file_put_contents($fileMax,$maxBytes);
        $state['feed_batch']['pairs'][4074]=['changed'];
        reliability_reject(fn()=>$apply($permitMax),'hook_max_button_evidence_changed_stop');
        $state=$maxCase;
        reliability_reject(fn()=>$apply(static function():void {throw new RuntimeException('permit_revoked');}),'permit_revoked');
        reliability_check($state===$maxCase && $GLOBALS['telegramPriceAppends']===[],'max_no_append_after_failure');
        $apply($permitMax);
        reliability_check($GLOBALS['telegramPriceAppends']===[$state] && $state['pending']===null && isset($state['holds'][68661])
            && $state['feed_batch']===$maxCase['feed_batch'] && file_get_contents($fileMax)===$maxBytes,'max_preserve_batch_and_original');
        reliability_reject(fn()=>$apply($permitMax),'hook_telegram_button_evidence_changed_stop');
        reliability_check($GLOBALS['telegramPriceAppends']===[$state],'max_no_second_append');
    } finally {
        unlink($fileMax);
        rmdir($dirMax);
    }
}finally{
    fclose($active);
    chdir($cwd);
    unlink($receipt);
    rmdir($dir);
    rmdir($root);
    unset($GLOBALS['telegramPriceAppends']);
}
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

// Evaluate the actual batch driver with in-memory post receipts and a feed transport.
// The CLI, SSH, server filesystem and real providers are outside this fixture.
$batchDriver=file_get_contents(__DIR__.'/monitor-price-after-collection.php');
$timingStart=strpos($batchDriver,'function hook_measure(');
$timingEnd=strpos($batchDriver,'function hook_read(',$timingStart);
$batchStart=strpos($batchDriver,'const HOOK_FEED_BATCH_SIZE');
$batchEnd=strpos($batchDriver,'/** Order publication work',$batchStart);
reliability_check($timingStart!==false&&$timingEnd!==false&&$batchStart!==false&&$batchEnd!==false,'batch_driver_source_missing');
eval(substr($batchDriver,$timingStart,$timingEnd-$timingStart).substr($batchDriver,$batchStart,$batchEnd-$batchStart));
function hook_need(bool $condition,string $error):void { monitor_price_require($condition,$error); }
function hook_append($lock,array $state):void { $GLOBALS['batchFixture']['persisted']=$state; }
function hook_journal(string $operation):?array { return $GLOBALS['batchFixture']['receipts'][$operation]??null; }
function hook_read(string $path,int $maximum):string { return $GLOBALS['batchFixture']['files'][basename($path)]; }
function hook_verify_public_feed(string $url,string $hash,?int $deadline):void {
    $fixture=&$GLOBALS['batchFixture'];
    $fixture['https_reads']++;
    hook_need(!$fixture['offline'],'hook_public_feed_readback_pending');
    hook_need(hash('sha256',$fixture['remote'][basename($url)]??$fixture['files'][basename($url)])===$hash,'fixture_bad_public_hash');
}
define('HOOK_WRITER_B64',base64_encode('fixture-feed-writer'));
define('HOOK_EDITOR_B64',base64_encode('fixture-editor'));
function hook_child(string $source,array $env,?array &$failure=null):array {
    $fixture=&$GLOBALS['batchFixture'];
    if($source==='fixture-editor'){
        $fixture['post_calls']++;
        if($env!==[])reliability_route_editor($env);
        return [];
    }
    reliability_check($source==='fixture-feed-writer','unexpected_batch_child');
    $fixture['feed_calls']++;
    $raw=base64_decode($env['PUBLIC_STATIC_FEED_INPUT_B64'],true);
    reliability_check(hash('sha256',$raw)===$env['PUBLIC_STATIC_FEED_INPUT_SHA256'],'batch_payload_hash');
    $input=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    $updates=[];
    foreach($input['price_updates'] as $binding){
        $updates[]=monitor_price_confirmed_journal(hook_journal($binding['operation']),$binding,time());
    }
    foreach($input['files'] as $file){
        $old=$fixture['files'][$file['name']];
        $new=base64_decode($file['content_base64'],true);
        reliability_check(hash('sha256',$old)===$file['expected_previous_sha256']
            &&hash('sha256',$new)===$file['sha256']
            &&monitor_price_render_feed($old,$updates,$file['name'],monitor_price_time($input['generated_at']))===$new,'batch_exact_writer_cas');
        $fixture['files'][$file['name']]=$new;
        if(isset($fixture['remote'][$file['name']]))$fixture['remote'][$file['name']]=$new;
    }
    return [];
}
function reliability_fixture_start(int $count, ?int $now=null):array {
    $files=[
        'hotel-posts-telegram.xml'=>['tg'], 'hotel-posts-max.xml'=>['max'], 'hotel-posts-all.xml'=>['tg','max']
    ];
    foreach($files as $name=>$platforms){
        $offers='';
        foreach(range(1,1055) as $tv)foreach($platforms as $platform){
            $offers.='<offer id="'.$platform.'_'.$tv.'"><url>https://example.test/'.$platform.'/'.$tv.'</url><description>Offer '.$tv.'</description></offer>';
        }
        $files[$name]='<?xml version="1.0" encoding="UTF-8"?>'."\n".'<yml_catalog date="2026-12-09 07:00"><shop><offers>'.$offers."</offers></shop></yml_catalog>\n";
    }
    $now??=time();$cycle=monitor_hook_nightly_gate([],$now,gmdate('c',$now),'481001')['cycle'];
    $dateFrom=gmdate('Y-m-d',$now+86400);$departure=gmdate('Y-m-d',$now+10*86400);
    $journals=[];$pendingRows=[];$templates=[];
    foreach(range(1,$count) as $tv){
        $scope=['tourvisorHotelIds'=>[$tv],'departureId'=>1,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB',
            'nightsFrom'=>5,'nightsTo'=>14,'dateFrom'=>$dateFrom,'dateTo'=>$departure];
        $offer=['price'=>100000+$tv,'recordId'=>hash('sha256',(string)$tv),'tourvisorHotelId'=>$tv,'departureId'=>1,
            'adults'=>2,'childrenCount'=>0,'currency'=>'RUB','nights'=>7,'tourId'=>(string)$tv,'roomType'=>'standard','mealId'=>7,
            'departureDate'=>$departure,'currentPriceVerified'=>false,'fullPackagePriceVerified'=>false,'availabilityVerified'=>false,
            'fuelIncluded'=>null,'source'=>'scheduled_monitor','priceKind'=>'listing_observation','ageSecondsAtExport'=>60,'expiresAt'=>gmdate('c',$now+900)];
        $snapshot=['format'=>'anytour-hotel-monitor-prices-v1','identityNamespace'=>'tourvisor','source'=>'scheduled_monitor',
            'observationWindowHours'=>36,'supplierRequests'=>0,'writes'=>0,'timeBasis'=>'database-relative; stored observation timezone is not asserted',
            'sourceUrl'=>'https://anytoour.ru/data/hotel-monitor-prices-read-v1.php','scope'=>$scope,
            'item'=>['tourvisorHotelId'=>$tv,'state'=>'observed','offers'=>[$offer]],'generatedAt'=>gmdate('c',$now)];
        $price=monitor_price_observation($snapshot,$tv,$now);
        $operation=monitor_price_operation($price);
        $binding=['tourvisor_hotel_id'=>$tv,'offer_ids'=>['max'=>'max_'.$tv,'telegram'=>'tg_'.$tv],
            'posts'=>['max'=>'https://example.test/max/'.$tv,'telegram'=>'https://example.test/tg/'.$tv],
            'destinations'=>['max'=>'https://example.test/max/'.$tv,'telegram'=>'https://example.test/tg/'.$tv]];
        $template="✈️ Туры в Hotel ".$tv."\n\n💰 [Минимальная актуальная цена тура — подтвердить перед выпуском]"
            ."\n[Город вылета · даты · ночи · состав туристов · номер · питание · время проверки]\n\nУзнать стоимость тура";
        $templates[$tv]=$template;
        $text=monitor_hook_draft($template,$price);
        $posts=[];
        foreach($binding['posts'] as $platform=>$url){
            $posts[]=['state'=>'confirmed','provider_write_attempts'=>1,'receipt'=>['platform'=>$platform,'state'=>'sent',
                'publication_id'=>2*$tv+(int)($platform==='max'),'version_id'=>100+$tv,'message_id'=>(string)$tv,
                'existing_message_reused'=>true,'body_photo_button_verified'=>true,'monitor_price'=>$price,
                'text'=>$text,'text_sha256'=>hash('sha256',$text),'post_url'=>$url]];
        }
        $manifest=hash('sha256',$operation);
        $journals[$operation]=['operation'=>$operation,'feed_binding'=>$binding,'manifest_hash'=>$manifest,
            'monitor_snapshot'=>$snapshot,'posts'=>$posts,'complete'=>true];
        $pendingRows[$tv]=['operation'=>$operation,'tourvisor_hotel_id'=>$tv,'collector_cycle'=>monitor_hook_preflight_cycle_identity($cycle),
            'at'=>gmdate('c',$now),'attempt_readback'=>['manifest_hash'=>$manifest],'requires_feed55'=>false];
    }
    $GLOBALS['batchFixture']=['offline'=>false,'revoked'=>false,'receipts'=>$journals,'templates'=>$templates,'files'=>$files,'feed_calls'=>0,'post_calls'=>0,'https_reads'=>0];
    return [['pending'=>null,'completed'=>[],'nightly_cycle'=>$cycle,'schema'=>1],
        ['updated_pairs'=>0,'updates'=>[],'deferred'=>[]],$pendingRows];
}
function reliability_fixture_permit(?array &$permit=null):void {
    hook_need(!$GLOBALS['batchFixture']['revoked'],'fixture_revoked');
    $permit=[];
}
function reliability_fixture_edit(array &$state,array &$out,array $pending):void {
    hook_fresh_write_permit($out,'reliability_fixture_permit');
    hook_child(base64_decode(HOOK_EDITOR_B64,true),[]);
    $state['pending']=$pending;
    hook_stage_feed_pair($state,null,hook_journal($pending['operation']));
}
$comparison=[];
$fixtureTime=time();
foreach([1,HOOK_FEED_BATCH_SIZE] as $size){
    [$state,$out,$rows]=reliability_fixture_start(105,$fixtureTime);
    $elapsed=hrtime(true);
    foreach($rows as $pending){
        reliability_fixture_edit($state,$out,$pending);
        if(count($state['feed_batch']['pairs'])===$size)hook_flush_feed_batch($state,null,'fixture',$out,'reliability_fixture_permit',null);
    }
    hook_flush_feed_batch($state,null,'fixture',$out,'reliability_fixture_permit',null);
    $outcome=$GLOBALS['batchFixture'];
    $comparison[$size]=['pairs'=>$out['updated_pairs'],'edits'=>$outcome['post_calls'],'flushes'=>$outcome['feed_calls'],
        'https_reads'=>$outcome['https_reads'],'elapsed_ms'=>(int)round((hrtime(true)-$elapsed)/1e6),'phases'=>hook_phase_metrics($out['timings_ms'])];
    $normalized=array_map(static fn(string $xml)=>preg_replace('/<yml_catalog date="[^"]+">/','<yml_catalog>',$xml),$outcome['files']);
    if($size===1)$singleFiles=$normalized;
    else reliability_check($singleFiles===$normalized,'batch_changed_exact_offer_bytes');
}
reliability_check($comparison[1]['flushes']===105&&$comparison[1]['https_reads']===315
    &&$comparison[10]['flushes']===11&&$comparison[10]['https_reads']===33
    &&$comparison[1]['edits']===105&&$comparison[10]['edits']===105&&$comparison[10]['pairs']===105,'batch_did_not_flush_exactly_and_once');

[$state,$out,$rows]=reliability_fixture_start(2);
reliability_fixture_edit($state,$out,$rows[1]);
$GLOBALS['batchFixture']['revoked']=true;
$edit=static function()use(&$state,&$out,$rows):void{reliability_fixture_edit($state,$out,$rows[2]);};
$flush=static function()use(&$state,&$out):void{hook_flush_feed_batch($state,null,'fixture',$out,'reliability_fixture_permit',null);};
reliability_reject($edit,'fixture_revoked');
reliability_reject($flush,'fixture_revoked');
reliability_check($GLOBALS['batchFixture']['post_calls']===1&&$GLOBALS['batchFixture']['feed_calls']===0
    &&$state['pending']===null&&$state['feed_batch']['started']===null,'write_after_revocation');
$GLOBALS['batchFixture']['revoked']=false;
hook_flush_feed_batch($state,null,'fixture',$out,'reliability_fixture_permit',null,true,static fn(int $id):array=>['state'=>'sent','version_id'=>999]);
reliability_check($GLOBALS['batchFixture']['post_calls']===1&&$GLOBALS['batchFixture']['feed_calls']===0
    &&$state['completed']===[]&&!isset($state['feed_batch'])&&$out['deferred'][0]['reason']==='confirmed_post_version_changed_before_feed',
    'changed_post_version_republished');

// Verify the pinned editor compares its live version with the preloaded manifest
// before any provider request, and the parent classifies the refusal as no-write.
$editorSource=file_get_contents(__DIR__.'/update-commercial-price-20261104-remaining1.php');
reliability_check(preg_match('/^\h*if\(\$monitorMode\)\{need\(.*monitor_publication_version_changed.*\}$/m',$editorSource,$versionGate)===1,
    'editor_live_version_gate_missing');
function need(bool $ok,string $reason):void { hook_need($ok,$reason); }
$editCalls=0;
$runVersionGate=static function(int $liveVersion)use($versionGate,&$editCalls):void{
    $monitorMode=true;$done=null;$r=['expected_version_id'=>11,'expected_post_url'=>'https://example.test/1'];
    $p=['version_id'=>$liveVersion,'snapshot'=>['post_url'=>$r['expected_post_url']]];
    eval($versionGate[0]);
    $editCalls++;
};
reliability_reject(static fn()=>$runVersionGate(12),'monitor_publication_version_changed');
reliability_check($editCalls===0&&monitor_hook_local_preflight_failure(['exit_code'=>2,'error'=>'monitor_publication_version_changed']),
    'new_post_version_was_not_held_before_provider');
$runVersionGate(11);
reliability_check($editCalls===1,'original_post_version_rejected');

[$state,$out,$rows]=reliability_fixture_start(2);
foreach($rows as $row)reliability_fixture_edit($state,$out,$row);
$GLOBALS['batchFixture']['offline']=true;
reliability_reject($flush,'hook_public_feed_readback_pending');
reliability_check($state===$GLOBALS['batchFixture']['persisted']&&$state['pending']===null&&$state['completed']===[]
    &&$state['feed_batch']['started']['ids']===[1,2],'failed_readback_lost_batch_evidence');
$GLOBALS['batchFixture']['offline']=false;
$recovered=['updated_pairs'=>0,'updates'=>[],'deferred'=>[]];
hook_flush_feed_batch($state,null,'fixture',$recovered,static function():void{throw new RuntimeException('unexpected_mutation_after_readback_failure');},null,true);
reliability_check($GLOBALS['batchFixture']['post_calls']===2&&$GLOBALS['batchFixture']['feed_calls']===1
    &&$recovered['reconciled_prior_feed_pairs']===2&&$recovered['updated_pairs']===0&&count($state['completed'])===2
    &&!isset($state['feed_batch'])&&$state['nightly_cycle']['state']==='budget_exhausted','https_recovery_replayed_a_write_or_lost_terminal');

// Exercise the real native scan, no-replay check and flush with only the transports replaced.
require_once __DIR__.'/monitor-price-telegram-ads19.php';
function reliability_driver_block(string $start,string $end):string {
    global $batchDriver;
    $from=strpos($batchDriver,$start);
    $to=strpos($batchDriver,$end,$from===false?0:$from+strlen($start));
    hook_need($from!==false&&$to!==false,'route_driver_block_changed');
    return substr($batchDriver,$from,$to-$from);
}
eval(reliability_driver_block('function hook_context(','function hook_prepare_feed('));
eval(reliability_driver_block('function hook_attempt_offer_hashes(','function hook_attempt_compare('));
eval(reliability_driver_block('function hook_route_index(','function hook_route_provider_url(')
    .reliability_driver_block('function hook_route_provider(','/** Bind only the hotel'));
final class ChannelPostRegistryService {
    public function publication(int $id):array { return $GLOBALS['batchFixture']['publications'][$id]; }
}
final class ChannelPostButtonTransport {
    public static function buttonUrl(array $post):string { return 'https://example.test/button'; }
}
function hook_get(string $url,int $max=4000000,int $timeout=40):string {
    $f=&$GLOBALS['batchFixture'];$f['route_reads']++;
    hook_need(empty($f['feed_unreachable']),'hook_http_read_failed');
    return $f['remote'][basename($url)]??$f['files'][basename($url)];
}
function hook_route_provider_url(string $platform,array $publication):string {
    $id=$publication['publication_id']??$publication['snapshot']['post_url'];
    $GLOBALS['batchFixture']['provider_reads'][]=$id;
    hook_need(($GLOBALS['batchFixture']['unavailable']??null)!==$id,'hook_route_max_unavailable');
    return $GLOBALS['batchFixture']['provider_urls'][$id]??$publication['snapshot']['post_url'];
}
function reliability_route_editor(array $env):void {
    $f=&$GLOBALS['batchFixture'];$op=$env['APPROVED_UPDATE_OPERATION'];$tv=$env['APPROVED_UPDATE_TOURVISOR_ID'];
    $raw=base64_decode($env['MANIFEST_BASE64'],true);
    $input=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    $journal=$f['planned'][$op];
    reliability_check(!isset($f['receipts'][$op])&&$journal['feed_binding']===$input['feed_binding']
        &&hash('sha256',$raw)===$env['APPROVED_MANIFEST_SHA256'],'unexpected_editor_replay_or_manifest');
    foreach($journal['posts'] as $post){
        $r=$post['receipt'];$platform=$r['platform'];$live=&$f['publications'][$r['publication_id']];
        $text=$input['rows'][0]['channel_texts'][$platform];
        reliability_check($text['expected_post_url']===$live['snapshot']['post_url']
            &&$text['expected_version_id']===$live['version_id']&&$text['new_text']===$r['text'],'unexpected_edit_target');
        $live['version_id']=$r['version_id'];$live['snapshot']['text']=$text['new_text'];
        $live['snapshot']['metadata']['monitor_price_record_id']=$r['monitor_price']['record_id'];
        $f['edits'][$platform][]=$tv;
    }
    $journal['manifest_hash']=$env['APPROVED_MANIFEST_SHA256'];$f['receipts'][$op]=$journal;
}
function reliability_route_pass(array &$state,int $pass):array {
    $f=&$GLOBALS['batchFixture'];
    $state['nightly_cycle']=monitor_hook_nightly_gate([],time(),gmdate('c'),(string)(481001+$pass))['cycle'];
    $checkWindow='reliability_fixture_permit';$registry=new ChannelPostRegistryService();
    $native=$nightly=true;$inspect=false;$installed='fixture';$lock=$promotedCutoff=null;
    $nativeReceipt=['deadline'=>time()+1800];$pairPolicy=monitor_hook_pass_policy(true,10,time());
    $routeCache=$feed55Ids=$snapshots=$roster=[];$snapshotsFetchedAt=time();
    $preloaded=['publications'=>$f['publications'],'proofs'=>$f['proofs']];
    foreach($f['planned'] as $journal){
        $binding=$journal['feed_binding'];$tv=$binding['tourvisor_hotel_id'];$snapshots[$tv]=$journal['monitor_snapshot'];
        $roster[]=['tourvisor_hotel_id'=>$tv,'hotel_id'=>$tv,'key'=>'h'.$tv,'logical_id'=>'hotel'.$tv,
            'posts'=>$binding['posts'],'feed_binding'=>$binding,'templates'=>array_fill_keys(['max','telegram'],$f['templates'][$tv]),
            'original_text_sha256'=>hash('sha256','before'),'expected_text_sha256'=>array_fill_keys(['max','telegram'],hash('sha256','before'))];
    }
    $out=['scanned_pairs'=>0,'eligible_pairs'=>0,'updated_pairs'=>0,'unchanged_pairs'=>0,'held_pairs'=>0,'updates'=>[],'deferred'=>[]];
    eval(reliability_driver_block('    foreach($roster as $rosterIndex=>$row){',"    }\n    if(\$nightly){\n        \$state['nightly_cycle']['state']="));
    return $out;
}
function reliability_route_test(string $surface,string $platform):void {
    [$state]=reliability_fixture_start(10);
    $holds=['tv630_hold'=>monitor_hook_tv630_proof(),'tv1582_hold'=>['operation'=>MONITOR_TV1582_OPERATION]];
    $state+=$holds;
    $f=&$GLOBALS['batchFixture'];$f['planned']=$f['receipts'];$f['receipts']=[];$f['route_reads']=0;
    foreach($f['planned'] as $j)foreach($j['posts'] as $post){
        $r=$post['receipt'];$tv=$j['feed_binding']['tourvisor_hotel_id'];$id=$r['publication_id'];
        $f['proofs'][$tv][$r['platform']]=$r;
        $f['publications'][$id]=['state'=>'sent','project_key'=>'anytour','platform'=>$r['platform'],'publication_id'=>$id,
            'version_id'=>1,'external_message_id'=>$r['message_id'],'snapshot'=>['text'=>'before','post_url'=>$r['post_url']]];
    }
    $target=$f['proofs'][5][$platform];$good=$target['post_url'];$bad='https://example.test/moved/5';
    $file=$surface==='public'?'hotel-posts-'.$platform.'.xml':'hotel-posts-all.xml';
    if(in_array($surface,['malformed','duplicate','unreachable'],true)){
        $f['feed_unreachable']=$surface==='unreachable';
        $f['remote'][$file]=$surface==='malformed'?'<broken>':str_replace('id="tg_6"','id="tg_5"',$f['files'][$file]);
        $stop=['malformed'=>'hook_route_xml_invalid_stop','duplicate'=>'hook_route_xml_duplicate_stop',
            'unreachable'=>'hook_route_feed_unavailable_stop'];
        reliability_reject(static fn()=>reliability_route_pass($state,1),$stop[$surface]);
        reliability_check($f['post_calls']===0&&$f['feed_calls']===0&&!isset($f['persisted']),'global_feed_fault_not_closed');
        return;
    }
    if($surface==='unresolved'){
        $first=$f['proofs'][1][$platform]['post_url'];
        $f['files'][$file]=str_replace($first.'<',$bad.'<',$f['files'][$file]);
        $f['receipts'][array_key_first($f['planned'])]=['complete'=>false];
        reliability_reject(static fn()=>reliability_route_pass($state,1),'hook_post_outcome_unresolved_stop');
        reliability_check($f['post_calls']===0&&$f['feed_calls']===0&&!isset($f['persisted']),'route_masked_unresolved');
        return;
    }
    if($surface==='provider')$f['provider_urls'][$target['publication_id']]=$bad;
    elseif($surface==='registry')$f['publications'][$target['publication_id']]['snapshot']['post_url']=$bad;
    elseif($surface==='unavailable')$f['unavailable']=$target['publication_id'];
    elseif($surface==='public')$f['remote'][$file]=str_replace($good.'<',$bad.'<',$f['files'][$file]);
    else $f['files'][$file]=str_replace($good.'<',$bad.'<',$f['files'][$file]);
    // TV5 is in the middle. A break after the mismatch would also lose TV6–TV10.
    $first=reliability_route_pass($state,1);
    $nine=[1,2,3,4,6,7,8,9,10];
    $hold=$first['deferred'][0]??[];
    reliability_check($first['scanned_pairs']===10&&$first['updated_pairs']===9&&$hold['tourvisor_hotel_id']===5,'route_scan_stopped');
    if($surface==='unavailable'){
        reliability_check(empty($first['route_held_ids'])&&$hold['reason']==='hook_route_max_unavailable','unreadable_is_not_mismatch');
    }else{
        reliability_check($first['route_held_ids']===[5]&&$hold['reason']==='route_mismatch_hold'&&$hold['platform']===$platform
            &&$hold['write_attempts']===0&&$hold['expected_url']===$good&&$hold['actual_url']===$bad,'wrong_route_hold_'.$surface);
    }
    reliability_check($f['post_calls']===9&&$f['edits']===['max'=>$nine,'telegram'=>$nine]&&$f['feed_calls']===1
        &&$f['https_reads']===3&&$f['route_reads']===3&&array_keys($state['completed'])===$nine,'unrelated_route_interrupted');
    foreach($f['files'] as $name=>$xml){
        $copies=$name==='hotel-posts-all.xml'?2:1;
        foreach(range(1,10) as $tv)reliability_check(substr_count($xml,'<price>'.(100000+$tv).'</price>')===($tv===5?0:$copies),'first_flush_missing_price');
    }
    unset($f['remote'],$f['provider_urls'],$f['unavailable']);
    $f['publications'][$target['publication_id']]['snapshot']['post_url']=$good;
    $f['files'][$file]=str_replace($bad.'<',$good.'<',$f['files'][$file]);
    // Restart from the actual checkpoint persisted by the previous pass, with the same observations.
    $state=json_decode(reliability_line($f['persisted']),true,64,JSON_THROW_ON_ERROR);
    $second=reliability_route_pass($state,2);
    $sequence=[...$nine,5];
    reliability_check($second['updated_pairs']===1&&$second['unchanged_pairs']===9&&$second['unchanged_ids']===$nine
        &&$second['deferred']===[]&&$f['edits']===['max'=>$sequence,'telegram'=>$sequence]&&$f['post_calls']===10
        &&$f['feed_calls']===2&&$f['https_reads']===6&&count($state['completed'])===10,'repaired_route_did_not_catch_up');
    foreach($f['files'] as $name=>$xml)reliability_check(substr_count($xml,'<price>100005</price>')===($name==='hotel-posts-all.xml'?2:1),'repaired_xml_price_missing');
    $third=reliability_route_pass($state,3);
    reliability_check($third['unchanged_pairs']===10&&$f['post_calls']===10&&$f['feed_calls']===2
        &&array_intersect_key($state,$holds)===$holds&&$state['pending']===null&&!isset($state['feed_batch']),'route_replay_or_holds_changed');
}
reliability_route_test('all','telegram');
reliability_route_test('public','max');
reliability_route_test('registry','telegram');
reliability_route_test('provider','telegram');
reliability_route_test('provider','max');
reliability_route_test('unavailable','max');
foreach(['malformed','duplicate','unreachable','unresolved'] as $fault)reliability_route_test($fault,'telegram');
$widget='<div data-post="example/15"><a class="tgme_widget_message_date" href="https://t.me/example/15">date</a></div>';
reliability_check(hook_route_telegram_url($widget,'example','15')==='https://t.me/example/15','tg_route_not_read');
reliability_reject(static fn()=>hook_route_telegram_url($widget,'example','16'),'hook_route_telegram_unavailable');
reliability_reject(static fn()=>hook_route_telegram_url($widget.$widget,'example','15'),'hook_route_telegram_unavailable');
reliability_reject(static fn()=>hook_route_provider(['posts'=>['max'=>'https://max.ru/demo/1']],[],time()+5),'hook_route_deadline');
$secret='https://example.test/5?token=dummy';
try{
    hook_route_check('telegram','provider','https://t.me/anytour/17',$secret);
    throw new RuntimeException('query_mismatch_accepted');
}catch(HookRouteMismatch $conflict){
    reliability_check($conflict->evidence['actual_url']==='sha256:'.hash('sha256',$secret),'raw_query_in_receipt');
}
// Recreate the distinct ad and edit destinations involved in the two original incidents.
require_once __DIR__.'/monitor-price-delivery.php';
foreach([2458,50261,106] as $tv){
    [$old,$new]=monitor_hook_telegram_redirect($tv);
    $posts=['max'=>'https://max.ru/example/1','telegram'=>$old];
    $maxAd='https://max.ru/example_bot?startapp=ad';
    $binding=['tourvisor_hotel_id'=>$tv,'posts'=>$posts,'destinations'=>['max'=>$maxAd,'telegram'=>$old],
        'offer_ids'=>['telegram'=>'tg_'.$tv,'max'=>'max_'.$tv]];
    $row=['tourvisor_hotel_id'=>$tv,'posts'=>$posts,'feed_binding'=>$binding];
    $index=['hotel-posts-max.xml'=>['max_'.$tv=>$maxAd],'hotel-posts-telegram.xml'=>['tg_'.$tv=>$new],
        'hotel-posts-all.xml'=>['max_'.$tv=>$maxAd,'tg_'.$tv=>$new]];
    $registry=static fn(int $id)=>['state'=>'sent','project_key'=>'anytour','platform'=>'telegram',
        'channel_id'=>'-1001845835645','publication_id'=>$id,'external_message_id'=>basename($new),
        'snapshot'=>['post_url'=>$new,'metadata'=>['hotel_catalog_id'=>$tv]]];
    $routed=hook_route_row($row,['local'=>$index,'public'=>$index],$registry);
    $readRoute=static fn($r)=>hook_route_row($r,['local'=>$index,'public'=>$index],$registry);
    $history=['feed_binding'=>$routed['feed_binding']];
    if($tv===2458)reliability_reject(static fn()=>delivery_original_binding($row,$history,$readRoute),'legacy_binding_unverified');
    else reliability_check(delivery_original_binding($row,$history,$readRoute)===$history['feed_binding'],'exact_transfer_missing');
    reliability_reject(static fn()=>delivery_original_binding($row,$history,null),'legacy_binding_unverified');
    reliability_reject(static fn()=>delivery_original_binding($row,$history,static fn($r)=>$r),'legacy_binding_unverified');
    $wrong=$history;
    $wrong['feed_binding']['posts']['telegram']=$new;
    reliability_reject(static fn()=>delivery_original_binding($row,$wrong,$readRoute),'legacy_binding_unverified');
    $wrong=$history;
    $wrong['feed_binding']['destinations']['max'].='x';
    reliability_reject(static fn()=>delivery_original_binding($row,$wrong,$readRoute),'legacy_binding_unverified');

    reliability_check($routed['posts']===$posts&&$routed['feed_binding']['destinations']===['max'=>$maxAd,'telegram'=>$new],
        'transferred_destination_replaced_edit_target');
    $context=['max'=>['publication_id'=>101,'snapshot'=>['post_url'=>$posts['max']]],
        'telegram'=>['publication_id'=>102,'snapshot'=>['post_url'=>$old]]];
    $GLOBALS['batchFixture']['provider_reads']=[];
    hook_route_provider($routed,$context,null);
    reliability_check($GLOBALS['batchFixture']['provider_reads']===[101,102,$new],'transferred_post_not_verified');
    $changed=$index;$changed['hotel-posts-all.xml']['tg_'.$tv]=$old;
    reliability_reject(static fn()=>hook_route_row($row,['local'=>$index,'public'=>$changed],$registry),'route_mismatch_hold');
}
echo 'MONITOR_PRICE_ROUTE_OK surfaces=all,public_max,registry,provider_tg,provider_max first=9 catchup=1 replay=0' . PHP_EOL;

echo 'MONITOR_PRICE_FEED_BATCH_FIXTURE '.json_encode($comparison,JSON_THROW_ON_ERROR)."\n";
echo 'MONITOR_PRICE_RELIABILITY_OK checks='.$checks.' history_bytes='.$largeBytes." local_fixture_only=1 production_writes=0\n";

$readyStart=strpos($driverSource,'function hook_ready_summary(');
$readyEnd=strpos($driverSource,'function hook_ready_cli(',$readyStart);
eval(substr($driverSource,$readyStart,$readyEnd-$readyStart));
$ready=['mode'=>'independent_ready_publication','ok'=>true,'roster_pairs'=>1043,'scanned_pairs'=>1043,
    'remaining_unscanned_pairs'=>0,'updated_pairs'=>0,'unchanged_pairs'=>0,'bounded_pass_stopped'=>false,
    'ready_cycle'=>['state'=>'completed'],'plan_unread'=>0,'held_pairs'=>0,
    'deferred'=>[['reason'=>'no_fresh_observation']],
    'channel_delivery'=>['telegram_waiting_ids'=>[],'telegram_backlog_ids'=>[],'telegram'=>['held'=>[]],
        'source_records'=>2,'telegram_checked_records'=>2,'xml'=>['confirmed'=>[12,15]]],
    'telegram_ads'=>['revision'=>'current','registered'=>[],'waiting'=>0,'pending'=>0,'held'=>22,'active_held'=>0,'unread'=>0]];
$clean=hook_ready_summary($ready,[]);
reliability_check($clean['ready_issues']===[] && monitor_hook_result_summary($ready)['result_status']==='partial','ready_legacy_separation');
foreach([
    ['scan',['scanned_pairs'=>1042]],['scan',['bounded_pass_stopped'=>true]],
    ['source',['deferred'=>[['reason'=>'read_failed']]]],['source',['plan_unread'=>1]],
    ['blocked',['held_pairs'=>1]],['xml',['channel_delivery'=>['xml_waiting_ids'=>[77]]]],
    ['primary',['channel_delivery'=>['telegram_backlog_ids'=>[113]]]],
    ['primary',['channel_delivery'=>['telegram_checked_records'=>1]]],
    ['primary',['telegram_withdrawal'=>['pending'=>[1]]]],
    ['additional',['telegram_ads'=>['active_held'=>1]]],['additional',['telegram_ads'=>['waiting'=>1]]],
    ['additional',['telegram_ads'=>['revision'=>null]]],['additional',['telegram_ads'=>['unresolved'=>[1]]]],
    ['verification',['telegram_ads'=>['pending'=>1]]]
] as [$reason,$change]){
    $input=array_replace_recursive($ready,$change);
    reliability_check(hook_ready_summary($input,[])['ready_issues']===[$reason],'ready_'.$reason);
}
$left=hook_ready_summary($ready,['telegram_pending'=>[12=>[]],'telegram_verify'=>[12=>[],13=>[]],'telegram_ads'=>['pending'=>[24=>[]]]]);
reliability_check($left['ready_issues']===['verification'] && $left['ready_primary_pending']===2 &&
    $left['ready_additional_pending']===1,'ready_receipts');
echo "READY status and delivery evidence OK\n";

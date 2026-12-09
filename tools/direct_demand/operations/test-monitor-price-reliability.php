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
    hook_need(hash('sha256',$fixture['files'][basename($url)])===$hash,'fixture_bad_public_hash');
}
define('HOOK_WRITER_B64',base64_encode('fixture-feed-writer'));
define('HOOK_EDITOR_B64',base64_encode('fixture-editor'));
function hook_child(string $source,array $env,?array &$failure=null):array {
    $fixture=&$GLOBALS['batchFixture'];
    if($source==='fixture-editor'){
        $fixture['post_calls']++;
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
    $journals=[];$pendingRows=[];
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
    $GLOBALS['batchFixture']=['offline'=>false,'revoked'=>false,'receipts'=>$journals,'files'=>$files,'feed_calls'=>0,'post_calls'=>0,'https_reads'=>0];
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
echo 'MONITOR_PRICE_FEED_BATCH_FIXTURE '.json_encode($comparison,JSON_THROW_ON_ERROR)."\n";
echo 'MONITOR_PRICE_RELIABILITY_OK checks='.$checks.' history_bytes='.$largeBytes." local_fixture_only=1 production_writes=0\n";

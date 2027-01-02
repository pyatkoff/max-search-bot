<?php

declare(strict_types=1);
$root=dirname(__DIR__);$tmp=sys_get_temp_dir().'/max-search-autopilot-'.bin2hex(random_bytes(4));mkdir($tmp,0777,true);
$fixtures=[
'production.json'=>['ok'=>true,'production'=>['sha'=>'abc123','branch'=>'main'],'migrations'=>[['version'=>'001','applied'=>true,'checksum_ok'=>true],['version'=>'002','applied'=>true,'checksum_ok'=>true]],'health'=>['manager_visibility_ok'=>true,'manager_response_ok'=>true],'manager_response_health'=>['pending'=>0,'overdue'=>0],'manager_push_health'=>[['manager_id'=>4,'status'=>'healthy']],'manager_visibility'=>[['manager_id'=>4,'waiting'=>0]],'handoff_integrity_health'=>['ok'=>true],'recent_messages'=>[['text'=>'SECRET CUSTOMER TEXT']]],
'live.json'=>['ok'=>true,'window_hours'=>1,'since_utc'=>'2026-08-27 16:00:00','summary'=>['sessions'=>2,'tours_opened'=>1,'flags'=>['repeated_same_input'=>1]],'sessions'=>[['conversation_id'=>101,'flags'=>['repeated_same_input'],'drop_point'=>'needs','message_tail'=>[['text'=>'SECRET LIVE TEXT']]],['conversation_id'=>102,'flags'=>[]]]],
'handoff.json'=>['ok'=>true,'summary'=>['pending'=>0]],
'website.json'=>['ok'=>true,'summary'=>['smoke'=>'ok']],
'ops.json'=>['sha'=>'abc123','migration'=>'success','snapshot'=>'success','live_sessions'=>'success','website_smoke'=>'success','health'=>'success'],
'daily.json'=>['ok'=>true,'window_hours'=>null,'since_utc'=>'2026-08-27 00:00:00','summary'=>['calendar_day'=>['conversations_started'=>2,'manager_requested'=>1]]],
'architecture.json'=>['ok'=>true,'schema_version'=>1,'generated_at'=>'2026-08-27T17:00:00Z','areas'=>['handlers'=>['files'=>10,'bytes'=>1000,'code_lines'=>200]],'hotspots'=>[['path'=>'handlers/Big.php','lines'=>900,'bytes'=>10000,'severity'=>'high']], 'signals'=>['runtime_ddl'=>[],'schema_infrastructure_ddl'=>['services/MigrationRunner.php'],'direct_sql_writes'=>['services/Example.php'],'authorization_mentions'=>[],'validation_mentions'=>[]]],
];
$fixtures['production.json']['paid_daily']=['ok'=>true,'days'=>[['date'=>'2026-08-27','paid_new'=>2,'tours_opened'=>1]]];
$fixtures['production.json']['channel_daily']=['ok'=>true,'days'=>[['date'=>'2026-08-27','channels'=>[['channel'=>'telegram','new_conversations'=>3]]]]];
$fixtures['production.json']['manager_ai_feedback']=['ok'=>true,'error'=>null,'generated_at'=>'2026-08-27T17:00:00Z','complete'=>false,'draft_limit_reached'=>true,'message_limit_reached'=>false,'counts'=>[],'window'=>['since'=>'2026-08-20 17:00:00','until'=>'2026-08-27 17:00:00','timezone'=>'UTC','days'=>7,'basis'=>'persisted_generation_cohort'],'limits'=>['draft_rows'=>1000,'message_rows'=>5000,'samples'=>10,'sample_characters'=>2000],'private_canary'=>'PRIVATE AI SUMMARY'];
$fixtures['production.json']['manager_ai_feedback_private']=[['proposed_text'=>'PRIVATE AI PROPOSAL','current_sent_text'=>'PRIVATE AI SENT','draft_id'=>str_repeat('a',32)]];
$fixtures['production.json']['manager_resource_profile']=[
    'scope'=>'host_and_mysql_global_during_manager_list_probes','started_at_utc'=>'2026-01-01T00:00:00+00:00','ended_at_utc'=>'2026-01-01T00:00:01+00:00','elapsed_ms'=>200,
    'host'=>['cpu_non_idle_pct'=>43.2,'memory_available_pct'=>['before'=>110,'after'=>40],'secret'=>'PRIVATE RESOURCE HOST'],
    'mysql'=>['gauges'=>['threads_running'=>['before'=>2,'after'=>'PRIVATE MYSQL TEXT']],'global_counter_deltas'=>['innodb_row_lock_waits'=>null,'innodb_row_lock_time'=>3,'unknown'=>'PRIVATE RESOURCE COUNTER']],
    'extra'=>'PRIVATE RESOURCE ROOT',
];
$fixtures['production.json']['manager_visibility'][0]['load_ms']=['all'=>12.3,'mine'=>4.5,'waiting'=>2.1];
$fixtures['production.json']['manager_mcp_discovery']=['sampled_count'=>1,'recent_attempts'=>[
    ['at'=>'2026-10-19T13:39:00Z','credential_header'=>'missing','http_status'=>401,'stage'=>'credentials','rpc_error'=>-32001]]];
$fixtures['production.json']['manager_preparation']=['tick'=>['available'=>true,'state'=>'awaiting_connection','stale'=>false], 'connections'=>['available'=>true,'active'=>0,'expired'=>1]];
$feed=['ok'=>true,'open'=>104,'eligible'=>103,'forecasted'=>103,'baseline'=>49,'missing_forecast'=>0,
    'pending'=>102,'covered_pending'=>102,'active'=>101,'deferred'=>1,'excluded'=>2,
    'assigned_pending'=>90,'owner_missing'=>0,'missing'=>0,'duplicates'=>0,'pages'=>2];
$legacyFeed=$feed;
foreach (['first','unassigned'] as $prefix) {
    $feed+=[$prefix.'_total'=>11,$prefix.'_shown'=>7,$prefix.'_outside'=>1,$prefix.'_queued'=>7,
        $prefix.'_manual'=>2,$prefix.'_suspended'=>1,$prefix.'_unexplained'=>0];
}
$feed+=['contextual'=>22,'aged'=>10,'backlog'=>12,'pending_backlog'=>11,'offer_reviews'=>3,
    'top_replies'=>6,'top_bookings'=>1,'top_urgent'=>1,'top_tasks'=>1,'top_offers'=>1,'top_other'=>0,
    'top_old_waits'=>0,'top_under_day'=>8,'priced_reviews'=>2,'top_priced_offers'=>1,'top_requests'=>5,
    'departure_estimates'=>4,'fit_matches'=>1,'fit_partial'=>1,'fit_mismatches'=>0,
    'top_departures'=>3,'top_fit_checked'=>1,'top_individual'=>7,'delivery_checks'=>2,
    'sales_total'=>51,'sales_top50'=>50,'sales_after50'=>1,'sales_above_floor'=>0,
    'sales_unlisted'=>4,'sales_unlisted_handoff'=>2,'sales_outside_booking'=>1,'sales_outside_soon'=>2,'sales_order_errors'=>0,
    'validation_recorded'=>0,'validation_observations'=>0,
    'validation_matched'=>0,'validation_sales'=>0,'retro_closed'=>42,'retro_matched'=>4,'retro_sales'=>1,
    'retro_signals'=>2,'retro_signal_sales'=>1,
    'recent14_open'=>48,'recent14_eligible'=>45,'recent14_forecasted'=>45,
    'recent14_individual'=>42,'recent14_behavioural'=>10,'recent14_general'=>3,
    'recent14_missing'=>0,'recent14_valued'=>12,'recent14_departures'=>17,
    'recent14_compared'=>2,'recent14_customers'=>40,'recent14_customer_individual'=>37,
    'recent14_answered'=>35,'recent14_answered_individual'=>34,'recent14_pending'=>10,
    'recent14_pending_individual'=>8,'unknown_activity_clock'=>2,
    'recent14_general_no_input'=>1,'recent14_general_clock'=>0,'recent14_general_blocked'=>0,
    'recent14_general_receipt'=>1,'recent14_general_profile'=>1,'recent14_general_other'=>0,'recent14_history_only'=>2,
    'all_individual'=>76,'all_general'=>27,'all_behavioural'=>13,'all_history_only'=>4,
    'all_general_no_input'=>8,'all_general_clock'=>3,'all_general_blocked'=>4,
    'all_general_receipt'=>4,'all_general_profile'=>5,'all_general_other'=>3,
    'offers_total'=>10,'offers_compared'=>2,'offers_no_options'=>1,'offers_no_request'=>1,
    'offers_changed'=>1,'offers_expired'=>2,'offers_unverified'=>3,'offer_scan_failed'=>0,
    'recent14_offers_detected'=>8,'top_offers_detected'=>2,'offers_prior_only'=>3,
    'recent14_prior_only'=>2,'offers_date_changed'=>1,
    'index_rows'=>80,'index_forecasted'=>79,'index_live'=>45,'index_skipped'=>59,'index_missed'=>0,
    'crm_total'=>125,'crm_total_sales'=>22,'crm_closed'=>100,'crm_sales'=>21,'crm_priced_sales'=>19,
    'crm_bound'=>55,'crm_bound_sales'=>16,'crm_forecasted'=>45,'crm_matched'=>38,
    'crm_matched_sales'=>12,'crm_amount_pairs'=>37,'crm_limited'=>1,
    'crm_quality_ready'=>1,'crm_brier_ppm'=>135000,'crm_proxy_ready'=>1,'crm_proxy_error_bps'=>2600];
foreach (['closed'=>[20,6],'dated'=>[17,5],'v3'=>[9,2],'v3_strong'=>[3,1],
    'replay'=>[7,1],'replay_strong'=>[2,0],
    'v3_missing'=>[3,2],'v3_invalid'=>[2,0],'v3_late'=>[2,1],'v3_expired'=>[1,0],
    'replay_no_input'=>[3,1],'replay_clock'=>[3,1],'replay_late'=>[2,1],'replay_unverified'=>[2,1]] as $key=>[$total,$sales]) {
    $feed['dialogue_'.$key]=$total;
    $feed['dialogue_'.$key.'_sales']=$sales;
}
$feed+=['observations_total'=>35,'observations_individual'=>30,'observations_matched'=>9,
    'observations_sales'=>3,'observations_priced'=>2,'observations_compared'=>15,
    'observations_compared_matched'=>4,'observations_compared_sales'=>1];
$extra=['customer'=>'PRIVATE FEED NAME','value_rub'=>812345,'context'=>['estimate'=>'PRIVATE FEED ESTIMATE'],
    'offer_id'=>3031,'observation_id'=>9031,'observation_text'=>'PRIVATE FEED',
    'dialogue_amount'=>924000,'dialogue_ids'=>[112233],'dialogue_note'=>'PRIVATE FEED EVIDENCE',
    'crm_sale_amount'=>873000,'crm_customer_id'=>334455,'crm_notes'=>'PRIVATE FEED OUTCOME'];
$fixtures['production.json']['manager3_feed']=$feed+$extra;
$pushDiagnostic=['schema'=>1,'manager_id'=>77,'browser_family'=>'Firefox','browser_major'=>145,'os_family'=>'macOS',
    'stage'=>'subscription_create','code'=>'AbortError','elapsed_ms'=>100,'permission'=>'granted',
    'secure_context'=>true,'worker_active'=>true,'worker_scope_matches'=>true,'web_locks'=>true,
    'key_length'=>65,'key_uncompressed'=>true,'trace'=>[['call'=>'subscribe','outcome'=>'AbortError','duration_ms'=>100,'stack'=>'PRIVATE PUSH STACK']],
    'endpoint'=>'PRIVATE PUSH ENDPOINT','token'=>'PRIVATE PUSH TOKEN','message'=>'PRIVATE PUSH ERROR'];
$pushEvent=['ts'=>'2026-10-17T15:21:09+03:00','component'=>'manager_push','event'=>'setup_failed','data'=>$pushDiagnostic,'actor'=>'PRIVATE PUSH ACTOR'];
$network=$pushEvent;$network['data']['code']='AbortError/PUSH_NETWORK';$network['data']['trace']=[
    ['call'=>'subscribe','outcome'=>'AbortError','duration_ms'=>10],['call'=>'recovery_read','outcome'=>'none','duration_ms'=>1],
    ['call'=>'retry_subscribe','outcome'=>'AbortError/PUSH_NETWORK','duration_ms'=>20]];
$unknown=$pushEvent;$unknown['data']['code']='PRIVATE PUSH CODE';
$invalid=$pushEvent;$invalid['data']['elapsed_ms']='PRIVATE PUSH DURATION';
$browser=$pushEvent;$browser['data']['browser_family']='PRIVATE PUSH BROWSER';
$successful=$pushEvent;$successful['data']['trace'][0]['outcome']='subscription';
$events=[$pushEvent,$network,$unknown,$invalid,$browser,$successful,['component'=>'other','event'=>'setup_failed','data'=>$pushDiagnostic],null];
while(count($events)<50)$events[]=['component'=>'manager_push','event'=>'delivery_failed','data'=>['error'=>'PRIVATE PUSH DELIVERY']];
$outsideSample=$pushEvent;$outsideSample['data']['code']='SecurityError';$outsideSample['data']['trace'][0]['outcome']='SecurityError';$events[]=$outsideSample;
$fixtures['production.json']['recent_manager_push_events']=$events;
$fixtures['production.json']['health']['manager_push_ok']=false;
foreach($fixtures as $name=>$data)file_put_contents($tmp.'/'.$name,json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
$cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/tools/compose_autopilot_snapshot.php').' '.implode(' ',array_map('escapeshellarg',array_map(fn($n)=>$tmp.'/'.$n,array_keys($fixtures))));
exec($cmd,$lines,$code);$raw=implode("\n",$lines);$json=json_decode($raw,true);$passed=0;$failed=0;
function aCheck(string $name,bool $ok):void{global$passed,$failed;if($ok){echo "PASS  {$name}\n";$passed++;}else{echo "FAIL  {$name}\n";$failed++;}}
aCheck('composer exits successfully',$code===0&&is_array($json)&&!empty($json['ok']));
aCheck('paid cohort aggregate survives composition',($json['paid_daily']['days'][0]['paid_new']??null)===2);
aCheck('channel aggregate survives composition',($json['channel_daily']['days'][0]['channels'][0]['new_conversations']??null)===3);
aCheck('AI aggregate preserves incomplete coverage while dropping private and unknown fields',($json['manager_ai_feedback']['ok']??null)===true&&($json['manager_ai_feedback']['complete']??null)===false&&($json['manager_ai_feedback']['draft_limit_reached']??null)===true&&!str_contains($raw,'PRIVATE AI')&&!array_key_exists('manager_ai_feedback_private',$json));
aCheck('production sha is surfaced',($json['production']['sha']??null)==='abc123');
aCheck('MCP connection evidence survives composition',($json['manager_mcp_discovery']??null)===$fixtures['production.json']['manager_mcp_discovery']);
aCheck('preparation heartbeat and connection state survive composition',($json['manager_preparation']??null)===$fixtures['production.json']['manager_preparation']);
aCheck('feed composition includes only the complete typed counters',($json['manager3_feed']??null)===$feed&&!str_contains($raw,'PRIVATE FEED'));
aCheck('migration summary is compact and healthy',($json['migrations']['total']??null)===2&&($json['migrations']['pending']??null)===0&&($json['migrations']['checksum_failures']??null)===0);
aCheck('manager health is surfaced',($json['manager']['response']['pending']??null)===0&&($json['manager']['push'][0]['status']??null)==='healthy');
aCheck('bounded real-database loading durations survive composition',($json['manager']['visibility'][0]['load_ms']??null)===['all'=>12.3,'mine'=>4.5,'waiting'=>2.1]);
aCheck('live funnel summary is surfaced',($json['live']['summary']['sessions']??null)===2&&($json['live']['summary']['tours_opened']??null)===1);
aCheck('flagged session metadata is surfaced',($json['live']['flagged_sessions'][0]['conversation_id']??null)===101&&in_array('repeated_same_input',$json['live']['flagged_sessions'][0]['flags']??[],true));
aCheck('architecture control-plane summary is surfaced',($json['architecture']['areas']['handlers']['files']??null)===10&&($json['architecture']['hotspots'][0]['path']??null)==='handlers/Big.php'&&($json['architecture']['signal_counts']['direct_sql_writes']??null)===1&&($json['architecture']['signal_counts']['runtime_ddl']??null)===0);
aCheck('compact snapshot excludes transcript text',strpos($raw,'SECRET CUSTOMER TEXT')===false&&strpos($raw,'SECRET LIVE TEXT')===false&&strpos($raw,'message_tail')===false&&strpos($raw,'recent_messages')===false);
aCheck('artifact pointers expose public-safe files only',array_keys((array)($json['artifacts']??[]))===['ops','architecture']&&($json['artifacts']['architecture']??null)==='architecture_inventory.json');
$pushSetup=$json['manager']['push_setup']??[];
aCheck('setup observations are bounded client reports and never change push health',($pushSetup['source']??null)==='client_reported'&&($pushSetup['sample_limit']??null)===50&&($pushSetup['failure_count']??null)===2&&($pushSetup['native_cause_available']??null)===false&&($json['health']['manager_push_ok']??null)===false);
aCheck('only valid native failures inside first fifty events affect code and terminal-call counts',($pushSetup['by_code']??null)===['AbortError'=>1,'AbortError/PUSH_NETWORK'=>1]&&($pushSetup['by_call']??null)===['subscribe'=>1,'retry_subscribe'=>1]);
$latest=$pushSetup['latest']??[];
aCheck('latest observation reprojects native data and validates coarse metadata and timestamp',($latest['code']??null)==='AbortError'&&($latest['browser_family']??null)==='Firefox'&&($latest['browser_major']??null)===145&&($latest['os_family']??null)==='macOS'&&($latest['ts']??null)==='2026-10-17T12:21:09Z'&&!array_key_exists('manager_id',$latest));
aCheck('raw and invalid setup observations never enter composed snapshot',!str_contains($raw,'PRIVATE PUSH')&&!str_contains($raw,'recent_manager_push_events')&&!str_contains(json_encode($pushSetup),'manager_id'));
file_put_contents($tmp.'/composed.json',$raw);
$publicLines=[];exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/tools/sanitize_public_diagnostics.php').' '.escapeshellarg($tmp.'/composed.json'),$publicLines,$publicCode);
$publicRaw=implode("\n",$publicLines);$public=json_decode($publicRaw,true);
aCheck('public diagnostics retain fixed-category MCP failure evidence',($public['manager_mcp_discovery']??null)===$fixtures['production.json']['manager_mcp_discovery']);
$resource=$public['manager']['resource_profile']??[];
aCheck('public diagnostics retain only typed aggregate resource metrics', ($resource['elapsed_ms']??null)===200 && ($resource['host']['cpu_non_idle_pct']??null)===43.2 && ($resource['host']['memory_available_pct']??null)===['before'=>null,'after'=>40] && ($resource['mysql']['gauges']['threads_running']??null)===['before'=>2,'after'=>null] && array_key_exists('innodb_row_lock_waits',$resource['mysql']['global_counter_deltas']??[]) && $resource['mysql']['global_counter_deltas']['innodb_row_lock_waits']===null && ($resource['mysql']['global_counter_deltas']['innodb_row_lock_time']??null)===3 && !str_contains($raw,'PRIVATE RESOURCE') && !str_contains($raw,'PRIVATE MYSQL TEXT'));
aCheck('public diagnostics retain aggregate preparation health',($public['manager_preparation']??null)===$fixtures['production.json']['manager_preparation']);
aCheck('feed coverage survives the actual publication path',($public['manager3_feed']??null)===$feed&&!str_contains($publicRaw,'PRIVATE FEED'));
$failedFeed=['ok'=>false];
$anomaly=array_replace($feed,['ok'=>false,'covered_pending'=>101,'owner_missing'=>1,'missing'=>1]);
require_once $root.'/services/Manager3FeedHealth.php';
require_once $root.'/tools/sanitize_public_diagnostics.php';
$archive=['archive_sends'=>12,'archive_bound'=>9,'archive_requests'=>4,'archive_partial'=>2,
    'archive_options'=>6,'archive_cards'=>2,'archive_links'=>6,'archive_pages'=>3];
$projected=publicManager3Inventory($feed+$archive+['archive_source_ids'=>[321]]);
$expectedArchive=$feed+$archive;
ksort($projected);
ksort($expectedArchive);
aCheck('only aggregate sent pairs survive publication', $projected===$expectedArchive
    && publicManager3Inventory($feed+['archive_sends'=>12])===['ok'=>false]
    && publicManager3Inventory($feed+['archive_pages'=>7]+$archive)===['ok'=>false]
    && publicManager3Inventory($feed+['archive_requests'=>8]+$archive)===['ok'=>false]);
$groups=publicManager3OutcomeGroups();
$outcomes=array_intersect_key($feed,array_flip(array_merge(...array_values($groups))));
$coverage=array_diff_key($feed,$outcomes);
$testRead=static function(string $probe)use($groups,$coverage,$outcomes):array {
    return $probe==='inventory' ? $coverage : array_intersect_key($outcomes,array_flip($groups[$probe]));
};
$fresh=Manager3FeedHealth::snapshot($testRead);
$valid=$coverage+['checks'=>$fresh['checks']]+$outcomes;
$limited=Manager3FeedHealth::snapshot(static function(string $probe)use($testRead):array {
    if ($probe==='inventory') throw new RuntimeException('audit_limit');
    return $testRead($probe);
});
$frozen=['ok'=>false,'checks'=>$limited['checks']]+$outcomes;
aCheck('inventory failure preserves independently measured sales only', $limited['checks']['inventory'][0]==='limit'
    && $limited['ok']===false && !isset($limited['open']) && $limited['crm_sales']===21 && $limited['dialogue_closed_sales']===6);
$broken=Manager3FeedHealth::snapshot(static function(string $probe)use($testRead):array {
    if ($probe==='crm') throw new PDOException('PRIVATE FEED DATABASE EXCEPTION');
    return $testRead($probe);
});
aCheck('private exception messages never enter a new snapshot', $broken['checks']['crm'][0]==='database'
    && !isset($broken['crm_total']) && $broken['ok']===true && $broken['dialogue_closed']===20
    && !str_contains(json_encode($broken),'PRIVATE'));
$noCrm=array_diff_key($valid,array_flip($groups['crm']));
$noCrm['checks']['crm'][0]='invalid';
$unsafe=$fresh;
$unsafe['checks']['inventory'][0]='PRIVATE FEED OPERATOR';
$invalid=$valid;
$invalid['checks']['inventory'][0]='invalid';
$oldChecks=$valid;
unset($oldChecks['checks']['observations']);
$oldChecks=array_diff_key($oldChecks,array_flip(['observations_total','observations_individual',
    'observations_matched','observations_sales','observations_priced','observations_compared',
    'observations_compared_matched','observations_compared_sales']));
$noObservations=$oldChecks;
$noObservations['checks']['observations']=['invalid',$valid['checks']['observations'][1]??0];
$ledger=['observations_closed'=>12,'observations_closed_sales'=>5,
    'observations_pending'=>2,'observations_pending_sales'=>1];
$metrics=['observations_quality_ready'=>0,'observations_brier_ppm'=>0,'observations_proxy_ready'=>0,'observations_proxy_error_bps'=>0];
$trips=['crm_trip_pending'=>3,'crm_trip_pending_sales'=>1,'crm_trip_matched'=>25,'crm_trip_sales'=>12,
    'crm_trip_priced'=>10,'crm_trip_quality_ready'=>1,'crm_trip_brier_ppm'=>140000,'crm_trip_proxy_ready'=>1,
    'crm_trip_proxy_error_bps'=>2100];
$reasons=['dialogue_before_records'=>11,'dialogue_before_records_sales'=>3,'dialogue_no_prior'=>3,
    'dialogue_no_prior_sales'=>1,'dialogue_prior_unverified'=>2,'dialogue_prior_unverified_sales'=>0,
    'dialogue_prior_confirmed'=>1,'dialogue_prior_confirmed_sales'=>1];
$withMetrics=$fresh+$trips+$reasons+$ledger+$metrics;
$newGroups=publicManager3OutcomeGroups($withMetrics);
$measured=$coverage+['checks'=>$fresh['checks']];
foreach ($newGroups as $group) $measured+=array_intersect_key($withMetrics,array_flip($group));
$noDialogue=array_diff_key($valid,array_flip($groups['dialogue']));
$noDialogue['checks']['dialogue'][0]='invalid';
$gaps=['offers_gap_history_window'=>0,'offers_gap_scope'=>0,'offers_gap_receipt'=>0,
    'offers_gap_clock'=>1,'offers_gap_delivery'=>1,'offers_gap_cards'=>0,'offers_gap_request_context'=>0,
    'offers_gap_reply_context'=>0,'offers_gap_form'=>1,'offers_gap_other'=>0];
$cases=[
    ['new direct CRM pairing and scoring survives both projections',$withMetrics+$extra,$measured],
    ['dialogue scores require enough outcomes',['observations_brier_ppm'=>1]+$fresh+$ledger+$metrics,$noObservations],
    ['a partial score set is unknown',$fresh+$ledger+['observations_proxy_ready'=>0],$noObservations],
    ['only confirmed trips can be counted',['crm_trip_pending'=>19,'crm_trip_pending_sales'=>9]+$fresh+$trips,$noCrm],
    ['no trip score with missing prices',['crm_trip_priced'=>9]+$fresh+$trips,$noCrm],
    ['incomplete trip audit fails closed',$fresh+['crm_trip_brier_ppm'=>0],$noCrm],
    ['prior coverage reconciles both wins and losses',['dialogue_no_prior_sales'=>2]+$fresh+$reasons,$noDialogue],
    ['incomplete prior coverage is unavailable',$fresh+['dialogue_prior_unverified'=>0],$noDialogue],
    ['the fifty must reconcile with the whole sales lane',['sales_after50'=>0]+$feed,$failedFeed],
    ['higher value beyond the top fifty invalidates a successful audit',['sales_above_floor'=>1]+$feed,$failedFeed],
    ['a misplaced sale invalidates a successful audit',['sales_order_errors'=>2]+$feed,$failedFeed],
    ['an incomplete ranking check is not a zero',array_diff_key($feed,['sales_outside_soon'=>1]),$failedFeed],
    ['no private amounts or labels in the aggregate',['sales_above_floor'=>'PRIVATE FEED']+$feed,$failedFeed],
    ['new independent offer and CRM counts',$fresh+$ledger+$gaps+$extra,
        $coverage+$gaps+['checks'=>$fresh['checks']]+$outcomes+$ledger],
    ['legacy snapshot plus offer counts',$feed+$gaps,$feed+$gaps],
    ['a missing offer cause is not zero',$feed+['offers_gap_form'=>3],$failedFeed],
    ['offer causes must explain all unknowns',['offers_gap_clock'=>0]+$feed+$gaps,$failedFeed],
    ['no free text in offer causes',['offers_gap_clock'=>'PRIVATE FEED']+$feed+$gaps,$failedFeed],
    ['unknown maturity is not zero',$fresh+['observations_closed'=>12],$noObservations],
    ['no premature sale counted twice',['observations_closed_sales'=>3]+$fresh+$ledger,$noObservations],
    ['losses cannot overlap',['observations_closed_sales'=>6]+$fresh+$ledger,$noObservations],
    ['no provisional outcome without a closed CRM row',['observations_closed'=>10]+$fresh+$ledger,$noObservations],
    ['previous snapshot remains readable',$oldChecks,$oldChecks],
    ['sales cannot exceed matched observations',['observations_sales'=>10]+$fresh,$noObservations],
    ['offer sales cannot exceed measured outcomes',['observations_compared_sales'=>6]+$fresh,$noObservations],
    ['private recording error cannot hide inventory',['observations_total'=>'PRIVATE FEED']+$fresh,$noObservations],
    ['inconsistent offer denominator',['offers_total'=>9]+$feed,$failedFeed],
    ['historical fit never double counts a current match',['offers_prior_only'=>9]+$feed,$failedFeed],
    ['missing offer exclusion',array_diff_key($feed,['offers_changed'=>1]),$failedFeed],
    ['private offer metadata',['offers_no_request'=>[32]]+$feed,$failedFeed],
    ['new independent snapshot',$fresh+$extra,$valid],
    ['time limit survives both sanitizers',$limited+$extra+$coverage,$frozen],
    ['damaged inventory cannot invent measurements',['open'=>-1]+$fresh,$failedFeed+['checks'=>$invalid['checks']]+$outcomes],
    ['invalid sales score leaves other checks unchanged',['crm_proxy_ready'=>0]+$fresh,$noCrm],
    ['private diagnostic code',$unsafe,$failedFeed],
    ['healthy with private extras',$feed+$extra,$feed],
    ['pre-reconciliation counters remain valid',$legacyFeed+$extra,$legacyFeed],
    ['private first reply list',['first_queued'=>['conversation_id'=>55]]+$feed,$failedFeed],
    ['missing reason in an otherwise valid set',array_diff_key($feed,['unassigned_manual'=>1]),$failedFeed],
    ['incomplete reconciliation',['first_total'=>11]+$legacyFeed,$failedFeed],
    ['private contact history',['recent14_history_only'=>['text'=>'PRIVATE']]+$feed,$failedFeed],
    ['incomplete general reasons',array_diff_key($feed,['recent14_general_receipt'=>1]),$failedFeed],
    ['private diagnostic details',['recent14_general_profile'=>['text'=>'PRIVATE']]+$feed,$failedFeed],
    ['incomplete recent inventory',array_diff_key($feed,['recent14_general'=>1]),$failedFeed],
    ['private recent estimates',['recent14_valued'=>['amount'=>120000]]+$feed,$failedFeed],
    ['negative recent estimates',['recent14_individual'=>-1]+$feed,$failedFeed],
    ['never publish exact ranked rows',['top_bookings'=>['PRIVATE FEED TEXT']]+$feed,$failedFeed],
    ['incomplete real outcome comparison',array_diff_key($feed,['validation_matched'=>1]),$failedFeed],
    ['incomplete retrospective',array_diff_key($feed,['retro_closed'=>1]),$failedFeed],
    ['incomplete activity inventory',array_diff_key($feed,['all_individual'=>1]),$failedFeed],
    ['incorrect inventory balance',['all_general'=>26]+$feed,$failedFeed],
    ['missing reason for a general forecast',['all_general_other'=>2]+$feed,$failedFeed],
    ['incomplete CRM comparison',array_diff_key($feed,['crm_sales'=>1]),$failedFeed],
    ['missing dialogue exclusion',array_diff_key($feed,['dialogue_replay_clock_sales'=>1]),$failedFeed],
    ['unknown date cannot match',['dialogue_dated'=>18]+$feed,$failedFeed],
    ['unbalanced dialogue forecasts',['dialogue_v3_missing'=>2]+$feed,$failedFeed],
    ['all failures must reconcile too',['dialogue_replay_unverified_sales'=>0]+$feed,$failedFeed],
    ['strong signal needs a matched sale',['dialogue_replay_strong_sales'=>2]+$feed,$failedFeed],
    ['limited dialogue audit',['dialogue_closed'=>101]+$feed,$failedFeed],
    ['private dialogue evidence',['dialogue_dated'=>['note'=>'PRIVATE FEED EVIDENCE']]+$feed,$failedFeed],
    ['CRM observed after decision is not a forecast',['crm_matched'=>46]+$feed,$failedFeed],
    ['small cohort cannot expose a score',['crm_matched_sales'=>8]+$feed,$failedFeed],
    ['unavailable scores must not leak',['crm_proxy_ready'=>0]+$feed,$failedFeed],
    ['an aggregate must be a count',['crm_sales'=>['money'=>873000]]+$feed,$failedFeed],
    ['private retrospective text',['retro_matched'=>['text'=>'PRIVATE']]+$feed,$failedFeed],
    ['detected omissions',$anomaly+$extra,$anomaly],
    ['technical failure',$failedFeed+['error'=>'PRIVATE FEED ERROR'],$failedFeed],
    ['malformed status',['ok'=>1]+$feed,$failedFeed],
    ['nested counter',['active'=>$extra]+$feed,$failedFeed],
    ['private forecast data',['baseline'=>['amount'=>812345]]+$feed,$failedFeed],
    ['private pending data',['covered_pending'=>['name'=>'PRIVATE FEED NAME']]+$feed,$failedFeed],
    ['private owner list',['assigned_pending'=>['manager_id'=>17]]+$feed,$failedFeed],
    ['private owner details',['owner_missing'=>['login'=>'PRIVATE FEED OWNER']]+$feed,$failedFeed],
    ['string counter',['open'=>'104']+$feed,$failedFeed],
    ['boolean counter',['pending'=>true]+$feed,$failedFeed],
    ['fractional counter',['pages'=>1.5]+$feed,$failedFeed],
    ['negative counter',['missing'=>-1]+$feed,$failedFeed],
    ['partial index',array_diff_key($feed,['index_missed'=>1]),$failedFeed],
    ['private index',['index_rows'=>['conversation_id'=>1234]]+$feed,$failedFeed],
    ['partial result',['ok'=>true,'active'=>0],$failedFeed],
    ['non-object result','PRIVATE FEED STRING',$failedFeed],
];
$sanitize=escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/tools/sanitize_public_diagnostics.php').' '.escapeshellarg($tmp.'/composed.json');
foreach($cases as [$name,$input,$expected]){
    $production=$fixtures['production.json'];
    $production['manager3_feed']=$input;
    file_put_contents($tmp.'/production.json',json_encode($production));
    $composedLines=$safeLines=[];
    exec($cmd,$composedLines,$composedCode);
    $composed=json_decode(implode("\n",$composedLines),true);
    // A corrupted intermediate file must not bypass the public boundary.
    file_put_contents($tmp.'/composed.json',json_encode(['manager3_feed'=>$input,'nested'=>['manager3_feed'=>$input]]));
    exec($sanitize,$safeLines,$safeCode);
    $safe=json_decode(implode("\n",$safeLines),true);
    aCheck('feed projection at both boundaries: '.$name,$composedCode===0&&$safeCode===0&&($composed['ok']??null)===true
        &&($composed['manager3_feed']??null)===$expected&&($safe['manager3_feed']??null)===$expected
        &&($safe['nested']['manager3_feed']??null)===$expected);
}
unset($production['manager3_feed']);
file_put_contents($tmp.'/production.json',json_encode($production));
$legacyLines=[];
exec($cmd,$legacyLines,$legacyCode);
$legacy=json_decode(implode("\n",$legacyLines),true);
aCheck('older snapshots without feed data remain valid',$legacyCode===0&&($legacy['ok']??null)===true&&!array_key_exists('manager3_feed',$legacy));
aCheck('actual public sanitizer preserves only the safe composed setup summary',$publicCode===0&&!empty($public['public_redacted'])&&($public['manager']['push_setup']??null)===$pushSetup&&!str_contains($publicRaw,'PRIVATE PUSH')&&!str_contains($publicRaw,'manager_id'));
@unlink($tmp.'/composed.json');
foreach(array_keys($fixtures) as $name)@unlink($tmp.'/'.$name);@rmdir($tmp);
echo "\n--------------------------\nTOTAL ".($passed+$failed)." | PASS {$passed} | FAIL {$failed}\n";exit($failed?1:0);

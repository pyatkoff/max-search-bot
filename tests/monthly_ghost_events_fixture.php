<?php
declare(strict_types=1);

/** Uses the isolated SQLite/native MySQL quality fixture and its existing grants. */
function monthlyGhostEventsRegression(PDO $pdo,string $connection,string $key,callable $check,callable $reject,callable $fingerprint): void
{
    $descriptor=MonthlyReplyQualityReadService::descriptor()['lanes']['prepared']['ghost_events']??[];
    $check(($descriptor['start_cursor']??null)==='qh.prepared.ghost_events.start'
        &&$descriptor['required_scopes']===['quality:read']&&!$descriptor['text_materialized'],'private_ghost_events_descriptor');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $pdo->exec("ALTER TABLE manager_prepared_replies ADD COLUMN purpose VARCHAR(20) DEFAULT 'background'");
    $pdo->exec('ALTER TABLE manager_prepared_replies ADD COLUMN ghost_id CHAR(64)');
    $pdo->exec('CREATE TEMPORARY TABLE manager_ghost_trigger_latency(job_id CHAR(64) UNIQUE,incoming_message_id BIGINT,
        has_draft INTEGER,saved_ms BIGINT,ready_ms BIGINT,trigger_source VARCHAR(5),trigger_attempt_ms BIGINT,
        queue_lane VARCHAR(7),stop_stage VARCHAR(24),worker_enter_ms BIGINT,sol_request_ms BIGINT,claimed_ms BIGINT,
        job_lookup_started_ms BIGINT,job_lookup_finished_ms BIGINT)');
    $pdo->exec('CREATE INDEX manager_ghost_trigger_window ON manager_ghost_trigger_latency(trigger_attempt_ms)');
    $pdo->exec('CREATE TEMPORARY TABLE manager_ghost_modes(job_id CHAR(64) PRIMARY KEY,
        requested_tier VARCHAR(7),served_tier VARCHAR(12),result_kind VARCHAR(12),focus_cabinet VARCHAR(8),output_tokens INTEGER,decided_ms BIGINT)');
    $pdo->exec('CREATE TEMPORARY TABLE manager_ghost_sol_metrics(job_id CHAR(64) PRIMARY KEY,
        request_started_ms BIGINT,input_tokens INTEGER,cached_tokens INTEGER,fallback_attempted INTEGER,
        ttfb_ms INTEGER,total_ms INTEGER)');
    if($mysql)$pdo->exec('ALTER TABLE manager_prepared_replies MODIFY proposal_json VARBINARY(32768)');
    $release=1797723041;$now=$release+2*86400;$from=$now-7*86400;
    $service=new MonthlyReplyQualityReadService($pdo,static fn()=>$now,static fn()=>$key);
    $read=static fn(string $which='start_cursor')=>$service->inventory(1,$connection,['cursor'=>$descriptor[$which]]);
    $empty=$read();
    $check($empty['counts']['generated']===0&&$empty['counts']['shown_per_generated']===null
        &&$empty['counts']['accepted_per_shown']===null,'empty_ghost_events_has_no_invented_rates');
    // A changed prompt/schema also changes job IDs. Preserve the outgoing contract in the reader
    // and add a frozen historical case before updating this canary.
    $check(ManagerPreparedReplyService::automaticJobId(9001,16000001)===
        'a620d2af8afe80e1a8a76170454e403636cc3f47095759f122075f92377d4975',
        'ghost_contract_changed_preserve_previous_binding_before_updating_fixture');
    // Frozen automatic keys for this synthetic conversation, starting with #2201 and #2207.
    $job=static fn(int $i):string=>match($i){
        16000001=>'a620d2af8afefced6e7b7a88d13ad83206b9a6b504e6ad7fceaa2f6b412666ed',
        16000002=>'a620d2af8afef92cfcb3de3bbcdc78839c5d19a4a2ae1cd76c7c47074b70df44',
        16000003=>'a620d2af8afe'.str_repeat('f',52), // Wrong job ID, same reserved prefix.
        16000004=>'a620d2af8afe4831db377670950338ba4c08384c488fc67f2555588a987967ac',
        17000001=>'a620d2af8afe21e946a5e9a4d35f2aec682f272bf0f021811b5e1d499c03ddf1', // #2206
        17000002=>'a620d2af8afe3fd30c29392ab79ccb63546aa58ebe19d0e13dca09d8cc9516cc', // #2243
        17000003=>'a620d2af8afe4e10147a0214c93618e1850203a98f296b64bf39045f415a50b9', // #2251 through #2318
        17000004=>'a620d2af8afee89ae1a23641c283a3945edb002f0dd513b27f0d0dca9adc5c8f',
        17000005=>'a620d2af8afeb9773f6973f2c264e9992df99b3fd1ae47739369906f277788e2',
        17000006=>'a620d2af8afe643b33a2d154aceb6004f5a7c721b3bb190b257319f596a1edb9',
        17000007=>ManagerPreparedReplyService::automaticJobId(9001,17000004), // Retry of the untraced input.
        17000008=>'a620d2af8afe638b393dea39a748d7ec6d5b8be6a244a86f88e99171c9b6e35e', // #2320 fast
        17000009=>'a620d2af8afe2850243c0217f15396d4c3f344934a1db040ace67edc9905c43d', // #2320 default
        default=>ManagerPreparedReplyService::automaticJobId(9001,$i)};
    $versions=[];
    $prepare=static function(int $i,int $at,int $manager=2,bool $marked=true,int $cid=9001,array $patch=[],
        string $purpose='background',string $status='ready')use($pdo,$job,&$versions):void{
        $json=json_encode($patch+['next_action'=>'clarify','should_draft'=>true,'draft'=>'PRIVATE_DRAFT_ТЕСТ'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $hash=hash('sha256',$json);$versions[$i]=hash('sha256','ghost:v1:'.$job($i).':'.$hash);
        $sql="INSERT INTO manager_prepared_replies(job_id,conversation_id,manager_id,project_key,status,proposal_json,
            proposal_sha256,prepared_at,purpose,ghost_id) VALUES(?,?,?,'anytour',?,?,?,?,?,?)";
        $q=$pdo->prepare($sql);
        foreach([$job($i),$cid,$manager,$status,$json,$hash,gmdate('Y-m-d H:i:s',$at),$purpose,$marked?$versions[$i]:null] as $n=>$value)
            $q->bindValue($n+1,$value,$n===4?PDO::PARAM_LOB:($value===null?PDO::PARAM_NULL:PDO::PARAM_STR));
        $q->execute();
    };
    $id=14000000;
    $event=static function(int $i,string $kind,int $ts,?string $cabinet='manager2',int $manager=2,array $extra=[],int $cid=9001)
        use(&$id,$pdo,$job,&$versions):void{
        $payload=$extra+['job_id'=>$job($i),'extra'=>'PRIVATE_EVENT_CANARY'];
        if($cabinet!==null){
            $payload+=['cabinet'=>$cabinet];
            if($kind!=='observed')$payload+=['ghost_id'=>$versions[$i]];
        }
        if($ts)$payload=ConversationRecordClock::stamp($payload,$ts);
        $type=$kind==='take'?'manager_waiting_ghost_at_take':'manager_ghost_'.$kind;
        $pdo->prepare("INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,actor_id)
            VALUES(?,?,?,'manager',?,?)")->execute([++$id,$cid,$type,json_encode($payload,JSON_THROW_ON_ERROR),(string)$manager]);
    };
    foreach([1=>2,2=>3,3=>3,4=>4] as $i=>$sender)
        $pdo->prepare("INSERT INTO messages(id,conversation_id,direction,sender_type,sender_id,channel,text)
            VALUES(?,9001,'outbound','manager',?,'max','PRIVATE_REPLY_CANARY')")->execute([13000000+$i,(string)$sender]);
    $prepare(1,$from,2,false);
    $event(1,'shown',$from,null);$event(1,'accepted',$from+1,null);
    $prepare(2,$release,2,false);
    $event(2,'shown',$release,null);$event(2,'accepted',$release+1,null);
    $t=$release+10;
    $prepare(3,$t);
    foreach([3=>2150,4=>4010,5=>9550,6=>-1] as $i=>$ms){
        $pdo->prepare("INSERT INTO manager_ghost_trigger_latency(job_id,incoming_message_id,has_draft,saved_ms,ready_ms)
            VALUES(?,?,1,?,?)")->execute([$job($i),$i,$t*1000-$ms,$t*1000]);
    }
    $pdo->exec("UPDATE manager_ghost_trigger_latency SET trigger_source='event',trigger_attempt_ms=saved_ms+30,
        worker_enter_ms=saved_ms+50,sol_request_ms=saved_ms+150");
    $pdo->exec('UPDATE manager_ghost_trigger_latency SET sol_request_ms=worker_enter_ms-1 WHERE incoming_message_id=5');
    $event(3,'shown',$t,'manager2',2,['shown_ms'=>$t*1000+225,'foreground_ms'=>2374,'render_ms'=>25]);
    $event(3,'shown',$t+1,'manager2',2,['shown_ms'=>$t*1000+1150]);
    $event(3,'accepted',$t+1,'manager3'); // Not yet shown there.
    $event(3,'shown',$t+2,'manager3',2,['shown_ms'=>$t*1000+2850,'foreground_ms'=>5000]);
    $event(3,'accepted',$t+3,'manager3');$event(3,'accepted',$t+4,'manager3');
    foreach(['exact','replaced'] as $result)
        $event(3,'sent_diff',$t+5,'manager3',2,['result'=>$result,'message_id'=>13000001,'accepted'=>true]);
    $prepare(4,$t,0);
    $event(4,'take',$t+1,null,3,['ready'=>true]);$event(4,'take',$t+2,null,2,['ready'=>true]);
    $event(4,'shown',$t+3,'manager2',3,['shown_ms'=>$t*1000+3120,'foreground_ms'=>10000]);$event(4,'accepted',$t+4,'manager2',3);
    $event(4,'sent_diff',$t+5,'manager2',3,['result'=>'edited','message_id'=>13000002,'accepted'=>true]);
    $prepare(5,$t,0);
    $event(5,'take',$t+1,null,3,['ready'=>false]);$event(5,'take',$t+1,null,3,['ready'=>1]);
    $event(5,'sent_diff',$t+5,'manager2',3,['result'=>'replaced','message_id'=>13000002,'accepted'=>false]);
    $prepare(6,$t,3);
    $event(6,'shown',$t+1,'manager3',3,['shown_ms'=>$t*1000+1100]);
    $event(6,'sent_diff',$t+2,'manager3',3,['result'=>'replaced','message_id'=>13000003,'accepted'=>false]);
    $prepare(7,$t);
    $event(7,'shown',$t-1);$event(7,'shown',0);$event(7,'shown',$now);
    $event(7,'shown',$t+1,'manager3',2,['ghost_id'=>$versions[6]]);
    $event(7,'shown',$t+1,'manager3',2,[],9002);$event(7,'shown',$t+1,'manager3',3);
    $prepare(8,$t,2,false); // New events for a version generated before the upgrade.
    $event(8,'shown',$t+1);$event(8,'accepted',$t+2,'manager3');
    $event(8,'sent_diff',$t+3,'manager2',2,['result'=>'edited','message_id'=>13000004,'accepted'=>false]);
    $prepare(9,$now);$prepare(10,$from-1);
    $prepare(11,$t,2,true,9001,['next_action'=>'no_contact']);
    $prepare(12,$t,2,true,9001,['should_draft'=>1]);
    $prepare(13,$t,2,true,9001,['draft'=>" \r\n\t "]);
    $prepare(14,$t,2,true,9001,[],'open_chat');
    $prepare(15,$t,2,true,9001,[],'background','pending');
    $mode=$pdo->prepare('INSERT INTO manager_ghost_modes(job_id,requested_tier,served_tier,result_kind,focus_cabinet) VALUES(?,?,?,?,?)');
    $mode->execute([$job(3),'fast','priority','sol','manager3']);
    $mode->execute([$job(4),'default','default','sol',null]);
    $mode->execute([$job(5),'fast',null,'fallback','manager2']);
    $mode->execute([$job(6),'none',null,'local','manager3']);
    $mode->execute([$job(7),'invalid','PRIVATE_TIER','sol','PRIVATE_']);
    $mode->execute([$job(11),'fast','fast','no_draft','manager3']);
    $pdo->exec('UPDATE manager_ghost_modes SET output_tokens=64');
    $sample=$pdo->prepare('INSERT INTO manager_ghost_sol_metrics VALUES(?,?,?,?,?,?,?)');
    $sample->execute([$job(3),$t*1000-2000,4096,2048,0,1800,1900]);
    $sample->execute([$job(4),$t*1000-3860,8192,null,0,4001,4000]);
    $sample->execute([$job(5),$t*1000,300,0,1,1,1]);
    $sample->execute([$job(7),$t*1000,300,0,0,1,1]);
    // A decision may have no retained packet. Report only recorded routing facts.
    $cases=$service->inventory(1,$connection,['cursor'=>'qh.prepared.start']);
    $refs=array_column($cases['records'],'record_ref','record_id');
    $answer=static fn(int $i)=>$service->context(1,$connection,['dialogue_ref'=>$refs[$job($i)]]);
    $evidence=static fn(int $i)=>$answer($i)['generation_evidence']??null;
    $check(($evidence(3)['result_kind']??null)==='sol'&&$evidence(5)['result_kind']==='fallback'
        &&$evidence(6)['result_kind']==='local'&&$evidence(6)['requested_tier']==='none'
        &&$evidence(7)===null&&$evidence(8)===null&&!isset($answer(3)['review_source_available']),
        'prepared_mode_is_job_specific_and_never_guessed_from_automatic_prefix');
    $decision=$answer(11);
    $check($decision['generation_evidence']===['result_kind'=>'no_draft','requested_tier'=>'fast','fallback_attempted'=>null]
        &&$service->context(1,$connection,['dialogue_ref'=>$decision['input_ref']])['availability']==='not_captured_or_no_longer_retained',
        'missing_input_does_not_invent_a_provider_or_hide_a_recorded_decision');
    foreach([0,1] as $attempted){
        $sample->execute([$job(11),$t*1000,300,0,$attempted,1,1]);
        $withMetric=$answer(11);
        $check($withMetric['generation_evidence']['fallback_attempted']===(bool)$attempted
            &&$withMetric['content']['projection_sha256']===$decision['content']['projection_sha256'],
            'recorded_no_draft_fallback_flag_leaves_projection_unchanged_'.$attempted);
        $pdo->prepare('DELETE FROM manager_ghost_sol_metrics WHERE job_id=?')->execute([$job(11)]);
    }
    $sol=$read('sol_week_cursor');
    $observed=$sol['by_requested_tier']['fast'];
    $regular=$sol['by_requested_tier']['default'];
    $check($observed['generated']===1&&$observed['served_tier']===['priority'=>1]
        &&$observed['seconds']['matched_priority_le4096_le64_at_least_half']['p50']===1.9
        &&$observed['seconds']['outside_http']['p50']===0.1&&$observed['seconds']['http_first_byte']['p50']===1.8
        &&$observed['cache_known']===1&&$observed['cached_tokens']===2048,
        'sol_transport_pairs_observed_http_with_same_job_and_excludes_fallback');
    $check($regular['generated']===1&&$regular['cache_known']===0
        &&$regular['seconds']['cache_unknown']['measured']===1
        &&!isset($regular['seconds']['cache_miss'])&&!isset($regular['seconds']['outside_http'])
        &&!isset($regular['seconds']['http_first_byte'])&&!str_contains(json_encode($sol),'PRIVATE_')
        &&!str_contains(json_encode($sol),$job(3))&&$read('sol_day_cursor')['by_requested_tier']['fast']['generated']===0,
        'sol_transport_unknown_cache_inverted_timing_privacy_and_day_bound');
    foreach([1,2,14,15,16,17,18,19] as $cid)$prepare(20+$cid,$t,2,true,$cid);
    $inputId=15000000;
    $inbound=static function(int $ts,?string $text,array $meta=[],int $cid=9001,string $channel='max',
        string $direction='inbound',string $sender='customer')use($pdo,&$inputId):void{
        if($ts)$meta=ConversationRecordClock::stamp($meta,$ts);
        $pdo->prepare("INSERT INTO messages(id,conversation_id,direction,sender_type,channel,text,metadata_json,created_at)
            VALUES(?,?,?,?,?,?,?,'2020-01-01 10:00:00')")->execute([++$inputId,$cid,$direction,$sender,$channel,$text,json_encode($meta,JSON_THROW_ON_ERROR)]);
    };
    $inbound($from,'PRIVATE_CUSTOMER_TEXT');$inbound($release-1,'/starter');
    $inbound($release,null,['type'=>'message','attachments'=>[['type'=>'voice']]],11,'telegram');
    $inbound($now-1,'',['type'=>'message','attachments'=>[['type'=>'photo']]]);
    $trigger=$pdo->prepare('INSERT INTO manager_ghost_trigger_latency(incoming_message_id,trigger_source,trigger_attempt_ms) VALUES(?,?,?)');
    $trigger->execute([$inputId-3,'event',$from*1000]);$trigger->execute([$inputId-3,'event',$from*1000+1]);
    $trigger->execute([$inputId-2,'cron',$release*1000]);
    $trigger->execute([$inputId-1,'event',$release*1000-1]);$trigger->execute([$inputId,'event',$now*1000]);
    foreach(['/start',' /START link',"/start\tchoice",'/start@demo_bot campaign'] as $command)$inbound($release,$command);
    foreach(['start','bot_started','callback','spam'] as $kind)$inbound($release,'selection',['type'=>$kind]);
    $inbound($release,'bot',['is_bot'=>true]);$inbound(0,'legacy');$inbound($from-1,'old');$inbound($now,'future');
    $inbound($release,'mismatched',[],9001,'telegram');$inbound($release,'out',[],9001,'max','outbound');
    $inbound($release,'staff',[],9001,'max','inbound','manager');
    foreach([2,15,16,17,18,19] as $cid)$inbound($release,'bad scope',[],$cid);
    // At handoff the latest transcript row may be an acknowledgement. The job still binds the original input.
    foreach([3,4,5,6] as $i)$pdo->prepare('UPDATE manager_prepared_replies SET latest_message_id=? WHERE job_id=?')->execute([$i===4?104:$i,$job($i)]);
    $pdo->prepare("INSERT INTO manager_ghost_trigger_latency(job_id,incoming_message_id,has_draft,saved_ms,ready_ms)
        VALUES(?,?,1,?,?)")->execute([$job(8),99,$t*1000-1000,$t*1000]);
    $before=$fingerprint();DialogueReviewTraceStatement::$payloadBytes=0;
    $week=$read();$short=$read('three_days_cursor');$since=$read('since_2175_cursor');$marked=$read('generation_marked_cursor');
    $counts=$week['counts'];$managers=array_column($week['by_manager'],null,'manager_id');$cabs=$week['by_cabinet'];
    $kinds=$week['by_result_kind']??[];
    $check(array_map(static fn(array $g)=>$g['generated'],$kinds)===['sol'=>2,'local'=>1,'fallback'=>1,'unknown'=>4]&&$kinds['sol']['shown']===2
        &&$kinds['sol']['accepted']===2&&$kinds['sol']['sent_edited']===1&&$kinds['sol']['sent_exact']===1
        &&$kinds['local']['sent_replaced']===1&&$kinds['fallback']['shown']===0
        &&$kinds['unknown']['shown']===3&&$kinds['unknown']['accepted']===2,
        'ghost_result_kind_counts_unique_versions_not_requested_tiers_or_cabinet_events');
    $times='input_saved_to_draft_ready_seconds';
    $check($kinds['sol'][$times]['p95']===4.01&&$kinds['fallback'][$times]['p95']===9.55
        &&$kinds['local'][$times]['unmeasured']===1&&$kinds['unknown'][$times]['p95']===null
        &&$empty['by_result_kind']['sol'][$times]['p95']===null,
        'ghost_ready_tail_by_result_keeps_unknown_clocks_out_of_successes');
    $check($week['mode_evidence']['absent_before_2192']===['generated'=>3,'shown'=>3]
        &&$week['mode_evidence']['absent_since_2192']===['generated'=>0,'shown'=>0]
        &&$week['mode_evidence']['invalid']===['generated'=>1,'shown'=>0]
        &&$week['mode_evidence']['recorded']===['generated'=>4,'shown'=>3],
        'ghost_missing_telemetry_not_conflated_with_invalid_mode_or_local_draft');
    $check($week['input_saved_to_draft_ready_seconds']===['measured'=>3,'unmeasured'=>5,'p50'=>4.01,'p90'=>9.55,'max'=>9.55,'within_5s'=>2,'p95'=>9.55,'within_2s'=>0]
        &&$empty['input_saved_to_draft_ready_seconds']['p90']===null,'ghost_timing_excludes_missing_and_negative_measurements');
    $field='input_saved_to_first_shown_seconds';
    $active='already_open_input_to_first_shown_seconds';
    $ready='input_saved_to_draft_ready_seconds';
    $tiers=$week['by_requested_tier']??[];
    $check(array_map(static fn(array $group)=>$group['generated'],$tiers)===['fast'=>2,'default'=>1,'none'=>1,'unknown'=>4]
        &&$marked['by_requested_tier']['unknown']['generated']===1
        &&$empty['by_requested_tier']['fast'][$ready]['within_5s_rate']===null,
        'ghost_modes_only_verified_drafts_separate_untracked_from_local');
    $check($tiers['unknown']['result_kind']['sol']===0&&$tiers['unknown']['result_kind']['unknown']===4,
        'ghost_invalid_mode_uses_same_unknown_outcome_in_both_breakdowns');
    $fast=$tiers['fast'];$normal=$tiers['default'];$none=$tiers['none'];
    $stages=$fast['stages_seconds']??[];
    $check(($stages['measured']??null)===1&&$stages['unmeasured']===1
        &&$stages['saved_to_trigger']['p50']===0.03&&$stages['trigger_to_worker']['p90']===0.02
        &&$stages['worker_to_request']['max']===0.1&&$stages['request_to_ready']['p50']===2
        &&$normal['stages_seconds']['request_to_ready']['max']===3.86
        &&$empty['by_requested_tier']['fast']['stages_seconds']['request_to_ready']['p50']===null,
        'ghost_request_stage_percentiles_require_one_complete_ordered_event_trace');
    $m2=$cabs['manager2']['by_requested_tier']??[];$m3=$cabs['manager3']['by_requested_tier']??[];
    $check(($m2['unknown']['shown']??null)===1&&$m3['none']['shown']===1
        &&array_sum(array_column($m2,'shown'))===$cabs['manager2']['shown']
        &&array_sum(array_column($m3,'shown'))===$cabs['manager3']['shown'],
        'ghost_cabinet_breakdown_includes_local_and_unknown_requests');
    $delivery='already_open_ready_to_first_shown_seconds';
    $check(($m2['fast'][$field]['p50']??null)===2.375&&$m2['fast'][$active]['measured']===0
        &&$m3['fast'][$field]['p50']===5&&$m3['fast'][$active]['within_5s']===1&&$m3['fast'][$delivery]['p50']===2.85
        &&$m2['default'][$field]['p50']===7.13&&$m2['default'][$delivery]['max']===3.12
        &&$m3['default'][$field]['measured']===0&&$m3['default'][$field]['p50']===null
        &&$empty['by_cabinet']['manager2']['by_requested_tier']['fast'][$field]['within_5s_rate']===null,
        'ghost_requested_tier_per_observed_cabinet_never_inferred_from_the_focus_at_request');
    $check($week['inbound_with_event_attempt']===1&&$week['inbound_without_event_attempt']===3
        &&$since['inbound_with_event_attempt']===0&&$since['inbound_without_event_attempt']===2
        &&$empty['inbound_without_event_attempt']===0,'ghost_event_input_counts_unique_attempts_ignore_cron_and_impossible_clocks');
    $gaps='inbound_without_event_attempt_by_channel';
    $zero=['empty_stamped'=>0,'empty_unstamped'=>0,'text_stamped'=>0,'text_unstamped'=>0];
    $check(($week[$gaps]??null)===['max'=>['empty_stamped'=>0,'empty_unstamped'=>1,'text_stamped'=>0,'text_unstamped'=>1],
            'telegram'=>array_replace($zero,['empty_unstamped'=>1])]
        &&$empty[$gaps]===['max'=>$zero,'telegram'=>$zero]&&$marked[$gaps]===$week[$gaps],
        'ghost_unconfirmed_attempts_split_by_channel_keep_cron_and_media_and_exclude_confirmed_duplicates');
    $check($fast['served_tier']['priority']===1&&$fast['served_tier']['unknown']===1
        &&$fast['result_kind']['sol']===1&&$fast['result_kind']['fallback']===1
        &&$fast['focus_cabinet']['manager3']===1&&$fast['focus_cabinet']['manager2']===1
        &&$normal['served_tier']['default']===1&&$normal['focus_cabinet']['unknown']===1
        &&$none['result_kind']['local']===1&&$none['served_tier']['none']===1,
        'ghost_requested_and_served_tiers_are_independent_of_fallback_and_focus');
    $age='last_focus_to_first_shown_seconds';
    $check(($fast[$age]['p50']??null)===2.374&&$normal[$age]['p50']===10
        &&$none[$age]['unmeasured']===1,'ghost_focus_timer_is_separate_from_server_and_wait_for_open');
    $check($fast['shown']===1&&$fast['accepted']===1&&$fast['shown_per_generated']===0.5
        &&$fast['sent_exact']===1&&$normal['sent_edited']===1&&$none['sent_replaced']===1
        &&$fast[$ready]['measured']===2&&$fast[$ready]['within_5s_rate']===0.5
        &&$fast[$field]['measured']===1&&$fast[$field]['p50']===2.375
        &&$fast[$active]['p50']===5&&$fast[$active]['within_5s_rate']===1.0
        &&$fast['already_open_ready_to_first_shown_seconds']['p50']===2.85
        &&$normal[$ready]['within_5s_rate']===1.0&&$normal[$active]['within_5s_rate']===0.0
        &&$none[$field]['unmeasured']===1&&$none[$active]['measured']===0,
        'ghost_tier_rates_deduplicate_cabinets_and_use_the_first_confirmed_foreground_display');
    $check(($cabs['manager2'][$active]??null)===['measured'=>1,'unmeasured'=>0,'p50'=>7.13,'p90'=>7.13,'max'=>7.13,'within_5s'=>0]
        &&$cabs['manager3'][$active]===['measured'=>1,'unmeasured'=>0,'p50'=>5,'p90'=>5,'max'=>5,'within_5s'=>1]
        &&$cabs['unknown'][$active]['measured']===0,'foreground_duration_must_cover_the_full_server_interval');
    $check(($cabs['manager2'][$field]??null)===['measured'=>2,'unmeasured'=>1,'p50'=>2.375,'p90'=>7.13,'max'=>7.13,'within_5s'=>1]
        &&$cabs['manager3'][$field]===['measured'=>1,'unmeasured'=>1,'p50'=>5,'p90'=>5,'max'=>5,'within_5s'=>1]
        &&$cabs['unknown'][$field]['unmeasured']===2&&$empty['by_cabinet']['manager2'][$field]['max']===null,
        'ghost_first_impression_latency_by_cabinet_counts_five_seconds_inclusively_and_wait_for_open');
    $check($week['inbound_customer_messages']===4&&$week['inbound_by_channel']===['max'=>3,'telegram'=>1]
        &&$marked['inbound_customer_messages']===4&&$short['inbound_customer_messages']===3&&$since['inbound_customer_messages']===2,
        'ghost_events_count_timestamped_customer_media_and_text_exclude_commands_callbacks_and_bots');
    $check($week['operation']==='quality_history_ghost_events'&&$week['from_utc']===gmdate(DATE_ATOM,$from)
        &&$counts['generated']===8&&$counts['shown']===6&&$counts['accepted']===4&&$counts['sent_exact']===1
        &&$counts['sent_edited']===1&&$counts['sent_replaced']===1&&$counts['shown_without_verified_send']===3
        &&$counts['shown_per_generated']===0.75&&$counts['accepted_per_shown']===0.6667,
        'ghost_events_unique_generated_versions_validated_sends_and_unknown_gaps');
    $check($cabs['manager2']['shown']===3&&$cabs['manager3']['shown']===2&&$cabs['unknown']['shown']===2
        &&$cabs['manager2']['accepted']===1&&$cabs['manager3']['accepted']===1
        &&$cabs['manager2']['sent_edited']===1&&$cabs['manager3']['sent_exact']===1&&$cabs['manager3']['sent_replaced']===1,
        'ghost_events_cabinet_impressions_overlap_click_and_send_stay_with_cabinet');
    $check($managers[2]['generated']===5&&$managers[3]['generated']===2&&$managers[3]['sent_edited']===1
        &&$managers['']['generated']===1&&$managers['']['manager_id']===null,'ghost_events_ready_take_or_unassigned_never_current_owner');
    $check($short['from_utc']===gmdate(DATE_ATOM,$now-3*86400)&&$short['counts']['generated']===7
        &&$since['from_utc']===gmdate(DATE_ATOM,$release)&&$since['counts']['generated']===7
        &&$week['cohorts']['pre_2175']['generated']===1&&$week['cohorts']['since_2175_unmarked']['generated']===2
        &&$marked['counts']===$week['cohorts']['generation_marked']&&$marked['counts']['generated']===5,
        'ghost_events_separate_legacy_and_instrumented_cohorts');
    $json=json_encode($week,JSON_THROW_ON_ERROR);
    $check(!str_contains($json,'PRIVATE_')&&!str_contains($json,$job(1))&&!str_contains($json,$versions[3])
        &&!preg_match('/"(?:job_id|conversation_id|message_id|draft|payload_json|ghost_id)":/',$json)
        &&DialogueReviewTraceStatement::$payloadBytes===0,'ghost_events_aggregate_only_without_text_or_private_keys');
    $args=['cursor'=>$descriptor['start_cursor']];
    $reject(fn()=>$service->inventory(2,$connection,$args),'forbidden');
    $wrong=new MonthlyReplyQualityReadService($pdo,static fn()=>$now,static fn()=>$key,null,true);
    $reject(fn()=>$wrong->inventory(1,$connection,$args),'invalid_arguments');
    $calls=0;
    $revoked=new MonthlyReplyQualityReadService($pdo,static fn()=>$now,static function()use(&$calls,$key){
        if(++$calls>1)throw new DomainException();return$key;
    });
    $reject(fn()=>$revoked->inventory(1,$connection,$args),'forbidden');
    $check(!$pdo->inTransaction()&&$before===$fingerprint(),'ghost_events_authorization_rechecked_without_writes');

    // Reconcile individual retained versions through the same inventory and context permissions.
    $start='qh.prepared.ghost_comparisons.start';
    $pairs=static fn(string $cursor,int $limit=25)=>$service->inventory(1,$connection,['cursor'=>$cursor,'limit'=>$limit]);
    DialogueReviewTraceStatement::$payloadBytes=0;
    $page=$pairs($start);
    $lane=MonthlyReplyQualityReadService::descriptor()['lanes']['prepared']['ghost_comparisons']??[];
    $check(($lane['start_cursor']??null)===$start&&$lane['required_scopes']===['quality:read']&&!$lane['text_materialized']
        &&$page['quality_period']===$cases['quality_period']&&$page['bounds']==='[from,until)'
        &&!array_column($cases['records'],'ghost_comparison'),'comparisons_are_opt_in_monthly_prepared_only');
    $byJob=array_column($page['records'],null,'record_id');
    $results=array_count_values(array_column(array_column($page['records'],'ghost_comparison'),'result'));
    $check(!$page['has_more']&&count($byJob)===3&&$results['exact']===$counts['sent_exact']
        &&$results['edited']===$counts['sent_edited']&&$results['replaced']===$counts['sent_replaced']
        &&$byJob[$job(3)]['ghost_comparison']['result']==='exact'
        &&$byJob[$job(3)]['ghost_comparison']['shown_at_utc']===gmdate(DATE_ATOM,$t+2)
        &&$byJob[$job(4)]['ghost_comparison']['result']==='edited',
        'comparisons_share_first_send_cabinet_impression_version_take_and_actor_checks_with_aggregate');
    $replacement=$byJob[$job(6)];
    $link=$replacement['ghost_comparison'];
    $wire=json_encode($page,JSON_THROW_ON_ERROR);
    $check($link===['cabinet'=>'manager3','result'=>'replaced','message_id'=>'13000003',
            'shown_at_utc'=>gmdate(DATE_ATOM,$t+1),'sent_at_utc'=>gmdate(DATE_ATOM,$t+2)]
        &&$replacement['saved_at']===gmdate('Y-m-d H:i:s',$t)&&$replacement['conversation_id']==='9001'
        &&!str_contains($wire,'PRIVATE_')&&!str_contains($wire,$versions[6])
        &&!preg_match('/"(?:actor_id|manager_id|sender_id|ghost_id|payload_json|text|draft)":/',$wire)
        &&DialogueReviewTraceStatement::$payloadBytes===0&&$before===$fingerprint(),
        'comparison_metadata_is_text_free_without_manager_identifiers_or_writes');
    $refArgs=['dialogue_ref'=>$replacement['record_ref']];
    $prepared=$service->context(1,$connection,$refArgs);
    $cursor='qh.native.start';
    do{
        $native=$service->inventory(1,$connection,['cursor'=>$cursor]);
        $nativeRef=array_column($native['records'],'record_ref','dialogue_id')[$replacement['conversation_id']]??null;
        $cursor=$native['next_cursor'];
    }while(!$nativeRef&&$cursor);
    $nativePage=$service->context(1,$connection,['dialogue_ref'=>$nativeRef,'limit'=>100]);
    $message=array_column($nativePage['messages'],null,'message_id')[$link['message_id']];
    $ordinary=$service->inventory(1,$connection,['cursor'=>'qh.prepared.start']);
    $ordinaryRef=array_column($ordinary['records'],'record_ref','record_id')[$job(6)];
    $check($prepared['content']===$service->context(1,$connection,['dialogue_ref'=>$ordinaryRef])['content']
        &&$message['role']==='manager'&&$message['text']==='PRIVATE_REPLY_CANARY'&&$message['text_minimized']
        &&$prepared['generation_evidence']['result_kind']==='local','comparison_uses_existing_prepared_and_native_projections');
    $reject(fn()=>$wrong->inventory(1,$connection,['cursor'=>$start]),'invalid_arguments');
    $reject(fn()=>$wrong->context(1,$connection,$refArgs),'invalid_arguments');
    $reject(fn()=>$service->inventory(2,$connection,['cursor'=>$start]),'forbidden');
    $calls=0;
    $reject(fn()=>$revoked->inventory(1,$connection,['cursor'=>$start]),'forbidden');
    $pdo->exec('DELETE FROM messages WHERE id=13000003');
    $reject(fn()=>$service->context(1,$connection,$refArgs),'source_changed');
    $check(!in_array($job(6),array_column($pairs($start)['records'],'record_id'),true)
        &&$service->context(1,$connection,['dialogue_ref'=>$ordinaryRef])['availability']==='available',
        'deleted_send_disappears_without_invalidating_ordinary_prepared_access');
    $pdo->exec("INSERT INTO messages(id,conversation_id,direction,sender_type,sender_id,channel,text)
        VALUES(13000003,9001,'outbound','manager','3','max','PRIVATE_REPLY_CANARY')");
    $lower=strtotime($page['quality_period']['from']);
    $firstEvent=$id;
    $boundaries=[80=>$lower-1,81=>$lower,82=>$now-2,83=>$now]+array_fill(84,24,$lower+1);
    foreach($boundaries as $i=>$at){
        $prepare($i,$at,2,$i!==81); // Versioned evidence can exist for an unmarked preparation.
        $pdo->prepare("INSERT INTO messages(id,conversation_id,direction,sender_type,sender_id,channel,text)
            VALUES(?,9001,'outbound','manager','2','max','PRIVATE_BOUNDARY')")->execute([13100000+$i]);
        $event($i,'shown',max($at,$lower));
        $event($i,'sent_diff',$at+2,'manager2',2,['result'=>'replaced','message_id'=>13100000+$i,'accepted'=>false]);
    }
    $prepare(108,$lower+2);$prepare(109,$lower+2);
    $page=$pairs($start,50);
    $check($page['examined_records']===25&&$page['returned']===25&&$page['has_more']&&$page['records'][0]['record_id']===$job(81)
        &&strlen(json_encode($page,JSON_THROW_ON_ERROR))<=65536
        &&$page['records'][0]['ghost_comparison']['shown_at_utc']===gmdate(DATE_ATOM,$lower),
        'comparison_includes_exact_month_start_caps_page_and_keeps_impression_clock');
    $next=$page['next_cursor'];
    $reject(fn()=>$pairs($next.'x'),'stale_cursor');
    $reject(fn()=>$service->inventory(1,str_repeat('e',32),['cursor'=>$next]),'stale_cursor');
    $reject(fn()=>$wrong->inventory(1,$connection,['cursor'=>$next]),'invalid_arguments');
    $gap=$pairs($next,2);
    $laterReader=new MonthlyReplyQualityReadService($pdo,static fn()=>$now+60,static fn()=>$key);
    $tail=$laterReader->inventory(1,$connection,['cursor'=>$gap['next_cursor']]);
    $check($gap['has_more']&&!$gap['records']&&!$tail['has_more']&&$tail['quality_period']===$page['quality_period']
        &&array_column($tail['records'],'ghost_comparison','record_id')===array_column($byJob,'ghost_comparison','record_id'),
        'comparison_signed_pagination_crosses_empty_pages_and_excludes_upper_send_and_save');
    $pdo->exec('DELETE FROM messages WHERE id BETWEEN 13100080 AND 13100107');
    $pdo->exec('DELETE FROM conversation_events WHERE id>'.$firstEvent.' AND id<='.$id);
    for($i=80;$i<110;++$i)$pdo->prepare('DELETE FROM manager_prepared_replies WHERE job_id=?')->execute([$job($i)]);
    DialogueReviewTraceStatement::$payloadBytes=0;
    $check(isset($descriptor['delivery_cursor'],$descriptor['delivery_last_hour_cursor']),'ghost_delivery_cursors');
    $inbound($now-7200,'PRIVATE_STAMPED',['_ghost_quiet_ms'=>0]);
    $inbound($now-7200,'PRIVATE_FALSE',['_ghost_quiet_ms'=>false]);
    $inbound($now-7200,'PRIVATE_STRING',['_ghost_quiet_ms'=>'0'],11,'telegram');
    $inbound($now-7200," \t\r\n",['_ghost_quiet_ms'=>0],11,'telegram');
    foreach([5,15] as $minutes){
        $recent=$read("delivery_last_{$minutes}m_cursor");
        $check(strtotime($recent['from_utc'])===$now-$minutes*60&&strtotime($recent['until_utc'])===$now
            &&$recent['by_cabinet']['manager2']['shown']===0,'short_delivery_window_excludes_old_shows_'.$minutes);
        $check($recent[$gaps]===['max'=>array_replace($zero,['empty_unstamped'=>1]),'telegram'=>$zero],
            'ghost_delivery_event_at_upper_boundary_remains_unconfirmed_'.$minutes);
    }
    // Independent requests can arrive in either order. A lost response can coexist with a saved impression.
    $event(3,'received',$t,'manager2',2,['stage_ms'=>$t*1000+270,'foreground_ms'=>2419]);
    $event(3,'received',$t+1,'manager2',2,['stage_ms'=>$t*1000+1200,'foreground_ms'=>4000]);
    $event(3,'visible',$t+1,'manager2',2,['render_ms'=>999]);
    $event(3,'blocked',$t,'manager2',2,['reason'=>'covered']);
    $event(5,'observed',$t-5,'manager2',2,['stage_ms'=>$t*1000-5000,'foreground_ms'=>4550]);
    $event(5,'observed',$t-5,'manager3',2,['stage_ms'=>$t*1000-5000,'foreground_ms'=>4550]);
    $event(5,'received',$t+2,'manager2',2,['stage_ms'=>$t*1000+2005]);
    $event(5,'blocked',$t+2,'manager2',2,['reason'=>'typing']);
    $event(5,'blocked',$t+2,'manager2',2,['reason'=>'covered']);
    $event(7,'received',$t+1,'manager3',2,['stage_ms'=>$t*1000+1000]);
    $event(7,'visible',$t+1,'manager3',2,['render_ms'=>31]);
    $event(7,'blocked',$t+1,'manager2',2,['reason'=>'PRIVATE_REASON']);
    $event(7,'received',$t,'manager2',3);
    $event(7,'received',$t,'manager2',2,['ghost_id'=>$versions[5]]);
    $event(7,'received',$now,'manager2');
    $event(7,'received',$t-1,'manager2');
    $before=$fingerprint();DialogueReviewTraceStatement::$payloadBytes=0;
    $delivery=$read('delivery_cursor');$m2=$delivery['by_cabinet']['manager2'];$m3=$delivery['by_cabinet']['manager3'];
    $check($delivery[$gaps]===['max'=>['empty_stamped'=>0,'empty_unstamped'=>1,'text_stamped'=>1,'text_unstamped'=>2],
            'telegram'=>['empty_stamped'=>1,'empty_unstamped'=>1,'text_stamped'=>0,'text_unstamped'=>1]]
        &&array_sum(array_map('array_sum',$delivery[$gaps]))===$delivery['inbound_without_event_attempt'],
        'ghost_delivery_unconfirmed_attempts_require_integer_zero_stamp_and_reconcile_with_total');
    $check($delivery['generated']===8&&$m2['received']===2&&$m2['shown']===3&&$m2['visible']===3
        &&$m2['visible_without_shown']===0&&$m2['shown_with_unacknowledged_report']===1&&$m2['received_without_visible']===1
        &&$m2['first_obstacle_without_visible']===['typing'=>1]
        &&$m2['by_requested_tier']['fast']['received']===2,'ghost_delivery_deduplicates_distinct_stages_and_suppresses_resolved_obstacles');
    $check($m2['already_open_at_save']===2&&$m2['already_open_without_visible']===1&&$m2['observed']===1
        &&$m3['already_open_without_receipt_or_visibility']===1&&$m3['observed']===1
        &&$m2['received_to_visible_seconds']['p50']===0.025&&$m2['ready_to_receipt_logged_seconds']['p50']===0.27
        &&$m3['received']===1&&$m3['visible']===3&&$m3['shown']===2&&$m3['visible_without_shown']===1
        &&$m3['by_requested_tier']['fast'][$active]['within_5s']===1
        &&$m2['by_requested_tier']['fast'][$active]['measured']===0
        &&$m3['received_to_visible_seconds']['p50']===0.031,'ghost_delivery_preserves_first_clocks_and_evidence_before_generation');
    $wire=json_encode($delivery,JSON_THROW_ON_ERROR);
    $check(!str_contains($wire,'PRIVATE_')&&!str_contains($wire,$job(3))&&!str_contains($wire,$versions[3])
        &&DialogueReviewTraceStatement::$payloadBytes===0&&$read('delivery_last_hour_cursor')['generated']===0
        &&$read('delivery_day_cursor')['from_utc']===gmdate(DATE_ATOM,$now-86400)
        &&$before===$fingerprint()&&$read()['counts']===$counts,'ghost_delivery_read_only_private_and_does_not_change_original_funnel');
    $reject(fn()=>$service->inventory(2,$connection,['cursor'=>$descriptor['delivery_cursor']]),'forbidden');
    // No implicit attribution even at the #2192 migration boundary. Test nearest-rank p95.
    $boundary=1797788478;
    for($i=1;$i<=20;$i++){
        $keyId=8000+$i;
        $prepare($keyId,$boundary);
        $pdo->prepare('UPDATE manager_prepared_replies SET latest_message_id=? WHERE job_id=?')->execute([$keyId,$job($keyId)]);
        $pdo->prepare('INSERT INTO manager_ghost_trigger_latency(job_id,incoming_message_id,has_draft,saved_ms,ready_ms)
            VALUES(?,?,1,?,?)')->execute([$job($keyId),$keyId,$boundary*1000-$i*200,$boundary*1000]);
    }
    $event(8001,'shown',$boundary+1);
    $later=$read('generation_marked_cursor');
    $tail=$later['by_result_kind']['unknown'][$times];
    $check($later['mode_evidence']['absent_since_2192']===['generated'=>20,'shown'=>1]
        &&$tail['p95']===3.8&&$tail['max']===4&&$tail['within_2s']===10&&$tail['unmeasured']===1,
        'ghost_recent_missing_modes_p95_and_inclusive_two_second_threshold');
    $pdo->prepare("UPDATE manager_ghost_trigger_latency SET incoming_message_id=8 WHERE job_id=?")->execute([$job(8)]);
    $event(8,'shown',$t+2,'manager2',2,['shown_ms'=>$t*1000+2100]);
    foreach([(string)($t*1000+21),$t*1000-1,$t*1000+1000] as $invalid){
        $event(8,'shown',$t,'manager3',2,['shown_ms'=>$invalid]);
        $report=$read()['by_cabinet'];
        $check($report['manager3'][$field]['measured']===1&&$report['manager2'][$field]['measured']===2,
            'ghost_bad_or_missing_initial_timestamp_is_not_replaced_by_a_later_impression');
        $pdo->exec('DELETE FROM conversation_events WHERE id='.$id);
    }
    $pdo->prepare('UPDATE manager_prepared_replies SET ghost_id=? WHERE job_id=?')->execute([$versions[4],$job(3)]);
    $reject(fn()=>$read(),'source_changed');
    $reject(fn()=>$pairs($start),'source_changed');
    $pdo->prepare('UPDATE manager_prepared_replies SET ghost_id=? WHERE job_id=?')->execute([$versions[3],$job(3)]);
    for($i=0;$i<2001;$i++)$event(3,'shown',$t+10);
    $reject(fn()=>$read(),'source_limit');
    $reject(fn()=>$pairs($start),'source_limit');
    $check($service->context(1,$connection,$refArgs)['availability']==='available',
        'comparison_budget_is_per_selected_jobs_even_with_a_noisy_conversation');
    DialogueReviewTraceStatement::$payloadBytes=0;

    $which='ready_since_2187_cursor';$cut=1797767240;$ms=$cut*1000;
    $check(isset($descriptor[$which])&&$read($which)['by_lane']['mine']['ready_per_registered']===null,'ghost_ready_window_descriptor');
    $attempt=static function(?string $lane,int $delay,?string $stop=null,?int $ready=null,?int $draft=null,string $source='event')
        use($pdo,$job,&$inputId,$ms):void{
        $pdo->prepare('INSERT INTO manager_ghost_trigger_latency(job_id,incoming_message_id,has_draft,saved_ms,ready_ms,
            trigger_source,trigger_attempt_ms,queue_lane,stop_stage,worker_enter_ms) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([
            $draft===null?null:$job($inputId),$inputId,$draft,$source==='event'?$ms:null,$ready===null?null:$ms+$ready,
            $source,$ms+$delay,$lane,$stop,$ms+$delay]);
    };
    $inbound($cut,'PRIVATE_IN');$attempt('mine',0,null,5000,1);$attempt('waiting',500,'job_unavailable');
    $prepare($inputId,$cut+5);
    $inbound($cut,'PRIVATE_QUEUE');$attempt('waiting',1,'model_slot_busy');$attempt('waiting',2,'generation_lock_busy');
    $attempt('mine',3000,null,5001,1,'cron');$prepare($inputId,$cut+5);
    $inbound($cut,'PRIVATE_UNTIMED');$attempt('mine',1);$prepare($inputId,$cut+2);
    $inbound($cut,'PRIVATE_DECLINE');$attempt('mine',2,null,2000,0);
    $prepare($inputId,$cut+2,2,false,9001,['next_action'=>'no_contact','should_draft'=>false,'draft'=>null]);
    $inbound($cut,'PRIVATE_MISSING');$attempt('mine',2,'job_unavailable');
    $inbound($cut,'PRIVATE_BLANK');$attempt('waiting',1,null,4000,1);
    $prepare($inputId,$cut+4,0,true,9001,['draft'=>" \t\n"]);
    $inbound($cut,'PRIVATE_FAILURE');$attempt('waiting',1,'PRIVATE_FAILURE');
    $inbound($cut,'PRIVATE_CRON');$attempt('mine',2,null,1000,1,'cron');$prepare($inputId,$cut+1);
    foreach(['stale','failed'] as $kind){
        $inbound($cut,'PRIVATE_NO_TEXT');$attempt('ai',1,'model_deadline_exceeded');
        $pdo->prepare('UPDATE manager_ghost_trigger_latency SET job_id=? WHERE incoming_message_id=?')->execute([$job($inputId),$inputId]);
        $mode->execute([$job($inputId),'default',null,$kind,null]);
    }
    $inbound($cut,'bot lane');$attempt(null,1);
    $inbound($cut,'bot',['is_bot'=>true]);$attempt('mine',2);
    $inbound($cut,'/start link');$attempt('mine',3);
    $inbound($cut-1,'old');$attempt('mine',4);
    $inbound($cut,'future');$attempt('mine',$now*1000-$ms);
    foreach([2,15,16,17,18,19] as $cid){$inbound($cut,'bad scope',[],$cid);$attempt('mine',4);}
    DialogueReviewTraceStatement::$queries=[];DialogueReviewTraceStatement::$payloadBytes=0;
    $report=$read($which);$mine=$report['by_lane']['mine'];$waiting=$report['by_lane']['waiting'];
    $ai=$report['by_lane']['ai']??[];
    $check(($ai['registered']??null)===2&&$ai['without_verified_draft']===2
        &&$ai['without_verified_draft_by_reason']===['stale'=>1,'failed'=>1],
        'ghost_ai_lane_counts_recorded_stale_and_failed_separately_from_missing_attempts');
    $check(($ai['failed_by_stage_and_tier']??null)===['deadline_unconfirmed_stage'=>['default'=>1]]
        &&empty($mine['failed_by_stage_and_tier']),'ghost_missing_request_stamp_is_not_proof_of_no_call');
    $pdo->exec("UPDATE manager_ghost_modes SET requested_tier='none' WHERE result_kind='failed'");
    $check($read($which)['by_lane']['ai']['failed_by_stage_and_tier']===['deadline_before_request'=>['none'=>1]],
        'ghost_deadline_on_failed_claim_only');
    $pdo->exec("UPDATE manager_ghost_modes SET requested_tier='default' WHERE result_kind='failed'");
    $pdo->exec("UPDATE manager_ghost_trigger_latency SET sol_request_ms=trigger_attempt_ms+1
        WHERE stop_stage='model_deadline_exceeded'");
    $check($read($which)['by_lane']['ai']['failed_by_stage_and_tier']===['deadline_after_request'=>['default'=>1]],
        'ghost_deadline_after_request_is_distinct_from_expired_before_request');
    $pdo->exec("UPDATE manager_ghost_trigger_latency SET stop_stage='PRIVATE_CODE' WHERE stop_stage='model_deadline_exceeded'");
    $check($read($which)['by_lane']['ai']['failed_by_stage_and_tier']===['unknown'=>['default'=>1]],
        'ghost_failure_never_exports_unrecognized_text');
    $timing='input_saved_to_draft_ready_seconds';
    $check($report['from_utc']===gmdate(DATE_ATOM,$cut)&&$mine['registered']===4&&$mine['ready']===2
        &&$mine['ready_per_registered']===0.5&&$mine[$timing]['within_5s']===1&&$mine[$timing]['over_5s']===0
        &&$mine[$timing]['unmeasured']===1&&$mine['without_verified_draft']===2
        &&$mine['without_verified_draft_by_reason']['no_draft']===1&&$mine['without_verified_draft_by_reason']['job_unavailable']===1,
        'ghost_registered_mine_only_counts_verified_text_and_deduplicates_before_attribution');
    $check($waiting['registered']===3&&$waiting['ready']===1&&$waiting[$timing]['max']===5.001
        &&$waiting[$timing]['over_5s']===1&&$waiting['without_verified_draft_by_reason']['draft_unverified']===1
        &&$waiting['without_verified_draft_by_reason']['unknown']===1,
        'ghost_waiting_cron_recovery_uses_original_event_lane_and_clock_and_excludes_empty_draft');
    $check(!str_contains(json_encode($report,JSON_THROW_ON_ERROR),'PRIVATE_')&&DialogueReviewTraceStatement::$payloadBytes===0
        &&!array_filter(DialogueReviewTraceStatement::$queries,static fn(string $sql)=>preg_match('/FROM (messages|conversation_events) /i',$sql)),
        'ghost_trigger_aggregate_avoids_history_scan_and_private_payload');
    $inbound($cut+2,'PRIVATE_CLOCK');$attempt('mine',2300,null,3000,1);$prepare($inputId,$cut+3);
    $bad=$read($which)['by_lane']['mine'];
    $check($bad['ready']===3&&$bad[$timing]['unmeasured']===2&&$bad[$timing]['within_5s']===1,
        'ghost_saved_before_inbound_is_never_counted_as_a_timed_success');
    $actions='no_draft_by_action';$webhook='webhook_to_draft_ready_seconds';
    $check(($mine[$actions]??[])===['no_contact'=>1]&&$waiting[$actions]===[]&&$ai[$actions]===[],
        'ghost_no_text_decisions_are_separate_from_failures_and_unverified_drafts');
    $empty=['draft'=>null,'should_draft'=>false];
    foreach(['prepare_selection','check_offer','answer_question','clarify','PRIVATE_ACTION'] as $action){
        $inbound($cut,'PRIVATE_IN');$attempt('waiting',1,null,3300,0,'cron');$attempt('ai',0);
        $prepare($inputId,$cut+3,0,false,9001,['next_action'=>$action]+$empty);
    }
    foreach(['premature','late','other_chat','wrong_purpose','pending','text','number','marked'] as $case){
        $inbound($cut+1,'PRIVATE_IN');$attempt('ai',1200,null,2500,0);
        $patch=match($case){'text'=>['draft'=>'PRIVATE_DRAFT'],'number'=>['should_draft'=>0],default=>[]};
        $prepare($inputId,$cut+match($case){'premature'=>0,'late'=>3,default=>2},0,$case==='marked',
            $case==='other_chat'?9002:9001,$patch+$empty,$case==='wrong_purpose'?'open_chat':'background',$case==='pending'?'pending':'ready');
    }
    $outcome=$read($which)['by_lane']['ai'];
    $check(($outcome['without_verified_draft_by_reason']['no_draft']??0)===13
        &&$outcome[$actions]===['prepare_selection'=>1,'check_offer'=>1,'answer_question'=>1,'clarify'=>1,'unknown'=>9]
        &&!str_contains(json_encode($outcome,JSON_THROW_ON_ERROR),'PRIVATE_'),'ghost_action_allowlist_requires_bound_private_completed_decision');
    $inputId=16000000;
    foreach([1,0] as $hasText){
        $inbound($cut+1,'PRIVATE_OLD',['_webhook_clock_ms'=>[$ms+500,$ms+1000]]);
        $attempt('waiting',1100,null,5501,$hasText);$prepare($inputId,$cut+5,0,(bool)$hasText,9001,$hasText?[]:$empty);
        $pdo->prepare('UPDATE manager_ghost_trigger_latency SET saved_ms=? WHERE job_id=?')->execute([$ms+1050,$job($inputId)]);
        $pdo->prepare('UPDATE manager_prepared_replies SET latest_message_id=? WHERE job_id=?')->execute([$inputId+100,$job($inputId)]);
    }
    $inbound($cut,'PRIVATE_WRONG_ID');$attempt('waiting',1,null,1000,0);$prepare($inputId,$cut+1,0,false,9001,$empty);
    $inbound($cut,'PRIVATE_MISSING_TRACE');$attempt('waiting',1);$prepare($inputId,$cut+1);
    $legacyLane=$read($which)['by_lane']['waiting'];
    $check($legacyLane['ready']===3&&$legacyLane[$actions]===['clarify'=>1]&&$legacyLane[$timing]['within_5s']===1
        &&$legacyLane[$timing]['unmeasured']===1&&$legacyLane[$webhook]['unmeasured']===2
        &&$legacyLane[$webhook]['measured']===1&&$legacyLane[$webhook]['max']===5.001&&$legacyLane[$webhook]['over_5s']===1,
        'ghost_previous_contract_resolves_handoff_and_rejects_wrong_keys_and_distinguishes_webhook_from_saved');
    foreach([[$ms+1000,$ms+1005],[$ms+1001,$ms+1000],[$ms+1000,$ms+2000],
        [(string)($ms+1000),$ms+1000],[$ms+1000,$ms+1000,1],[$ms-121000,$ms+1000],[$ms+1000,$ms+1200]] as $clock){
        $inbound($cut+1,'PRIVATE_CLOCK',['_webhook_clock_ms'=>$clock]);$attempt('ai',1100,null,6000,1);
        $pdo->prepare('UPDATE manager_ghost_trigger_latency SET saved_ms=NULL WHERE job_id=?')->execute([$job($inputId)]);
        $prepare($inputId,$cut+6);
    }
    $clocks=$read($which)['by_lane']['ai'];
    $check($clocks[$timing]['measured']===0&&$clocks[$webhook]['measured']===1&&$clocks[$webhook]['unmeasured']===6
        &&$clocks[$webhook]['max']===5&&$clocks[$webhook]['within_5s']===1&&$clocks[$webhook]['over_5s']===0,
        'ghost_webhook_uses_strict_independent_clock_and_inclusive_five_seconds');
    $slow='over_5s_stages_seconds';
    $check(($mine[$slow]['measured']??null)===0&&$mine[$slow]['unmeasured']===0
        &&$mine[$slow]['request_to_ready']['p50']===null&&$waiting[$slow]['unmeasured']===1,
        'ghost_exactly_five_seconds_is_not_slow_or_an_incomplete_trace');
    $set=$pdo->prepare('UPDATE manager_ghost_trigger_latency SET worker_enter_ms=?,claimed_ms=?,sol_request_ms=? WHERE job_id=?');
    foreach(['cron','retry','direct','late_claim','early_worker','early_trigger','late_request','local'] as $path){
        $inbound($cut,'PRIVATE_SLOW');
        if(in_array($path,['cron','retry','early_trigger'],true))$attempt('ai',100,'model_slot_busy');
        $cron=in_array($path,['cron','early_trigger'],true);
        $attempt($cron?'mine':'ai',match($path){'early_trigger'=>50,'cron'=>3100,'retry'=>1100,default=>100},null,6100,1,$cron?'cron':'event');
        $prepare($inputId,$cut+6);
        $set->execute([$ms+($path==='early_worker'?50:3200),$ms+($path==='late_claim'?4300:3300),
            $path==='local'?null:$ms+($path==='late_request'?7000:3600),$job($inputId)]);
        if($path==='local')$mode->execute([$job($inputId),'none',null,'local',null]);
    }
    $lane=$read($which)['by_lane']['ai'];$stages=$lane[$slow];
    $check($lane[$timing]['over_5s']===8&&$stages['measured']===3&&$stages['unmeasured']===5
        &&$stages['by_attempt']===['first_event'=>1,'retry_event'=>1,'cron'=>1],
        'ghost_recovered_slow_drafts_keep_original_lane_and_do_not_mix_attempt_clocks');
    $check($stages['saved_to_event']['p50']===0.1&&$stages['event_to_attempt']['p50']===1
        &&$stages['event_to_attempt']['max']===3&&$stages['attempt_to_worker']['p50']===2.1
        &&$stages['worker_to_request']['p50']===0.4&&$stages['request_to_ready']['max']===2.5
        &&!str_contains(json_encode($stages,JSON_THROW_ON_ERROR),'PRIVATE_'),
        'ghost_slow_stages_separate_retry_delay_from_request_and_storage');
    foreach(['last_hour_cursor'=>'counts','ready_last_hour_cursor'=>'by_lane'] as $name=>$field){
        $hour=$read($name);
        $check($hour['from_utc']===gmdate(DATE_ATOM,$now-3600)&&$hour['until_utc']===gmdate(DATE_ATOM,$now)
            &&isset($hour[$field])&&($field==='counts'?$hour[$field]['generated']===0:$hour[$field]['ai']['registered']===0),
            'ghost_fixed_hour_excludes_older_jobs_and_attempts_'.$field);
    }
    foreach([$now-3601,$now-3600,$now-2,$now] as $at){
        $inbound($at,'PRIVATE_BOUNDARY');
        $attempt('mine',($at-$cut)*1000,null,($at-$cut)*1000+1000,1);
        $pdo->prepare('UPDATE manager_ghost_trigger_latency SET saved_ms=? WHERE job_id=?')->execute([$at*1000,$job($inputId)]);
        $prepare($inputId,$at);
    }
    $hour=$read('last_hour_cursor');$queue=$read('ready_last_hour_cursor')['by_lane']['mine'];
    // The full window also includes the earlier photo fixture at now - 1.
    $check($hour['counts']['generated']===2&&$hour['inbound_customer_messages']===3
        &&$queue['registered']===2&&$queue['ready']===2&&$queue[$timing]['within_2s']===2,
        'ghost_hourly_windows_include_lower_exclude_upper_and_count_ready_within_two_seconds');
    $reject(fn()=>$service->inventory(1,$connection,['cursor'=>'qh.prepared.ghost_events.ready_2h']),'invalid_arguments');
    $reject(fn()=>$service->inventory(2,$connection,['cursor'=>$descriptor['last_hour_cursor']]),'forbidden');
    // Both automatic keys can occur when an input spans a rollout. Keep its original lane.
    $inbound($now-120,'PRIVATE_OLD_NEW');
    $prefix=ManagerPreparedReplyService::AUTOMATIC_JOB_PREFIX;
    $oldKey=$prefix.substr(hash('sha256',serialize([9001,$inputId,
        '2cbd19159f37c2aa7d9a804e56e49433ea85aa8f53bf22ae9481f9be93ae0cb9'])),strlen($prefix));
    $ts=($now-120)*1000;
    $pdo->prepare("INSERT INTO manager_ghost_trigger_latency(job_id,incoming_message_id,trigger_source,trigger_attempt_ms,
        queue_lane,saved_ms,worker_enter_ms,claimed_ms) VALUES(?,?,'event',?,'waiting',?,?,?)")
        ->execute([$oldKey,$inputId,$ts+10,$ts,$ts+100,$ts+150]);
    $mode->execute([$oldKey,'default',null,'failed',null]);
    $attempt('mine',$ts-$ms+2000,null,$ts-$ms+6100,1,'cron');
    $prepare($inputId,$now-114);
    $mode->execute([$job($inputId),'default',null,'sol',null]);
    $set->execute([$ts+2200,$ts+2300,$ts+2500,$job($inputId)]);
    $recovered=$read('ready_last_hour_cursor')['by_lane']['waiting'];
    $check($recovered['registered']===1&&$recovered['ready']===1&&$recovered[$slow]['by_attempt']['cron']===1
        &&$recovered[$timing]['max']===6.1&&$recovered[$slow]['event_to_attempt']['max']===1.99,
        'ghost_prior_failed_contract_cannot_hide_current_cron_recovery');
    $pdo->prepare('UPDATE manager_ghost_trigger_latency SET job_id=NULL WHERE job_id=?')->execute([$job($inputId)]);
    $untraced=$read('ready_last_hour_cursor')['by_lane']['waiting'];
    $check($untraced['ready']===1&&$untraced[$timing]['unmeasured']===1&&$untraced[$slow]['measured']===0,
        'ghost_ready_untraced_version_never_inherits_a_different_contract_clock');
    // Work started during #2194 cannot be assigned to either side of the rollout.
    // Include missing drafts and a later attempt, which must not replace the first.
    $dispatch='first_dispatch';$groups='waiting_paths';
    $prior=$read($which)['by_lane']['waiting'];
    $check(isset($prior[$dispatch][$groups]),'ghost_first_dispatch_path_breakdown');
    $paths=$prior[$dispatch][$groups];
    $check($paths['before_2194']['registered']===7&&$paths['before_2194']['over_5s_ready']===1
        &&$paths['unverified']['registered']===1&&$paths['unverified']['over_5s_ready']===0
        &&$paths['unverified']['saved_to_event_seconds']['max']===0.01,
        'ghost_old_queue_samples_and_missing_clock_proof_remain_separate');
    $after=1797797170;
    $cases=[
        [-1,[],200], [0,[],30], [1,['_ghost_before_handoff'=>true],10452],
        [2,['type'=>'contact'],1000], [3,['_ghost_before_handoff'=>'true'],60],
        [4,['_ghost_quiet_ms'=>'0'],10], [5,['type'=>'PRIVATE_TYPE'],1],
        [6,[],null], [7,[],0], [8,['_webhook_clock_ms'=>[0,0]],50],
    ];
    foreach($cases as [$delta,$metadata,$delay]){
        $at=$after+$delta;$saved=$at*1000;
        $inbound($at,'PRIVATE_WAIT',$metadata+['type'=>'message','_ghost_quiet_ms'=>0,
            '_webhook_clock_ms'=>[$saved,$saved]]);
        $offset=$saved-$ms;$full=$delay===10452;
        $attempt('waiting',$offset+($delay??1),null,$full?$offset+13000:null,$full?1:null);
        $pdo->prepare('UPDATE manager_ghost_trigger_latency SET saved_ms=? WHERE incoming_message_id=?')
            ->execute([$delay===null?null:$saved,$inputId]);
        if($full){
            $prepare($inputId,$at+13);
            $attempt('mine',$offset+12000,'generation_lock_busy');
        }
    }
    $recheck=$read($which)['by_lane']['waiting'];$info=$recheck[$dispatch];$paths=$info[$groups];
    $check($paths['before_2194']['registered']===7&&$paths['unverified']['registered']===6
        &&$paths['contact']['registered']===1&&$paths['contact']['saved_to_event_seconds']['max']===1
        &&$paths['waiting_message']['registered']===3&&$paths['waiting_message']['saved_to_event_seconds']['measured']===2
        &&$paths['waiting_message']['saved_to_event_seconds']['max']===0.03
        &&$paths['waiting_message']['saved_to_event_seconds']['p50']===0,
        'ghost_dispatch_strict_native_route_evidence_rollout_invalid_types_and_missing_stamps');
    $handoff=$paths['handoff_message'];
    $check($handoff['registered']===1&&$handoff['over_5s_ready']===1
        &&$handoff['saved_to_event_seconds']['max']===10.452&&$handoff['slow_ready_saved_to_event_seconds']['p50']===10.452
        &&array_sum(array_column($paths,'registered'))===$recheck['registered']
        &&array_sum(array_column($paths,'over_5s_ready'))===$recheck[$timing]['over_5s']
        &&$info['saved_to_event_seconds']['unmeasured']===1
        &&!str_contains(json_encode($info,JSON_THROW_ON_ERROR),'PRIVATE_'),
        'ghost_slow_first_event_ignores_retry_and_does_not_require_a_complete_model_trace');
    $check($read('ready_last_hour_cursor')['by_lane']['waiting'][$dispatch]['saved_to_event_seconds']['measured']===1,
        'ghost_dispatch_analysis_respects_existing_hour_boundary');
    $stamp=$after*1000;
    $inbound($after,'PRIVATE_INVERTED',['type'=>'message','_ghost_quiet_ms'=>0,
        '_webhook_clock_ms'=>[$stamp,$stamp+900]]);
    $attempt('waiting',$stamp-$ms+1200,null,$stamp-$ms+6200,1);
    $pdo->prepare('UPDATE manager_ghost_trigger_latency SET saved_ms=? WHERE incoming_message_id=?')
        ->execute([$stamp+100,$inputId]);
    $prepare($inputId,$after+6);
    $inverted=$read($which)['by_lane']['waiting'];
    $check($inverted[$timing]['over_5s']===$recheck[$timing]['over_5s']
        &&$inverted[$timing]['unmeasured']===$recheck[$timing]['unmeasured']+1
        &&$inverted[$dispatch][$groups]['unverified']['saved_to_event_seconds']['unmeasured']===1,
        'ghost_subsecond_save_before_recording_does_not_inflate_slow_dispatch');
    // Replay the intermediate releases in one window, with a greeting after each original input.
    $beforeTiming=$read('last_hour_cursor')[$timing]['measured'];
    $inputId=17000000;$at=$now-60;$ts=$at*1000;$offset=$ts-$ms;
    for($i=0;$i<3;++$i){
        $inbound($at,'PRIVATE_HISTORY',['_webhook_clock_ms'=>[$ts-500,$ts]]);
        $attempt('ai',$offset+100,null,$offset+3000,1);
        $prepare($inputId,$at+3);
        $pdo->prepare('UPDATE manager_ghost_trigger_latency SET saved_ms=? WHERE job_id=?')->execute([$ts+50,$job($inputId)]);
        $pdo->prepare('UPDATE manager_prepared_replies SET latest_message_id=? WHERE job_id=?')->execute([$inputId+100,$job($inputId)]);
    }
    $inbound($at,'PRIVATE_UNTRACED');$attempt('ai',$offset+100);$prepare($inputId,$at+2);
    $inbound($at,'PRIVATE_STOP');$attempt('ai',$offset+100,null,$offset+2000,0);
    $prepare($inputId,$at+2,0,false,9001,['next_action'=>'no_contact']+$empty);
    $inbound($at,'PRIVATE_FAILED');$attempt('ai',$offset+100,'context_failed');
    $pdo->prepare('UPDATE manager_ghost_trigger_latency SET job_id=? WHERE incoming_message_id=?')->execute([$job($inputId),$inputId]);
    $mode->execute([$job($inputId),'default',null,'failed',null]);
    $history=$read('ready_last_hour_cursor')['by_lane']['ai'];
    $check($history['registered']===6&&$history['ready']===4&&$history[$timing]['measured']===3
        &&$history[$timing]['max']===2.95&&$history[$webhook]['measured']===3&&$history[$webhook]['max']===3.5
        &&$history[$timing]['unmeasured']===1,'ghost_all_released_contracts_bind_text_even_without_trace');
    $check($history['without_verified_draft_by_reason']===['no_draft'=>1,'failed'=>1]
        &&$history[$actions]===['no_contact'=>1]&&$history['failed_by_stage_and_tier']['context_failed']['default']===1,
        'ghost_historical_decisions_and_failures_stay_distinct');
    $check($read('last_hour_cursor')[$timing]['measured']===$beforeTiming+3,
        'ghost_historical_handoffs_keep_bound_ready_clocks');
    // Both versions produced text. Only the earlier version wins, even when only the retry has clocks.
    $prepare(17000007,$at+4);
    $pdo->prepare("INSERT INTO manager_ghost_trigger_latency(job_id,incoming_message_id,trigger_source,trigger_attempt_ms,
        queue_lane,has_draft,ready_ms) VALUES(?,17000004,'cron',?,'mine',1,?)")
        ->execute([$job(17000007),$ts+2100,$ts+4000]);
    $pdo->prepare("UPDATE manager_ghost_trigger_latency SET saved_ms=? WHERE incoming_message_id=17000004 AND trigger_source='event'")
        ->execute([$ts+50]);
    $both=$read('ready_last_hour_cursor')['by_lane']['ai'];
    $check($both['registered']===6&&$both['ready']===4&&$both[$timing]===$history[$timing],
        'ghost_earliest_historical_text_never_borrows_a_later_retry_clock');
    // The same window contains two #2320 and two current jobs. A later greeting means
    // latest_message_id alone cannot bind the prepared reply to the incoming message.
    $inputId=17000007;
    $beforeTiers=$read('sol_day_cursor')['by_requested_tier'];
    foreach(['fast','default','fast','default'] as $tier){
        $inbound($at,'PRIVATE_ROTATION');
        $attempt('ai',$offset+100,null,$offset+3000,1);
        $prepare($inputId,$at+3);
        $keyForJob=$job($inputId);
        $mode->execute([$keyForJob,$tier,$tier==='fast'?'priority':'default','sol',$tier==='fast'?'manager2':null]);
        $pdo->prepare('UPDATE manager_ghost_trigger_latency SET saved_ms=? WHERE job_id=?')->execute([$ts+50,$keyForJob]);
        $pdo->prepare('UPDATE manager_prepared_replies SET latest_message_id=? WHERE job_id=?')->execute([$inputId+100,$keyForJob]);
    }
    $rotated=$read('ready_last_hour_cursor')['by_lane']['ai'];
    $check($rotated['registered']===$both['registered']+4&&$rotated['ready']===$both['ready']+4
        &&$rotated[$timing]['measured']===$both[$timing]['measured']+4,'ghost_rotation_binds_previous_and_current_inputs');
    $afterTiers=$read('sol_day_cursor')['by_requested_tier'];
    foreach(['fast','default'] as $tier){
        $check($afterTiers[$tier]['ready_seconds']['measured']===$beforeTiers[$tier]['ready_seconds']['measured']+2,
            'ghost_rotation_preserves_measured_ready_time_'.$tier);
    }
    // A separate hour spanning #2240. Move the original receipt, not the measured worker intervals.
    $traceReader=new MonthlyReplyQualityReadService($pdo,static fn()=>1798040000,static fn()=>$key);
    $traceArgs=['cursor'=>$descriptor['ready_last_hour_cursor']];
    $trace=static function(int $stamp,int $age=20,?array $metrics=null,string $stop='model_deadline_exceeded',
        bool $cron=false,array $meta=[])use($inbound,&$inputId,$pdo,$job,$sample):void{
        $inbound(intdiv($stamp,1000),'PRIVATE_FAILURE_TEST',$meta+['_ghost_quiet_ms'=>0,'_webhook_clock_ms'=>[$stamp-$age,$stamp]]);
        $id=$job($inputId);
        $request=$metrics===null?null:$stamp+80;
        if($cron)$pdo->prepare("INSERT INTO manager_ghost_trigger_latency(incoming_message_id,trigger_source,
            trigger_attempt_ms,queue_lane,saved_ms,stop_stage) VALUES(?,'event',?,'ai',?,'model_slot_busy')")
            ->execute([$inputId,$stamp+15,$stamp+10]);
        $pdo->prepare('INSERT INTO manager_ghost_trigger_latency(job_id,incoming_message_id,trigger_source,
            trigger_attempt_ms,queue_lane,saved_ms,worker_enter_ms,job_lookup_started_ms,job_lookup_finished_ms,
            claimed_ms,sol_request_ms,stop_stage) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')->execute([
                $id,$inputId,$cron?'cron':'event',$stamp+20,$cron?'mine':'ai',$cron?null:$stamp+10,
                $stamp+30,$cron?null:$stamp+40,$cron?null:$stamp+50,$stamp+60,$request,$stop]);
        $pdo->prepare("INSERT INTO manager_ghost_modes(job_id,requested_tier,result_kind,decided_ms)
            VALUES(?,?,'failed',?)")->execute([$id,$metrics===null?'none':'default',$stamp+70]);
        if($metrics)$sample->execute([$id,$request+($metrics[3]??0),null,null,$metrics[0],$metrics[1],$metrics[2]]);
    };
    $inputId=18000000;$stamp=1798039700000;
    foreach([0,10,20,30,40,50,60,70,80] as $offset)$trace($stamp,3500-$offset);
    $trace($stamp,3480,cron:true);
    $trace($stamp,3480,meta:['_ghost_quiet_ms'=>'0']);
    $trace($stamp,3480,meta:['_webhook_clock_ms'=>[$stamp-3480,$stamp+11]]);
    $trace($stamp,3480);
    $pdo->exec('UPDATE manager_ghost_trigger_latency SET job_lookup_finished_ms=claimed_ms+1 WHERE incoming_message_id='.$inputId);
    $trace($stamp,3480);
    $pdo->exec('UPDATE manager_ghost_trigger_latency SET job_lookup_started_ms=NULL WHERE incoming_message_id='.$inputId);
    $trace($stamp,metrics:[0,100,3399]);
    $trace($stamp,metrics:[1,null,3400]);
    $trace($stamp,metrics:[0,null,5900]);
    $trace($stamp,metrics:[0,10,5899],stop:'provider_unavailable');
    $trace($stamp,metrics:[1,10,100,1],stop:'provider_unavailable');
    $trace($stamp,metrics:[],stop:'provider_unavailable');
    $trace($stamp,metrics:[0,101,100],stop:'provider_unavailable');
    $trace($stamp,metrics:[2,1,100],stop:'provider_unavailable');
    $trace($stamp,metrics:[1,null,null],stop:'provider_unavailable');
    $trace($stamp,metrics:[1,10,120],stop:'provider_unavailable');
    $trace($stamp,metrics:[1,10,120],stop:'provider_unavailable');
    $pdo->exec('UPDATE manager_ghost_modes SET decided_ms=decided_ms+20 WHERE job_id='.$pdo->quote($job($inputId)));
    $trace(1798039554979,metrics:[0,null,3400]);
    $trace(1798039554980,metrics:[0,null,3400]);
    $trace(1798039662979,metrics:[0,null,3400]);
    $trace(1798039662980,metrics:[0,null,3400]);
    DialogueReviewTraceStatement::$payloadBytes=0;
    $traceReport=$traceReader->inventory(1,$connection,$traceArgs);
    $failures=$traceReport['by_lane']['ai']['failed_by_trace']??[];
    $early=$failures['deadline_before_request']??[];
    $check(($early['event']['after_2240']??[])==array_fill_keys(['recorded','saved','first_event','worker',
        'lookup_start','lookup_end','claim','decision','after_decision'],1)+['unverified'=>4]
        &&($early['cron']['after_2240']??[])===['attempt'=>1]&&empty($traceReport['by_lane']['mine']['failed_by_trace']),
        'ghost_deadline_first_observed_crossing_on_claimed_attempt_keeps_original_lane');
    $late=$failures['deadline_after_request']['event']??[];
    $check(($late['after_2240']??[])==['lt_3500'=>['primary_ttfb'=>1],'3500_to_5999'=>['fallback_no_ttfb'=>1,'primary_no_ttfb'=>1],
            'ge_6000'=>['primary_no_ttfb'=>1]]
        &&($late['before_2240']['3500_to_5999']['primary_no_ttfb']??null)===1
        &&($late['sync_2240']['3500_to_5999']['primary_no_ttfb']??null)===2,
        'ghost_failed_transport_elapsed_from_receipt_and_attempt_sync_boundary_seconds');
    $check(($failures['provider_unavailable']['event']['after_2240']??[])==['3500_to_5999'=>['primary_ttfb'=>1],
            'lt_3500'=>['fallback_ttfb'=>1],'unverified'=>['unverified'=>5,'fallback_no_ttfb'=>1]]
        &&$traceReport['by_lane']['ai']['failed_by_stage_and_tier']['provider_unavailable']===['default'=>8],
        'ghost_failed_metrics_require_exact_job_request_valid_fallback_and_first_byte');
    $wire=json_encode($traceReport,JSON_THROW_ON_ERROR);
    $check(strlen($wire)<=65536&&!str_contains($wire,'PRIVATE_')&&!str_contains($wire,$job($inputId))
        &&!str_contains($wire,(string)$stamp)&&DialogueReviewTraceStatement::$payloadBytes===0,
        'ghost_failure_breakdown_is_bounded_and_aggregate_only');
    $future=new MonthlyReplyQualityReadService($pdo,static fn()=>$now+8*86400,static fn()=>$key);
    $args=['cursor'=>$descriptor[$which]];
    $check($future->inventory(1,$connection,$args)['from_utc']===gmdate(DATE_ATOM,$now+86400),'ghost_trigger_window_clipped_to_week');
    $reject(fn()=>$service->inventory(2,$connection,$args),'forbidden');
    $inbound($cut,'limit');
    for($i=0;$i<2001;++$i)$attempt('mine',$i);
    $reject(fn()=>$read($which),'source_limit');
}

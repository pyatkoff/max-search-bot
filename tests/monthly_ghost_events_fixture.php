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
    $pdo->exec('CREATE TEMPORARY TABLE manager_ghost_trigger_latency(job_id CHAR(64) PRIMARY KEY,incoming_message_id BIGINT,has_draft INTEGER,saved_ms BIGINT,ready_ms BIGINT)');
    if($mysql)$pdo->exec('ALTER TABLE manager_prepared_replies MODIFY proposal_json VARBINARY(32768)');
    $release=1797723041;$now=$release+2*86400;$from=$now-7*86400;
    $service=new MonthlyReplyQualityReadService($pdo,static fn()=>$now,static fn()=>$key);
    $read=static fn(string $which='start_cursor')=>$service->inventory(1,$connection,['cursor'=>$descriptor[$which]]);
    $empty=$read();
    $check($empty['counts']['generated']===0&&$empty['counts']['shown_per_generated']===null
        &&$empty['counts']['accepted_per_shown']===null,'empty_ghost_events_has_no_invented_rates');
    $job=static fn(int $i):string=>ManagerPreparedReplyService::automaticJobId(9001,$i);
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
        if($cabinet!==null)$payload+=['cabinet'=>$cabinet,'ghost_id'=>$versions[$i]];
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
        $pdo->prepare("INSERT INTO manager_ghost_trigger_latency VALUES(?,?,1,?,?)")->execute([$job($i),$i,$t*1000-$ms,$t*1000]);
    }
    $event(3,'shown',$t,'manager2',2,['shown_ms'=>$t*1000+225]);
    $event(3,'shown',$t+1,'manager2',2,['shown_ms'=>$t*1000+1150]);
    $event(3,'accepted',$t+1,'manager3'); // Not yet shown there.
    $event(3,'shown',$t+2,'manager3',2,['shown_ms'=>$t*1000+2850]);
    $event(3,'accepted',$t+3,'manager3');$event(3,'accepted',$t+4,'manager3');
    foreach(['exact','replaced'] as $result)
        $event(3,'sent_diff',$t+5,'manager3',2,['result'=>$result,'message_id'=>13000001,'accepted'=>true]);
    $prepare(4,$t,0);
    $event(4,'take',$t+1,null,3,['ready'=>true]);$event(4,'take',$t+2,null,2,['ready'=>true]);
    $event(4,'shown',$t+3,'manager2',3,['shown_ms'=>$t*1000+3120]);$event(4,'accepted',$t+4,'manager2',3);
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
    foreach(['/start',' /START link',"/start\tchoice",'/start@demo_bot campaign'] as $command)$inbound($release,$command);
    foreach(['start','bot_started','callback','spam'] as $kind)$inbound($release,'selection',['type'=>$kind]);
    $inbound($release,'bot',['is_bot'=>true]);$inbound(0,'legacy');$inbound($from-1,'old');$inbound($now,'future');
    $inbound($release,'mismatched',[],9001,'telegram');$inbound($release,'out',[],9001,'max','outbound');
    $inbound($release,'staff',[],9001,'max','inbound','manager');
    foreach([2,15,16,17,18,19] as $cid)$inbound($release,'bad scope',[],$cid);
    // At handoff the latest transcript row may be an acknowledgement. The job still binds the original input.
    foreach([3,4,5,6] as $i)$pdo->prepare('UPDATE manager_prepared_replies SET latest_message_id=? WHERE job_id=?')->execute([$i===4?104:$i,$job($i)]);
    $pdo->prepare("INSERT INTO manager_ghost_trigger_latency VALUES(?,?,1,?,?)")->execute([$job(8),99,$t*1000-1000,$t*1000]);
    $before=$fingerprint();DialogueReviewTraceStatement::$payloadBytes=0;
    $week=$read();$short=$read('three_days_cursor');$since=$read('since_2175_cursor');$marked=$read('generation_marked_cursor');
    $counts=$week['counts'];$managers=array_column($week['by_manager'],null,'manager_id');$cabs=$week['by_cabinet'];
    $check($week['input_saved_to_draft_ready_seconds']===['measured'=>3,'unmeasured'=>5,'p50'=>4.01,'p90'=>9.55]
        &&$empty['input_saved_to_draft_ready_seconds']['p90']===null,'ghost_timing_excludes_missing_and_negative_measurements');
    $field='input_saved_to_first_shown_seconds';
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
    $pdo->prepare('UPDATE manager_prepared_replies SET ghost_id=? WHERE job_id=?')->execute([$versions[3],$job(3)]);
    for($i=0;$i<2001;$i++)$event(3,'shown',$t+10);
    $reject(fn()=>$read(),'source_limit');
}

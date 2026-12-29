<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli')exit(1);

/** Exercise the worker's real finally and locks without launching APP subprocesses. */
function preparedReplyGhostRecovery(): void
{
    foreach(['failed','stale','missing','same','claimed','ready','answered'] as $case){
        $pdo=preparedReplyFixture();
        $now=ManagerGhostTriggerLatency::now();
        $stamp=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$now-10,$now-20);
        $pdo->mutate("UPDATE messages SET text='Готовы документы?',metadata_json=".$pdo->quote(json_encode($stamp))." WHERE id=2");
        $original=ManagerAutomaticDraftService::request(101,2);
        $timeout=static fn()=>['_error'=>'provider_timeout'];
        $reserve=static fn()=>null;
        $collision=null;
        $attempts=[];
        $dispatch=static function(int $cid,int $input)use(&$attempts):void{$attempts[]=[$cid,$input];};
        $fallback=static function()use($pdo,$case,$timeout,$reserve,&$collision):?array {
            if($case==='same')return null;
            foreach([3=>'Что означает BB?',4=>'Что значит HB?'] as $id=>$text){
                $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
                    SELECT $id,101,'inbound','customer','$text',created_at,channel,metadata_json FROM messages WHERE id=2");
                if($case==='missing'&&$id===4)return null;
                $job=ManagerAutomaticDraftService::request(101,$id);
            }
            // One non-waiting attempt models the final busy attempt of the bounded webhook loop.
            $collision=ManagerAutomaticDraftService::run($job,true,$timeout,$reserve,
                trigger:['cron',ManagerGhostTriggerLatency::now()]);
            if($case==='claimed')ManagerPreparedReplyService::claimAutomatic($job);
            if($case==='ready'){
                $packet=ManagerPreparedReplyService::context($job,automatic:true,fast:true);
                $proposal=ManagerGhostQuickReply::proposal($packet['context'],4);
                ManagerPreparedReplyService::complete($job,$packet['revision'],$proposal,automatic:true);
            }
            if($case==='answered')$pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel)
                SELECT 5,101,'outbound','manager','Готово',created_at,channel FROM messages WHERE id=2");
            return $case==='stale'?['next_action'=>'clarify','draft'=>'Откуда вылет?','rationale'=>'Причина']:null;
        };
        $run=ManagerAutomaticDraftService::run($original,true,$timeout,$fallback,dispatch:$dispatch);
        $resume=in_array($case,['failed','stale','missing'],true);
        preparedReplyCheck('only newer unattended work resumes on worker exit: '.$case,
            $run['state']===($case==='stale'?'stale':'failed')&&$run['fallback']===1
            &&(in_array($case,['same','missing'],true)||($collision['state']==='skipped'&&$collision['calls']===0))
            &&$attempts===($resume?[[101,4]]:[]));
        $latest=ManagerPreparedReplyService::automaticJobId(101,4);
        if($resume){
            $ready=ManagerAutomaticDraftService::run($latest,true,$timeout,$reserve);
            $duplicate=ManagerAutomaticDraftService::run($latest,true,$timeout,$reserve);
            preparedReplyCheck('latest input is queued, claimable once and visible after release: '.$case,
                $ready['state']==='ready'&&$duplicate['calls']===0
                &&(ManagerAutomaticDraftService::suggestion(101,1,4)['last_tourist_message_id']??null)===4
                &&ManagerAutomaticDraftService::suggestion(101,1,2)===null);
        }
        if($case==='ready')preparedReplyCheck('a ready newer answer survives the older failure',
            (ManagerAutomaticDraftService::suggestion(101,1,4)['last_tourist_message_id']??null)===4);
        if($case==='claimed')preparedReplyCheck('a newer claim survives the older failure',
            !ManagerPreparedReplyService::claimAutomatic($latest)&&ManagerPreparedReplyService::automaticCurrent($latest));
    }
    $pdo=preparedReplyFixture();
    $now=ManagerGhostTriggerLatency::now();
    $stamp=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$now-10,$now-20);
    $pdo->mutate("UPDATE messages SET metadata_json=".$pdo->quote(json_encode($stamp))." WHERE id=2");
    $job=ManagerAutomaticDraftService::request(101,2);
    $one=ManagerPreparedReplyService::tryAutomaticSlot();
    $two=ManagerPreparedReplyService::tryAutomaticSlot();
    $reads=0;
    $pdo->beforeQuietGate=static function(PreparedReplyPdo $pdo)use(&$reads,&$one):void{
        if(++$reads!==2)return;
        $pdo->beforeQuietGate=null;
        ManagerPreparedReplyService::releaseAutomaticSlot($one);
        $one=null;
    };
    try{
        $run=ManagerAutomaticDraftService::run($job,true,$timeout,$reserve);
        preparedReplyCheck('detached recovery waits for a briefly occupied global slot without duplicating a webhook',
            $run['state']==='ready'&&$run['calls']===1&&$reads===2);
    }finally{
        if($one!==null)ManagerPreparedReplyService::releaseAutomaticSlot($one);
        if($two!==null)ManagerPreparedReplyService::releaseAutomaticSlot($two);
    }
    preparedReplyGhostSlots();
}

/** Hold the real global locks and observe each admission attempt. */
function preparedReplyGhostSlots(): void
{
    // At +400 ms worker entry, the previous backoff checked at +2900 and then +3500,
    // when the slot could no longer be taken. A release at +3050 must be observed.
    $elapsed=400;$probes=[];
    foreach((new ReflectionClass(ManagerAutomaticDraftService::class))->getConstant('SLOT_RETRY_MS') as $delay){
        if($elapsed>=3500)break;
        $probes[]=$elapsed;
        $elapsed+=$delay;
    }
    preparedReplyCheck('live contention leaves an admission probe before the deadline',
        max($probes)>=3050&&max($probes)<3500&&$elapsed>=3500&&count($probes)<=15);
    $dir=sys_get_temp_dir().'/ghost-slots-'.bin2hex(random_bytes(8));
    if(!mkdir($dir,0700))throw new RuntimeException('fixture slot directory');
    $previous=(new ReflectionProperty(DiagnosticLogger::class,'file'))->getValue();
    DiagnosticLogger::setFile($dir.'/structured.log');
    try{
        foreach(['late_release'=>4,'focused_first'=>2,'webhook'=>2,'manager2'=>3,'manager3'=>3,'cron'=>2,'old'=>2,'future'=>2,'before_stamp'=>2,
            'no_clock'=>2,'legacy'=>2,'no_focus'=>3,'wrong_owner'=>3,'other_chat'=>3,'expired_focus'=>3,'waiting'=>3,
            'focus_on_retry'=>3,'full'=>4,'superseded'=>4,'claimed_on_retry'=>4] as $case=>$held){
            $pdo=preparedReplyFixture($case==='manager3'?'max':'telegram');
            $now=ManagerGhostTriggerLatency::now();
            $meta=['type'=>'message','_ghost_quiet_ms'=>$case==='legacy'?300:0];
            $recorded=$now-($case==='legacy'?500:10);
            $received=match($case){'old'=>$now-10_000,'full'=>$now-3_000,default=>$recorded-10};
            $meta=$case==='no_clock'?ConversationRecordClock::stamp($meta)
                :ManagerAutomaticDraftDispatch::stampWebhookMessage($meta,$recorded,$received);
            $pdo->mutate("UPDATE messages SET text='Какая страховка нужна для поездки с ребёнком 8 лет?',metadata_json="
                .$pdo->quote(json_encode($meta,JSON_THROW_ON_ERROR))." WHERE id=2");
            if($case==='waiting')$pdo->mutate("UPDATE conversations SET manager_id=NULL,status='waiting_manager'");
            $job=ManagerAutomaticDraftService::request(101,2);
            $slots=[];
            try{
                for($i=1;$i<=$held;++$i){
                    $slot=ManagerPreparedReplyService::tryAutomaticSlot($i>=3,static fn():bool=>$i===4);
                    if($slot===null)throw new RuntimeException('FAIL acquiring slot '.$i.' '.$case);
                    $slots[]=$slot;
                }
                if(!in_array($case,['webhook','no_focus','focus_on_retry'],true))ManagerGhostFocus::observe(
                    $case==='other_chat'?102:101,$case==='wrong_owner'?2:1,$case==='manager3'?'manager3':'manager2',
                    $case==='expired_focus'?$now-5000:ManagerGhostTriggerLatency::now());
                $reads=$calls=0;
                $start=hrtime(true);
                $pdo->beforeQuietGate=static function(PreparedReplyPdo $pdo)use(&$reads,&$slots,$case,$start,$received,$job):void{
                    ++$reads;
                    if($case==='late_release'){
                        if(hrtime(true)-$start<2_300_000_000||count($slots)!==4)return;
                        if(!ManagerPreparedReplyService::tryGeneration(101))throw new RuntimeException('FAIL retry held conversation lock');
                        ManagerPreparedReplyService::releaseGeneration(101);
                        // Only the shared webhook reserve opens, past the old 2.1 s retry horizon.
                        ManagerPreparedReplyService::releaseAutomaticSlot($slots[2]);
                        unset($slots[2]);
                        return;
                    }
                    if(in_array($case,['full','old'],true))return;
                    if($reads!==2)return;
                    if($case==='focus_on_retry'){
                        ManagerGhostFocus::observe(101,1,'manager3');
                        return;
                    }
                    // Another worker claims after the pending read, then exits without an outcome.
                    if($case==='claimed_on_retry'&&!ManagerPreparedReplyService::claimAutomatic($job))
                        throw new RuntimeException('FAIL competing claim');
                    if($case==='superseded')$pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
                        SELECT 3,101,'inbound','customer','Что значит HB?',created_at,channel,metadata_json FROM messages WHERE id=2");
                    ManagerPreparedReplyService::releaseAutomaticSlot(array_shift($slots));
                };
                $sol=static function()use(&$calls,&$slots,$case):array{
                    ++$calls;
                    if($case==='focused_first'){
                        $unfocused=ManagerPreparedReplyService::tryAutomaticSlot(true);
                        if($unfocused!==null)$slots[]=$unfocused;
                    }
                    return ['next_action'=>'clarify','draft'=>'Какой вид страховки вас интересует?'];
                };
                $trigger=[$case==='cron'?'cron':'event',match($case){'future'=>$now+60_000,'before_stamp'=>$now-100,default=>$now}];
                $run=ManagerAutomaticDraftService::run($job,true,$sol,static fn()=>null,$trigger);
                $pdo->beforeQuietGate=null;
                if($case==='claimed_on_retry'){
                    $duplicate=ManagerAutomaticDraftService::run($job,true,$sol,static fn()=>null,$trigger);
                    preparedReplyCheck('a competing claim is never replayed even without a saved result',
                        $reads===2&&$run['state']==='skipped'&&$run['calls']===0&&$duplicate['state']==='skipped'
                        &&$duplicate['calls']===0&&$calls===0&&ManagerPreparedReplyService::automaticCurrent($job));
                }elseif(in_array($case,['full','old'],true)){
                    $retry=ManagerAutomaticDraftService::run($job,true,$sol,static fn()=>null,['cron',ManagerGhostTriggerLatency::now()]);
                    preparedReplyCheck('expired receipt never acquires a model slot or restarts via cron '.$case,
                        $run===['state'=>'ready','calls'=>0,'fallback'=>0]&&$retry['state']==='skipped'&&$calls===0
                        &&str_contains(ManagerAutomaticDraftService::suggestion(101,1,2)['draft']??'','ребёнка')
                        &&count($slots)===$held&&ManagerGhostTriggerLatency::now()>=$received+3500
                        &&($case==='old'?$reads===1:$reads>1&&$reads<=5));
                }elseif(in_array($case,['cron','superseded'],true)){
                    $pending=$pdo->query("SELECT worker_started_at FROM manager_prepared_replies WHERE job_id=".$pdo->quote($job))->fetch();
                    preparedReplyCheck('busy slots never claim or bill blocked work '.$case,
                        $run['state']==='skipped'&&$run['calls']===0&&$calls===0&&$pending&&$pending['worker_started_at']===null
                        &&$reads===($case==='cron'?1:2));
                }else{
                    $duplicate=ManagerAutomaticDraftService::run($job,true,$sol,static fn()=>null,$trigger);
                    $immediate=in_array($case,['webhook','manager2','manager3','focused_first'],true);
                    if($case==='focused_first')preparedReplyCheck('focused then unfocused webhooks both fit behind two busy workers',
                        count($slots)===3&&count(array_unique($slots))===3);
                    $admitted=$case==='late_release'?($reads>2&&$reads<=15&&count($slots)===3):$reads===($immediate?1:2);
                    preparedReplyCheck('automatic slot admission with '.$held.' busy: '.$case,
                        $admitted&&$run['state']==='ready'&&$run['calls']===1&&$calls===1
                        &&$duplicate['state']==='skipped'&&$duplicate['calls']===0);
                }
            }finally{
                foreach($slots as $slot)ManagerPreparedReplyService::releaseAutomaticSlot($slot);
                foreach(glob($dir.'/*') as $path)unlink($path);
            }
        }
    }finally{
        DiagnosticLogger::setFile($previous);
        rmdir($dir);
    }
}

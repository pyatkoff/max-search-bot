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
}

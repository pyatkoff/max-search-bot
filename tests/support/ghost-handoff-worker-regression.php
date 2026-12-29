<?php
declare(strict_types=1);

/** Run the real automatic worker while the independently sent handoff receipt arrives. */
function preparedReplyGhostHandoffRace(): void
{
    require_once dirname(__DIR__,2).'/services/ConversationControlService.php';
    require_once dirname(__DIR__,2).'/services/ManagerGhostWatch.php';
    foreach(['during','after','unmarked','other_question','burst','interrupted','pending','unmarked_pending'] as $point){
        $channel=in_array($point,['during','unmarked'],true)?'max':'telegram';
        $pdo=preparedReplyFixture($channel);
        $pdo->mutate("ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40) DEFAULT NULL");
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->mutate('ALTER TABLE conversation_events MODIFY id INTEGER NOT NULL AUTO_INCREMENT');
        $pdo->guard=false;
        try{
            $now=ManagerGhostTriggerLatency::now();
            $pdo->prepare('UPDATE messages SET metadata_json=? WHERE id=2')->execute([json_encode(
                ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$now-10,$now-20),JSON_THROW_ON_ERROR)]);
            $pdo->exec("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=101");
            ConversationControlService::event(101,'waiting_manager','customer',null,['source'=>'manager_dispatch','trip_after_message_id'=>2]);
        }finally{$pdo->guard=true;}
        $input=2;
        if(in_array($point,['burst','interrupted'],true)){
            $input=4;
            $pdo->guard=false;
            try{
                if($point==='interrupted')$pdo->prepare("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel)
                    VALUES(3,101,'outbound','ai','Изменённый контекст',?,?)")->execute([gmdate('Y-m-d H:i:s'),$channel]);
                $pdo->prepare("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
                    SELECT 4,101,'inbound','customer','И ещё на неделю',created_at,channel,metadata_json FROM messages WHERE id=2")->execute();
            }finally{$pdo->guard=true;}
        }
        $receipt=static function()use($pdo,$point,$channel,$input):void{
            $meta=['has_buttons'=>true];
            if(!str_starts_with($point,'unmarked'))$meta['ghost_handoff_ack_for']=$point==='other_question'?1:2;
            $pdo->guard=false;
            try{
                $pdo->prepare("INSERT INTO messages (id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
                    VALUES(?,101,'outbound','ai','Менеджер подключится.',?,?,?)")
                    ->execute([$input+1,gmdate('Y-m-d H:i:s'),$channel,json_encode(ConversationRecordClock::stamp($meta),JSON_THROW_ON_ERROR)]);
            }finally{$pdo->guard=true;}
        };
        $job=ManagerAutomaticDraftService::request(101,$input);
        $pending=str_ends_with($point,'pending');
        if($pending){
            $receipt();
            ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
            $jobs=ManagerPreparedReplyService::pending(automatic:true)['jobs']??[];
            preparedReplyCheck('only proven receipts preserve unclaimed automatic work in the queue '.$point,
                in_array($job,array_column($jobs,'job_id'),true)===($point==='pending'));
        }
        $prepare=static fn()=>ManagerAutomaticDraftService::run($job,true,static function(...$args)use($point,$receipt):array{
            if($point==='during')$receipt();
            if(end($args)())return ['_error'=>'provider_timeout'];
            return ['next_action'=>'clarify','draft'=>'Откуда вылет?'];
        },static fn()=>null);
        if(!$pending)$run=$prepare();
        if(!$pending&&$point!=='during')$receipt();
        $pdo->guard=false;
        try{
            $pdo->beginTransaction();
            $pdo->exec("UPDATE conversations SET status='manager',manager_id=1 WHERE id=101");
            ConversationControlService::event(101,'manager_taken','manager',1);
            ManagerPreparedReplyService::recordWaitingTake($pdo,101,1);
            $pdo->commit();
        }finally{if($pdo->inTransaction())$pdo->rollBack();$pdo->guard=true;}
        if($pending){
            $jobs=ManagerPreparedReplyService::pending(automatic:true)['jobs']??[];
            preparedReplyCheck('only a genuine greeting enables a fast watch and worker recovery after take '.$point,
                in_array($job,array_column($jobs,'job_id'),true)===($point==='pending')
                &&ManagerAutomaticDraftService::suggestionStatus(101,1,$input+1)['ghost_pending']===($point==='pending'));
            if($point==='unmarked_pending')continue;
            $run=$prepare();
        }
        $suggestion=ManagerAutomaticDraftService::suggestion(101,1,$input+1);
        $retry=ManagerAutomaticDraftService::request(101,$input);
        $visible=in_array($point,['during','after','burst','pending'],true);
        preparedReplyCheck('only the exact handoff receipt preserves a single Ghost after take: '.$point,
            $run['state']==='ready'&&$run['calls']===1&&$retry===$job
            &&($visible?(($suggestion['draft']??null)==='Откуда вылет?'&&$suggestion['last_tourist_message_id']===$input):$suggestion===null));
        foreach(['manager2','manager3'] as $cabinet){
            preparedReplyCheck($cabinet.' detects ready on authorized receipt only: '.$point,
                ManagerGhostWatch::read(101,1,$input+1,$cabinet)===['changed'=>false,'ready'=>$visible]);
        }
        if($visible){
            $pdo->mutate("UPDATE messages SET text='Другая история' WHERE id=1");
            preparedReplyCheck('receipt does not mask an edit to older history: '.$point,
                ManagerAutomaticDraftService::suggestion(101,1,$input+1)===null);
        }
    }
}

<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/services/Manager3ConversationSnapshot.php';

(static function():void {
    $fixture=static function(string $channel,string $text,array $extra=[]):PreparedReplyPdo {
        $pdo=preparedReplyFixture($channel);
        $now=ManagerGhostTriggerLatency::now();
        $stamp=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0]+$extra,$now-1,$now-2);
        $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
            ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32);
            UPDATE messages SET text=".$pdo->quote($text).",metadata_json=".$pdo->quote(json_encode($stamp,JSON_THROW_ON_ERROR))." WHERE id=2");
        return $pdo;
    };
    foreach(['telegram','max'] as $channel){
        $pdo=$fixture($channel,'Что значит HB?');
        $job=ManagerAutomaticDraftService::request(101,2);
        $packet=ManagerPreparedReplyService::context($job,automatic:true,fast:true);
        $context=ManagerGhostTripState::enrich($pdo,$packet,2)['context'];
        $expected=ManagerGhostQuickReply::proposal($context,2);
        $before=preparedReplySourceState($pdo);
        $calls=0;
        $timeout=static function()use(&$calls):array{++$calls;return ['_error'=>'provider_timeout'];};
        $run=ManagerAutomaticDraftService::run($job,true,$timeout,$timeout);
        $m2=ManagerAutomaticDraftService::suggestion(101,1,2);
        $m3=Manager3ConversationSnapshot::read(101,static fn():int=>1)['ghost_audit']??null;
        preparedReplyCheck($channel.' standalone definition is ready in both cabinets without inference',
            $run===['state'=>'ready','calls'=>0,'fallback'=>0]&&$calls===0
            &&str_contains($expected['draft'],'полупансион')&&$m2['draft']===$expected['draft']&&$m3['draft']===$m2['draft']
            &&strlen($m2['ghost_id'])===64&&$m3['ghost_id']===$m2['ghost_id']
            &&ManagerAutomaticDraftService::suggestion(101,2,2)===null&&$before===preparedReplySourceState($pdo));
        $repeat=ManagerAutomaticDraftService::run($job,true,$timeout,$timeout);
        preparedReplyCheck($channel.' local completion is unique and carries no provider input receipt',
            $repeat['state']==='skipped'&&$calls===0
            &&(int)$pdo->query("SELECT COUNT(*) FROM manager_prepared_replies WHERE ghost_id IS NOT NULL")->fetchColumn()===1
            &&(int)$pdo->query("SELECT COUNT(*) FROM manager_prepared_reply_input_links")->fetchColumn()===0);
        $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel)
            SELECT 3,101,'inbound','customer','А для детей?',created_at,channel FROM messages WHERE id=2");
        preparedReplyCheck($channel.' newer question revokes the definition in both cabinets',
            ManagerAutomaticDraftService::suggestion(101,1,2)===null
            &&Manager3ConversationSnapshot::read(101,static fn():int=>1)['ghost_audit']===null);
    }

    $pdo=$fixture('telegram','7 ночей это сколько дней?');
    $pdo->mutate("UPDATE conversations SET manager_id=NULL,status='waiting_manager'");
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        $pdo->mutate(file_get_contents(dirname(__DIR__,2).'/migrations/116_manager_ghost_trigger_latency.sql'));
    }else{
        $pdo->mutate('CREATE TABLE manager_ghost_trigger_latency(
            incoming_message_id INTEGER,trigger_source TEXT,trigger_attempt_ms INTEGER,worker_enter_ms INTEGER,
            saved_ms INTEGER,series_end_ms INTEGER,queue_lane TEXT,claimed_ms INTEGER,sol_request_ms INTEGER,
            ready_ms INTEGER,has_draft INTEGER,job_id TEXT UNIQUE,
            PRIMARY KEY(incoming_message_id,trigger_source,trigger_attempt_ms))');
    }
    $job=ManagerAutomaticDraftService::request(101,2);
    $attempt=ManagerGhostTriggerLatency::now();
    ManagerGhostTriggerLatency::attempt(2,'event',$attempt,saved:$attempt-1,lane:'waiting');
    $run=ManagerAutomaticDraftService::run($job,true,$timeout,$timeout,trigger:['event',$attempt]);
    $result=$pdo->query("SELECT sol_request_ms,ready_ms,has_draft FROM manager_ghost_trigger_latency WHERE job_id=".$pdo->quote($job))->fetch();
    preparedReplyCheck('waiting definition records readiness without attributing it to a model',
        $run['state']==='ready'&&$run['calls']===0&&$result&&$result['sol_request_ms']===null&&$result['ready_ms']>0
        &&(int)$result['has_draft']===1&&ManagerAutomaticDraftService::suggestion(101,1,2)===null);
    require_once dirname(__DIR__,2).'/services/ConversationControlService.php';
    $pdo->mutate('ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40) DEFAULT NULL');
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->mutate('ALTER TABLE conversation_events MODIFY id INTEGER NOT NULL AUTO_INCREMENT');
    $pdo->guard=false;
    try{
        $pdo->beginTransaction();
        $pdo->exec("UPDATE conversations SET manager_id=1,status='manager' WHERE id=101");
        ConversationControlService::event(101,'manager_taken','manager',1);
        ManagerPreparedReplyService::recordWaitingTake($pdo,101,1);
        $pdo->commit();
    }finally{if($pdo->inTransaction())$pdo->rollBack();$pdo->guard=true;}
    preparedReplyCheck('only the new owner can retrieve the immediate waiting answer after taking the chat',
        str_contains(ManagerAutomaticDraftService::suggestion(101,1,2)['draft']??'','8 календарных дней')
        &&ManagerAutomaticDraftService::suggestion(101,2,2)===null);

    $direct=static function(array $input,int $images=0):bool {
        return ManagerGhostQuickReply::candidate($input,2,imageCount:$images)['immediate']??false;
    };
    foreach(['Подскажите, что означает питание AI?','Чем отличается HB от FB?','Здравствуйте, что такое BB?',
        '7 ночей это сколько дней?','1 ночь сколько дней?','21 ночь это сколько дней?'] as $question){
        $input=$context;
        $input['messages'][1]['text']=$question;
        preparedReplyCheck('standalone reference: '.$question,$direct($input));
    }
    foreach(['Что такое AI?','Что значит HB в том отеле?','Что значит HB? Есть ли места?',
        'Можно не звонить? Что значит HB?','Что значит HB и сколько стоит тур?','Какой у вас сайт?',
        'Где можно посмотреть туры?','Подберите тур в Египет из Уфы на двоих на 7 ночей в апреле'] as $question){
        $input=$context;
        $input['messages'][1]['text']=$question;
        preparedReplyCheck('keep interpretation for: '.$question,!$direct($input));
    }
    $input=$context;$input['messages'][1]['text']='Что такое AI?';
    preparedReplyCheck('a timeout cannot silently turn ambiguous AI into an all-inclusive meal plan',
        ManagerGhostQuickReply::proposal($input,2)===null);
    foreach(['history_incomplete','selections_link_unread','media_unread','reference_coverage','request_profile',
        'selection_snapshots','working_selection','hotel_request_intent','search3_inquiry'] as $flag){
        $input=$context;
        $input[$flag]=true;
        preparedReplyCheck('no direct reply with '.$flag,!$direct($input));
    }
    $input=$context;$input['ghost_trip_state']['sent_card_message_ids']=[1];
    preparedReplyCheck('no shortcut around sent or attached material',!$direct($input)&&!$direct($context,1));
    $input=$context;$input['messages'][0]['text']='Я проверяю стоимость';
    preparedReplyCheck('do not skip an ongoing calculation',!$direct($input));
    foreach(['prior','quote','mixed','ambiguous','stop'] as $case){
        $question=match($case){
            'mixed'=>'Что значит HB? Есть новые цены?', 'ambiguous'=>'Что такое AI?',
            'stop'=>'Не пишите мне.', default=>'Что значит HB?',
        };
        $pdo=$fixture('telegram',$question,$case==='quote'?['linked_message'=>['type'=>'reply']]:[]);
        if($case==='prior')$pdo->mutate("UPDATE messages SET sender_type='customer',direction='inbound',text='Готовы документы?' WHERE id=1");
        $job=ManagerAutomaticDraftService::request(101,2);
        $run=ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>'no_contact','draft'=>null],static fn()=>null);
        preparedReplyCheck('respect no-contact for '.$case,
            $run['state']==='ready'&&$run['calls']===($case==='stop'?0:1)&&ManagerAutomaticDraftService::suggestion(101,1,2)===null);
    }
})();

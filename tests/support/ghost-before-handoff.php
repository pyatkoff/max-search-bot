<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli')exit(1);

(static function():void {
    require_once dirname(__DIR__,2).'/services/ManagerGhostWatch.php';
    require_once dirname(__DIR__,2).'/services/ConversationControlService.php';
    $setup=static function(string $channel='max'):PreparedReplyPdo{
        $pdo=preparedReplyFixture($channel);
        $now=ManagerGhostTriggerLatency::now();
        $stamp=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0,
            '_ghost_before_handoff'=>true],$now-1,$now-2);
        $pdo->mutate("UPDATE conversations SET status='ai',manager_id=NULL WHERE id=101;
            UPDATE messages SET sender_type='ai',sender_id=NULL WHERE id=1;
            UPDATE messages SET text='Нужна ли страховка?', metadata_json=".$pdo->quote(json_encode($stamp))." WHERE id=2");
        return $pdo;
    };
    $bot=static function(PreparedReplyPdo $pdo,int $input):void{
        $id=$input+1;
        $meta=$pdo->quote(json_encode(ConversationRecordClock::stamp(['ghost_bot_reply_for'=>$input])));
        $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
            SELECT $id,101,'outbound','ai','Уточните даты поездки',created_at,channel,$meta FROM messages WHERE id=$input");
    };
    $answer=static fn()=>['draft'=>'Что должно входить в страховку?','next_action'=>'clarify'];
    $noBackup=static fn()=>null;
    foreach([false,true] as $superseded){
        $pdo=$setup();
        $pdo->beforeGhostAdmission=static function(PreparedReplyPdo $pdo)use($superseded):void{
            $pdo->mutate("UPDATE conversations SET status='manager',manager_id=1 WHERE id=101");
            if($superseded)$pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
                SELECT 3,101,'inbound','customer','Другая поездка',created_at,channel,metadata_json FROM messages WHERE id=2");
        };
        $job=ManagerAutomaticDraftService::request(101,2);
        preparedReplyCheck('take before admission keeps the same input only '.(int)$superseded,
            $pdo->beforeGhostAdmission===null&&($superseded?$job===null:
                $job===ManagerPreparedReplyService::automaticJobId(101,2)&&ManagerAutomaticDraftService::run($job,true,$answer,$noBackup)['state']==='ready'));
    }
    foreach(['telegram','max'] as $channel){
        $pdo=$setup($channel);
        $gate=ManagerPreparedReplyService::inboundQuietGate(101,2);
        preparedReplyCheck('new private input starts before routing '.$channel,
            $gate!==null&&$gate['queue_lane']==='ai'&&$gate['owner']===0&&$gate['immediate']);
        preparedReplyCheck('ordinary preparation still needs manager handoff '.$channel,
            empty(ManagerAiDraftContextService::preparationSnapshot(101,0)['ok']));
        $jobs=[];
        for($i=0;$i<7;++$i){
            $input=2+$i*2;
            if($i>0)$pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
                SELECT $input,101,'inbound','customer','А страховка от отмены?',created_at,channel,metadata_json FROM messages WHERE id=2");
            if($i===1)$bot($pdo,$input);
            $job=ManagerAutomaticDraftService::request(101,$input);
            preparedReplyCheck('exact native input admitted privately '.$i.' '.$channel,
                $job===ManagerPreparedReplyService::automaticJobId(101,$input));
            $jobs[]=$job;
            if($i===6)$pdo->mutate("UPDATE conversations SET status='waiting_manager' WHERE id=101");
            $sol=static function($instructions,$context)use($pdo,$input,$i,$bot,$answer){
                if($context['as_of_message_id']!==$input)return null;
                if($i===2)$bot($pdo,$input);
                return $answer();
            };
            $run=ManagerAutomaticDraftService::run($job,true,$sol,$noBackup);
            preparedReplyCheck('one validated result per input '.$i.' '.$channel,$run['state']==='ready'
                &&$run['calls']===1&&$run['fallback']===0);
            if($i<6){
                preparedReplyCheck('no private text for regular viewer while bot owns the chat '.$i,
                    ManagerAutomaticDraftService::suggestion(101,1,$input)===null
                    &&empty(ManagerPreparedReplyService::context($job)['ok']));
                if(!in_array($i,[1,2],true))$bot($pdo,$input);
            }
            preparedReplyCheck('no replay of same input '.$i,ManagerAutomaticDraftService::run($job,true,$sol,$noBackup)['calls']===0);
        }
        preparedReplyCheck('all seven turns, no extra sends or assignments '.$channel,
            count(array_unique($jobs))===7&&(int)$pdo->query("SELECT COUNT(*) FROM manager_prepared_replies WHERE status='ready' AND manager_id=0")->fetchColumn()===7
            &&(int)$pdo->query("SELECT COUNT(*) FROM messages WHERE direction='outbound'")->fetchColumn()===7
            &&(int)$pdo->query("SELECT COUNT(*) FROM conversations WHERE status='waiting_manager' AND manager_id IS NULL")->fetchColumn()===1);
    }
    $stop=static function(PreparedReplyPdo $pdo):void{
        $pdo->preferenceWrites=true;
        $result=ManagerPreparationPolicy::mutateQueue($pdo,2,'anytour',['scope'=>'stop_all','expected_queue_version'=>0]);
        $pdo->preferenceWrites=false;
        preparedReplyCheck('queue pause recorded by its owner',$result['ok']);
    };
    $pdo=$setup();
    $stop($pdo);
    preparedReplyCheck('early input obeys the queue switch',ManagerAutomaticDraftService::request(101,2)===null);
    $pdo=$setup();
    $job=ManagerAutomaticDraftService::request(101,2);
    $revoke=static function()use($pdo,$stop,$answer){$stop($pdo);return $answer();};
    $run=ManagerAutomaticDraftService::run($job,true,$revoke,$noBackup);
    preparedReplyCheck('queue switch during generation fences the private result',$run['state']==='stale');

    foreach(['normal','wrong_input','take','bot_only','late','interrupted'] as $case){
        $pdo=$setup();
        $pdo->mutate("ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40) DEFAULT NULL");
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->mutate('ALTER TABLE conversation_events MODIFY id INTEGER NOT NULL AUTO_INCREMENT');
        $input=2;
        if(in_array($case,['late','interrupted'],true)){
            if($case==='interrupted')$bot($pdo,2);
            $input=4;
            $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
                SELECT 4,101,'inbound','customer','Можно с ребёнком?',created_at,channel,metadata_json FROM messages WHERE id=2");
        }
        $job=ManagerAutomaticDraftService::request(101,$input);
        $id=$input+1;
        $append=static function()use($case,$pdo,$id):void{
            $receipt=in_array($case,['take','normal'],true);
            $metadata=$receipt?['has_buttons'=>true,'ghost_handoff_ack_for'=>2]
                :['ghost_bot_reply_for'=>$case==='wrong_input'?1:2];
            $meta=$pdo->quote(json_encode(ConversationRecordClock::stamp($metadata)));
            if($receipt)$pdo->mutate("UPDATE conversations SET status='waiting_manager' WHERE id=101");
            $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
                SELECT $id,101,'outbound','ai','Сообщение бота',created_at,channel,$meta FROM messages WHERE id=2");
        };
        if($case==='bot_only'){
            $append();
            ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
            $inventory=ManagerPreparedReplyService::pending(automatic:true);
            preparedReplyCheck('automatic recovery sees private pending work without exposing MCP jobs',
                array_column($inventory['jobs']??[],'job_id')===[$job]&&ManagerPreparedReplyService::pending()['jobs']===[]);
        }
        $sol=static function()use($case,$append,$answer){
            if($case!=='bot_only'&&$case!=='normal')$append();
            return $answer();
        };
        $run=ManagerAutomaticDraftService::run($job,true,$sol,$noBackup);
        if($case==='normal')$append();
        $valid=!in_array($case,['wrong_input','interrupted'],true);
        preparedReplyCheck('later message cannot silently invalidate or promote a bot turn '.$case,
            $run['state']===($valid?'ready':'stale')&&$run['calls']===1);
        if(!$valid||$case==='late')continue;
        $pdo->guard=false;
        try{
            $pdo->beginTransaction();
            $pdo->exec("UPDATE conversations SET status='manager',manager_id=1 WHERE id=101");
            ConversationControlService::event(101,'manager_taken','manager',1);
            ManagerPreparedReplyService::recordWaitingTake($pdo,101,1);
            $pdo->commit();
        }finally{if($pdo->inTransaction())$pdo->rollBack();$pdo->guard=true;}
        $shown=$case!=='bot_only';
        foreach(['manager2','manager3'] as $cabinet){
            preparedReplyCheck('only a verified handoff survives a take '.$case.' '.$cabinet,
                ManagerGhostWatch::read(101,1,$id,$cabinet)===['changed'=>false,'ready'=>$shown]
                &&(ManagerAutomaticDraftService::suggestion(101,1,$id)!==null)===$shown);
        }
    }

    $directTakeFixture=static function(string $channel='max')use($setup):PreparedReplyPdo{
        $pdo=$setup($channel);
        $pdo->mutate("ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40) DEFAULT NULL;
            CREATE TABLE manager_assignments(conversation_id INTEGER,manager_id INTEGER,assignment_type VARCHAR(32))");
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
            $pdo->mutate("ALTER TABLE conversation_events MODIFY id INTEGER NOT NULL AUTO_INCREMENT;
                CREATE TEMPORARY TABLE manager_groups(id INTEGER PRIMARY KEY,project_id INTEGER)");
        }
        return $pdo;
    };

    // A validated empty action on a new bot turn must retain useful, grounded text across an authorized take.
    foreach([
        ['telegram','Куда хотите поехать?','Выбираем Египет.','prepare_selection','Из какого города'],
        ['max','Здравствуйте!','Подберите тур в Турцию из Казани в июне, едем вдвоём, на 7 ночей.','check_offer','сдвиг'],
        ['max','Здравствуйте!','Подберите тур в Турцию из Казани 12 июня, едем вдвоём, на 7 ночей.','check_offer','бюджет'],
        ['telegram','Какое питание предпочитаете?','Что значит HB? И есть ли места?','check_offer','полупансион'],
        ['max','На сколько ночей планируете поездку?','На 10 вместо 7 ночей.','check_offer','10 ночей'],
        ['telegram','Здравствуйте!','Сколько стоит тур из Мск в Турцию?','prepare_selection','дата вылета'],
    ] as [$channel,$prompt,$text,$action,$expected]){
        $pdo=$directTakeFixture($channel);
        $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
            ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32);
            UPDATE messages SET text=".$pdo->quote($prompt)." WHERE id=1;
            UPDATE messages SET text=".$pdo->quote($text)." WHERE id=2");
        $before=preparedReplySourceState($pdo);
        $job=ManagerAutomaticDraftService::request(101,2);
        $run=ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>$action,'draft'=>null],$noBackup);
        preparedReplyCheck($channel.' pre-handoff '.$action.' uses one Sol call and attributes the local answer to fallback',
            $run===['state'=>'ready','calls'=>1,'fallback'=>1]&&$before===preparedReplySourceState($pdo)
            &&ManagerAutomaticDraftService::suggestion(101,1,2)===null
            &&$pdo->query('SELECT result_kind FROM manager_ghost_modes')->fetchColumn()==='fallback'
            &&(int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_reply_input_links')->fetchColumn()===0);
        $pdo->guard=false;
        try{
            preparedReplyCheck('authorized direct take after empty Sol action',!empty(ManagerConversationService::takeResult(101,1)['ok']));
        }finally{$pdo->guard=true;}
        $m2=ManagerAutomaticDraftService::suggestion(101,1,2);
        $m3=Manager3ConversationSnapshot::read(101,static fn():int=>1)['ghost_audit']??null;
        preparedReplyCheck($channel.' both cabinets display the same grounded answer to '.$action,
            str_contains($m2['draft']??'',$expected)&&$m2['next_action']===$action
            &&$m2['draft']===($m3['draft']??null)&&$m2['ghost_id']===$m3['ghost_id']
            &&!preg_match('/дети|реб[её]н|уточню|проверю|подберу|забронирую|места есть/iu',$m2['draft'])
            &&ManagerAutomaticDraftService::run($job,true,$answer,$noBackup)['calls']===0);
    }

    foreach(['ready','in_flight','answered','paused','personal_stop'] as $case){
        $pdo=$directTakeFixture();
        $job=ManagerAutomaticDraftService::request(101,2);
        $take=static function()use($pdo,$case):void{
            $pdo->guard=false;
            try{
                preparedReplyCheck('authorized direct take '.$case,!empty(ManagerConversationService::takeResult(101,1)['ok']));
            }finally{$pdo->guard=true;}
        };
        $sol=static function()use($case,$take,$answer){
            if($case==='in_flight')$take();
            return $answer();
        };
        $run=ManagerAutomaticDraftService::run($job,true,$sol,$noBackup);
        preparedReplyCheck('one validated draft across direct take '.$case,$run['state']==='ready'&&$run['calls']===1);
        if($case==='answered')$bot($pdo,2);
        if($case==='paused')$stop($pdo);
        if($case==='personal_stop'){
            $rule=ManagerPreparationPolicy::apply(null,['scope'=>'conversation','conversation_id'=>101,'enabled'=>false]);
            $json=$pdo->quote(json_encode(['ai_preparation'=>$rule]));
            $pdo->mutate("INSERT INTO manager_personal_workspace_states VALUES(1,1,$json,'2026-01-01 10:00:00')");
        }
        if($case!=='in_flight')$take();
        $visible=in_array($case,['ready','in_flight'],true);
        $last=$case==='answered'?3:2;
        preparedReplyCheck('direct take binds only an untouched eligible input '.$case,
            (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE event_type='manager_waiting_ghost_at_take'")->fetchColumn()===(int)$visible);
        foreach(['manager2','manager3'] as $cabinet){
            preparedReplyCheck('direct take opens the exact draft '.$case.' '.$cabinet,
                (ManagerAutomaticDraftService::suggestion(101,1,$last)!==null)===$visible
                &&(!$visible||ManagerGhostWatch::read(101,1,$last,$cabinet)===['changed'=>false,'ready'=>true]));
        }
        if($visible)preparedReplyCheck('direct take needs no extra generation '.$case,
            ManagerAutomaticDraftService::requestFromOpen(101,1,preparedReplySnapshot())['preparation_state']==='ready'
            &&ManagerAutomaticDraftService::run($job,true,$sol,$noBackup)['calls']===0);
    }

    foreach(['unmarked','test','inactive','owner','closed','bot','start','different'] as $case){
        $pdo=$setup();
        $pdo->mutate(match($case){
            'unmarked'=>"UPDATE messages SET metadata_json='{}' WHERE id=2",
            'test'=>"UPDATE conversations SET is_test=1",
            'inactive'=>"UPDATE managers SET is_active=0 WHERE role='admin'",
            'owner'=>"UPDATE conversations SET manager_id=1",
            'closed'=>"UPDATE conversations SET status='closed'",
            'bot'=>"UPDATE messages SET metadata_json=REPLACE(metadata_json,'\"type\"','\"is_bot\":true,\"type\"') WHERE id=2",
            'start'=>"UPDATE messages SET metadata_json=REPLACE(metadata_json,'message','start') WHERE id=2",
            default=>"UPDATE conversations SET project_key='another'",
        });
        preparedReplyCheck('no expansion of private scope '.$case,ManagerAutomaticDraftService::request(101,2)===null);
    }
})();

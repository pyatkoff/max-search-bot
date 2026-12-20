<?php
declare(strict_types=1);

function preparedReplyGhostSentDiff(): void
{
    require_once dirname(__DIR__,2).'/services/ManagerGhostAuditService.php';
    require_once dirname(__DIR__,2).'/services/ManagerGhostTextTelemetry.php';
    require_once dirname(__DIR__,2).'/services/ConversationControlService.php';
    $question='Из какого города планируете вылет?';
    foreach([
        'trimmed without insertion'=>[$question,"  $question\n",'exact',false],
        'part of the question survives'=>[$question,'Подскажите, из какого города планируете вылет и на какие даты?','edited',true],
        'short question without insertion'=>['Сколько туристов?','Подскажите, сколько туристов поедет?','edited',false],
        'manual rewrite after insertion'=>[$question,'Сколько взрослых поедут с ребёнком?','replaced',true],
        'salutation and hotel alone'=>['Добрый день! Рассматриваете Rixos Premium Belek?',
            'Добрый день! В Rixos Premium Belek нет мест на выбранные даты.','replaced',false],
        'shared introductory phrase'=>['Спасибо за Ваше обращение! Нравится «белый берег»?',
            'Спасибо за Ваше обращение! «белый берег» уже закрыт.','replaced',false],
        'escaped transport and two cabinets'=>['Вас интересуют перелёт & проживание?',
            'Вас интересуют перелёт & проживание?','exact',true],
        'acceptance after fence'=>[$question,$question,'exact',false],
        'acceptance in unshown cabinet'=>[$question,$question,'exact',false],
        'acceptance of another version'=>[$question,$question,'exact',false],
        'fallback with no Sol receipt'=>[$question,$question,'exact',false],
        'legacy job only'=>[$question,$question,null,false],
        'foreign version'=>[$question,$question,null,false],
        'missing version'=>[$question,$question,null,false],
        'missing cabinet'=>[$question,$question,null,false],
        'unsupported cabinet'=>[$question,$question,null,false],
        'no confirmed text'=>[$question,'  ',null,false],
    ] as $case=>[$draft,$final,$result,$accepted]){
        $pdo=preparedReplyFixture();
        $pdo->mutate("ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40) DEFAULT NULL");
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
            $pdo->mutate('ALTER TABLE conversation_events MODIFY id INTEGER NOT NULL AUTO_INCREMENT');
            $pdo->mutate(file_get_contents(dirname(__DIR__,2).'/migrations/115_manager_ghost_audit_pairs.sql'));
        }else{
            $pdo->mutate('CREATE TABLE manager_ghost_audit_pairs(message_id INTEGER PRIMARY KEY,job_id TEXT UNIQUE,
                disposition TEXT,context_json TEXT,sol_draft TEXT,manager_reply TEXT,saved_at TEXT)');
        }
        $job=ManagerAutomaticDraftService::request(101,2);
        $fallback=$case==='fallback with no Sol receipt';
        $model=static fn()=>['next_action'=>'clarify','draft'=>$draft];
        $run=ManagerAutomaticDraftService::run($job,true,$fallback?static fn()=>null:$model,
            static fn()=>$model()+['rationale'=>'Синтетическое уточнение']);
        preparedReplyCheck($case.' has a confirmed automatic draft',$run['state']==='ready');
        $hash=$pdo->query("SELECT proposal_sha256 FROM manager_prepared_replies WHERE status='ready'")->fetchColumn();
        $ghost=ManagerPreparedReplyService::ghostId($job,$hash);
        $other=ManagerPreparedReplyService::ghostId($job,hash('sha256','older revision'));
        $pdo->guard=false;
        try {
            $two=$case==='escaped transport and two cabinets';
            $cabinet=$two?'manager3':'manager2';
            $meta=['job_id'=>$job,'ghost_id'=>$ghost,'cabinet'=>$cabinet];
            if($case==='legacy job only')unset($meta['ghost_id'],$meta['cabinet']);
            if($case==='missing version')unset($meta['ghost_id']);
            if($case==='missing cabinet')unset($meta['cabinet']);
            if($case==='unsupported cabinet')$meta['cabinet']='manager1';
            if($case==='foreign version')$meta['ghost_id']=$other;
            if($result!==null){
                preparedReplyCheck($case.' binds the owner to this version',
                    (ManagerAutomaticDraftService::suggestion(101,1,2)['ghost_id']??null)===$ghost
                    &&ManagerGhostTextTelemetry::record(101,1,2,'shown',$ghost,$cabinet)
                    &&(!$accepted||ManagerGhostTextTelemetry::record(101,1,2,'accepted',$ghost,$cabinet)));
            }else{
                ConversationControlService::event(101,'manager_ghost_shown','manager',1,$meta);
            }
            if($case==='acceptance in unshown cabinet')
                ConversationControlService::event(101,'manager_ghost_accepted','manager',1,['cabinet'=>'manager3']+$meta);
            if($case==='acceptance of another version'){
                ConversationControlService::event(101,'manager_ghost_shown','manager',1,['ghost_id'=>$other]+$meta);
                ConversationControlService::event(101,'manager_ghost_accepted','manager',1,['ghost_id'=>$other]+$meta);
            }
            if($two)ConversationControlService::event(101,'manager_ghost_shown','manager',1,['cabinet'=>'manager2']+$meta);
            $fence=ManagerGhostAuditService::fence($pdo,101,1);
            ConversationControlService::event(101,'manager_ghost_accepted','manager',1,$meta);
            $q=$pdo->prepare("INSERT INTO messages(id,conversation_id,direction,sender_type,sender_id,channel,text)
                VALUES(?,101,'outbound','manager','1','telegram',?)");
            $q->execute([3,htmlspecialchars($final,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')]);
            $read=static fn()=>$pdo->query("SELECT conversation_id,actor_type,actor_id,payload_json FROM conversation_events
                WHERE event_type='manager_ghost_sent_diff'")->fetchAll(PDO::FETCH_ASSOC);
            ManagerGhostAuditService::record($pdo,3,101,2,2,$fence,$final);
            ManagerGhostAuditService::record($pdo,3,101,1,2,0,$final);
            ManagerGhostAuditService::record($pdo,3,101,1,2,$fence,'Подмена исходящего сообщения');
            preparedReplyCheck($case.' requires the actual sender, send fence and stored text',$read()===[]);
            if($two){
                $pdo->beginTransaction();
                ManagerGhostAuditService::record($pdo,3,101,1,2,$fence,$final);
                preparedReplyCheck('native mirror owns the transaction',$pdo->inTransaction()&&count($read())===1);
                $pdo->rollBack();
                preparedReplyCheck('rolled-back mirror leaves no sent diff',$read()===[]);
            }
            if($case==='trimmed without insertion'&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
                $pdo->exec("CREATE TEMP TRIGGER fail_diff BEFORE INSERT ON conversation_events
                    WHEN NEW.event_type='manager_ghost_sent_diff' BEGIN SELECT RAISE(FAIL,'unavailable'); END");
                preparedReplyCheck('a failed event insert cannot block a Sol pair or leak a transaction',
                    ManagerGhostAuditService::record($pdo,3,101,1,2,$fence,$final)&&$read()===[]&&!$pdo->inTransaction());
                $pdo->exec('DROP TRIGGER fail_diff');
            }
            ManagerGhostAuditService::record($pdo,3,101,1,2,$fence,$final);
            ManagerGhostAuditService::record($pdo,3,101,1,2,$fence,$final);
            if($two){
                $pdo->exec("UPDATE messages SET text='Новый текст' WHERE id=3");
                ManagerGhostAuditService::record($pdo,3,101,1,2,$fence,'Новый текст');
            }
            if($fallback)$pdo->exec("DELETE FROM messages WHERE id=3");
            $q->execute([4,'Второе сообщение']);
            ManagerGhostAuditService::record($pdo,4,101,1,2,$fence,'Второе сообщение');
            $rows=$read();
            preparedReplyCheck($case.' first confirmed send only',count($rows)===($result===null?0:1)&&!$pdo->inTransaction());
            if($result!==null){
                $row=$rows[0];$payload=json_decode($row['payload_json'],true,16,JSON_THROW_ON_ERROR);
                $expected=['job_id'=>$job,'ghost_id'=>$ghost,'cabinet'=>$cabinet,'message_id'=>3,'result'=>$result,'accepted'=>$accepted];
                unset($payload['_recorded_clock']);
                ksort($expected);ksort($payload);
                preparedReplyCheck($case.' carries no message text and preserves version and cabinet',
                    (int)$row['conversation_id']===101&&$row['actor_type']==='manager'&&(int)$row['actor_id']===1
                    &&ConversationRecordClock::read($row['payload_json'])!==null&&$payload===$expected);
            }
            $pair=!$fallback&&($result!==null||$case==='legacy job only');
            $disposition=$accepted?($result==='exact'?'accepted_exact':'accepted_edited'):'rejected_rewritten';
            preparedReplyCheck($case.' keeps the separate Sol pair scope',
                $pdo->query('SELECT disposition FROM manager_ghost_audit_pairs')->fetchAll(PDO::FETCH_COLUMN)===($pair?[$disposition]:[]));
        }finally{$pdo->guard=true;}
    }
}

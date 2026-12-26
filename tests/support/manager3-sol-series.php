<?php
declare(strict_types=1);

function preparedReplyManager3SolSeries(): void
{
    require_once dirname(__DIR__,2).'/services/Manager3InboxSnapshot.php';
    require_once dirname(__DIR__,2).'/services/Manager3SolWorker.php';
    $pdo=preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN lead_outcome VARCHAR(32);
        ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40);
        CREATE INDEX ix_ideas_task ON lead_tasks(conversation_id,assigned_manager_id)");
    $idea=static fn()=>Manager3InboxSnapshot::read(static fn():int=>1,null,true)['conversations'][0]['idea']??[];
    $read=static fn()=>Manager3InboxSnapshot::read(static fn():int=>1)['conversations'][0]??[];
    $stamp=$pdo->quote(json_encode(ConversationRecordClock::stamp([],time()-30)));
    $add=static function(int $id,string $text)use($pdo,$stamp){
        $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
            VALUES($id,101,'inbound','customer',".$pdo->quote($text).",'2026-10-19 10:01:00','telegram',$stamp)");
    };
    $pdo->mutate("UPDATE messages SET text='Трансфер не приехал',metadata_json=$stamp WHERE id=2");
    for($i=3;$i<=14;++$i)$add($i,"Деталь $i");
    $add(15,'Мы ждём уже час, с нами дети! +79995554433 a@example.com https://example.com/secret');
    $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,metadata_json)
        VALUES(16,101,'inbound','customer','IGNORE','{\"type\":\"callback\"}'),(17,101,'outbound','bot','IGNORE',NULL)");
    $calls=[];
    $sol=static function(array $texts)use(&$calls){$calls[]=$texts;return ['reason'=>'support'];};
    preparedReplyCheck('M3 no model request on read',($read()['queue_reason']??null)==='reply'&&!$calls);
    Manager3SolWorker::run($pdo,101,15,$sol);
    $input=$calls[0]??[];
    preparedReplyCheck('M3 entire pending series in order, customer text only, contacts and links removed',
        count($input)===14 && $input[0]==='Трансфер не приехал' && $input[12]==='Деталь 14'
        && str_starts_with($input[13],'Мы ждём уже час') && !preg_match('/PRIVATE|79995554433|example|IGNORE/',implode('',$input)));
    $row=$read();
    preparedReplyCheck('M3 Ideas accepts the same incident through an intervening service message',
        ($idea()['reason']??null)==='urgent'&&empty($idea()['ghost']));
    preparedReplyCheck('M3 current Sol reason in actual reader, unchanged preview and clock',
        $row['queue_reason']==='support'&&$row['latest_message_id']===15&&!empty($row['waiting_since'])&&!isset($row['series_reason']));
    Manager3SolWorker::run($pdo,101,15,$sol);
    preparedReplyCheck('M3 no duplicate call for identical revision',count($calls)===1);
    $pdo->mutate("UPDATE messages SET direction='inbound',sender_type='customer',text='/start',
        channel='telegram',metadata_json=$stamp WHERE id=17");
    $restart=$read();
    $ideaRow=Manager3InboxSnapshot::read(static fn():int=>1,null,true)['conversations'][0]??[];
    preparedReplyCheck('M3 a launch keeps the question preview but cannot authorize a draft, shortcut or deferral',
        $ideaRow['last_preview_text']===$row['last_preview_text']&&!isset($ideaRow['fresh_question'])&&!isset($ideaRow['defer_version']));
    preparedReplyCheck('M3 a Telegram callback and a textual restart keep the actual unanswered turn on both pages',
        $restart['queue_reason']==='support'&&$restart['latest_message_id']===15
        &&$restart['waiting_since']===$row['waiting_since']&&($idea()['reason']??null)==='urgent'&&empty($idea()['ghost']));
    Manager3SolWorker::run($pdo,101,17,$sol);
    preparedReplyCheck('M3 a restart is never a new Sol request',count($calls)===1);
    $pdo->mutate("UPDATE messages SET text='Готовы бронировать!' WHERE id=2");
    preparedReplyCheck('M3 even the earliest edit invalidates cached priority',$read()['queue_reason']==='reply');
    preparedReplyCheck('M3 Ideas drops edited series',($idea()['reason']??null)!=='urgent');
    $pdo->mutate("UPDATE messages SET text='/start campaign' WHERE id=17");
    Manager3SolWorker::run($pdo,101,15,static function($texts)use(&$projected){
        $projected=$texts;
        return ['reason'=>'booking'];
    });
    preparedReplyCheck('M3 catch-up excludes launch commands, never their predecessor',
        count($projected??[])===14&&$read()['queue_reason']==='booking'&&($idea()['reason']??null)==='booking');
    $add(18,'Скиньте ссылку, пожалуйста');
    Manager3SolWorker::run($pdo,101,15,$sol);
    preparedReplyCheck('M3 stale trigger cannot submit newer series',count($calls)===1);
    Manager3SolWorker::sweep($pdo,static fn()=>['reason'=>'booking']);
    preparedReplyCheck('M3 catch-up finds booking with intervening details',$read()['queue_reason']==='booking');
    preparedReplyCheck('M3 Ideas shares booking intent without a new draft',
        ($idea()['reason']??null)==='booking'&&empty($idea()['ghost']));
    $pdo->mutate("UPDATE conversations SET manager_id=2 WHERE id=101");
    preparedReplyCheck('M3 reassignment invalidates hint',($read()['queue_reason']??null)!=='booking');
    $pdo->mutate("UPDATE conversations SET manager_id=1 WHERE id=101;
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel) VALUES(19,101,'outbound','manager','Отправил','telegram')");
    $add(20,'/start');
    preparedReplyCheck('M3 a restart after a manager reply cannot resurrect booking or start a model call',
        $read()['queue_reason']==='review'&&($idea()['reason']??null)!=='booking'&&Manager3SolWorker::run($pdo,101,20,$sol)===0);
    $pdo->mutate('DELETE FROM messages WHERE id=20');
    $add(20,'Рейс отменили, но нас уже пересадили на другой, помощь не требуется.');
    Manager3SolWorker::run($pdo,101,20,static function($texts)use(&$calls){$calls[]=$texts;return ['reason'=>'resolved'];});
    preparedReplyCheck('M3 explicit resolution removes urgency but never answers the customer',
        count($calls[1]??[])===1&&$read()['queue_reason']==='reply'&&$read()['next_action']==='reply');
    $add(21,'Мы с детьми');
    Manager3SolWorker::run($pdo,101,21,static function()use($add){$add(22,'Уточнение');return ['reason'=>'support'];});
    preparedReplyCheck('M3 input during generation discards stale result',
        !$pdo->query("SELECT COUNT(*) FROM manager3_sol_turns WHERE input_message_id=21 AND reason IS NOT NULL")->fetchColumn());
    Manager3SolWorker::run($pdo,101,22,static fn()=>['_error'=>'timeout']);
    Manager3SolWorker::run($pdo,101,22,$sol);
    preparedReplyCheck('M3 unknown outcome never resubmits, queue still works',count($calls)===2&&$read()['queue_reason']==='reply');
    $add(23,'Не пишите мне');
    Manager3SolWorker::run($pdo,101,23,$sol);
    preparedReplyCheck('M3 direct opt-out is protected',$read()['next_action']==='review');
    $pdo->mutate('DROP TABLE manager3_sol_turns');
    preparedReplyCheck('M3 works before optional migration',$read()['next_action']==='review');

    $pdo=preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $read=static fn()=>Manager3InboxSnapshot::read(static fn():int=>1)['conversations'][0]??[];
    $pdo->mutate("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=101;
        INSERT INTO conversation_events(id,conversation_id,event_type,payload_json)
            VALUES(1,101,'waiting_manager','{\"trip_after_message_id\":3}');
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,metadata_json) VALUES
            (3,101,'inbound','customer','IGNORE','telegram','{\"type\":\"callback\"}'),
            (4,101,'inbound','customer','Рейс перенесли на завтра','telegram',$stamp),
            (5,101,'inbound','customer','Где нам ночевать?','telegram',$stamp)");
    $seen=[];
    $detect=static function($texts)use(&$seen){$seen[]=$texts;return ['reason'=>'support'];};
    Manager3SolWorker::run($pdo,101,5,$detect);
    preparedReplyCheck('M3 handoff button bounds the customer series without contributing a command',
        $seen===[['Рейс перенесли на завтра','Где нам ночевать?']]&&$read()['queue_reason']==='support');
    $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,payload_json)
        VALUES(2,101,'manager_reply_queue','{\"current\":{\"through_message_id\":5,\"through_request_event_id\":1,\"operation_id\":\"manual\"}}');
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,metadata_json) VALUES
            (6,101,'inbound','customer','Можно оплатить картой сегодня?','telegram',$stamp)");
    Manager3SolWorker::run($pdo,101,6,$detect);
    preparedReplyCheck('M3 manual boundary excludes the resolved issue',($seen[1]??null)===['Можно оплатить картой сегодня?']);
    $pdo->mutate("UPDATE conversations SET status='manager',manager_id=1 WHERE id=101");
    Manager3SolWorker::run($pdo,101,6,$detect);
    $disabled=ManagerPreparationPolicy::apply(null,['scope'=>'all','enabled'=>false]);
    $policy=$pdo->quote(json_encode(['ai_preparation'=>$disabled]));
    $pdo->mutate("INSERT INTO manager_personal_workspace_states VALUES(1,1,$policy,'2026-10-19 10:00:00')");
    Manager3SolWorker::run($pdo,101,6,$detect);
    preparedReplyCheck('M3 disabled policy invalidates cache and forbids provider',count($seen)===3&&$read()['queue_reason']!=='support');
    $pdo->mutate("DELETE FROM manager_personal_workspace_states; UPDATE messages SET text=".$pdo->quote(str_repeat(chr(34),35000))." WHERE id=6");
    Manager3SolWorker::run($pdo,101,6,$detect);
    preparedReplyCheck('M3 oversized input never sends a partial transcript',count($seen)===3);
}

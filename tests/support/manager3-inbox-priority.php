<?php
declare(strict_types=1);

function preparedReplyManager3Priority(): void
{
    require_once dirname(__DIR__,2).'/services/Manager3InboxSnapshot.php';
    $pdo = preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $read = static fn()=>Manager3InboxSnapshot::read(static fn():int=>1);
    $now = time();
    $stamp = static fn(int $at, array $meta=[])=>$pdo->quote(json_encode(ConversationRecordClock::stamp($meta,$at)));
    $pdo->mutate("UPDATE messages SET text='Готова бронировать, куда внести предоплату?',metadata_json=".$stamp($now-3600)." WHERE id=2;
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,metadata_json)
        VALUES(3,101,'inbound','customer','show_tours','{\"type\":\"callback\"}'),
            (4,101,'outbound','bot','Системное уведомление',NULL)");
    $item = $read()['conversations'][0] ?? [];
    preparedReplyCheck('M3 a click never clears the unanswered booking question',
        ($item['queue_reason']??null)==='booking' && $item['next_action']==='reply'
        && $item['latest_message_id']===2 && $item['waiting_since']===gmdate('Y-m-d\TH:i:s\Z',$now-3600)
        && str_starts_with($item['last_preview_text'],'Готова бронировать'));

    $add = static function(int $id,string $text,int $at,?int $manager=1,array $meta=[])use($pdo,$stamp):void {
        $state = $manager===null ? "'waiting_manager',NULL" : "'manager',$manager";
        $date = gmdate('Y-m-d H:i:s',$at);
        $pdo->mutate("INSERT INTO conversations(id,customer_id,project_key,channel,status,manager_id,started_at,last_message_at)
            VALUES($id,10,'anytour','telegram',$state,'$date','$date');
            INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,metadata_json)
            VALUES($id,$id,'inbound','customer',".$pdo->quote($text).",'$date',".$stamp($at,$meta).")");
    };
    $add(102,'Спасибо!',$now-5);
    $add(103,'А бассейн есть?',$now-10);
    $add(104,'Нас не заселяют в отель',$now-30);
    $add(105,'Нужен менеджер',$now-12,null);
    $add(106,'На какие даты есть места?',$now-40);
    $add(107,'Спасибо',$now-120);
    $add(108,'Спасибо',$now-60);
    $add(109,'Жду расчёт',$now-2*86400);
    $old = gmdate('Y-m-d H:i:s',$now-6*86400);
    $recent = gmdate('Y-m-d H:i:s',$now-180);
    $promise = gmdate('Y-m-d H:i:s',$now-600);
    $pdo->mutate("INSERT INTO lead_tasks VALUES (1,107,1,'open','$old'),(2,107,1,'open','$recent'),
        (3,108,1,'open','$old'),(4,108,1,'open','$promise'),(5,101,1,'open','$promise');
        INSERT INTO manager_task_promises(conversation_id,task_id,kind) VALUES (108,4,'send_selection'),(101,5,'send_calculation')");
    $rows = $read()['conversations'] ?? [];
    preparedReplyCheck('M3 one shared order by support, booking, overdue work, assignment, wait, task and courtesy',
        array_column($rows,'queue_reason','id')===[104=>'support',101=>'booking',109=>'waiting',108=>'promise',
            105=>'unassigned',106=>'reply',103=>'reply',107=>'task',102=>'courtesy']);
    $byId = array_column($rows,null,'id');
    preparedReplyCheck('M3 current task, explicit promise and additional booking deadline survive old backlog',
        $byId[107]['task_due_at']===str_replace(' ','T',$recent).'Z' &&
        $byId[108]['task_due_at']===$byId[101]['task_due_at'] && $byId[101]['next_action']==='reply' &&
        $byId[108]['next_action']==='task');
    $pdo->mutate("INSERT INTO lead_tasks VALUES(6,109,1,'open','$recent');
        INSERT INTO manager_task_promises(conversation_id,task_id,kind) VALUES(109,6,'send_calculation')");
    $waiting = $read()['conversations'];
    preparedReplyCheck('M3 a more recent promise never pushes back an older overdue reply',
        $waiting[2]['id']===109 && $waiting[2]['queue_reason']==='promise'
        && $waiting[2]['waiting_since']===gmdate('Y-m-d\TH:i:s\Z',$now-2*86400)
        && $waiting[2]['task_due_at']===str_replace(' ','T',$recent).'Z');
    $pdo->mutate("UPDATE messages SET text='📎 Фото',metadata_json=".$stamp($now-2*86400,
            ['attachments'=>[['type'=>'image']]])." WHERE id=109;
        DELETE FROM manager_task_promises WHERE task_id=6");
    $file = $read()['conversations'][2];
    preparedReplyCheck('M3 a due task preserves the priority and waiting time of an attachment',
        $file['id']===109 && $file['queue_reason']==='attachment' && $file['next_action']==='review'
        && $file['waiting_since']===gmdate('Y-m-d\TH:i:s\Z',$now-2*86400)
        && $file['task_due_at']===str_replace(' ','T',$recent).'Z');
    $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,metadata_json)
        VALUES(110,106,'inbound','customer','Уточните, пожалуйста',".$stamp($now-1)."),
        (111,101,'outbound','manager','Готово',NULL);
        UPDATE lead_tasks SET status='done' WHERE id=5");
    $byId = array_column($read()['conversations'],null,'id');
    preparedReplyCheck('M3 follow-up retains first wait, actual answer clears booking',
        $byId[106]['waiting_since']===gmdate('Y-m-d\TH:i:s\Z',$now-40)
        && $byId[101]['next_action']==='review' && !isset($byId[101]['waiting_since']));
    $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,payload_json)
        VALUES(1,104,'manager_reply_queue','{\"current\":{\"through_message_id\":104,\"operation_id\":\"manual\"}}')");
    preparedReplyCheck('M3 respects manual completion of the latest customer request',
        array_column($read()['conversations'],'queue_reason','id')[104]==='review');

    // Keep an urgent question behind two full candidate batches, then send another 100 clicks.
    for ($i=200;$i<610;$i++) $add($i,'show_tours',$now-1,1,['type'=>'callback']);
    $add(610,'Пришлите ссылку на оплату',$now-60);
    // Count work, not wall-clock time. After a bulk insert the optimizer may
    // underestimate distinct conversation IDs and scan all messages per row.
    $reads = static function() use ($pdo): int {
        $guard = $pdo->guard;
        $pdo->guard = false;
        try {
            return array_sum($pdo->query("SHOW SESSION STATUS LIKE 'Handler_read_%'")->fetchAll(PDO::FETCH_COLUMN,1));
        } finally { $pdo->guard = $guard; }
    };
    if (PreparedReplyPdo::$mysqlFixture) {
        $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type)
            SELECT id,id,'note' FROM conversations WHERE id>=200");
        $before=$reads();
    }
    $after=$read();
    if (PreparedReplyPdo::$mysqlFixture) {
        $work=$reads()-$before;
        preparedReplyCheck('M3 ranks 420 conversations without a history scan per conversation',
            $work>0 && $work<420*100);
    }
    preparedReplyCheck('M3 scans past the first batch and clips only after ranking eligible work',
        $after['has_more'] && count($after['conversations'])===100
        && $after['conversations'][0]['id']===610 && $after['conversations'][0]['queue_reason']==='booking'
        && in_array(109,array_column($after['conversations'],'id'),true) && !$pdo->sourceWriteAttempts);
    // Exercise full batches with few substantive questions and many acknowledgements.
    $pdo->mutate("UPDATE messages SET text='Спасибо!',metadata_json='{}' WHERE id BETWEEN 200 AND 609;
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,metadata_json)
        VALUES(611,610,'inbound','customer','Благодарю',NULL),(612,610,'inbound','customer','🙏',NULL)");
    $first=$read()['conversations'][0]??[];
    preparedReplyCheck('M3 a full batch of thanks keeps the right booking and message ID',
        ($first['id']??null)===610 && $first['queue_reason']==='booking' && $first['latest_message_id']===610);
}

function preparedReplyManager3Boundaries(): void
{
    preparedReplyManager3FollowUps();
    require_once dirname(__DIR__,2).'/services/Manager3InboxSnapshot.php';
    $pdo = preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $read = static fn()=>Manager3InboxSnapshot::read(static fn():int=>1)['conversations'][0] ?? [];
    $now = time();
    $clock = static fn(int $at)=>$pdo->quote(json_encode(ConversationRecordClock::stamp([],$at)));
    $pdo->mutate("UPDATE messages SET text='Нас не заселяют в отель',metadata_json=".$clock($now-60)." WHERE id=2;
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,metadata_json)
        VALUES(3,101,'inbound','customer','Спасибо!',".$clock($now-40).")");
    $item=$read();
    preparedReplyCheck('M3 a courtesy cannot bury outstanding help',
        ($item['queue_reason']??null)==='support' && $item['latest_message_id']===2);
    $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,metadata_json)
        VALUES(4,101,'inbound','customer','Благодарю',".$clock($now-30).")");
    $item=$read();
    preparedReplyCheck('M3 a second thanks cannot hide an unresolved emergency',
        ($item['queue_reason']??null)==='support' && $item['latest_message_id']===2);
    $pdo->mutate("UPDATE messages SET text='👍' WHERE id=4");
    $item=$read();
    preparedReplyCheck('M3 a trailing thumbs-up preserves a still unanswered request',
        ($item['queue_reason']??null)==='support' && $item['latest_message_id']===2);
    $pdo->mutate("UPDATE messages SET text='Спасибо 🙏' WHERE id=4;
        UPDATE messages SET text='Не надо, уже всё решили' WHERE id=3");
    $item=$read();
    preparedReplyCheck('M3 courtesy stops at the last substantive update',
        ($item['queue_reason']??null)==='reply' && $item['latest_message_id']===3);
    $pdo->mutate("UPDATE messages SET direction='outbound',sender_type='manager',text='Готово' WHERE id=3");
    $item=$read();
    preparedReplyCheck('M3 courtesy cannot cross an actual send',
        ($item['queue_reason']??null)==='courtesy' && $item['latest_message_id']===4);
    $pdo->mutate("DELETE FROM messages WHERE id=4;
        UPDATE messages SET direction='inbound',sender_type='customer' WHERE id=3");
    $pdo->mutate("UPDATE messages SET text='Есть ли варианты?' WHERE id=3");
    preparedReplyCheck('M3 a new substantive message replaces the earlier signal',$read()['queue_reason']==='reply');
    $pdo->mutate("DELETE FROM messages WHERE id=3;
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at)
        VALUES(4,101,'outbound','manager','Готово','2026-12-03 14:00:00');
        INSERT INTO conversation_events(id,conversation_id,event_type,created_at,payload_json)
        VALUES(1,101,'waiting_manager','2026-12-03 14:05:00',".$clock($now-10).")");
    $item=$read();
    preparedReplyCheck('M3 new handoff never revives a resolved question',
        ($item['queue_reason']??null)==='reply' && !isset($item['latest_message_id'])
        && $item['waiting_since']===gmdate('Y-m-d\TH:i:s\Z',$now-10));
    $pdo->mutate("UPDATE messages SET metadata_json='{\"_manager_reply_boundary\":{\"version\":1,\"customer_message_id\":1,\"request_event_id\":0}}' WHERE id=4");
    preparedReplyCheck('M3 preserves a concurrent question not covered by the outgoing message',$read()['queue_reason']==='support');
    $pdo->mutate("UPDATE messages SET text='📎 Аудио',metadata_json='{\"attachments\":[{\"type\":\"audio\"}]}' WHERE id=2");
    preparedReplyCheck('M3 recorder media gets human review',$read()['queue_reason']==='attachment');
    $pdo->mutate("UPDATE messages SET text='Согласны на этот вариант',metadata_json=".$clock($now-60)." WHERE id=2;
        INSERT INTO sol_dialogue_assessments VALUES(2,101,$now,1,80,'high','booking')");
    $item=$read();
    preparedReplyCheck('M3 accepts a valid current Sol assessment without exposing its score',
        ($item['queue_reason']??null)==='booking' && !isset($item['purchase_30d_pct']));
    $pdo->mutate("UPDATE messages SET text='Не готовы бронировать' WHERE id=2");
    preparedReplyCheck('M3 direct negation overrides a forecast',$read()['queue_reason']==='reply');
    $pdo->mutate("UPDATE messages SET text='Уже оплатили, спасибо!' WHERE id=2");
    preparedReplyCheck('M3 completed payment cannot revive a booking forecast',$read()['queue_reason']==='reply');
    $pdo->mutate("UPDATE messages SET text='Согласны на этот вариант' WHERE id=2;
        UPDATE sol_dialogue_assessments SET recorded_at_unix=recorded_at_unix-120");
    preparedReplyCheck('M3 ignores predictions older than the question',$read()['queue_reason']==='reply');
    $pdo->mutate('DROP TABLE sol_dialogue_assessments');
    preparedReplyCheck('M3 ordinary queue works without optional Sol history',($read()['queue_reason']??null)==='reply');
    $pdo->mutate("UPDATE messages SET text='Больше не пишите' WHERE id=2;
        INSERT INTO lead_tasks VALUES(1,101,1,'open','2020-01-01 10:00:00');
        INSERT INTO manager_task_promises(conversation_id,task_id,kind) VALUES(101,1,'send_selection')");
    $declined=$read();
    preparedReplyCheck('M3 keeps a task for manual review on explicit refusal',
        $declined['next_action']==='task' && $declined['queue_reason']==='task' && !isset($declined['waiting_since']));
    $night = strtotime('2026-01-02 01:00:00 +0300');
    $opening = strtotime('2026-01-02 11:00:00 +0300');
    preparedReplyCheck('M3 urgency uses only working seconds including across shifts',
        !Manager3InboxPriority::waiting($night,$opening+299)
        && Manager3InboxPriority::waiting($night,$opening+300)
        && Manager3InboxPriority::waiting(strtotime('2026-01-01 20:58:00 +0300'),$opening+180)
        && !Manager3InboxPriority::waiting(strtotime('2026-01-01 20:58:01 +0300'),$opening+180));
}

function preparedReplyManager3FollowUps(): void
{
    require_once dirname(__DIR__,2).'/services/Manager3InboxSnapshot.php';
    $pdo=preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $now=time();
    $read=static fn()=>Manager3InboxSnapshot::read(static fn():int=>1)['conversations'][0] ?? [];
    $stamp=static fn(int $at,array $meta=[])=>$pdo->quote(json_encode(ConversationRecordClock::stamp($meta,$at)));
    $pdo->mutate("UPDATE messages SET text='Трансфер не приехал',metadata_json=".$stamp($now-90)." WHERE id=2;
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,metadata_json) VALUES
        (3,101,'inbound','customer','Что нам делать?',".$stamp($now-70).")");
    $item=$read();
    preparedReplyCheck('M3 a clarification keeps support urgency and the current input',
        ($item['queue_reason']??null)==='support' && $item['latest_message_id']===3
        && $item['last_preview_text']==='Что нам делать?' && $item['waiting_since']===gmdate('Y-m-d\TH:i:s\Z',$now-90));
    foreach ([
        ['Нас не заселяют','Мы на ресепшене','support'],
        ['Вылет задержан на 3 часа','С нами ребёнок','support'],
        ['Нас не заселяют','Можно картой?','reply'],
        ['Готовы бронировать','Мы в аэропорту','reply'],
        ['Готовы бронировать','Можно картой?','booking'],
        ['Бронируйте!','На 7 ночей','booking'],
        ['Готовы бронировать','Нас не заселяют','support'],
        ['Уже оплатили','Можно картой?','reply'],
    ] as $i=>[$start,$end,$expected]) {
        $pdo->mutate('UPDATE messages SET text='.$pdo->quote($start).' WHERE id=2;
            UPDATE messages SET text='.$pdo->quote($end).' WHERE id=3');
        $item=$read();
        preparedReplyCheck("M3 only compatible details carry urgency $i",($item['queue_reason']??null)===$expected
            && $item['last_preview_text']===$end && $item['latest_message_id']===3);
    }
    $pdo->mutate("UPDATE messages SET text='Готовы бронировать!' WHERE id=2;
        UPDATE messages SET text='Можно картой?' WHERE id=3;
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,metadata_json) VALUES
        (4,101,'inbound','customer','А как оплатить?',".$stamp($now-50)."),
        (5,101,'inbound','customer','Спасибо!',".$stamp($now-10).")");
    $item=$read();
    preparedReplyCheck('M3 payment questions and thanks keep the last question and booking',
        ($item['queue_reason']??null)==='booking' && $item['latest_message_id']===4 && $item['last_preview_text']==='А как оплатить?');
    foreach (['Передумали, пока не бронируйте','Уже оплатили','Теперь подберите другой отель','Всё уже решили'] as $i=>$text) {
        $pdo->mutate('UPDATE messages SET text='.$pdo->quote($text).' WHERE id=3');
        preparedReplyCheck("M3 no carry across a new decision or topic $i",($read()['queue_reason']??null)==='reply');
    }
    $pdo->mutate("UPDATE messages SET text='Спасибо' WHERE id=3");
    preparedReplyCheck('M3 a courtesy inside the series keeps the active booking',($read()['queue_reason']??null)==='booking');
    $pdo->mutate("UPDATE messages SET text='Сколько ждать?',metadata_json=".$stamp($now-70,['forwarded'=>true])." WHERE id=3");
    preparedReplyCheck('M3 no carry through a forwarded turn',($read()['queue_reason']??null)==='reply');
    $pdo->mutate("UPDATE messages SET direction='outbound',sender_type='manager',text='Ответ' WHERE id=3");
    preparedReplyCheck('M3 no carry across an answer',($read()['queue_reason']??null)==='reply');
    $pdo->mutate("UPDATE messages SET direction='inbound',sender_type='customer',text='Спасибо',metadata_json=".$stamp($now-70)." WHERE id=3;
        INSERT INTO conversation_events(id,conversation_id,event_type,payload_json)
        VALUES(1,101,'manager_reply_queue','{\"current\":{\"through_message_id\":2,\"operation_id\":\"manual\"}}')");
    preparedReplyCheck('M3 no carry across manual completion',($read()['queue_reason']??null)==='reply');
}

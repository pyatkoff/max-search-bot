<?php
declare(strict_types=1);

// Reuse the smart-feed fixture and the same turn clocks in both roles.
(static function() use ($pdo,$seed,$booking,$now,$day,$utc,$stamp,$testCards):void {
    $request='С 15 июня на 10 ночей 2 взрослых.Вылет из Москвы';
    $greeting='Добрый день -Менеджер подключился.';
    $seed(921,'working',11,$request,null,$greeting);
    $touch=$now-11*$day;
    $handoff=$touch-60;
    $ack=$pdo->quote(ManagerRequestService::onlineMessageText(true));
    $boundary=$stamp($touch,[ManagerReplyQueueService::SEND_BOUNDARY=>
        ['version'=>1,'customer_message_id'=>92100,'request_event_id'=>4921]]);
    $pdo->mutate("UPDATE messages SET id=92102,metadata_json=".$pdo->quote($boundary)." WHERE id=92101;
        INSERT INTO messages VALUES(92101,921,'outbound','ai',$ack,'".$utc($handoff)."','telegram',"
            .$pdo->quote($stamp($handoff)).",NULL,'ack');
        INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at)
            VALUES(4921,921,'waiting_manager','customer',".$pdo->quote($stamp($handoff)).",'".$utc($handoff)."')");
    $check=static function(int $time) use ($pdo):array {
        $rows=$pdo->query("SELECT c.*,
            (SELECT MAX(m.id) FROM messages m WHERE m.conversation_id=c.id) latest_message_id,
            NOT EXISTS(SELECT 1 FROM messages m WHERE m.conversation_id=c.id AND m.sender_type='manager') first_reply
            FROM conversations c WHERE c.id=921")->fetchAll(PDO::FETCH_ASSOC);
        $work=Manager3IdeaObligations::read($pdo,1,'manager',$rows,$time);
        $inputs=Manager3IdeaSignals::actionable($pdo,1,$rows,'manager',$work,$time);
        return Manager3SalesChecks::read($pdo,$rows,$work,$time,$reasons,[],$inputs)[921]??[];
    };
    $private=static function(int $time) use ($pdo,$testCards,$utc):bool {
        $owner=$testCards($time)[921]??[];
        $admin=array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($time)),null,'id')[921]??[];
        return ($owner['idea']??null)===['action'=>'check_offer','reason'=>'review','ghost'=>false,'sales_check'=>'first_check']
            && $owner['idea_lane']==='sale' && $owner['idea_next']==='review' && $owner['turn']===null
            && $owner['due']===null && $owner['task_id']===null && !isset($owner['deferral'])
            && $owner['idea']===($admin['idea']??null) && $owner['sort']===$admin['sort'];
    };
    preparedReplyCheck('Only a private review follows a single receipted greeting without a substantive answer',
        $private($now) && $check($now)['departure_days']===177 && !$check($touch+$day-1) && !$check($touch+14*$day+1));
    $reviewAt=$touch+$day;
    foreach (['Сейчас подберу варианты.', 'Сейчас проверю подходящие варианты и вернусь с предложениями.',
        'Здравствуйте! Я подключился к вашему запросу и сейчас помогу с подбором.',
        'Здравствуйте! Я подключилась к вашему запросу и сейчас помогу с подбором.',
        'Добрый день! Менеджер подключилась. Сейчас подберу варианты.'] as $i=>$holding) {
        $pdo->mutate("UPDATE messages SET text=".$pdo->quote($holding)." WHERE id=92102");
        preparedReplyCheck("A first holding reply restores a private review only after one quiet day $i",
            !$check($reviewAt-1) && $private($reviewAt) && $check($touch+7*$day-1) && !$check($touch+7*$day));
    }
    $pdo->mutate("INSERT INTO messages VALUES(92103,921,'outbound','manager','Отправила подборку.',
        '".$utc($touch+60)."','telegram',".$pdo->quote($stamp($touch+60)).",'1','done')");
    preparedReplyCheck('A later answer ends the first holding review',!$check($reviewAt+$day));
    $pdo->mutate("DELETE FROM messages WHERE id=92103;
        UPDATE messages SET external_message_id='' WHERE id=92102");
    preparedReplyCheck('A holding reply needs a delivery receipt',!$check($reviewAt));
    foreach (['Подскажите, пожалуйста, какой бюджет ориентировочно планируете на поездку?',
        'Сейчас подберу варианты. На какие даты нужен расчёт?', 'Сейчас подберу варианты, если решите поехать.',
        'Сейчас подберу варианты. Ссылка на подборку https://example.invalid/tours',
        'Уже подобрала варианты.', 'Сейчас подберу варианты?'] as $i=>$answer) {
        $pdo->mutate("UPDATE messages SET text=".$pdo->quote($answer).",external_message_id='ok' WHERE id=92102");
        preparedReplyCheck("A question, condition or actual answer is not a holding reply $i",
            ($check($reviewAt)['kind']??null)!=='first_check');
    }
    $pdo->mutate("UPDATE messages SET text='Добрый день! Уже отправил подборку' WHERE id=92102");
    preparedReplyCheck('A substantive response cannot be interpreted as a greeting',!$check($now));
    $pdo->mutate("UPDATE messages SET text=".$pdo->quote($greeting).",external_message_id='' WHERE id=92102");
    preparedReplyCheck('A missing greeting receipt is not a first check',!$check($now));
    $pdo->mutate("UPDATE messages SET external_message_id='ok' WHERE id=92102;
        INSERT INTO messages VALUES(92099,921,'outbound','manager','Уже отвечали','".$utc($touch-180)."','telegram',"
            .$pdo->quote($stamp($touch-180)).",'1','prior')");
    preparedReplyCheck('A subsequent greeting cannot rewind an earlier manager exchange',!$check($now));
    $pdo->mutate("DELETE FROM messages WHERE id=92099;
        UPDATE messages SET text='Возможно с 21 декабря на 7 ночей 2 взрослых. Вылет из Москвы' WHERE id=92100");
    preparedReplyCheck('A hypothetical date cannot create a first response review',!$check($now));

    // A single greeting can leave a concrete search request unfinished
    // even without all four questionnaire fields. Never invent a date.
    $ask=static fn(string $text)=>$pdo->mutate("UPDATE messages SET text=".$pdo->quote($text)." WHERE id=92100");
    $ask('Подберите тур в Египет с 15 июня');
    preparedReplyCheck('An incomplete request with a distant departure survives just the first greeting',
        $private($now) && $check($now)['departure_days']===177 && !$check($reviewAt-1)
        && $private($reviewAt) && !$check($touch+14*$day));
    $ask('Подберите тур в Египет с 17 по 21 декабря');
    $end=strtotime('2026-12-21 21:00:00 UTC');
    preparedReplyCheck('The named range expires at the end of its Moscow day without a guessed countdown',
        $private($now) && !isset($check($now)['departure_days']) && $check($end-1) && !$check($end));
    $ask('С 15 июня по 20 июня на 10 ночей 2 взрослых. Вылет из Москвы');
    preparedReplyCheck('A complete distant travel window needs no fabricated day to retain a private check',
        $private($now) && !isset($check($now)['departure_days']));
    $direct='Здравствуйте! Подберите, пожалуйста, тур в Египет на двоих.';
    $ask($direct);
    preparedReplyCheck('An explicit undated search warrants review only, in the same position in both roles',
        $private($now) && !isset($check($now)['departure_days']));
    $pdo->mutate("INSERT INTO messages VALUES
        (92098,921,'inbound','customer','Подберите тур в Турцию с 12 июня','".$utc($touch-180)."','telegram',"
            .$pdo->quote($stamp($touch-180)).",'guest921','original'),
        (92099,921,'outbound','ai','На сколько ночей планируете поездку?','".$utc($touch-150)."','telegram',"
            .$pdo->quote($stamp($touch-150)).",NULL,'prompt')");
    $ask('8');
    preparedReplyCheck('An explicit request survives a partial questionnaire with a verified answer',
        $private($now) && $check($now)['departure_days']===174);
    $pdo->mutate("UPDATE messages SET text='Хорошо' WHERE id=92099");
    preparedReplyCheck('Never silently skip unrelated bot text to find a prior request',!$check($now));
    $pdo->mutate("UPDATE messages SET text='Подберите тур на двоих' WHERE id=92098;
        UPDATE messages SET text='Какая ориентировочная дата вылета?' WHERE id=92099");
    $ask('Июнь 2027');
    preparedReplyCheck('A prompted future month retains only the original request, without a countdown',
        $private($now) && !isset($check($now)['departure_days']));
    $ask('Ноябрь 2026');
    preparedReplyCheck('A prompted past month ends the incomplete request',!$check($now));
    $pdo->mutate("DELETE FROM messages WHERE id IN (92098,92099)");
    foreach (['Доброе утро', 'Египет', 'На двоих', 'Подберите тур в Египет. Пока подумаем.',
        'Подберите тур в Египет, если решим', 'Подберите тур в Египет. Не пишите больше',
        'Подберите тур в Египет. Уже купили', 'Подберите тур на завтра', 'Подберите тур с 12 декабря',
        'Подберите тур на 31.02.2027', 'Подберите тур, нас не заселяют в отель',
        'С 15 июня по 20 июня на 10 ночей 2 взрослых. Вылет из Москвы. Пока подумаем.'] as $i=>$text) {
        $ask($text);
        preparedReplyCheck("A fragment, reversal, incident or uncertain date cannot reopen a first check $i",!$check($now));
    }
    $ask($direct);
    $pdo->mutate("UPDATE messages SET metadata_json='{}' WHERE id=92102");
    preparedReplyCheck('An untimed greeting does not restore an incomplete request',!$check($now));
    $pdo->mutate("UPDATE messages SET metadata_json=".$pdo->quote($boundary)." WHERE id=92102;
        UPDATE messages SET sender_id='other' WHERE id=92100");
    preparedReplyCheck('An unrelated sender cannot supply the incomplete request',!$check($now));
    $pdo->mutate("UPDATE messages SET sender_id='guest921' WHERE id=92100;
        UPDATE conversations SET manager_id=2 WHERE id=921");
    preparedReplyCheck('A greeting cannot carry a review into a different scope',
        !isset($testCards($now)[921]) && !isset(array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($now)),null,'id')[921]['idea']['sales_check']));
    $pdo->mutate("UPDATE conversations SET manager_id=1 WHERE id=921;
        INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json)
            VALUES(4923,921,'manager_reassigned','manager',".$pdo->quote($stamp($touch+60)).")");
    preparedReplyCheck('A later reassignment ends the first greeting check even after the owner changed back',!$check($now));
    $pdo->mutate("DELETE FROM conversation_events WHERE id=4923;
        UPDATE messages SET text='Уточните даты, пожалуйста.' WHERE id=92102");
    preparedReplyCheck('A substantive clarification ends the review of an incomplete request',!$check($now));

    $today=strtotime('2026-12-31 21:00:00 UTC');
    $now=$today+12*3600;
    $at=$now-4*$day;
    $pdo->mutate("DELETE FROM messages WHERE conversation_id=921;
        UPDATE conversation_events SET payload_json=".$pdo->quote($stamp($at)).",created_at='".$utc($at)."' WHERE id=4921;
        UPDATE conversations SET last_message_at='".$utc($at)."' WHERE id=921");
    $form=[];
    foreach (['city'=>'Сочи','country'=>'Египет','adults'=>'2','children'=>'Нет','date'=>'02.01.2027','nights'=>'7'] as $field=>$answer) {
        $form[]=ModeledConversionQuestionnaireContext::QUESTIONS[$field];
        $form[]=$answer;
    }
    $form[]=ManagerRequestService::onlineMessageText(true);
    foreach ($form as $i=>$text) {
        $bot=$i%2===0;
        $role=$bot?"'outbound','ai'":"'inbound','customer'";
        $sender=$bot?'NULL':"'guest921'";
        $t=$at-30*(12-$i);
        $meta=$stamp($t,$i===12?['ghost_handoff_ack_for'=>92111,'has_buttons'=>true]:[]);
        $pdo->mutate("INSERT INTO messages VALUES(".(92100+$i).",921,$role,".$pdo->quote($text).",'".$utc($t)."',
            'telegram',".$pdo->quote($meta).",$sender,'event$i')");
    }
    $midnight=$today+$day;
    preparedReplyCheck('A completed waiting questionnaire with imminent departure survives the three-day backlog cutoff',
        $private($now) && $check($today-1)['departure_days']===2 && $check($today)['departure_days']===1
        && $check($now)['departure_days']===1 && !$check($at+3*$day-1));
    $expected=static fn()=>Manager3IdeaFeed::indexBatch($pdo,2,[921],$now)[921][1];
    $waiting=$expected();
    $pdo->mutate("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=921");
    preparedReplyCheck('An imminent unanswered form remains a private review before assignment in both views',
        $check($now) && $private($now) && $check($today)['departure_days']===1
        && !$check($at+3*$day-1) && !$check($midnight+$day));
    $pdo->mutate("UPDATE conversations SET status='manager',manager_id=1 WHERE id=921");
    $done=$stamp($at+30,['current'=>['through_request_event_id'=>4921,'through_message_id'=>92112]]);
    $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,actor_id,payload_json)
        VALUES(4922,921,'manager_reply_queue','manager',1,".$pdo->quote($done).")");
    preparedReplyCheck('A manually cleared form keeps its exact departure through Moscow midnight and expires the next night',
        $private($now) && $check($midnight-1)['departure_days']===1 && $check($midnight)['departure_days']===0
        && $private($midnight+$day-1) && !$check($midnight+$day));
    $cleared=$expected();
    $pdo->mutate("UPDATE messages SET text='Из какого города планируете вылет?' WHERE id=92108");
    preparedReplyCheck('A confirmed imminent departure refines the shared index amount both before and after queue clearance',
        $waiting===$cleared && $cleared>$expected());
    preparedReplyCheck('An unrelated prompt cannot promote a numeric answer to a departure',!$check($now));
    $pdo->mutate("UPDATE messages SET text='Какая ориентировочная дата вылета?' WHERE id=92108;
        INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at)
        VALUES(4923,921,'conversation_reopened','manager',".$pdo->quote($stamp($now-60)).",'".$utc($now-60)."')");
    preparedReplyCheck('An event-only restart also removes an earlier first check',!$check($now));
    $pdo->mutate("DELETE FROM conversation_events WHERE id=4923");
    $booking(921,'Вылет 02.01.2027');
    preparedReplyCheck('A recorded booking blocks the review despite the near departure date',!$check($now));
    $pdo->mutate("UPDATE conversations SET status='closed',closed_at='2027-01-01 10:00:00' WHERE id=921");
})();

<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !function_exists('preparedReplyFixture')) exit;

(static function(): void {
    require_once dirname(__DIR__,2).'/services/Manager3InboxSnapshot.php';
    require_once dirname(__DIR__,2).'/services/Manager3IdeaFeed.php';
    $pdo = preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN lead_outcome VARCHAR(32);
        ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40);
        CREATE INDEX ix_ideas_task ON lead_tasks(conversation_id,assigned_manager_id)");
    $now = time();
    $stamp = static fn(int $delta) => $pdo->quote(json_encode(ConversationRecordClock::stamp([], $now+$delta)));
    $utc = static fn(int $delta) => gmdate('Y-m-d H:i:s', $now+$delta);
    $iso = static fn(int $delta) => gmdate('Y-m-d\TH:i:s\Z', $now+$delta);
    $viewer = static fn():int => 1;
    $read = static fn() => Manager3InboxSnapshot::read($viewer, null, true);
    $pdo->mutate("UPDATE messages SET metadata_json=".$stamp(-600)." WHERE id=2");
    $job = ManagerAutomaticDraftService::request(101,2);
    ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>'check_offer','draft'=>'Только синтетическая подсказка']);
    $writes = $pdo->cacheWrites;
    $first = $read();
    preparedReplyCheck('Ideas uses a verified owner Ghost without a draft in the list',
        ($first['conversations'][0]['idea'] ?? null) === ['action'=>'check_offer','reason'=>'waiting','ghost'=>true,'since'=>$iso(-600),'baseline'=>true,'contextual'=>true]
        && !str_contains(json_encode($first,JSON_UNESCAPED_UNICODE), 'синтетическая подсказка'));
    $oversight = static fn()=>Manager3InboxSnapshot::read(static fn():int=>2,null,true)['conversations'];
    preparedReplyCheck('Admin can see a pending question without inheriting a private owner draft',
        $oversight()[0]['idea']===['action'=>'prepare_selection','reason'=>'waiting','ghost'=>false,'since'=>$iso(-600),'baseline'=>true,'contextual'=>true]);
    $administrator=static fn():int=>2;
    $view=Manager3InboxSnapshot::read($administrator,ideas:true,viewManager:1);
    preparedReplyCheck('Manager perspective follows the same decision without returning text from a private draft',
        $view['viewer_id']===2 && $view['view_manager_id']===1
        && $view['conversations'][0]['idea']===$first['conversations'][0]['idea']
        && !str_contains(json_encode($view,JSON_UNESCAPED_UNICODE),'синтетическая подсказка'));
    preparedReplyCheck('Manager perspective never authorizes a dialogue read, write target or a manager as viewer',
        Manager3InboxSnapshot::read($administrator,viewManager:1)===null
        && Manager3InboxSnapshot::read($administrator,ideas:true,target:101,viewManager:1)===null
        && Manager3InboxSnapshot::read($viewer,ideas:true,viewManager:1)===null);

    // The profiler publishes the version and its tick in the same commit.
    // Move the marker between the first read and its cutoff, even in one second.
    $pdo->mutate("CREATE TEMPORARY TABLE modeled_conversion_profiles_state(project_key VARCHAR(40) PRIMARY KEY,ticks INTEGER);
        INSERT INTO modeled_conversion_profiles_state VALUES('anytour',5)");
    $attempts=[];
    $clock=static function(bool $retry) use (&$attempts,$pdo,$now):int {
        $attempts[]=$retry;
        if (!$retry) $pdo->mutate('UPDATE modeled_conversion_profiles_state SET ticks=ticks+1');
        return $now+(int)$retry;
    };
    $live=Manager3IdeaFeed::livePage($pdo,1,'manager',1,$clock,$asOf,$pager);
    preparedReplyCheck('Ideas discards a mixed generation and restarts the entire page with a fresh cutoff',
        $attempts===[false,true] && $asOf===$now+1 && $pager['ideas_total']===1
        && count($live)===1 && $live[0]['idea']===$first['conversations'][0]['idea']);
    $changes=0;
    $moving=static function() use (&$changes,$pdo,$now):int {
        ++$changes;
        $pdo->mutate('UPDATE modeled_conversion_profiles_state SET ticks=ticks+1');
        return $now;
    };
    $rejected=false;
    try { Manager3IdeaFeed::livePage($pdo,1,'manager',1,$moving,$asOf,$pager); }
    catch (Manager3IdeaChanged $expected) { $rejected=true; }
    preparedReplyCheck('Ideas treats two concurrent updates as transient without an unbounded retry',
        $rejected && $changes===2);
    $advance=static function(PreparedReplyPdo $db):void {
        $db->mutate('UPDATE modeled_conversion_profiles_state SET ticks=ticks+1');
    };
    $pdo->beforeIdeaCandidates=$advance;
    $retryCalls=0;
    $verify=static function()use(&$retryCalls):int { ++$retryCalls; return 1; };
    preparedReplyCheck('The interactive inbox checks the session again before a profile retry',
        Manager3InboxSnapshot::read($verify,null,true)===$first && $retryCalls===4 && $pdo->beforeIdeaCandidates===null);
    $pdo->beforeIdeaCandidates=$advance;
    $retryCalls=0;
    $revoked=static function()use(&$retryCalls):int { return ++$retryCalls===3 ? 0 : 1; };
    preparedReplyCheck('A session lost before a retry never receives the mixed page',
        Manager3InboxSnapshot::read($revoked,null,true)===null && $retryCalls===3);
    $pdo->beforeIdeaCandidates=$advance;
    $retryCalls=0;
    $changedScope=static function()use(&$retryCalls,$pdo):int {
        if (++$retryCalls===3) $pdo->mutate("UPDATE managers SET is_active=0 WHERE id=1");
        return 2;
    };
    preparedReplyCheck('A disabled manager blocks the admin perspective before retrying a changed profile',
        Manager3InboxSnapshot::read($changedScope,ideas:true,viewManager:1)===null && $retryCalls===3);
    $pdo->mutate("UPDATE managers SET is_active=1 WHERE id=1");
    $pdo->mutate('DROP TABLE modeled_conversion_profiles_state');

    $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,metadata_json) VALUES
        (3,101,'inbound','customer','Другой состав','telegram',".$stamp(-90)."),
        (4,101,'inbound','customer','Двое детей','telegram',".$stamp(-60).");
        INSERT INTO sol_dialogue_assessments VALUES(2,101,$now,1,92,'high','booking')");
    $burst = $read()['conversations'];
    preparedReplyCheck('Ideas keeps one turn and its original wait, clearing stale Sol and Ghost on new input',
        count($burst) === 1 && $burst[0]['latest_message_id'] === 4 &&
        $burst[0]['idea'] === ['action'=>'reply','reason'=>'waiting','ghost'=>false,'since'=>$iso(-600),'baseline'=>true]);

    $image=$pdo->quote(json_encode(ConversationRecordClock::stamp(['attachments'=>[['type'=>'image']]],$now-60)));
    $pdo->mutate("UPDATE messages SET text='В четверг забронирую. Нужен прямой рейс.' WHERE id=3;
        UPDATE messages SET text='',metadata_json=$image WHERE id=4");
    $photo=$read()['conversations'][0];
    preparedReplyCheck('A dated decision immediately before a plain photo retains priority only',
        $photo['latest_message_id']===4 && $photo['idea']['reason']==='booking' && !$photo['idea']['ghost']
        && $oversight()[0]['idea']===$photo['idea']);
    $tuesday=strtotime('2026-12-29 04:26:00 UTC');
    $asAdmin=static fn(int $at)=>Manager3IdeaFeed::page($pdo,2,'admin',gmdate('Y-m-d H:i:s',$at))[0];
    $pdo->mutate("UPDATE messages SET text='Нужен прямой рейс. В среду забронирую.',metadata_json=".$stamp($tuesday-$now)." WHERE id=3;
        UPDATE messages SET metadata_json=".$pdo->quote(json_encode(ConversationRecordClock::stamp(['attachments'=>[['type'=>'image']]],$tuesday+40)))." WHERE id=4;
        UPDATE messages SET metadata_json=".$stamp($tuesday-$now-90)." WHERE id=2");
    $wednesdayEnd=strtotime('2026-12-30 21:00:00 UTC');
    $onDay=$asAdmin($wednesdayEnd-1);
    preparedReplyCheck('A dated decision before a photo stays live through the named Moscow day after 24 hours',
        $onDay['idea']['reason']==='booking' && !$onDay['idea']['ghost'] && $onDay['latest_message_id']===4
        && !isset($onDay['idea']['day']) && $asAdmin($wednesdayEnd)['idea']['reason']!=='booking');
    $pdo->mutate("UPDATE messages SET text='Завтра забронирую.' WHERE id=3");
    preparedReplyCheck('Tomorrow binds to the original message and does not roll forward on refresh',
        $asAdmin($wednesdayEnd-1)['idea']['reason']==='booking' && $asAdmin($wednesdayEnd)['idea']['reason']!=='booking');
    $justBefore=$wednesdayEnd-86400-25;
    $pdo->mutate("UPDATE messages SET text='Сегодня забронирую.',metadata_json=".$stamp($justBefore-$now)." WHERE id=3;
        UPDATE messages SET metadata_json=".$pdo->quote(json_encode(ConversationRecordClock::stamp(['attachments'=>[['type'=>'image']]],$justBefore+40)))." WHERE id=4");
    preparedReplyCheck('A photo across midnight cannot move a commitment into a different day',
        $asAdmin($justBefore+50)['idea']['reason']!=='booking');
    $pdo->mutate("UPDATE messages SET text='Во вторник забронируем тур.',metadata_json=".$stamp($justBefore-$now)." WHERE id=4");
    preparedReplyCheck('An explicit decision without an attachment has the same calendar boundary',
        $asAdmin($justBefore+1)['idea']['reason']==='booking'
        && $asAdmin($justBefore+25)['idea']['reason']!=='booking');
    $pdo->mutate("UPDATE messages SET text='Спасибо',metadata_json=".$stamp($justBefore+5-$now)." WHERE id=4");
    preparedReplyCheck('A courtesy cannot extend the prior booking day',
        $asAdmin($justBefore+10)['idea']['reason']==='booking'
        && $asAdmin($justBefore+25)['idea']['reason']!=='booking');
    $pdo->mutate("UPDATE messages SET text='Ожидайте',direction='outbound',sender_type='bot' WHERE id=4");
    preparedReplyCheck('An intervening bot message cannot extend the customer booking day',
        $asAdmin($justBefore+10)['idea']['reason']==='booking'
        && $asAdmin($justBefore+25)['idea']['reason']!=='booking');
    $pdo->mutate("UPDATE messages SET text='',direction='inbound',sender_type='customer' WHERE id=4");
    $pdo->mutate("UPDATE messages SET metadata_json=".$stamp(-600)." WHERE id=2;
        UPDATE messages SET text='В четверг забронирую. Нужен прямой рейс.',metadata_json=".$stamp(-90)." WHERE id=3;
        UPDATE messages SET metadata_json=$image WHERE id=4");
    $pdo->mutate("UPDATE messages SET text='Уже не надо' WHERE id=4");
    preparedReplyCheck('A real caption supersedes the dated decision',$oversight()[0]['idea']['reason']!=='booking');
    $pdo->mutate("UPDATE messages SET text='' WHERE id=4; UPDATE messages SET metadata_json=".$stamp(-190)." WHERE id=3");
    preparedReplyCheck('A separate photo cannot recover old intent',$oversight()[0]['idea']['reason']!=='booking');
    $pdo->mutate("UPDATE messages SET text='Другой состав',metadata_json=".$stamp(-90)." WHERE id=3;
        UPDATE messages SET text='Двое детей',metadata_json=".$stamp(-60)." WHERE id=4");
    $pdo->mutate("INSERT INTO lead_tasks VALUES(1,101,1,'open','".$utc(-300)."'),(2,101,1,'open','".$utc(3600)."');
        INSERT INTO manager_task_promises VALUES(1,101,'send_calculation');
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel) VALUES
            (5,101,'outbound','manager','Смотрю','telegram'),(6,101,'inbound','customer','Спасибо','telegram')");
    $row = $read()['conversations'][0];
    preparedReplyCheck('Ideas preserves the earliest open promise through a status reply and thanks',
        $row['idea'] === ['action'=>'promise','reason'=>'overdue','ghost'=>false,'at'=>$iso(-300)]);
    $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,metadata_json) VALUES
        (7,101,'inbound','customer','Бронируйте этот тур!','telegram',".$stamp(-40).")");
    $row = $read()['conversations'][0];
    preparedReplyCheck('Ideas promotes a direct booking in the same chat without erasing its promised deadline',
        $row['idea']['action']==='check_booking' && $row['idea']['reason']==='booking' && $row['idea']['at']===$iso(-300));
    preparedReplyCheck('Admin sees the same explicit booking in an assigned chat', $oversight()[0]['idea']===$row['idea']);
    $pdo->mutate("UPDATE messages SET text='Нас не заселяют в отель' WHERE id=7");
    preparedReplyCheck('Trip emergency remains urgent for the admin and the owner',
        $oversight()[0]['idea']['reason']==='urgent' && $read()['conversations'][0]['idea']['reason']==='urgent');
    $pdo->mutate("UPDATE messages SET metadata_json=".$stamp(-8*86400)." WHERE id=7;
        UPDATE lead_tasks SET due_at_utc='".$utc(-7*86400)."' WHERE id=1;
        UPDATE lead_tasks SET status='done' WHERE id=2");
    preparedReplyCheck('An expired promise with only historical input stays out of both feeds',
        $oversight()===[] && $read()['conversations']===[]);
    $pdo->mutate("UPDATE lead_tasks SET status='open' WHERE id=2");
    $pdo->mutate("UPDATE lead_tasks SET status='done' WHERE id=1;
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel) VALUES
            (8,101,'outbound','manager','Отправлено','telegram')");
    $row = $read()['conversations'][0];
    preparedReplyCheck('Ideas removes answered questions but keeps the next plan',
        $row['idea'] === ['action'=>'task','reason'=>'planned','ghost'=>false,'at'=>$iso(3600)]);
    $at = static fn(int $delta) => Manager3IdeaFeed::page($pdo,1,'manager',$utc($delta))[0]['idea']['reason'];
    preparedReplyCheck('Ideas advances deadlines without a new message or clock write',
        $at(3000) === 'soon' && $at(3600) === 'due' && $at(3601) === 'overdue');
    $pdo->mutate("UPDATE lead_tasks SET status='done'");
    preparedReplyCheck('Ideas omits handled work', $read()['conversations'] === []);
    $pdo->mutate("UPDATE lead_tasks SET status='open',due_at_utc='".$utc(-7*86400)."' WHERE id=1");
    $beforeWeek = Manager3IdeaFeed::page($pdo,1,'manager',$utc(-1));
    $atWeek = Manager3IdeaFeed::page($pdo,1,'manager',$utc(0));
    preparedReplyCheck('At exactly seven days a promise leaves Ideas and its CRM task stays open',
        ($beforeWeek[0]['idea']['action'] ?? null)==='promise' && $atWeek===[]
        && $pdo->query("SELECT status FROM lead_tasks WHERE id=1")->fetchColumn()==='open');
    $pdo->mutate("UPDATE lead_tasks SET status='open',due_at_utc='".$utc(-2*86400)."' WHERE id=2");
    $other = Manager3IdeaFeed::page($pdo,1,'manager',$utc(0));
    preparedReplyCheck('A week-old promise cannot mask a more recent overdue task in the same dialogue',
        count($other)===1 && $other[0]['task_id']===2 && $other[0]['idea']['action']==='task');
    $pdo->mutate("UPDATE lead_tasks SET status='done' WHERE id IN (1,2)");
    $bound = $pdo->quote(json_encode([ManagerReplyQueueService::SEND_BOUNDARY=>
        ['version'=>1,'customer_message_id'=>7,'request_event_id'=>0]]));
    $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,metadata_json) VALUES
        (9,101,'inbound','customer','Наш рейс отменили!','telegram',".$stamp(-40)."),
        (10,101,'outbound','manager','Отправил подборку','telegram',$bound)");
    $late = $read()['conversations'][0];
    preparedReplyCheck('A send started before a travel emergency cannot bury it or enable a stale shortcut',
        $late['idea']['reason']==='urgent' && !$late['idea']['ghost']
        && !isset($late['defer_version']) && !isset($late['fresh_question']));
    $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,metadata_json) VALUES
        (11,101,'inbound','customer','Готовы бронировать','telegram',".$stamp(-20)."),
        (12,101,'inbound','customer','Кнопка','telegram','{\"type\":\"callback\"}')");
    $interrupted = $read()['conversations'][0];
    preparedReplyCheck('A callback cannot replace a live buying decision or authorize a direct reply',
        $interrupted['idea']['reason']==='booking' && !isset($interrupted['fresh_question']));
    $quote = $pdo->quote(json_encode(['linked_message'=>['type'=>'reply','text'=>str_repeat('Цитата ',5000)]],JSON_UNESCAPED_UNICODE));
    $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,metadata_json) VALUES
        (13,101,'inbound','customer','Больше не пишите','telegram',$quote)");
    preparedReplyCheck('A long quotation cannot invalidate a direct opt-out', $read()['conversations']===[]);
    $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel)
        VALUES (14,101,'outbound','manager','Принято','telegram')");
    $people = $messages = $tasks = [];
    foreach (range(201,415) as $id) {
        $people[] = "($id,10,'anytour',0,'telegram','manager',1,'2020-01-01 10:00:00','2020-01-01 10:01:00')";
        $messages[] = "($id,$id,'inbound','customer','Вопрос','telegram',".$stamp(-120).")";
        if ($id < 311) $tasks[] = "($id,$id,1,'open','2020-01-01 00:00:00')";
    }
    $pdo->mutate("INSERT INTO conversations(id,customer_id,project_key,source_id,channel,status,manager_id,started_at,last_message_at)
        VALUES ".implode(',',$people).";
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,metadata_json) VALUES ".implode(',',$messages).";
        INSERT INTO lead_tasks VALUES ".implode(',',$tasks).";
        INSERT INTO sol_dialogue_assessments VALUES(409,409,$now,1,80,'normal','booking'),
            (410,410,$now,1,0,'low','support'),(411,411,$now,1,100,'normal','specific');
        UPDATE messages SET text='Не пишите' WHERE id=412;
        UPDATE conversations SET manager_id=2 WHERE id=413;
        INSERT INTO lead_tasks VALUES(501,413,2,'open','".$utc(-1800)."'),(502,414,1,'open','".$utc(-600)."'),
            (503,415,1,'open','".$utc(600)."');
        INSERT INTO manager_task_promises VALUES(502,414,'send_selection')");
    $before = preparedReplySourceState($pdo);
    $ordinary = Manager3InboxSnapshot::read($viewer)['conversations'];
    $start = count($pdo->executed);
    $page = $read();
    $queryCount = count($pdo->executed)-$start;
    $ids = array_column($page['conversations'], 'id');
    preparedReplyCheck('A higher forecast beats a booking while support and deadlines still lead urgent replies',
        count($ordinary) === 100 && $page['has_more'] && count($ids) === 100
        && array_slice($ids,0,5) === [411,409,410,414,415] && !in_array(412,$ids,true) && !in_array(413,$ids,true)
        && array_slice(array_column($page['conversations'],'idea_lane'),0,5)===['both','both','urgent','urgent','urgent']
        && $page['conversations'][0]['idea']['reason'] === 'new_request'
        && $page['conversations'][1]['idea']['reason'] === 'booking');
    preparedReplyCheck('Ideas stays batched and read-only and keeps ordinary inbox order and projection intact',
        $queryCount < 100 && $pdo->cacheWrites === $writes && $pdo->sourceWriteAttempts === 0
        && preparedReplySourceState($pdo) === $before && Manager3InboxSnapshot::read($viewer)['conversations'] === $ordinary);
    $pdo->mutate("INSERT INTO sol_dialogue_assessments VALUES(301,301,$now,1,18,'normal','specific');
        UPDATE messages SET metadata_json=".$stamp(-30)." WHERE id=411;
        UPDATE messages SET text='Спасибо!' WHERE id BETWEEN 201 AND 300");
    $commercial = $read()['conversations'];
    preparedReplyCheck('Ideas compares current estimated commissions across batches before limiting the page',
        array_slice(array_column($commercial,'id'),0,6)===[411,409,301,410,414,415]
        && ($commercial[0]['idea']['profit'] ?? null)===true && ($commercial[2]['idea']['profit'] ?? null)===true
        && !str_contains(json_encode($commercial), 'purchase_30d_pct'));
    $pdo->mutate("UPDATE sol_dialogue_assessments SET purchase_30d_pct=80 WHERE input_message_id=411");
    $equal=$read()['conversations'];
    preparedReplyCheck('At equal amounts a booking beats a newer request without losing either urgent shortcut',
        array_slice(array_column($equal,'id'),0,6)===[409,411,301,410,414,415]
        && array_slice(array_column($equal,'idea_lane'),0,2)===['both','both']);
    $pdo->mutate("UPDATE sol_dialogue_assessments SET purchase_30d_pct=100 WHERE input_message_id=411");
    $calls = 0;
    $denied = Manager3InboxSnapshot::read(static function() use (&$calls,$pdo):int {
        if (++$calls === 3) $pdo->mutate("UPDATE conversations SET manager_id=2 WHERE id=414");
        return 1;
    }, null, true);
    preparedReplyCheck('Ideas refuses a reassigned customer after the unlocked wait', $denied === null);
    $calls = 0;
    $changed = false;
    try {
        Manager3InboxSnapshot::read(static function() use (&$calls,$pdo):int {
            if (++$calls === 3) $pdo->mutate("UPDATE lead_tasks SET assigned_manager_id=2 WHERE id=503");
            return 1;
        }, null, true);
    } catch (Manager3IdeaChanged $expected) {
        $changed = true;
    }
    preparedReplyCheck('Ideas never returns a moved task, and a content-only race does not revoke the chat', $changed);
})();

(static function():void {
    $pdo=preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    ProjectAccessService::initializeReadOnly();
    $now=time();
    $stamp=static fn(int $at,array $meta=[])=>$pdo->quote(json_encode(ConversationRecordClock::stamp($meta,$at)));
    $utc=static fn(int $at)=>gmdate('Y-m-d H:i:s',$at);
    $departure=gmdate('d.m.Y',$now+12*86400+10800);
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN lead_outcome VARCHAR(32);
        ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40);
        ALTER TABLE customer_channels ADD COLUMN external_chat_id VARCHAR(64);
        CREATE TEMPORARY TABLE modeled_conversion_stream_versions(project_key VARCHAR(16),source_kind VARCHAR(16),source_id INTEGER);
        INSERT INTO customer_channels VALUES(101,10,'anytour','telegram','guest','room');
        DELETE FROM messages;
        UPDATE conversations SET status='waiting_manager',manager_id=NULL,customer_channel_id=101,external_chat_id='room',
            last_message_at='".$utc($now-5)."';
        INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at)
            VALUES(1,101,'waiting_manager','customer',".$stamp($now-6,['source'=>'manager_dispatch','trip_after_message_id'=>6]).",'".$utc($now-6)."')");
    $chain=[['customer','/start',['type'=>'start']],['customer','ai_start',['type'=>'callback']],
        ['ai',"Опишите поездку одним сообщением или несколькими.\n\nНапример: «Хотим из Москвы в Турцию в конце сентября, 2 взрослых и ребёнок 6 лет, 9–11 ночей, отель от 4★, всё включено».\n\nЯ уточню только то, чего не хватает."],
        ['customer',"Москва ОАЭ Дубай $departure на 9 дней 3 взрослых без детей завтраки 4 звезды"],
        ['ai','Вы указали срок поездки в днях. Сколько ночей нужно в отеле? Напишите, например, «6 ночей».'],
        ['customer','8 ночей'],['ai',ManagerRequestService::outsideHoursMessageText(),['has_buttons'=>true]]];
    foreach ($chain as $i=>$event) {
        [$type,$body]=$event;
        $sender=$type==='customer'?"'inbound','customer'":"'outbound','ai'";
        $user=$type==='customer'?"'guest'":'NULL';
        $at=$now-5-10*(6-$i);
        $pdo->mutate("INSERT INTO messages VALUES(".($i+1).",101,$sender,".$pdo->quote($body).",'".$utc($at)."',
            'telegram',".$stamp($at,$event[2]??[]).",$user,'m$i')");
    }
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    try {
        if ($mysql) $pdo->mutate(file_get_contents(dirname(__DIR__,2).'/migrations/066_modeled_conversion_profiles.sql'));
        else $pdo->mutate("CREATE TABLE modeled_conversion_profile_versions(id INTEGER PRIMARY KEY,project_key TEXT,platform TEXT,
            customer_key TEXT,conversation_id TEXT,journal_cursor INTEGER,observed_at_unix INTEGER,profile_json TEXT);
            CREATE TABLE modeled_conversion_profile_sources(project_key TEXT,source_kind TEXT,source_id INTEGER,
                platform TEXT,customer_key TEXT,conversation_id TEXT,journal_id INTEGER,source_status TEXT)");
        $page=static fn(int $actor)=>Manager3IdeaFeed::page($pdo,$actor,$actor===2?'admin':'manager',$utc($now))[0]??null;
        $waiting=$page(2);
        preparedReplyCheck('AI request with verified night clarification is both a sale and urgent assignment',
            ($waiting['idea_lane']??null)==='both' && $waiting['idea_next']==='assign' && $waiting['sort'][1]===5
            && $waiting['turn']===null && !$waiting['idea']['ghost'] && !isset($waiting['deferral']));
        $pdo->mutate("UPDATE conversations SET status='manager',manager_id=1");
        $owner=$page(1);
        preparedReplyCheck('Assignment preserves the same AI sale without creating a draft, shortcut or booking claim',
            ($owner['idea_lane']??null)==='both' && $owner['sort']===$waiting['sort'] && $owner['sort']===$page(2)['sort']
            && $owner['idea']['action']==='prepare_selection' && !$owner['idea']['ghost'] && $owner['turn']===null);
        $pdo->mutate("UPDATE messages SET text='Подскажите, сколько ночей?' WHERE id=5");
        preparedReplyCheck('Unbound night counts stay in urgent replies only',
            ($page(1)['idea_lane']??null)==='urgent' && ($page(2)['idea_lane']??null)==='urgent');
    } finally {
        if ($mysql) $pdo->mutate('DROP TABLE IF EXISTS modeled_conversion_profile_versions,
            modeled_conversion_profile_sources, modeled_conversion_profiles_state');
    }
})();

(static function(): void {
    $pdo = preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN lead_outcome VARCHAR(32);
        ALTER TABLE customer_channels ADD COLUMN external_chat_id VARCHAR(64);
        ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40);
        CREATE TABLE manager_send_attempts(conversation_id INTEGER,state VARCHAR(16),result_json TEXT,updated_at TEXT);
        CREATE TABLE manager_request_profiles(conversation_id INTEGER,version INTEGER,trip_id TEXT,boundary_message_id INTEGER,
            manager_id INTEGER,context_sha256 TEXT,profile_json TEXT,profile_sha256 TEXT,created_at TEXT,PRIMARY KEY(conversation_id,version));
        UPDATE conversations SET closed_at='2026-11-01 10:00:00' WHERE id=101");
    ProjectAccessService::initializeReadOnly();
    $now = strtotime('2026-12-20 09:00:00 UTC');
    $day = 86400;
    $stamp = static fn(int $at,array $meta=[])=>json_encode(ConversationRecordClock::stamp($meta,$at),JSON_THROW_ON_ERROR);
    $utc = static fn(int $at)=>gmdate('Y-m-d H:i:s',$at);
    $seed = static function(int $cid,string $stage,int $days,string $text,?string $date=null,string $reply='Понял, спасибо')
        use($pdo,$now,$day,$stamp,$utc): void {
        $touch = $now-$days*$day;
        $id = $cid*100;
        $source = ['id'=>$id,'direction'=>'inbound','sender_type'=>'customer','text'=>$text,
            'created_at'=>$utc($touch-120),'metadata'=>$stamp($touch-120)];
        $boundary = [ManagerReplyQueueService::SEND_BOUNDARY=>['version'=>1,'customer_message_id'=>$id,'request_event_id'=>0]];
        $pdo->mutate("INSERT INTO customer_channels VALUES($cid,10,'anytour','telegram','guest$cid','room$cid');
            INSERT INTO conversations(id,customer_id,customer_channel_id,project_key,source_id,channel,status,manager_id,
                lead_stage_key,started_at,last_message_at,external_chat_id)
                VALUES($cid,10,$cid,'anytour',0,'telegram','manager',1,'$stage','2025-01-01 10:00:00','".$utc($touch)."','room$cid');
            INSERT INTO messages VALUES
                ($id,$cid,'inbound','customer',".$pdo->quote($text).",'".$source['created_at']."','telegram',"
                    .$pdo->quote($source['metadata']).",'guest$cid','in$cid'),
                (".($id+1).",$cid,'outbound','manager',".$pdo->quote($reply).",'".$utc($touch)."','telegram',"
                    .$pdo->quote($stamp($touch,$boundary)).",'1','out$cid')");
        if ($date === null) return;
        $fields = ManagerRequestProfile::normalize(['dates'=>['value'=>$date,'kind'=>'customer_statement','importance'=>'hard',
            'note'=>'','source_id'=>$id,'quote'=>$date]], [$id=>ManagerRequestProfileService::messageSource($source)],$id);
        $json = json_encode(['schema_version'=>1,'label'=>'Проверка','fields'=>$fields],ManagerRequestProfile::FLAGS);
        $pdo->mutate("INSERT INTO manager_request_profiles VALUES($cid,1,'".str_repeat('a',32)."',$id,1,'"
            .str_repeat('b',64)."',".$pdo->quote($json).",'".hash('sha256',$json)."','".$utc($touch-60)."')");
    };
    $booking = static function(int $cid,string $terms) use($pdo): void {
        $record = ['schema'=>1,'source_key'=>'web:5',
            'binding'=>['project_key'=>'anytour','customer_id'=>10,'channel'=>'telegram','external_chat_id'=>'room'.$cid],
            'source'=>['kind'=>'web','id'=>5,'demo'=>false,'choice'=>['inquiry_id'=>5,'public_offer'=>['nights'=>7]]],
            'revision'=>1,'actor_id'=>1,'fields'=>['state'=>'confirmed','amount'=>'120000','currency'=>'RUB',
                'available'=>true,'checked_at'=>'2025-01-01T10:00:00Z','verification_source'=>'operator',
                'terms'=>$terms,'customer_agreed'=>true,'agreement_evidence'=>'yes','operator'=>'operator',
                'booking_reference'=>'PRIVATE','confirmed_at'=>'2025-01-01T22:00:00Z']];
        $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,actor_id)
            VALUES($cid,$cid,'tour_booking_record','manager',".$pdo->quote(json_encode($record,JSON_THROW_ON_ERROR)).",1)");
    };
    $read = static fn(int $delta=0)=>array_column(Manager3IdeaFeed::page($pdo,1,'manager',$utc($now+$delta)),'idea','id');
    $selection='Рассчитал тур, ссылка на подборку отелей https://example.invalid/selection';
    foreach ([400=>0,401=>1,402=>7,403=>2,404=>3] as $cid=>$age) {
        $seed($cid,'offer_sent',$age,'Подберите тур на двоих',null,$selection);
    }
    $booking(403,'Вылет 30.12.2026');
    $pdo->mutate("UPDATE messages SET external_message_id='' WHERE id=40401");
    $offers=$read();
    $supervisor=array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($now)),'idea','id');
    preparedReplyCheck('Only a confirmed selection after one quiet day and before day seven allows internal review',
        $offers===[401=>['action'=>'check_offer','reason'=>'review','ghost'=>false,
            'offer_at'=>gmdate('Y-m-d\TH:i:s\Z',$now-$day)]] && $offers===$supervisor);

    // Synthetic calendar, recent changes and independent manager scope.
    $seed(601,'offer_sent',1,'Завтра хочу забронировать тур',null,$selection);
    $seed(602,'offer_sent',1,'Если всё устроит, завтра хочу забронировать тур',null,$selection);
    $seed(603,'offer_sent',1,'Завтра хочу забронировать тур',null,$selection);
    $booking(603,'Вылет 30.12.2026');
    $seed(604,'offer_sent',1,'Завтра хочу забронировать тур',null,'Бронь подтверждена');
    $seed(605,'offer_sent',2,'Когда можно вылететь?',null,$selection);
    $seed(606,'working',10,'Подберите поездку',null,$selection);
    $seed(607,'offer_sent',3,'Тур на двоих с 23 декабря. Сколько будет стоить?',null,$selection);
    $seed(608,'offer_sent',3,'Подберите с 10 января. Бюджет 200 тыс. на двоих',null,"🌴 Sunset Bay 4*\n📅 10.01 на 10 ночей\n🔥 201 000 RUB");
    $seed(609,'offer_sent',1,'Завтра хочу забронировать тур',null,$selection);
    $seed(610,'offer_sent',1,'Завтра хочу забронировать тур',null,$selection);
    $seed(611,'offer_sent',1,'Завтра хочу забронировать тур',null,$selection);
    $seed(612,'working',2,'Нас двое',null,$selection);
    $seed(613,'working',2,'Нас двое',null,$selection);
    $seed(614,'working',2,'Нас двое',null,$selection);
    foreach ([605=>'Завтра хочу забронировать тур',606=>'Теперь нам нужен выезд после 25.01',
        612=>'Новый бюджет до 145 тысяч рублей',613=>'Теперь нужен только прямой перелёт',614=>'Спасибо, мы подумаем'] as $cid=>$text) {
        $at=$now-($cid===606?8:1)*$day;
        $event=$pdo->quote($stamp($at+20,['current'=>['through_request_event_id'=>0,'through_message_id'=>$cid*100+2]]));
        $pdo->mutate("INSERT INTO messages VALUES(".($cid*100+2).",$cid,'inbound','customer',".$pdo->quote($text).",
            '".$utc($at)."','telegram',".$pdo->quote($stamp($at)).",'guest$cid','new$cid');
            INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,actor_id,payload_json)
                VALUES(".(4000+$cid).",$cid,'manager_reply_queue','manager',1,$event)");
    }
    $pdo->mutate("UPDATE conversations SET lead_stage_key='won' WHERE id=609;
        UPDATE messages SET external_message_id='' WHERE id=61001;
        INSERT INTO lead_tasks VALUES(611,611,1,'open','".$utc($now+100)."')");
    $testCards=static fn(int $at)=>array_column(Manager3IdeaFeed::page($pdo,1,'manager',$utc($at)),null,'id');
    $today=$testCards($now);
    $midnight=strtotime('2026-12-20 21:00:00 UTC');
    $nextDay=$testCards($midnight);
    $lastSecond=$testCards($midnight+$day-1);
    $unresolved=$testCards($midnight+$day);
    $checkOnly=static fn(?array $card,string $lane='sale',int $band=2):bool=>($card['idea']??null)===['action'=>'check_booking','reason'=>'review',
        'ghost'=>false,'sales_check'=>'checkout'] && $card['idea_next']==='review' && $card['idea_lane']===$lane
        && $card['turn']===null && $card['task_id']===null && $card['due']===null && !isset($card['deferral'])
        && $card['sort'][1]===$band;
    preparedReplyCheck('Decision survives a verified quote or a cleared question as a private review until Moscow midnight',
        ($today[601]['idea']['sales_check']??null)==='decision' && ($today[605]['idea']['sales_check']??null)==='decision'
        && $today[605]['turn']===null && $today[605]['idea_next']==='review' && !$today[605]['idea']['ghost']
        && !isset($today[605]['deferral']) && ($testCards($midnight-1)[605]['idea']['sales_check']??null)==='decision');
    preparedReplyCheck('Cleared and quoted decisions keep a lower internal review after the second Moscow midnight',
        $checkOnly($nextDay[605]??null) && $checkOnly($lastSecond[605]??null) && $checkOnly($unresolved[605]??null,'sale',7)
        && $checkOnly($nextDay[601]??null) && $checkOnly($lastSecond[601]??null) && $checkOnly($unresolved[601]??null,'sale',7)
        && $nextDay[605]['sort']===array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($midnight)),null,'id')[605]['sort']);
    preparedReplyCheck('Only the first seven days after the decision receive additional priority',
        $checkOnly($testCards($midnight+7*$day-1)[605]??null,'sale',7)
        && $checkOnly($testCards($midnight+7*$day)[605]??null,'sale',8));
    $later=$midnight+35*$day;
    $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at)
        VALUES(4698,605,'bot_started','system',".$pdo->quote($stamp($now-2*$day)).",'".$utc($now-2*$day)."')");
    preparedReplyCheck('An earlier session start does not end an unresolved internal check',
        $checkOnly($testCards($later)[605]??null,'sale',8));
    $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at)
        VALUES(4699,605,'conversation_reopened','manager',".$pdo->quote($stamp($midnight)).",'".$utc($midnight)."')");
    preparedReplyCheck('A new session without a new message cannot inherit an old booking review',
        !isset($testCards($later)[605]['idea']['sales_check']));
    $pdo->mutate("DELETE FROM conversation_events WHERE id IN (4698,4699)");
    $excluded=static fn(array $cards):bool=>
        !array_intersect([602,603,604,609,610,611],array_keys(array_filter($cards,static fn($r)=>isset($r['idea']['sales_check']))))
        && $cards[611]['idea_next']==='task';
    preparedReplyCheck('No new decision check after conditional language, sale, delivery failure or task',
        $excluded($today) && $excluded($nextDay) && $excluded($unresolved));
    $pdo->mutate("UPDATE messages SET text='Завтра забронирую. Вылет 5 января 2027.' WHERE id=60502");
    $departureEnd=strtotime('2027-01-06 00:00:00 Europe/Moscow');
    preparedReplyCheck('The original trip window survives New Year but cannot promote a departed request',
        $checkOnly($testCards($departureEnd-1)[605]??null,'sale',8)
        && !isset($testCards($departureEnd)[605]['idea']['sales_check']));
    $pdo->mutate("UPDATE messages SET text='Завтра хочу забронировать тур' WHERE id=60502");
    preparedReplyCheck('New dates, budget and essential flight requirements after an offer survive manual disposition without reopening a reply',
        ($today[606]['idea']['sales_check']??null)==='changes' && ($today[612]['idea']['sales_check']??null)==='changes'
        && ($today[613]['idea']['sales_check']??null)==='changes' && !isset($today[614]));
    preparedReplyCheck('Review upcoming date and a concrete budget with priced options without representing them as bookings',
        ($today[607]['idea']['sales_check']??null)==='opportunity' && ($today[608]['idea']['sales_check']??null)==='opportunity'
        && $today[601]['sort'][1]<$today[607]['sort'][1] && $today[607]['sort'][1]<=$today[608]['sort'][1]);
    $why=Manager3IdeaFeed::explain($pdo,1,[601,603,609,614,901],$now);
    preparedReplyCheck('Private reasons follow the card, CRM and unavailable scope without leaking a foreign ID',
        $why[601]==='active' && $why[603]==='booking_record' && $why[609]==='closed_stage' && !isset($why[901]));
    // No answer or resolution yet. Preserve the urgency of an active
    // pending turn independently from the next day's internal check.
    foreach ([643,644,645,646,647,648] as $cid) {
        $seed($cid,'working',$cid===645?6:1,$cid===645?'В воскресенье забронирую':'Завтра хочу забронировать тур');
        $pdo->mutate("DELETE FROM messages WHERE id=".($cid*100+1));
    }
    $picture=$pdo->quote($stamp($now-$day-60,['attachments'=>[['type'=>'image']]]));
    $pdo->mutate("INSERT INTO messages VALUES
        (64401,644,'inbound','customer','📎 Фото','".$utc($now-$day-60)."','telegram',$picture,'guest644','pic'),
        (64601,646,'inbound','customer','Уже не надо','".$utc($now-$day-60)."','telegram',$picture,'guest646','pic');
        INSERT INTO manager_send_attempts(conversation_id,state) VALUES(648,'pending')");
    $booking(647,'Вылет 30.12.2026');
    foreach ([1=>'manager',2=>'admin'] as $actor=>$role) {
        $cards=static fn(int $at)=>array_column(Manager3IdeaFeed::page($pdo,$actor,$role,$utc($at)),null,'id');
        $before=$cards($midnight-1);
        $after=$cards($midnight);
        $last=$cards($midnight+$day-1);
        $later=$cards($midnight+$day);
        $week=$cards($now+6*$day);
        $archive=$cards($midnight+35*$day);
        foreach ([643,644,645] as $cid) {
            $lane=$cid===645?'sale':'both';
            preparedReplyCheck("Pending decision $cid keeps an internal check for $role without granting a reply",
                ($before[$cid]['idea']['reason']??null)==='booking'
                && $checkOnly($after[$cid]??null,$lane) && $checkOnly($last[$cid]??null,$lane)
                && $checkOnly($later[$cid]??null,$lane,7)
                && $checkOnly($week[$cid]??null,'sale',7) && $checkOnly($archive[$cid]??null,'sale',8));
        }
        preparedReplyCheck("A reversal, a booking record or an uncertain send blocks pending follow-up for $role",
            !isset($after[646]['idea']['sales_check']) && !isset($after[647]['idea']['sales_check'])
            && !isset($after[648]['idea']['sales_check'])
            && !isset($archive[646]['idea']['sales_check']) && !isset($archive[647]['idea']['sales_check'])
            && !isset($archive[648]['idea']['sales_check']));
        if ($actor===1) $ownerChecks=$after;
        else foreach ([643,644,645] as $cid) preparedReplyCheck("Pending check $cid uses one sales key for both roles",
            $after[$cid]['sort']===$ownerChecks[$cid]['sort']);
    }
    $message=$pdo->query('SELECT '.Manager3InboxSnapshot::messageColumns($pdo).',
        NULL AS next_deadline FROM messages m WHERE m.id=64300')->fetch(PDO::FETCH_ASSOC);
    [$question]=Manager3InboxSnapshot::deferral(1,'manager',$ownerChecks[643]+$message,null,$midnight-60);
    $pdo->mutate("CREATE TEMPORARY TABLE manager3_idea_deferrals(manager_id INTEGER,conversation_id INTEGER,
        question_hash CHAR(64),revision INTEGER,until_utc INTEGER,PRIMARY KEY(manager_id,conversation_id));
        INSERT INTO manager3_idea_deferrals VALUES(1,643,'$question',1,".($midnight+600).")");
    $held=$testCards($midnight)[643];
    preparedReplyCheck('An existing personal hold crosses midnight and expires into the internal check only for its owner',
        ($held['deferral']['defer_until']??null)===$midnight+600 && $held['sort']===$ownerChecks[643]['sort']
        && $checkOnly($cards($midnight)[643]??null,'both') && $checkOnly($testCards($midnight+600)[643]??null,'both'));
    $pdo->mutate("DROP TABLE manager3_idea_deferrals");
    $pdo->mutate("UPDATE conversations SET status='closed',closed_at='2026-12-20 10:00:00' WHERE id BETWEEN 643 AND 648");
    // The booking day belongs to the customer's original turn. A later
    // adjoining photo and the delivered price must not move that boundary.
    $seed(615,'working',1,'Подскажите, что есть?',null,$selection);
    $answerAt=$now-600;
    $inputAt=$now-25*3600;
    $photoMeta=$pdo->quote($stamp($inputAt+30,['attachments'=>[['type'=>'photo']]]));
    $answerMeta=$pdo->quote($stamp($answerAt,[ManagerReplyQueueService::SEND_BOUNDARY=>
        ['version'=>1,'customer_message_id'=>61502,'request_event_id'=>0]]));
    $pdo->mutate("UPDATE messages SET text='Нравится этот отель. В воскресенье забронирую. Нужен прямой рейс.',
        metadata_json=".$pdo->quote($stamp($inputAt))." WHERE id=61500;
        DELETE FROM messages WHERE id=61501;
        INSERT INTO messages VALUES
            (61502,615,'inbound','customer','📎 Фото','".$utc($inputAt+30)."','telegram',$photoMeta,'guest615','pic'),
            (61503,615,'outbound','manager','Прямой рейс, стоимость 160 000 RUB','".$utc($answerAt)."','telegram',$answerMeta,'1','price')");
    $seed(616,'working',18,'С 14 января по 20 января');
    $handoff=$now-18*$day;
    $done=$pdo->quote($stamp($handoff+15,['current'=>['through_request_event_id'=>4616,'through_message_id'=>61606]]));
    $pdo->mutate("DELETE FROM messages WHERE id=61601;
        INSERT INTO messages VALUES
            (61602,616,'inbound','customer','Казань','".$utc($handoff-90)."','telegram',".$pdo->quote($stamp($handoff-90)).",'guest616','city'),
            (61603,616,'inbound','customer','2','".$utc($handoff-60)."','telegram',".$pdo->quote($stamp($handoff-60)).",'guest616','party'),
            (61604,616,'inbound','customer','Нет','".$utc($handoff-30)."','telegram',".$pdo->quote($stamp($handoff-30)).",'guest616','children'),
            (61605,616,'outbound','ai','Заявка передана','".$utc($handoff)."','telegram',".$pdo->quote($stamp($handoff)).",'','bot');
        INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,actor_id,payload_json)
            VALUES(4616,616,'waiting_manager','customer',NULL,'{}'),(4617,616,'manager_reply_queue','manager',1,$done)");
    $seed(617,'working',1,'С 14 февраля на 8 ночей',null,'Варианты https://qui-quo.ru/AA11-BB22. '
        .'По датам вылета: к сожалению, 14 февраля вылетов нет. Ближайший доступный вариант — 13 февраля, '
        .'но туров на 8 ночей также нет, доступны варианты на 9 ночей.');
    $seed(618,'working',10,'Ещё есть хорошие отели с пляжем?',null,
        "Если готовы рассмотреть увеличение бюджета, могу предложить следующие отели:\n🌴 Blue Resort 4 — 162 300 ₽\n📅 Вылет 14.01, 7 ночей.");
    $pdo->mutate("INSERT INTO messages VALUES(61799,618,'inbound','customer','Бюджет 110-140','".$utc($now-10*$day-500)."',
        'telegram',".$pdo->quote($stamp($now-10*$day-500)).",'guest618','budget')");
    foreach ([619=>'Как происходит оплата при раннем бронировании?',620=>'Бронирую первый раз. Как всё происходит?',
        621=>'Всё оплатили. Как получить договор?',622=>'Как происходит оплата?',623=>'Как происходит оплата?'] as $cid=>$question) {
        $age=$cid===623?16:3;
        $seed($cid,'offer_sent',$age,$question,null,'Для оформления договора нужна предоплата 25%.');
        if ($cid===622) continue;
        $offered=$now-$age*$day-600;
        $pdo->mutate("INSERT INTO messages VALUES(".($cid*100-1).",$cid,'outbound','manager',".$pdo->quote($selection).",
            '".$utc($offered)."','telegram',".$pdo->quote($stamp($offered)).",'1','proposal$cid')");
    }
    $latest=$now-3*$day+60;
    $ack=$pdo->quote($stamp($latest+15,['current'=>['through_request_event_id'=>0,'through_message_id'=>61902]]));
    $pdo->mutate("INSERT INTO messages VALUES(61902,619,'inbound','customer','👌','".$utc($latest)."','telegram',
        ".$pdo->quote($stamp($latest)).",'guest619','ack');
        INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,actor_id,payload_json)
        VALUES(4619,619,'manager_reply_queue','manager',1,$ack)");
    $again=$testCards($now);
    preparedReplyCheck('Explicit proposed budget increase on unpriced options is a review, not a quoted amount',
        ($again[618]['idea']['sales_check']??null)==='changes');
    preparedReplyCheck('Customer payment questions tied to a selection remain a non-urgent check after terms, including a simple acknowledgement',
        ($again[619]['idea']['sales_check']??null)==='terms' && ($again[620]['idea']['sales_check']??null)==='terms'
        && $again[619]['idea_next']==='review' && $again[619]['sort'][1]>$again[615]['sort'][1]
        && !array_intersect([621,622,623],array_keys(array_filter($again,static fn($r)=>($r['idea']['sales_check']??null)==='terms'))));
    preparedReplyCheck('A booking decision survives the attached photo and confirmed price after two midnights',
        ($again[615]['idea']['sales_check']??null)==='decision' && $checkOnly($testCards($midnight)[615]??null)
        && $checkOnly($testCards($midnight+$day)[615]??null,'sale',7));
    $ackStamp=$pdo->quote($stamp($answerAt+60));
    $pdo->mutate("INSERT INTO messages VALUES(61504,615,'inbound','customer','Спасибо!','".$utc($answerAt+60)."',
        'telegram',$ackStamp,'guest615','thanks')");
    $decision=$testCards($now)[615];
    $other=array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($now)),null,'id')[615];
    preparedReplyCheck('A thank-you after a verified quote keeps an explicit booking day as a sales check only',
        ($decision['idea']['sales_check']??null)==='decision' && $decision['idea_lane']==='sale'
        && $decision['idea_next']==='review' && $decision['turn']===null && !$decision['idea']['ghost']
        && $decision['sort']===$other['sort'] && $checkOnly($testCards($midnight)[615]??null)
        && $checkOnly($testCards($midnight+$day)[615]??null,'sale',7)
        && $checkOnly($testCards($midnight+35*$day)[615]??null,'sale',8));
    preparedReplyCheck('The last second of follow-up is still measured from the named weekday, even after an acknowledgement',
        $checkOnly($testCards($midnight+$day-1)[615]??null));
    $pdo->mutate("UPDATE messages SET metadata_json=".$pdo->quote($stamp($midnight+$day))." WHERE id=61504");
    $late=$testCards($midnight+$day+60)[615]??null;
    preparedReplyCheck('A late acknowledgement cannot refresh a past booking day or the original priority timestamp',
        $checkOnly($late,'sale',7) && $late['sort'][2]===-$inputAt
        && $checkOnly($testCards($midnight+7*$day)[615]??null,'sale',8));
    $pdo->mutate("UPDATE messages SET metadata_json=$ackStamp WHERE id=61504;
        INSERT INTO manager_send_attempts(conversation_id,state) VALUES(615,'pending')");
    preparedReplyCheck('An uncertain delivery blocks a next-day booking check despite the previous receipt',
        !isset($testCards($midnight)[615]['idea']['sales_check']) && !isset($testCards($midnight+$day)[615]['idea']['sales_check']));
    $pdo->mutate("DELETE FROM manager_send_attempts WHERE conversation_id=615");
    $pdo->mutate("UPDATE messages SET external_message_id='' WHERE id=61503");
    preparedReplyCheck('No booking check through a missing receipt',!isset($testCards($now)[615]['idea']['sales_check'])
        && !isset($testCards($midnight)[615]['idea']['sales_check']));
    $pdo->mutate("UPDATE messages SET external_message_id='price' WHERE id=61503;
        UPDATE messages SET text='Спасибо, подумаем' WHERE id=61504");
    preparedReplyCheck('A pause after a dated quote cannot inherit the earlier decision',
        !isset($testCards($now)[615]['idea']['sales_check'])
        && !isset($testCards($midnight)[615]['idea']['sales_check']) && !isset($testCards($midnight+$day)[615]['idea']['sales_check']));
    $pdo->mutate("DELETE FROM messages WHERE id=61504");
    preparedReplyCheck('A completed handoff with detailed dates but no native response gets a first-answer review only',
        ($again[616]['idea']['sales_check']??null)==='first_check' && $again[616]['idea_next']==='review');
    $pdo->mutate("UPDATE messages SET text='На 14 января' WHERE id=61600");
    preparedReplyCheck('Manual questionnaire keeps the requested day without a leading prompt',
        ($testCards($now)[616]['idea']['sales_check']??null)==='first_check');
    $questionAt=$handoff-300;
    $pdo->mutate("INSERT INTO messages VALUES(61599,616,'outbound','ai','Какая ориентировочная дата вылета?',
        '".$utc($questionAt)."','telegram',".$pdo->quote($stamp($questionAt)).",'','date');
        UPDATE messages SET text='Февраль 2027' WHERE id=61600");
    preparedReplyCheck('Manual questionnaire with a month and year keeps the review without guessing the day',
        ($testCards($now)[616]['idea']['sales_check']??null)==='first_check');
    $pdo->mutate("UPDATE messages SET text='Февраль 2026' WHERE id=61600");
    preparedReplyCheck('A past month must not restore a review',!isset($testCards($now)[616]['idea']['sales_check']));
    $pdo->mutate("DELETE FROM messages WHERE id=61599;
        UPDATE messages SET text='С 14 января по 20 января' WHERE id=61600");
    // A manually resolved questionnaire is not a new sale after a fresh
    // session. The last real turn still owns an unanswered, live request.
    $adminCards=static fn()=>array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($now)),null,'id');
    $restart=static function(int $id,int $at,string $type,string $text) use($pdo,$stamp,$utc):void {
        $pdo->mutate("INSERT INTO messages VALUES($id,616,'inbound','customer',".$pdo->quote($text).",
            '".$utc($at)."','telegram',".$pdo->quote($stamp($at,['type'=>$type])).",'guest616','control')");
    };
    foreach (['message'=>'/start entry_token','start'=>'/start','bot_started'=>'/start'] as $type=>$command) {
        $restart(61606,$now-60,$type,$command);
        preparedReplyCheck("A genuine $type restart cannot promote an old completed questionnaire to a first check",
            !isset($testCards($now)[616]['idea']['sales_check']) && !isset($adminCards()[616]['idea']['sales_check'])
            && Manager3IdeaFeed::forecastAudit($pdo,2,[616],$now)[616]['priority']==='quiet');
        $pdo->mutate("DELETE FROM messages WHERE id=61606");
    }
    $restart(61606,$now-60,'message','/start');
    $pdo->mutate("INSERT INTO messages VALUES(61607,616,'outbound','ai','Здравствуйте','".$utc($now-50)."',
        'telegram',".$pdo->quote($stamp($now-50)).",'','hello')");
    preparedReplyCheck('A bot greeting after a restart cannot restore an older first check',
        !isset($testCards($now)[616]['idea']['sales_check']));
    $pdo->mutate("UPDATE messages SET metadata_json='{}' WHERE id=61606");
    preparedReplyCheck('A legacy /start without a clock still isolates the earlier questionnaire after a greeting',
        !isset($testCards($now)[616]['idea']['sales_check']) && !isset($adminCards()[616]['idea']['sales_check'])
        && Manager3IdeaFeed::forecastAudit($pdo,2,[616],$now)[616]['priority']==='quiet');
    $restart(61608,$now-30,'message','Подберите тур на двоих в Турцию');
    $fresh=$testCards($now)[616];
    preparedReplyCheck('A genuine new question after a restart still belongs to the reply queue and sales feed',
        $fresh['idea_next']==='reply' && $fresh['turn']===61608 && $fresh['idea_lane']==='both'
        && !isset($fresh['idea']['sales_check']) && $fresh['sort']===$adminCards()[616]['sort']);
    $pdo->mutate("DELETE FROM messages WHERE id BETWEEN 61606 AND 61608");
    $restart(61601,$handoff-105,'message','/start');
    preparedReplyCheck('Questionnaire answers on different sides of a restart cannot be combined',
        !isset($testCards($now)[616]['idea']['sales_check']));
    $pdo->mutate("DELETE FROM messages WHERE id=61601");
    $restart(61598,$handoff-180,'message','/start');
    preparedReplyCheck('An independent complete questionnaire after a restart still gets a first check',
        ($testCards($now)[616]['idea']['sales_check']??null)==='first_check');
    $pdo->mutate("DELETE FROM messages WHERE id=61598");
    $pdo->mutate("UPDATE messages SET text='05.02.' WHERE id=61600");
    preparedReplyCheck('A short numeric answer alone cannot establish the date of an unanswered handoff',
        !isset($testCards($now)[616]['idea']['sales_check']));
    $pdo->mutate("INSERT INTO messages VALUES(61599,616,'outbound','ai','Какая ориентировочная дата вылета?',
        '".$utc($handoff-130)."','telegram',".$pdo->quote($stamp($handoff-130)).",'','date')");
    $shortDate=$testCards($now)[616]??[];
    preparedReplyCheck('A future numeric date directly after the bot departure prompt allows only a first-answer review',
        ($shortDate['idea']['sales_check']??null)==='first_check' && $shortDate['idea_next']==='review'
        && $shortDate['turn']===null && !$shortDate['idea']['ghost']);
    $pdo->mutate("UPDATE messages SET text='Из какого города планируете вылет?' WHERE id=61599");
    preparedReplyCheck('An unrelated bot prompt cannot give a numeric answer a departure date',
        !isset($testCards($now)[616]['idea']['sales_check']));
    $pdo->mutate("DELETE FROM messages WHERE id=61599; UPDATE messages SET text='С 14 января по 20 января' WHERE id=61600");
    preparedReplyCheck('A stated substitution needs review even without an archived price',
        ($again[617]['idea']['sales_check']??null)==='changes');
    $pdo->mutate("UPDATE messages SET metadata_json=".$pdo->quote($stamp($inputAt+30,['attachments'=>'invalid']))." WHERE id=61502;
        INSERT INTO messages VALUES(61606,616,'outbound','manager','На связи','".$utc($now)."','telegram',".$pdo->quote($stamp($now)).",'1','done')");
    $after=$testCards($now);
    preparedReplyCheck('Corrupt attachment metadata and a new first send remove old checks without breaking adjacent rows',
        !isset($after[615]['idea']['sales_check']) && !isset($after[616]['idea']['sales_check']) && isset($after[617]));
    $pdo->mutate("UPDATE conversations SET status='closed',closed_at='2026-12-20 10:00:00' WHERE id BETWEEN 601 AND 623");
    require __DIR__.'/manager3-unanswered-request.php';
    $lead="Направляю варианты с минимальной стоимостью на данный момент. Это нижняя граница бюджета для выбранного направления.  "
        ."Если рассматриваете только этот бюджет, можем отталкиваться от этих вариантов:\n\n";
    $priceCards="🌴 Island Bay 3*\n📅 06.01 на 9+1 ночей\n🔥 200 650 RUB\n\n"
        ."🌴 Quiet Garden 2*\n📅 06.01 на 9+1 ночей\n🔥 203 000 RUB\n\n"
        ."🌴 Hotel Palm (Ex. Summer Inn) 4*\n📅 04.01 на 10 ночей\n🔥 230 000 RUB";
    $link="\n\nПодробнее здесь: https://qui-quo.ru/AA11-BB22";
    $ask="С 03.01 +-3дня\nНа 10-11 ночей\nБюджет +-200тыс за 10 дней";
    foreach ([624=>$priceCards,625=>str_replace('203 000 RUB','203 000 RUB за человека',$priceCards),
        626=>str_replace('06.01','20.02',$priceCards),627=>$priceCards."\nПлюс билеты",628=>$priceCards."\nЕсли оплатите сегодня",
        629=>str_replace('203 000 RUB','от 203 000 RUB',$priceCards)] as $cid=>$blocks) {
        $seed($cid,'offer_sent',3,$ask,null,$lead.$blocks.$link);
    }
    $sub="Подборка туров https://qui-quo.ru/AA11-BB22\nОбратите внимание: к сожалению, вариантов с возвращением 14-го числа нет. "
        ."На данный момент доступны только туры продолжительностью 6 ночей с возвращением 11-го числа.";
    foreach ([630=>$sub,631=>$sub,632=>$selection] as $cid=>$reply) {
        $seed($cid,'offer_sent',4,'На десять дней',null,$reply);
        for ($j=1;$j<=18;++$j) {
            $stampAt=$now-5*$day+$j;
            $pdo->mutate("INSERT INTO messages VALUES(".($cid*100-$j).",$cid,'outbound','ai','Анкета','".$utc($stampAt)."',
                'telegram',".$pdo->quote($stamp($stampAt)).",NULL,'button$j')");
        }
        $old=$now-20*$day;
        $pdo->mutate("UPDATE messages SET id=".($cid*100-19).",metadata_json=".$pdo->quote($stamp($old))." WHERE id=".($cid*100).";
            UPDATE messages SET metadata_json=".$pdo->quote($stamp($now-4*$day))." WHERE id=".($cid*100+1));
    }
    $pdo->mutate("UPDATE messages SET external_message_id='' WHERE id=63101");
    $checked=$testCards($now);
    preparedReplyCheck('A bounded budget introduction preserves nearby dated options for review only',
        ($checked[624]['idea']['sales_check']??null)==='opportunity' && $checked[624]['idea_next']==='review'
        && $checked[624]['turn']===null && !$checked[624]['idea']['ghost']
        && !array_filter(ManagerSelectionPackagePrice::parse($lead.$priceCards.$link),static fn($o)=>$o['amount']!==null));
    preparedReplyCheck('Never infer a full tour from a conditional or incomplete package, or borrow the date of the expensive option',
        !array_intersect([625,626,627,628,629],array_keys(array_filter($checked,static fn($r)=>isset($r['idea']['sales_check'])))));
    preparedReplyCheck('A verified live offer retains a stated return substitution through form navigation, without reviving an old request',
        ($checked[630]['idea']['sales_check']??null)==='changes' && !isset($checked[631]['idea']['sales_check'])
        && !isset($checked[632]['idea']['sales_check']));
    $pdo->mutate("UPDATE conversations SET status='closed',closed_at='2026-12-20 10:00:00' WHERE id BETWEEN 624 AND 632");
    foreach ([633=>'А ещё дешевле есть варианты? С 23 декабря до 29 декабря',
        634=>'Есть дешевле с 12 января?',635=>'Есть дешевле с 23 декабря?',636=>'Не нужно дешевле с 23 декабря'] as $cid=>$question) {
        $seed($cid,'working',2,$question,null,'Это нижняя граница бюджета для выбранного направления.');
        $when=$now-2*$day-1800;
        $receipt=$cid===635?'':'offer'.$cid;
        $pdo->mutate("INSERT INTO messages VALUES(".($cid*100-1).",$cid,'outbound','manager',".$pdo->quote($selection).",
            '".$utc($when)."','telegram',".$pdo->quote($stamp($when)).",'1','$receipt')");
    }
    $adjusted=$testCards($now);
    preparedReplyCheck('Only a recent price objection on a delivered selection with upcoming dates needs a review after a budget floor reply',
        ($adjusted[633]['idea']['sales_check']??null)==='changes'
        && !array_intersect([634,635,636],array_keys(array_filter($adjusted,static fn($r)=>isset($r['idea']['sales_check'])))));
    preparedReplyCheck('A verified budget floor with no new option remains a routine sale review',
        $adjusted[633]['idea_lane']==='sale' && $adjusted[633]['sort'][1]===8);
    $pdo->mutate("UPDATE conversations SET status='closed',closed_at='2026-12-20 10:00:00' WHERE id BETWEEN 633 AND 636");


    // A confirmed offer, a short clarification and a buying question may
    // outlive the 48-hour checkout window. Never reuse the previous amount.
    $later=$now-3*$day;
    require __DIR__.'/manager3-sales-interest.php';
    $buy='Как мне забронировать?';
    $terms='Отправлю договор и ссылку на оплату.';
    $deposit='25 % для бронирования, остаток до поездки.';
    foreach ([637,638,639,640,641,642] as $cid) {
        $direct=$cid<=638;
        $seed($cid,'offer_sent',3,$direct?'Вариант понравился. А как оплата, сколько нужно на бронь?':$buy,null,
            $direct?($cid===638?'Скидка 25 % для путешествия.':$deposit):$terms);
        $at=$later-1200;
        $receipt=$cid===640?'':'verified';
        $pdo->mutate("INSERT INTO messages VALUES(".($cid*100-3).",$cid,'outbound','manager',".$pdo->quote($selection).",
            '".$utc($at)."','telegram',".$pdo->quote($stamp($at)).",'1','$receipt')");
        if (!$direct) {
            $question=$cid===641?'Нам не подходит.':'Это рядом с морем?';
            $sender=$cid===642?2:1;
            $pdo->mutate("INSERT INTO messages VALUES
                (".($cid*100-2).",$cid,'inbound','customer','$question','".$utc($at+60)."','telegram',".$pdo->quote($stamp($at+60)).",'guest$cid','detail'),
                (".($cid*100-1).",$cid,'outbound','manager','До пляжа 100 метров.','".$utc($at+120)."','telegram',".$pdo->quote($stamp($at+120)).",'$sender','answer')");
        }
    }
    $laterCards=$testCards($now);
    $teamCards=array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($now)),null,'id');
    foreach ([637,639] as $cid) {
        preparedReplyCheck('A verified deposit or a booking question after a short clarification remains reviewable '.$cid,
            ($laterCards[$cid]['idea']['sales_check']??null)==='terms' && $laterCards[$cid]['idea_next']==='review'
            && $laterCards[$cid]['idea_lane']==='sale' && $laterCards[$cid]['turn']===null
            && $laterCards[$cid]['sort']===$teamCards[$cid]['sort']);
    }
    preparedReplyCheck('A selection with deposit terms wins the stage tie-break against a general booking question',
        $laterCards[637]['sort'][1]<$laterCards[639]['sort'][1] && $laterCards[637]['sort'][1]>1);
    $audit=Manager3IdeaFeed::forecastAudit($pdo,2,[637,639],$now);
    preparedReplyCheck('Only categorical priority and coverage cross the private audit boundary',
        array_keys($audit)===[637,639] && array_keys($audit[637])===['before','after','priority']
        && $audit[637]['priority']==='checkout' && $audit[639]['priority']==='request');
    foreach ([[1,[637]],[2,[637,637]],[2,[637,999997]],[2,array_fill(0,51,637)]] as [$actor,$ids]) {
        $blocked=false;
        try { Manager3IdeaFeed::forecastAudit($pdo,$actor,$ids,$now); }
        catch (Manager3IdeaChanged) { $blocked=true; }
        preparedReplyCheck('A non-admin or invalid forecast page cannot access a partial audit',$blocked);
    }
    preparedReplyCheck('Do not cross a missing receipt, a refusal, a different manager or an unrelated percentage',
        !array_intersect([638,640,641,642],array_keys(array_filter($laterCards,static fn($r)=>isset($r['idea']['sales_check'])))));
    $pdo->mutate("UPDATE conversations SET status='closed',closed_at='2026-12-20 10:00:00' WHERE id BETWEEN 637 AND 642");

    // A failed first response is a supervisor check only. A manual disposition
    // stays resolved, and a fresh question keeps its existing priority.
    $failure=static fn(int $at,string $category='unknown')=>$pdo->quote($stamp($at,[
        'channel'=>'telegram','project_key'=>'anytour','category'=>$category,'message'=>'PRIVATE_ERROR']));
    $checks=static fn()=>array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($now)),null,'id');
    foreach ([491,492,493,494,495,496,497,498,499] as $cid) {
        $seed($cid,'working',1,$cid===498?'Не пишите мне':'Подберите тур на двоих');
        $at=match($cid) {493=>$now-15*$day,494=>$now+1,default=>$now-$day};
        $payload=$failure($at,$cid===492 || $cid===498?'suspended':'unknown');
        $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,actor_id,payload_json,created_at)
            VALUES($cid,$cid,'manager_message_failed','manager',1,$payload,'".$utc($at)."')");
        if ($cid!==495) $pdo->mutate('DELETE FROM messages WHERE id='.($cid*100+1));
        if (!in_array($cid,[492,496,498],true)) {
            $manual=$pdo->quote($stamp($now-60,['current'=>['through_request_event_id'=>0,'through_message_id'=>$cid*100]]));
            $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,actor_id,payload_json)
                VALUES(".(1000+$cid).",$cid,'manager_reply_queue','manager',1,$manual)");
        }
    }
    $callback=$pdo->quote($stamp($now-$day-120,['type'=>'callback']));
    $maxFailure=$pdo->quote($stamp($now-$day,['channel'=>'max','project_key'=>'anytour','category'=>'suspended']));
    $pdo->mutate("UPDATE conversation_events SET actor_id='2' WHERE id=497;
        UPDATE customer_channels SET external_chat_id='ROOM499' WHERE id=499;
        UPDATE customer_channels SET channel='max' WHERE id=492;
        UPDATE conversations SET channel='max' WHERE id=492;
        UPDATE messages SET channel='max',metadata_json=$callback WHERE id=49200;
        UPDATE conversation_events SET payload_json=$maxFailure WHERE id=492;
        INSERT INTO manager_send_attempts(conversation_id,state) VALUES(492,'rejected')");
    preparedReplyCheck('A callback without a manager request is not a failed handoff',empty($checks()[492]['delivery_check']));
    $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json)
        VALUES(490,492,'waiting_manager','customer','{}')");
    $all=$checks();
    $marked=array_keys(array_filter($all,static fn($r)=>isset($r['delivery_check'])));
    $mine=$read();
    preparedReplyCheck('Only recent failed first responses for the same recipient and owner reach supervisor review',
        $marked===[491,492] && !isset($mine[491]) && !isset($mine[492]) && isset($mine[496])
        && isset($all[496]) && empty($all[496]['idea']['backlog'])
        && $all[491]['idea']===['action'=>'review','reason'=>'review','ghost'=>false,'backlog'=>true]
        && $all[492]['idea']===$all[491]['idea'] && $all[491]['turn']===null && !isset($all[491]['deferral']));
    $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,actor_id,payload_json)
        VALUES(1601,491,'manager_message_failed','manager',1,".$failure($now-$day)."),
              (1602,492,'waiting_manager','customer',NULL,'{}')");
    $changed=false;
    try { Manager3IdeaFeed::stillOpen($pdo,[$all[491]],2,'admin',$utc($now)); }
    catch (Manager3IdeaChanged) { $changed=true; }
    $pdo->mutate("INSERT INTO manager_send_attempts(conversation_id,state) VALUES(491,'confirmed')");
    preparedReplyCheck('A superseded failed send cannot survive a refresh, confirmation or new handoff',
        $changed && !array_filter($checks(),static fn($r)=>isset($r['delivery_check'])));
    $live=time();
    $pdo->mutate("DELETE FROM manager_send_attempts WHERE conversation_id=491;
        UPDATE conversations SET closed_at='2026-12-20 12:00:00' WHERE id BETWEEN 492 AND 499;
        UPDATE conversation_events SET payload_json=".$failure($live-30)." WHERE id=1601;
        UPDATE messages SET metadata_json=".$pdo->quote($stamp($live-120))." WHERE id=49100");
    $snapshot=static fn()=>array_column(Manager3InboxSnapshot::read(static fn()=>2,null,true)['conversations'],null,'id');
    $wire=$snapshot()[491] ?? [];
    require_once dirname(__DIR__,2).'/services/Manager3FeedHealth.php';
    $delivery=Manager3FeedHealth::collect($pdo);
    preparedReplyCheck('Repeated supervisor snapshots retain only the review marker, with an independent aggregate',
        $delivery['delivery_checks']===1 && ($wire['delivery_check'] ?? false)===true
        && $wire['next_action']==='review' && $wire===$snapshot()[491]
        && !array_intersect_key($wire,array_flip(['fresh_question','latest_message_id','delivery_event','defer_until']))
        && !str_contains(json_encode($wire),'PRIVATE_ERROR'));
    $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json)
        VALUES(1603,491,'manager_reassigned','manager','{}')");
    preparedReplyCheck('A reassignment invalidates delivery evidence even after the owner changes back',
        empty($snapshot()[491]['delivery_check']));
    $seed(489,'working',2,'Подскажите стоимость');
    $again=$pdo->quote($stamp($now-$day-120));
    $laterFailure=$pdo->quote($stamp($now-$day,['channel'=>'max','project_key'=>'anytour','category'=>'suspended']));
    $pdo->mutate("UPDATE customer_channels SET channel='max' WHERE id=489;
        UPDATE conversations SET channel='max' WHERE id=489;
        UPDATE messages SET channel='max' WHERE conversation_id=489;
        INSERT INTO messages VALUES(48902,489,'inbound','customer','Один взрослый и двое подростков',
            '".$utc($now-$day-120)."','max',$again,'guest489','in48902');
        INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,actor_id,payload_json,created_at)
            VALUES(1604,489,'manager_message','manager',1,'{}','".$utc($now-2*$day)."'),
                  (1605,489,'manager_message_failed','manager',1,$laterFailure,'".$utc($now-$day)."');
        INSERT INTO manager_send_attempts(conversation_id,state,updated_at)
            VALUES(489,'confirmed','".$utc($now-2*$day)."'),(489,'rejected','".$utc($now-$day)."')");
    preparedReplyCheck('A previous answer cannot mask a failed response to the next genuine question',
        !empty($checks()[489]['delivery_check']) && !isset($read()[489]));
    $pdo->mutate("UPDATE manager_send_attempts SET updated_at='".$utc($now-10)."' WHERE state='confirmed' AND conversation_id=489");
    preparedReplyCheck('A newer provider confirmation vetoes review even before its message becomes visible',
        empty($checks()[489]['delivery_check']));
    $pdo->mutate("UPDATE manager_send_attempts SET updated_at='".$utc($now-2*$day)."' WHERE state='confirmed' AND conversation_id=489;
        DELETE FROM messages WHERE id=48902");
    preparedReplyCheck('A second failed manager message without another customer question is not a new wait',
        empty($checks()[489]['delivery_check']));
    $pdo->mutate("DELETE FROM manager_send_attempts WHERE conversation_id=489;
        DELETE FROM conversation_events WHERE conversation_id=489;
        DELETE FROM messages WHERE conversation_id=489;
        DELETE FROM conversations WHERE id=489;
        DELETE FROM customer_channels WHERE id=489");
    $pdo->mutate("DELETE FROM manager_send_attempts WHERE conversation_id IN (491,492);
        DELETE FROM conversation_events WHERE conversation_id BETWEEN 491 AND 499;
        DELETE FROM messages WHERE conversation_id BETWEEN 491 AND 499;
        DELETE FROM conversations WHERE id BETWEEN 491 AND 499;
        DELETE FROM customer_channels WHERE id BETWEEN 491 AND 499");
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') {
        // CAST(manager_id AS CHAR) inherits the connection collation. A mismatch
        // with messages.sender_id used to silently remove all team offers.
        $original=$pdo->query('SELECT @@session.collation_connection')->fetchColumn();
        try {
            foreach (['utf8mb4_general_ci','utf8mb4_unicode_ci'] as $collation) {
                $pdo->mutate("SET SESSION collation_connection='$collation'");
                $team=array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($now)),'idea','id');
                preparedReplyCheck('Team offer survives MySQL connection collation '.$collation,$team===$offers);
            }
        } finally {
            $pdo->mutate('SET SESSION collation_connection='.$pdo->quote($original));
        }
    }
    $package="✈️ Москва → Египет\n📅 12.01 на 🌙 7 ночей\n🌴 Test Bay 4*\n🛌 standard, 2 взрослых\n🍽 AI\n🔥 230\u{00a0}000 RUB";
    // Price today's send and one exactly seven days old. Neither warrants a card.
    $pdo->mutate("UPDATE messages SET text=".$pdo->quote($package)." WHERE id IN (40001,40201,40301,40401)");
    $projections=[];
    $collect=static function($rows,$work,$inputs,$values) use (&$projections): void { $projections+=$values; };
    $audited=Manager3IdeaFeed::page($pdo,2,'admin',$utc($now),1,$auditMeta,$collect);
    preparedReplyCheck('Off-list deliveries get separate values, with no new contact or price from an unverified send',
        array_column($audited,'idea','id')===$supervisor
        && !empty($projections[400]['priced']) && !empty($projections[402]['priced'])
        && $projections[400]['base_rub']===16100 && $projections[402]['base_rub']===16100
        && $projections[400]['value_rub']>$projections[402]['value_rub']
        && !isset($projections[403]['priced']) && !isset($projections[404]['priced'])
        && empty($projections[403]['contextual']) && empty($projections[404]['contextual']));
    // Both viewers must see exactly one internal check. An existing booking,
    // an open task or a later refusal always wins. The old price stays private.
    $customerAt=$now-7200;
    $managerAt=$now-3600;
    foreach ([401,403] as $cid) {
        $in=$cid*100+2;
        $boundary=[ManagerReplyQueueService::SEND_BOUNDARY=>['version'=>1,'customer_message_id'=>$in,'request_event_id'=>0]];
        $pdo->mutate("UPDATE messages SET text=".$pdo->quote($package)." WHERE id=".($in-1).";
            UPDATE conversations SET last_message_at='".$utc($managerAt)."' WHERE id=$cid;
            INSERT INTO messages VALUES
                ($in,$cid,'inbound','customer','Как купить этот тур?','".$utc($customerAt)."','telegram',"
                    .$pdo->quote($stamp($customerAt)).",'guest$cid','checkout$cid'),
                (".($in+1).",$cid,'outbound','manager','Отправлю ссылку на договор','".$utc($managerAt)."','telegram',"
                    .$pdo->quote($stamp($managerAt,$boundary)).",'1','reply$cid')");
    }
    $projections=[];
    $audit=Manager3IdeaFeed::page($pdo,2,'admin',$utc($now),1,$auditMeta,$collect);
    $check=[401=>['action'=>'check_booking','reason'=>'review','ghost'=>false,'sales_check'=>'checkout']];
    preparedReplyCheck('Only an unfinished sale appears for both viewers, with no price, turn or shortcut',
        $read()===$check && array_column($audit,'idea','id')===$check && empty($projections[401]['priced'])
        && $audit[0]['idea_next']==='review' && $audit[0]['turn']===null);
    $pdo->mutate("INSERT INTO lead_tasks VALUES(417,401,1,'open','".$utc($now+600)."')");
    preparedReplyCheck('An existing task still owns the next step',($read()[401]['action'] ?? '')==='task');
    $pdo->mutate("DELETE FROM lead_tasks WHERE id=417; UPDATE messages SET text='Не пишите мне' WHERE id=40102");
    preparedReplyCheck('Opt-out blocks the check for both viewers',$read()===[]
        && Manager3IdeaFeed::page($pdo,2,'admin',$utc($now))===[]);
    $pdo->mutate("DELETE FROM messages WHERE id IN (40102,40103,40302,40303);
        UPDATE conversations SET last_message_at='".$utc($now-$day)."' WHERE id=401;
        UPDATE conversations SET last_message_at='".$utc($now-2*$day)."' WHERE id=403");
    // This format names the inclusions, but has no airport, route or party.
    // The true total informs the projection only. Never grant a new contact.
    $short="Здравствуйте! ☀️\nМеня зовут Анна, менеджер турагентства AnyTour! 🌴\n"
        ."Мы получили ваш запрос на расчёт стоимости тура в выбранный отель и подготовили для вас актуальное предложение с учётом указанных параметров.\n"
        ."📅 12.01 на 7+1 ночей\n🌴 Test Bay 4*\n🔥 170\u{00a0}000 RUB\n"
        ."📅 14.01 на 7 ночей\n🌴 Test Resort 5*\n🔥 210 000 RUB\n"
        ."Подробнее здесь: https://example.invalid/77\n"
        ."✈️ В стоимость включено:  авиаперелёт, проживание, питание, трансфер, страховка.";
    $pdo->mutate("UPDATE messages SET text=".$pdo->quote($short)." WHERE id IN (40001,40101,40201,40301,40401)");
    $projections=[];
    $audit=Manager3IdeaFeed::page($pdo,2,'admin',$utc($now),1,$auditMeta,$collect);
    preparedReplyCheck('Verified flight-inclusive totals work outside the review window without new reminders',
        $audit===[] && $read()===[] && $projections[400]['base_rub']===11900 && $projections[402]['base_rub']===11900
        && !empty($projections[401]['priced']) && ($projections[401]['fit']??'unknown')==='unknown'
        && !isset($projections[403]['priced']) && !isset($projections[404]['priced']));
    $navTime=$now-$day-300;
    $nav=['type'=>'callback','is_bot'=>true];
    $pdo->mutate("UPDATE conversations SET channel='max' WHERE id=401;
        UPDATE customer_channels SET channel='max' WHERE id=401;
        UPDATE messages SET channel='max' WHERE conversation_id=401;
        INSERT INTO messages VALUES(40099,401,'inbound','customer','Кнопка','".$utc($navTime)."','max',"
        .$pdo->quote($stamp($navTime,$nav)).",'guest401','navigate')");
    $projections=[];
    $audit=Manager3IdeaFeed::page($pdo,2,'admin',$utc($now),1,$auditMeta,$collect);
    preparedReplyCheck('MAX can value a complete quote after a button and a real question without permitting contact',
        $audit===[] && $read()===[] && !empty($projections[401]['priced']) && $projections[401]['base_rub']===11900);
    $pdo->mutate("UPDATE messages SET text=".$pdo->quote($package)." WHERE id=40101");
    $projections=[];
    $audit=Manager3IdeaFeed::page($pdo,2,'admin',$utc($now),1,$auditMeta,$collect);
    preparedReplyCheck('Historical MAX navigation also blocks a routed review for the manager and supervisor',
        $audit===[] && $read()===[] && $projections[401]['base_rub']===16100);
    foreach ([['Кнопка',['type'=>'message','is_bot'=>true]],['Кнопка',$nav+['is_deleted'=>true]],['Не пишите мне',$nav]] as [$body,$meta]) {
        $pdo->mutate("UPDATE messages SET text=".$pdo->quote($body).",metadata_json=".$pdo->quote($stamp($navTime,$meta))." WHERE id=40099");
        $projections=[];
        Manager3IdeaFeed::page($pdo,2,'admin',$utc($now),1,$auditMeta,$collect);
        preparedReplyCheck('A bot message, deleted button or refusal cannot authorize a price',empty($projections[401]['priced']));
    }
    $pdo->mutate("DELETE FROM messages WHERE id=40099;
        UPDATE conversations SET channel='telegram' WHERE id=401;
        UPDATE customer_channels SET channel='telegram' WHERE id=401;
        UPDATE messages SET channel='telegram' WHERE conversation_id=401;
        UPDATE messages SET text=".$pdo->quote($short)." WHERE id=40101");
    $boundaryFor=static fn(int $id)=>$pdo->quote($stamp($now-$day,[ManagerReplyQueueService::SEND_BOUNDARY=>
        ['version'=>1,'customer_message_id'=>$id,'request_event_id'=>0]]));
    $pdo->mutate("UPDATE messages SET metadata_json=".$boundaryFor(40000)." WHERE id=40101");
    $projections=[];
    Manager3IdeaFeed::page($pdo,2,'admin',$utc($now),1,$auditMeta,$collect);
    preparedReplyCheck('A short quote for a different question cannot set the amount during the review window',
        empty($projections[401]['priced']));
    $pdo->mutate("UPDATE messages SET text=".$pdo->quote($package)." WHERE id=40101");
    $projections=[];
    Manager3IdeaFeed::page($pdo,2,'admin',$utc($now),1,$auditMeta,$collect);
    preparedReplyCheck('An explicit reply boundary for a different question also rejects a routed price',
        empty($projections[401]['priced']));
    $pdo->mutate("UPDATE messages SET metadata_json=".$boundaryFor(40100)." WHERE id=40101");
    $projections=[];
    $pdo->mutate("UPDATE messages SET text=".$pdo->quote($short."\nЦена за одного человека")." WHERE id=40001;
        UPDATE messages SET text=".$pdo->quote(str_replace('авиаперелёт, ','',$short))." WHERE id=40101;
        UPDATE messages SET text=".$pdo->quote(str_replace('170','от 170',$short))." WHERE id=40201");
    Manager3IdeaFeed::page($pdo,2,'admin',$utc($now),1,$auditMeta,$collect);
    preparedReplyCheck('Unit rate, missing flight and ambiguous total cannot price a short package',
        !isset($projections[400]['priced']) && !isset($projections[401]['priced']) && !isset($projections[402]['priced']));
    $pdo->mutate("UPDATE messages SET text=".$pdo->quote($package)." WHERE id IN (40001,40201,40301,40401);
        UPDATE messages SET text=".$pdo->quote($selection)." WHERE id=40101");
    $seed(405,'working',2,'Подберите тур на двоих',null,$package);
    $seed(406,'working',1,'Подберите тур на двоих',null,str_replace('230','110',$package));
    $seed(407,'working',2,'Подберите тур на двоих',null,str_replace('12.01','19.12',$package));
    $seed(408,'working',2,'Не пишите мне',null,$package);
    $direct=$read();
    $team=array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($now)),'idea','id');
    preparedReplyCheck('Review direct packages by expected commission, never quote private totals or revive expired trips',
        array_keys($direct)===[405,401,406] && $direct===$team &&
        $direct[405]===['action'=>'check_offer','reason'=>'review','ghost'=>false,'offer_at'=>gmdate('Y-m-d\TH:i:s\Z',$now-2*$day)]);
    require_once dirname(__DIR__,2).'/services/DialogueReviewReadService.php';
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN updated_at VARCHAR(19)");
    $family=str_repeat('a',32);
    $key=static fn()=>str_repeat('k',32);
    $reader=new DialogueReviewReadService($pdo,static fn()=>$now,$key);
    $inventory=$reader->inventory(2,$family);
    $cursor=$inventory['manager3_ideas']['start_cursor']??null;
    preparedReplyCheck('A current admin can explicitly request an Ideas audit without changing inventory order',
        is_string($cursor) && array_column($inventory['dialogues'],'dialogue_id')===array_map('strval',range(400,408)));
    $ideas=$reader->inventory(2,$family,['cursor'=>$cursor]);
    $byId=array_column($inventory['dialogues'],null,'dialogue_id');
    preparedReplyCheck('The audit returns only ordinary inventory fields in live admin order, never task or financial details',
        $ideas['dialogues']===[$byId[405],$byId[401],$byId[406]] && $ideas['coverage']['order']==='manager3_ideas'
        && $ideas['coverage']['positions']===[1,2,3] && !$ideas['coverage']['inventory_traversal_exhausted_within_id_fence']
        && !$ideas['has_more'] && $ideas['next_cursor']===null && !isset($ideas['manager3_ideas']));
    // The directory is a separate, signed, current-only read. An ordinary
    // grant must not expose the roster or turn a manager into the caller.
    $directoryStart=$inventory['manager3_views']['start_cursor']??null;
    preparedReplyCheck('Explicit personal review requires a separate cursor without revealing the roster',
        is_string($directoryStart) && !isset($inventory['manager3_views']['managers']));
    $directory=$reader->inventory(2,$family,['cursor'=>$directoryStart]);
    $managers=$directory['manager3_views']['managers']??[];
    preparedReplyCheck('Only current AnyTour managers are selectable without contacts or login',
        $directory['dialogues']===[] && !$directory['has_more'] && count($managers)===1
        && array_keys($managers[0])===['name','ideas_cursor','scope_cursor'] && $managers[0]['name']==='PRIVATE manager');
    $personal=$managers[0]['ideas_cursor'];
    $scope=$managers[0]['scope_cursor'];
    $mine=static fn(string $cursor,int $limit=50)=>$reader->inventory(2,$family,['cursor'=>$cursor,'limit'=>$limit]);
    $first=$mine($personal,2);
    $last=$mine($first['next_cursor'],2);
    preparedReplyCheck('Live personal review preserves manager ranks across read-only slices',
        $first['coverage']['order']==='manager3_view' && $first['coverage']['positions']===[1,2]
        && $first['coverage']['sections']===['active','active'] && $first['coverage']['sales_checks']===['','']
        && $last['coverage']['positions']===[3] && !$last['has_more']
        && [...$first['dialogues'],...$last['dialogues']]===$ideas['dialogues']);
    $pdo->mutate("UPDATE conversations SET manager_id=2 WHERE id=405");
    $filtered=$mine($personal);
    $outside=$mine($scope,4);
    $others=$mine($outside['next_cursor']);
    preparedReplyCheck('Manager inventory includes quiet eligible rows and excludes reassigned work in both lanes',
        $filtered['dialogues']===[$byId[401],$byId[406]] && $filtered['coverage']['positions']===[1,2]
        && $outside['coverage']['order']==='manager3_scope' && !$others['has_more']
        && array_column([...$outside['dialogues'],...$others['dialogues']],'dialogue_id')===['408','407','406','404','403','402','401','400']);
    preparedReplyCheck('Only the manager scope includes actual ranks and exclusion reasons',
        !isset($filtered['dialogues'][0]['idea_reason']) && count(array_column($outside['dialogues'],'idea_reason'))===4
        && array_column($outside['dialogues'],'idea_reason','dialogue_id')[406]==='active');
    $pdo->mutate("UPDATE conversations SET manager_id=1 WHERE id=405");
    // Historical imports carry calendar dates without a provider timestamp or UTC offset.
    foreach ([440=>[118,'Спасибо за подборку','{}'],441=>[99,'','{"attachments":[{"type":"audio"}]}'],
        442=>[83,'Кнопка','{"type":"callback"}'],443=>[65,'Есть ли в отеле детский бассейн?','{}']] as $cid=>[$days,$text,$meta]) {
        $seed($cid,'working',$days,'Подберите тур на двоих',null,$selection);
        $when=$utc($now-$days*$day+60);
        $pdo->mutate("UPDATE messages SET metadata_json='{}' WHERE conversation_id=$cid;
            UPDATE conversations SET last_message_at='$when' WHERE id=$cid;
            INSERT INTO messages VALUES(".($cid*100+2).",$cid,'inbound','customer',".$pdo->quote($text).",
                '$when','telegram',".$pdo->quote($meta).",'guest$cid','tail$cid')");
    }
    $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at)
        VALUES(442,442,'waiting_manager','customer','{}','".$utc($now-83*$day+120)."'),
              (443,443,'waiting_manager','customer','{}','".$utc($now-65*$day+120)."')");
    $legacy=Manager3IdeaFeed::page($pdo,2,'admin',$utc($now),1,$pageMeta);
    $audit=$reader->inventory(2,$family,['cursor'=>$cursor]);
    $review=['action'=>'review','reason'=>'review','ghost'=>false,'backlog'=>true,'unanswered'=>true];
    $backlog=array_column(array_slice($legacy,3),'idea','id');
    ksort($backlog);
    preparedReplyCheck('Legacy thanks, audio, callback and hotel question stay behind current offers and out of the active audit',
        ($pageMeta['backlog_total']??0)===4 && array_slice(array_column($legacy,'id'),0,3)===[405,401,406]
        && $backlog===array_fill(440,4,$review)
        && $audit['coverage']['positions']===[1,2,3] && $audit['dialogues']===$ideas['dialogues']);
    $recent=$utc($now-60);
    $pdo->mutate("UPDATE conversations SET last_message_at='$recent' WHERE id IN (440,443);
        INSERT INTO messages VALUES
            (44003,440,'inbound','customer','Можно ещё один вариант?','$recent','telegram','{}','guest440','new440'),
            (44303,443,'inbound','customer','Готовы бронировать!','$recent','telegram',".$pdo->quote($stamp($now-60)).",'guest443','new443');
        INSERT INTO lead_tasks VALUES(441,441,1,'open','".$utc($now+600)."');
        INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at)
            VALUES(444,442,'waiting_manager','customer','{}','$recent')");
    $live=array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($now),1,$pageMeta),null,'id');
    $audit=$reader->inventory(2,$family,['cursor'=>$cursor]);
    preparedReplyCheck('Current questions, handoff and due work revive legacy dialogues without inventing UTC waits',
        count($live)===7 && empty($pageMeta['backlog_total']) && $live[440]['idea_next']==='reply'
        && !isset($live[440]['idea']['since']) && !isset($live[442]['idea']['since'])
        && array_values(array_intersect(array_keys($live),[405,401,406,440]))===[405,401,406,440]
        && $live[441]['idea']['action']==='task' && $live[442]['idea_next']==='reply'
        && $live[443]['idea']['reason']==='booking' && $live[443]['turn']===44303
        && array_column($audit['dialogues'],'dialogue_id')===array_map('strval',array_keys(array_filter($live,
            static fn($r)=>in_array($r['idea_lane']??'', ['sale','both'],true)))));
    $pdo->mutate("UPDATE messages SET metadata_json=".$pdo->quote($stamp($now-118*$day+60))." WHERE id=44002;
        UPDATE messages SET metadata_json=".$pdo->quote($stamp($now-83*$day-120))." WHERE id=44200");
    $mixed=array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($now),1,$pageMeta),null,'id');
    preparedReplyCheck('An earlier stamped turn cannot date a new calendar-only question or handoff',
        empty($pageMeta['backlog_total']) && $mixed[440]['turn']===44003 && $mixed[442]['turn']===null
        && !isset($mixed[440]['idea']['since']) && !isset($mixed[442]['idea']['since']));
    $pdo->mutate("UPDATE conversations SET closed_at='2026-12-20 09:00:00' WHERE id BETWEEN 440 AND 443");
    $rejected=static function(callable $read):bool {
        try { $read(); } catch (DialogueReviewReadException $e) { return in_array($e->reason,['stale_cursor','forbidden'],true); }
        return false;
    };
    $history=new DialogueReviewReadService($pdo,static fn()=>$now,$key,null,true);
    $future=new DialogueReviewReadService($pdo,static fn()=>$now+DialogueReviewReadService::CURSOR_TTL+1,$key);
    preparedReplyCheck('The audit is scoped to the current grant and signed cursor lifetime',
        $rejected(fn()=>$reader->inventory(2,str_repeat('b',32),['cursor'=>$cursor]))
        && $rejected(fn()=>$reader->inventory(1,$family,['cursor'=>$cursor]))
        && $rejected(fn()=>$history->inventory(2,$family,['cursor'=>$cursor]))
        && $rejected(fn()=>$future->inventory(2,$family,['cursor'=>$cursor])));
    foreach ([$directoryStart,$personal,$scope] as $privateCursor) {
        preparedReplyCheck('Personal inventory rejects other connections, actors, modes, cursors and expired reads',
            $rejected(fn()=>$reader->inventory(2,str_repeat('b',32),['cursor'=>$privateCursor]))
            && $rejected(fn()=>$reader->inventory(1,$family,['cursor'=>$privateCursor]))
            && $rejected(fn()=>$history->inventory(2,$family,['cursor'=>$privateCursor]))
            && $rejected(fn()=>$future->inventory(2,$family,['cursor'=>$privateCursor]))
            && $rejected(fn()=>$mine('m3.'.substr($privateCursor,3))));
    }
    $pdo->mutate("UPDATE managers SET is_active=0 WHERE id=1");
    preparedReplyCheck('A disabled manager vanishes and existing personal cursors stop working',
        !$mine($directoryStart)['manager3_views']['managers']
        && $rejected(fn()=>$mine($personal)) && $rejected(fn()=>$mine($scope)));
    $pdo->mutate("UPDATE managers SET is_active=1 WHERE id=1");
    $turns=0;
    $during=new DialogueReviewReadService($pdo,static fn()=>$now,
        static function()use(&$turns,$pdo,$key) {
            if (++$turns===2) $pdo->mutate("DELETE FROM manager_projects WHERE manager_id=1");
            return $key();
        });
    $closed=false;
    try { $during->inventory(2,$family,['cursor'=>$personal]); }
    catch (DialogueReviewReadException $e) { $closed=in_array($e->reason,['source_changed','permission_changed'],true); }
    $pdo->mutate("INSERT INTO manager_projects VALUES(1,1)");
    preparedReplyCheck('Manager project loss after the private read withholds the entire page',$closed && !$pdo->inTransaction());
    $seed(1,'working',1,'Подберите тур на двоих',null,str_replace('230','550',$package));
    $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,metadata_json)
        VALUES(102,1,'inbound','customer','Можно оплатить?','telegram',".$pdo->quote($stamp($now-5)).")");
    $preceding=array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($now)),'id');
    $partial=$reader->inventory(2,$family,['cursor'=>$cursor,'limit'=>2]);
    preparedReplyCheck('An excluded subject cannot supply a forecast or take a sales position',
        $preceding===[405,401,406,1] && $partial['coverage']['positions']===[1,2]
        && $partial['dialogues']===[$byId[405],$byId[401]]);
    $pdo->mutate("UPDATE conversations SET closed_at='2026-12-20 09:00:00' WHERE id=1");
    foreach(range(421,431) as $cid) $seed($cid,'working',1,'Подберите тур на двоих',null,$package);
    // A lower ID would win an otherwise exact tie. Make its response slower.
    $pdo->mutate("UPDATE messages SET metadata_json=".$pdo->quote($stamp($now-$day-6*3600))." WHERE id=42100");
    $ordered=array_map('strval',array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($now)),'id'));
    $ten=$reader->inventory(2,$family,['cursor'=>$cursor,'limit'=>50]);
    preparedReplyCheck('Repeated reads recompute live order and stop at ten even with a larger inventory limit',
        count($ordered)>10 && array_search('422',$ordered,true)<array_search('421',$ordered,true)
        && $ten['coverage']['positions']===range(1,10)
        && array_column($ten['dialogues'],'dialogue_id')===array_slice($ordered,0,10));
    $ownerOrder=array_map('strval',array_column(Manager3IdeaFeed::page($pdo,1,'manager',$utc($now)),'id'));
    $personalPage=$mine($personal);
    preparedReplyCheck('Personal panel checks below the first ten with no widening of the ordinary admin sample',
        count($ownerOrder)>10 && array_column($personalPage['dialogues'],'dialogue_id')===$ownerOrder
        && $personalPage['coverage']['positions']===range(1,count($ownerOrder))
        && !$personalPage['has_more'] && $personalPage['next_cursor']===null);
    $pdo->mutate("UPDATE conversations SET closed_at='2026-12-20 09:00:00' WHERE id BETWEEN 421 AND 431");
    $pdo->mutate("UPDATE conversations SET closed_at='2026-12-20 09:00:00' WHERE id BETWEEN 405 AND 408");
    $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,metadata_json)
        VALUES(40102,401,'inbound','customer','Можно оплатить?','telegram',".$pdo->quote($stamp($now-5)).")");
    preparedReplyCheck('A new question immediately replaces the review without duplicating a selection',
        !isset($read()[401]['offer_at']) && isset($read()[401]));
    $pdo->mutate("UPDATE conversations SET closed_at='2026-12-20 09:00:00' WHERE id BETWEEN 400 AND 404");
    // Same price, age and manager. Reverse the IDs to catch a fallback to receipt time.
    $ask='Подберите тур в Египет с 25.12 на 7 ночей';
    $soon=str_replace('12.01','25.12',$package);
    $seed(409,'working',1,$ask,null,str_replace(['Египет','230'],['Турция','800'],$soon));
    $seed(410,'working',1,str_replace('25.12','25.06',$ask),null,str_replace('25.12','25.06',$soon));
    $seed(411,'working',1,$ask,null,str_replace('7 ночей','5 ночей',$soon));
    $seed(412,'working',1,$ask,null,$soon);
    $fit=$read();
    $audit=$reader->inventory(2,$family,['cursor'=>$cursor]);
    preparedReplyCheck('Both matching weeks precede the wrong duration, nearer match first and wrong country last',
        array_keys($fit)===[412,410,411,409] && $fit===$read()
        && array_column($audit['dialogues'],'dialogue_id')===['412','410','411','409']
        && array_keys($fit[412])===['action','reason','ghost','offer_at']);
    $wrongDuration=str_replace('7 ночей','5 ночей',$soon);
    $pdo->mutate("UPDATE messages SET text=".$pdo->quote(str_replace('230','900',$wrongDuration))." WHERE id=41101");
    preparedReplyCheck('Even an expensive short alternative cannot lift a seven-night request above a matching week',
        str_contains($wrongDuration,'230') && $read()===$fit
        && array_column($reader->inventory(2,$family,['cursor'=>$cursor])['dialogues'],'dialogue_id')
            ===['412','410','411','409']);
    $pdo->mutate("UPDATE messages SET text=".$pdo->quote($wrongDuration)." WHERE id=41101");
    $offers=$reader->inventory(2,$family)['manager3_offers']['start_cursor'];
    $pageCursor=$offers;$reviews=[];$passes=0;
    do{
        $page=$reader->inventory(2,$family,['cursor'=>$pageCursor,'limit'=>2]);
        $pageCursor=$page['next_cursor'];
        preparedReplyCheck('A separate offer review page respects the requested bound and live grant',
            $page['coverage']['order']==='manager3_offers' && $page['returned']<=2
            && $page['has_more']===($pageCursor!==null) && !$page['coverage']['transcripts_returned']
            && !isset($page['manager3_offers']) && !isset($page['manager3_ideas']) && $page['external_fetches']===0);
        foreach($page['dialogues']as$row){
            $check=$row['offer_review'];$id=$row['dialogue_id'];
            preparedReplyCheck('Offer review is a fixed text-free projection, distinct from private scoring',
                !isset($reviews[$id]) && count($check)===6 && isset($check['before'],$check['after'],
                    $check['prior_before'],$check['prior_after'],$check['evidence']) && $check['reason']==='compared'
                && !isset($row['external_user_id']) && !isset($row['value_rub']) && !isset($row['text']));
            $reviews[$id]=$check['after'];
        }
        if(++$passes>10)throw new RuntimeException('offer_cursor_loop');
    }while($pageCursor!==null);
    preparedReplyCheck('Offer review is in ID order, matches conditions on one variant and respects earlier fences',
        $reviews===[409=>'mismatch',410=>'match',411=>'partial',412=>'match'] && $passes>=2
        && $reader->inventory(2,$family,['cursor'=>$inventory['manager3_offers']['start_cursor']])['dialogues']===[]
        && $rejected(fn()=>$history->inventory(2,$family,['cursor'=>$offers]))
        && $rejected(fn()=>$future->inventory(2,$family,['cursor'=>$offers]))
        && $rejected(fn()=>$reader->inventory(1,$family,['cursor'=>$offers])));
    $pdo->mutate("UPDATE messages SET text='Понял, спасибо' WHERE id=40901");
    $gap=$reader->inventory(2,$family,['cursor'=>$offers,'limit'=>1]);
    preparedReplyCheck('An empty page without a selection still advances to the next eligible dialogue',
        $gap['dialogues']===[] && $gap['has_more'] && $gap['next_cursor']!==null
        && array_column($reader->inventory(2,$family,['cursor'=>$gap['next_cursor'],'limit'=>1])['dialogues'],'dialogue_id')===['410']);
    $pdo->mutate("UPDATE messages SET text=".$pdo->quote(str_replace(['Египет','230'],['Турция','800'],$soon))." WHERE id=40901");
    $calls=0;
    $moved=new DialogueReviewReadService($pdo,static fn()=>$now,static function()use(&$calls,$pdo,$key){
        if(++$calls===2)$pdo->mutate("UPDATE conversations SET manager_id=2 WHERE id=409");
        return $key();
    });
    $blocked=false;
    try { $moved->inventory(2,$family,['cursor'=>$offers]); }
    catch(DialogueReviewReadException $e){ $blocked=$e->reason==='source_changed'; }
    $pdo->mutate("UPDATE conversations SET manager_id=1 WHERE id=409");
    preparedReplyCheck('A late reassignment blocks the entire private response',
        $blocked && !$pdo->inTransaction() && $pdo->cacheWrites===0 && $pdo->sourceWriteAttempts===0);
    $pdo->mutate("UPDATE conversations SET closed_at='2026-12-20 09:00:00' WHERE id BETWEEN 409 AND 412");
    // A viable short window informs the forecast and stage without
    // displacing a higher value. A mismatch cannot borrow the window.
    $near=str_replace(['12.01','230'],['23.12','110'],$package);
    $seed(413,'working',1,'Подберите тур в Египет с 23.12 на 7 ночей',null,$near);
    $seed(414,'working',1,'Подберите тур в Египет с 12.01 на 7 ночей',null,$package);
    $seed(415,'working',1,'Подберите тур в Турцию с 23.12 на 7 ночей',null,$near);
    $seed(416,'working',1,'Подберите тур в Египет с 21.12 на 7 ночей',null,$near);
    $urgentOffers=$read();
    $orderedOffers=array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($now)),null,'id');
    preparedReplyCheck('A higher forecast outranks a short window and only a compatible route receives that stage',
        array_keys($urgentOffers)===[414,413,416,415] && isset($urgentOffers[413]['offer_at'])
        && $urgentOffers===array_column($orderedOffers,'idea','id')
        && $orderedOffers[414]['sort'][0]<$orderedOffers[413]['sort'][0]
        && $orderedOffers[413]['sort'][1]===5 && $orderedOffers[414]['sort'][1]===8
        && $orderedOffers[415]['sort'][1]===8 && $orderedOffers[416]['sort'][1]===8);
    $pdo->mutate("UPDATE messages SET text=".$pdo->quote(str_replace('230','110',$package))." WHERE id=41401");
    preparedReplyCheck('With equal totals the nearby viable option leads in both views',
        array_keys($read())===[413,414,416,415]
        && array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($now)),'id')===[413,414,416,415]);
    // Keep an independent check even when fifty more valuable sales fill the first screen.
    (static function()use($seed,$pdo,$near,$package,$utc,$now) {
        foreach (range(950,999) as $cid) $seed($cid,'working',1,'Подберите тур в Египет с 12.01 на 7 ночей',null,$package);
        $seed(940,'working',7,'Хочу посмотреть тур',null,str_replace('23.12','22.12',$near));
        $seed(941,'working',7,'Подберите тур в Египет с 28.12 на 7 ночей',null,$near);
        $seed(942,'working',7,'Подберите тур в Египет на 9 ночей',null,$near);
        $seed(943,'working',14,'Подберите тур в Египет с 21.12 на 9 ночей',null,$near);
        $seed(944,'working',1,'Египет с 22.12',null,str_replace(['Москва →','12.01'],['из Москвы →','29.01'],$package));
        $seed(945,'working',1,'Подберите тур в Египет с 22.12 на 7 ночей. Бюджет до 170 тыс.',null,$near);
        $seed(946,'working',2,'Хочу посмотреть тур',null,$near."\n\n".$package);
        $seed(947,'working',1,'Не пишите мне',null,$near);
        $seed(948,'working',1,'Подберите тур в Египет с 22.12 на 7 ночей',null,$near);
        $pdo->mutate("UPDATE messages SET external_message_id='' WHERE id=94801");
        $read=static fn(int $actor,string $feed,int $at)=>array_column(Manager3IdeaFeed::page(
            $pdo,$actor,$actor===1?'manager':'admin',$utc($at),feed:$feed),null,'id');
        $team=$read(2,'sale',$now);
        foreach ([1,2] as $actor) {
            $sales=$read($actor,'sale',$now);
            $urgent=$read($actor,'urgent',$now);
            preparedReplyCheck('An internal check survives a low commercial rank and a repeated read '.$actor,
                array_column($sales,'sort')===array_column($team,'sort') && array_search(413,array_keys($sales),true)>=50
                && array_keys($urgent)===array_keys(array_intersect_key($sales,array_flip([413,415,416,940,944,945])))
                && $urgent===$read($actor,'urgent',$now) && ($urgent[413]['offer_review_reason']??null)==='requested'
                && ($urgent[940]['offer_review_reason']??null)==='quoted' && ($urgent[944]['idea']['sales_check']??null)==='date');
            foreach ([415,416,944,945] as $id) preparedReplyCheck('Only the requested window can escalate a mismatch '.$id,
                ($urgent[$id]['offer_review_reason']??null)==='mismatch_soon');
            foreach ($urgent as $id=>$review) preparedReplyCheck('No contact shortcut for an urgent private check '.$id,
                $review===$sales[$id] && $review['idea_lane']==='both' && $review['idea_next']==='review'
                && !$review['idea']['ghost'] && $review['turn']===null && !isset($review['review_key']));
            preparedReplyCheck('Only current conflicts are labelled, with no urgency borrowed from the wrong package',
                ($sales[941]['offer_review_reason']??null)==='mismatch' && ($sales[942]['offer_review_reason']??null)==='mismatch'
                && !isset($sales[943]) && !isset($sales[946]['offer_review_reason'])
                && !isset($sales[947]['offer_review_reason']) && !isset($sales[948]['offer_review_reason']));
        }
        $midnight=strtotime('2026-12-22 00:00:00 Europe/Moscow');
        preparedReplyCheck('A quoted departure stops at Moscow midnight without resetting the customer clock',
            isset($read(2,'urgent',$midnight-1)[940]) && !isset($read(2,'urgent',$midnight)[940]));
        $pdo->mutate("UPDATE conversations SET closed_at='2026-12-20 09:00:00' WHERE id BETWEEN 940 AND 999");
    })();
    $pdo->mutate("UPDATE conversations SET closed_at='2026-12-20 09:00:00' WHERE id BETWEEN 413 AND 416");
    foreach ([7=>2,8=>3,21=>3,22=>7,60=>7,61=>14] as $left=>$gap) {
        $date = gmdate('d.m.Y',$now+$left*$day);
        $seed(200+$left,'waiting_customer',$gap,'Вылет '.$date,$date);
    }
    preparedReplyCheck('Ideas uses elapsed days for contact, calendar days for departure and closest departure first',
        !$read(-1) && array_keys($read())===[207,208,221,222,260,261] && $read()[221]['reason']==='near_departure'
        && $read()[222]['reason']==='later_departure' && !isset($read(7*$day)[207]));
    $seed(270,'won',8,'Спасибо');
    $booking(270,"Возвращение 18.12.2026");
    $seed(271,'follow_up',7,'Напишите мне о турах на НГ',null,'Туров на НГ пока нет, напишу позже');
    $seed(272,'working',30,'Интересуют туры по РБ');
    $seed(273,'won',60,'Спасибо');
    $booking(273,"Раннее бронирование\nВозвращение 10.11.2026");
    $seed(274,'won',2,'Спасибо',null,'Как вы отдохнули?');
    $booking(274,"Возвращение 18.12.2026");
    $seed(275,'working',38,'Напомните о турах на Новый год',null,'Напоминаю о турах на Новый год');
    $seed(276,'working',38,'Интересуют туры по РБ, но больше не пишите');
    $seed(277,'working',40,'Интересуют туры по РБ');
    $pdo->mutate("INSERT INTO manager_send_attempts(conversation_id,state) VALUES(277,'processing')");
    $ideas = $read();
    preparedReplyCheck('Ideas interleaves once per dialogue, suppressing a prior reminder, refusal and pending send',
        array_keys($ideas)===[207,208,221,270,222,260,261,271,273,272]
        && $ideas[270]===['action'=>'ask_review','reason'=>'returned','ghost'=>false,'day'=>'2026-12-18']
        && $ideas[271]['action']==='new_year' && $ideas[272]['reason']==='early_interest' && $ideas[273]['reason']==='past_early');
    preparedReplyCheck('Ideas asks about a return on Moscow days two and three only and respects seasonal windows',
        !isset($read(-43201)[270]) && isset($read(-43200)[270]) && isset($read(129599)[270])
        && !isset($read(129600)[270]) && !isset($read(-1)[271]) && !isset($read(-1)[272]) && !isset($read(11*$day)[271]));
    $pdo->mutate("INSERT INTO messages VALUES
        (30000,207,'inbound','customer','Готовы бронировать!','".$utc($now)."','telegram',".$pdo->quote($stamp($now)).",'guest207','in'),
        (30001,208,'outbound','manager','Сверяю цену','".$utc($now)."','telegram',".$pdo->quote($stamp($now,[ManagerReplyQueueService::SEND_BOUNDARY=>
            ['version'=>1,'customer_message_id'=>20800,'request_event_id'=>0]])).",'1','out');
        INSERT INTO lead_tasks VALUES(900,272,1,'open','".$utc($now+600)."')");
    $ideas = $read();
    preparedReplyCheck('Ideas replaces follow-ups on new input, schedule or contact and rechecks the shortening interval',
        array_key_first($ideas)===207 && $ideas[207]['reason']==='booking' && !isset($ideas[208])
        && $ideas[272]['action']==='task' && !isset($read(2*$day-1)[208]) && $read(2*$day)[208]['action']==='reprice'
        && $pdo->sourceWriteAttempts===0 && $pdo->cacheWrites===0);
})();

(static function(): void {
    $pdo = preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN lead_outcome VARCHAR(32);
        ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40)");
    $now = time();
    $stamp = static fn(int $age) => $pdo->quote(json_encode(ConversationRecordClock::stamp([], $now-$age)));
    $read = static fn(int $page) => Manager3InboxSnapshot::read(static fn():int=>1,null,true,$page);
    $people=$messages=$scores=[];
    foreach (range(201,300) as $id) {
        $people[]="($id,10,'anytour',0,'telegram','manager',1,'2020-01-01 10:00:00','2020-01-01 10:01:00')";
        $messages[]="($id,$id,'inbound','customer','Подберите тур','telegram',".$stamp(360).")";
        $scores[]="($id,$id,$now,1,85,'normal','specific')";
    }
    $pdo->mutate("UPDATE messages SET metadata_json=".$stamp(7200)." WHERE id=2;
        INSERT INTO conversations(id,customer_id,project_key,source_id,channel,status,manager_id,started_at,last_message_at)
        VALUES ".implode(',',$people).";
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,metadata_json) VALUES ".implode(',',$messages).";
        INSERT INTO sol_dialogue_assessments VALUES ".implode(',',$scores));
    $first=$read(1);
    $last=$read(2);
    $all=array_merge($first['conversations'],$last['conversations']);
    preparedReplyCheck('A two-hour wait stays reachable without displacing profitable sales across pages',
        $first['ideas_total']===101 && $first['ideas_pages']===2 && count($first['conversations'])===100
        && count($last['conversations'])===1 && $last['ideas_page']===2 && $last===$read(3)
        && array_column($all,'id')===[...range(201,300),101] && $all[100]['idea']['long_wait']
        && $all[100]['idea']['baseline'] && $all[100]['idea_lane']==='both' && count(array_filter($all,static fn($r)=>!empty($r['idea']['profit'])))===100);
    require_once dirname(__DIR__,2).'/services/Manager3ForecastObservations.php';
    require_once dirname(__DIR__,2).'/services/Manager3FeedHealth.php';
    $health=Manager3FeedHealth::collect($pdo);
    preparedReplyCheck('Live audit reconciles every page against the independent reply queue without private data',
        $health===['ok'=>true,'open'=>101,'eligible'=>101,'forecasted'=>101,'baseline'=>1,'missing_forecast'=>0,
            'pending'=>101,'covered_pending'=>101,'active'=>101,'deferred'=>0,'excluded'=>0,'assigned_pending'=>101,'owner_missing'=>0,'missing'=>0,'duplicates'=>0,'pages'=>2,
            'contextual'=>1,'aged'=>0,'backlog'=>0,'pending_backlog'=>0,'offer_reviews'=>0,
            'top_replies'=>10,'top_bookings'=>0,'top_urgent'=>0,'top_tasks'=>0,'top_offers'=>0,
            'top_other'=>0,'top_old_waits'=>0,'top_under_day'=>10,
            'priced_reviews'=>0,'top_priced_offers'=>0,'top_requests'=>10,
            'departure_estimates'=>0,'fit_matches'=>0,'fit_partial'=>0,'fit_mismatches'=>0,
            'top_departures'=>0,'top_fit_checked'=>0,'top_individual'=>10,'delivery_checks'=>0,
            'sales_total'=>101,'sales_top50'=>50,'sales_after50'=>51,'sales_above_floor'=>0,
            'sales_unlisted'=>0,'sales_unlisted_handoff'=>0,'sales_outside_booking'=>0,'sales_outside_soon'=>0,'sales_order_errors'=>0,
            'recent14_open'=>101,'recent14_eligible'=>101,'recent14_forecasted'=>101,
            'recent14_individual'=>101,'recent14_behavioural'=>0,'recent14_general'=>0,
            'recent14_missing'=>0,'recent14_valued'=>0,'recent14_departures'=>0,
            'recent14_compared'=>0,'recent14_customers'=>101,'recent14_customer_individual'=>101,
            'recent14_answered'=>0,'recent14_answered_individual'=>0,'recent14_pending'=>101,
            'recent14_pending_individual'=>101,'unknown_activity_clock'=>0,
            'recent14_general_no_input'=>0,'recent14_general_clock'=>0,'recent14_general_blocked'=>0,
            'recent14_general_receipt'=>0,'recent14_general_profile'=>0,'recent14_general_other'=>0,'recent14_history_only'=>0,
            'all_individual'=>101,'all_general'=>0,'all_behavioural'=>0,'all_history_only'=>0,
            'all_general_no_input'=>0,'all_general_clock'=>0,'all_general_blocked'=>0,
            'all_general_receipt'=>0,'all_general_profile'=>0,'all_general_other'=>0,
            'offers_total'=>0,'offers_compared'=>0,'offers_no_options'=>0,'offers_no_request'=>0,
            'offers_changed'=>0,'offers_expired'=>0,'offers_unverified'=>0,'offer_scan_failed'=>0,
            'recent14_offers_detected'=>0,'top_offers_detected'=>0,'offers_prior_only'=>0,
            'recent14_prior_only'=>0,'offers_date_changed'=>0,
            'offers_gap_history_window'=>0,'offers_gap_scope'=>0,'offers_gap_receipt'=>0,'offers_gap_clock'=>0,
            'offers_gap_delivery'=>0,'offers_gap_cards'=>0,'offers_gap_request_context'=>0,
            'offers_gap_reply_context'=>0,'offers_gap_form'=>0,'offers_gap_other'=>0]);
    $pdo->mutate("UPDATE conversations SET status='ai' WHERE id=300");
    $pdo->beforeIdeaCandidates=static function(PreparedReplyPdo $db): void {
        $db->mutate("UPDATE conversations SET status='manager' WHERE id=300");
    };
    preparedReplyCheck('A live handoff between inventory and page is counted in a fresh complete audit',
        Manager3FeedHealth::collect($pdo)===$health && $pdo->beforeIdeaCandidates===null);
    $pdo->beforeIdeaCandidates=static function(PreparedReplyPdo $db): void {
        $db->mutate("UPDATE conversations SET status='ai' WHERE id=300");
        $db->beforeIdeaCandidates=static function(PreparedReplyPdo $again): void {
            $again->mutate("UPDATE conversations SET status='manager' WHERE id=300");
        };
    };
    $churn=Manager3FeedHealth::collect($pdo);
    preparedReplyCheck('A second change during reconciliation remains visible as a failed audit',
        !$churn['ok'] && $pdo->beforeIdeaCandidates===null && $churn['open']===100);
    $counts=Manager3ForecastObservations::coverage($pdo,$now);
    preparedReplyCheck('Read-only audit also counts unprofiled leads without storing observations',
        $counts['manager']===['open'=>101,'restricted'=>0,'support'=>0,'saved'=>0,'sol'=>100,'baseline'=>1,'without_forecast'=>0]
        && $counts['waiting_manager']['open']===0);
    $pdo->mutate("UPDATE messages SET text='В аэропорту нас не встретили' WHERE id=2;
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,metadata_json) VALUES
        (301,101,'inbound','customer','Спасибо','telegram',".$stamp(50)."),
        (302,101,'inbound','customer','👍','telegram',".$stamp(20).")");
    $urgent=array_column($read(1)['conversations'],null,'id')[101];
    preparedReplyCheck('Repeated thanks keep a prior travel incident without enabling a stale shortcut',
        $urgent['id']===101 && $urgent['idea_lane']==='urgent' && $urgent['idea']['reason']==='urgent' && $urgent['last_preview_text']==='В аэропорту нас не встретили'
        && !isset($urgent['fresh_question']) && !isset($urgent['defer_version']) && !isset($urgent['latest_message_id']));
    $pdo->mutate("UPDATE messages SET text='Больше не пишите' WHERE id=2");
    preparedReplyCheck('Thanks cannot override an earlier unanswered contact refusal', $read(1)['ideas_total']===100);
    $pdo->mutate("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=300");
    $counts=Manager3ForecastObservations::coverage($pdo,$now);
    preparedReplyCheck('Coverage audit separates contact refusals and requests awaiting a manager',
        $counts['manager']['restricted']===1 && $counts['manager']['sol']===99
        && $counts['waiting_manager']['open']===1 && $counts['waiting_manager']['sol']===1);
    $health=Manager3FeedHealth::collect($pdo);
    preparedReplyCheck('Live audit counts the refusal separately and includes the unassigned lead',
        $health['ok'] && $health['eligible']===100 && $health['forecasted']===100 && $health['covered_pending']===100
        && $health['excluded']===1 && $health['pending']===101 && $health['pages']===1);
    $pdo->mutate("UPDATE managers SET is_active=0 WHERE id=1");
    $health=Manager3FeedHealth::collect($pdo);
    preparedReplyCheck('Admin coverage cannot conceal a missing personal queue',
        !$health['ok'] && $health['assigned_pending']===99 && $health['owner_missing']===99 && $health['missing']===0);
    $pdo->mutate("UPDATE managers SET is_active=1 WHERE id=1;
        UPDATE conversations SET customer_id=99999 WHERE id=300");
    $health=Manager3FeedHealth::collect($pdo);
    preparedReplyCheck('Live audit detects a pending lead lost to a broken join',
        !$health['ok'] && $health['missing']===1 && $health['missing_forecast']===1 && $health['eligible']===100
        && $health['covered_pending']===99 && $pdo->sourceWriteAttempts===0 && $pdo->cacheWrites===0);
})();

(static function(): void {
    $pdo=preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN lead_outcome VARCHAR(32);
        ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40)");
    $now=time();
    $stamp=static fn(int $age)=>$pdo->quote(json_encode(ConversationRecordClock::stamp([],$now-$age)));
    $pdo->mutate("UPDATE messages SET metadata_json=".$stamp(100)." WHERE id=2;
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,metadata_json,channel) VALUES
        (3,101,'inbound','customer','Что нам делать?',".$stamp(60).",'telegram')");
    $read=static fn()=>Manager3InboxSnapshot::read(static fn():int=>1,null,true)['conversations'][0] ?? [];
    foreach ([
        ['Трансфер не приехал','Что нам делать?','urgent'],
        ['Нас не заселяют','Мы на ресепшене','urgent'],
        ['Готовы бронировать','Можно картой?','booking'],
        ['Готовы бронировать','Мы в аэропорту','waiting'],
        ['Нас не заселяют','Можно картой?','waiting'],
        ['Готовы бронировать','Всё уже решили','waiting'],
    ] as $i=>[$start,$end,$reason]) {
        $pdo->mutate('UPDATE messages SET text='.$pdo->quote($start).' WHERE id=2;
            UPDATE messages SET text='.$pdo->quote($end).' WHERE id=3');
        $item=$read();
        preparedReplyCheck("Ideas follows compatible clarifications while preserving the newest question $i",
            ($item['idea']['reason'] ?? '')===$reason && $item['last_preview_text']===$end
            && $item['idea']['since']===gmdate('Y-m-d\TH:i:s\Z',$now-100)
            && ($reason!=='urgent' || (!isset($item['defer_version']) && !isset($item['idea']['baseline']))));
    }
    $pdo->mutate("UPDATE messages SET text='Нас не заселяют' WHERE id=2;
        UPDATE messages SET text='Что нам делать?' WHERE id=3;
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,metadata_json,channel) VALUES
        (4,101,'inbound','customer','Спасибо',".$stamp(20).",'telegram')");
    $item=$read();
    preparedReplyCheck('Thanks after clarification keep support and show the latest question without a stale shortcut',
        ($item['idea']['reason'] ?? '')==='urgent' && $item['last_preview_text']==='Что нам делать?' && !isset($item['defer_version']));
})();

(static function(): void {
    $pdo=preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN lead_outcome VARCHAR(32);
        ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40);
        INSERT INTO customer_channels VALUES(17,10,'anytour','telegram','PRIVATE_PROVIDER_ID');
        UPDATE conversations SET customer_channel_id=17 WHERE id=101;
        INSERT INTO conversations(id,customer_id,customer_channel_id,project_key,source_id,channel,status,manager_id,started_at,last_message_at)
        VALUES(102,10,17,'anytour',0,'telegram','waiting_manager',NULL,'2026-10-19 10:00:00','2026-10-19 10:01:00'),
              (103,10,17,'anytour',0,'telegram','waiting_manager',NULL,'2026-10-19 10:00:00','2026-10-19 10:01:00');
        INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at)
        VALUES(1,102,'waiting_manager','customer','{}','2026-10-19 10:03:00'),
              (2,103,'waiting_manager','customer','{}','2026-10-19 10:03:00'),
              (3,103,'manager_reply_queue','manager','{\"current\":{\"through_request_event_id\":2,\"operation_id\":\"done\"}}','2026-10-19 10:04:00')");
    // 101 needs a reply to a later message. 103 was resolved without sending.
    // 104 is outside Manager3. Neither queue is a subset of the other.
    $health=Manager3FeedHealth::collect($pdo,[102,103,104]);
    preparedReplyCheck('First-response monitoring and assignment status reconcile by ID with the live reply queue',
        $health['ok'] && $health['pending']===2 && $health['covered_pending']===2
        && $health['first_total']===3 && $health['first_queued']===1 && $health['first_manual']===1
        && $health['first_outside']===1 && $health['first_shown']===1 && !$health['first_unexplained']
        && $health['unassigned_total']===2 && $health['unassigned_queued']===1 && $health['unassigned_manual']===1
        && $health['unassigned_shown']===1 && !$health['unassigned_outside'] && !$health['unassigned_unexplained']);
    $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at)
        VALUES(4,103,'waiting_manager','customer','{}','2026-10-19 10:05:00'),
              (5,102,'manager_message_failed','manager','{\"category\":\"suspended\"}','2026-10-19 10:05:00')");
    $health=Manager3FeedHealth::collect($pdo,[103]);
    preparedReplyCheck('A new handoff supersedes manual completion and a suspension remains separate',
        $health['ok'] && $health['first_queued']===1 && $health['first_shown']===1 && $health['unassigned_manual']===0
        && $health['unassigned_suspended']===1 && $health['unassigned_queued']===1 && $health['unassigned_shown']===1);
    $pdo->mutate("UPDATE conversations SET closed_at='2026-10-19 10:07:00' WHERE id=103");
    $health=Manager3FeedHealth::collect($pdo,[]);
    preparedReplyCheck('An inconsistent closed_at in the native inventory is visible outside the open feed',
        $health['first_total']===0 && $health['unassigned_total']===2 && $health['unassigned_outside']===1
        && $health['unassigned_suspended']===1 && $pdo->sourceWriteAttempts===0 && $pdo->cacheWrites===0);
    $pdo->mutate("INSERT INTO conversations(id,customer_id,customer_channel_id,project_key,source_id,channel,status,manager_id,started_at,last_message_at)
        VALUES(105,10,17,'anytour',0,'telegram','manager',1,'2026-10-19 10:00:00','2026-10-19 10:01:00')");
    $health=Manager3FeedHealth::collect($pdo,[105]);
    preparedReplyCheck('Missing handoff evidence cannot be presented as a manual resolution',
        !$health['ok'] && $health['first_unexplained']===1 && !$health['first_manual'] && !$health['first_shown']);
    try {
        Manager3FeedHealth::collect($pdo,[105,105]);
        $rejected=false;
    } catch (RuntimeException $error) {
        $rejected=$error->getMessage()==='invalid_inventory';
    }
    preparedReplyCheck('Duplicate first-response identities cannot inflate coverage',$rejected);
})();

(static function(): void {
    require_once dirname(__DIR__,2).'/services/Manager3IdeaIndex.php';
    $pdo=preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    ProjectAccessService::initializeReadOnly();
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN lead_outcome VARCHAR(32);
        ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40);
        ALTER TABLE customer_channels ADD COLUMN external_chat_id VARCHAR(64);
        CREATE TABLE manager_send_attempts(conversation_id INTEGER,state VARCHAR(16),result_json TEXT,updated_at TEXT);
        CREATE TABLE manager_request_profiles(conversation_id INTEGER,version INTEGER,trip_id TEXT,boundary_message_id INTEGER,
            manager_id INTEGER,context_sha256 TEXT,profile_json TEXT,profile_sha256 TEXT,created_at TEXT,PRIMARY KEY(conversation_id,version));
        CREATE TEMPORARY TABLE manager3_idea_deferrals(manager_id INTEGER,conversation_id INTEGER,
            question_hash CHAR(64),revision INTEGER,until_utc INTEGER,PRIMARY KEY(manager_id,conversation_id))");
    $now=time();
    $stamp=static fn(int $at,array $meta=[])=>$pdo->quote(json_encode(ConversationRecordClock::stamp($meta,$at)));
    $utc=static fn(int $at)=>gmdate('Y-m-d H:i:s',$at);
    $old=$now-40*86400;
    $liveIds=static fn()=>Manager3IdeaIndex::liveIds($pdo,2,'admin',$now);
    $compare=static function(string $case,int $actor=1,string $role='manager',bool $sparse=false)use($pdo,$now,$utc):array {
        $full=Manager3IdeaFeed::page($pdo,$actor,$role,$utc($now),1,$all);
        $start=count($pdo->executed);
        $live=Manager3IdeaFeed::livePage($pdo,$actor,$role,1,static fn()=>$now,$at,$meta);
        preparedReplyCheck("Idea index matches complete ranking and pagination $case",
            $at===$now && $meta===$all && $live===$full);
        if ($sparse) {
            $batches=array_filter(array_slice($pdo->executed,$start),
                static fn(string $sql)=>str_starts_with($sql,'SELECT page.id,page.needed,'));
            preparedReplyCheck('Live page checks obligations for one small batch instead of scanning the full inventory',
                count($batches)===1 && str_contains(reset($batches),'c.id IN (?,?)'));
        }
        return array_column($live,null,'id');
    };
    $refresh=static function(?int $at=null)use($pdo,$now):int {
        $before=preparedReplySourceState($pdo);
        $pdo->guard=false;
        try { $count=Manager3IdeaIndex::refresh($pdo,$at??$now); }
        finally { $pdo->guard=true; }
        preparedReplyCheck('Refreshing the index preserves the source state',preparedReplySourceState($pdo)===$before);
        return $count;
    };
    $channels=$conversations=$messages=[];
    foreach (range(102,508) as $id) {
        $channels[]="($id,10,'anytour','telegram','guest$id','room$id')";
        $conversations[]="($id,10,'anytour',0,'telegram','manager','new','open',1,'".$utc($old-60)."','".$utc($old)."',$id,'room$id')";
        $boundary=[ManagerReplyQueueService::SEND_BOUNDARY=>['version'=>1,'customer_message_id'=>$id,'request_event_id'=>0]];
        $messages[]="($id,$id,'inbound','customer','Подберите тур','".$utc($old-60)."','telegram',".$stamp($old-60).",'guest$id','in$id')";
        $messages[]="(".($id+1000).",$id,'outbound','manager','Отправил варианты','".$utc($old)."','telegram',".$stamp($old,$boundary).",'1','out$id')";
    }
    $pdo->mutate("INSERT INTO customer_channels VALUES ".implode(',',$channels).";
        INSERT INTO conversations(id,customer_id,project_key,source_id,channel,status,lead_stage_key,
            lead_outcome,manager_id,started_at,last_message_at,customer_channel_id,external_chat_id) VALUES ".implode(',',$conversations).";
        INSERT INTO messages VALUES ".implode(',',$messages).";
        UPDATE messages SET text='Готовы бронировать',metadata_json=".$stamp($now-60)." WHERE id=2;
        UPDATE conversations SET last_message_at='".$utc($now-60)."' WHERE id=101");
    preparedReplyCheck('Missing index requests a full read', $liveIds()===null);
    $before=$compare('before migration');
    preparedReplyCheck('The lowest dialogue ID is a current booking',array_keys($before)===[101]
        && $before[101]['idea']['reason']==='booking');
    $ddl=file_get_contents(dirname(__DIR__,2).'/migrations/130_manager3_idea_index.sql');
    $schedule=file_get_contents(dirname(__DIR__,2).'/migrations/132_manager3_idea_calendar.sql');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    if (!$mysql) {
        $ddl=preg_replace(['/ CHARACTER SET ascii COLLATE ascii_bin/','/ ENGINE=InnoDB[^;]+;/'],['',';'],$ddl);
        preg_match_all("~ALTER TABLE manager3_idea_index ADD COLUMN [^']+~",$schedule,$alters);
        $schedule=str_replace(' CHARACTER SET ascii COLLATE ascii_bin','',implode(';',$alters[0]));
    }
    try {
        if ($mysql) $pdo->mutate(file_get_contents(dirname(__DIR__,2).'/migrations/066_modeled_conversion_profiles.sql'));
        $pdo->mutate($ddl);
        $pdo->mutate($schedule);
        if ($mysql) $pdo->mutate($schedule);
        $calendar=static fn()=>$pdo->query('SELECT conversation_id,review_reason,review_unix,next_check_unix
            FROM manager3_idea_index')->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
        $count=static fn()=>(int)$pdo->query('SELECT COUNT(*) FROM manager3_idea_index')->fetchColumn();
        preparedReplyCheck('First refresh is bounded and keeps the hot low ID visible',
            $refresh()===200 && $count()===200 && in_array(101,$liveIds(),true));
        $pdo->mutate("INSERT INTO conversations(id,customer_id,project_key,source_id,channel,status,lead_stage_key,
                lead_outcome,manager_id,started_at,last_message_at)
            VALUES(509,10,'anytour',0,'telegram','manager','new','open',1,'".$utc($now-180)."','".$utc($now-120)."');
            INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
            VALUES(2000,509,'inbound','customer','Какие есть варианты?','".$utc($now-120)."','telegram',".$stamp($now-120).")");
        $pdo->mutate("ALTER TABLE conversations ADD COLUMN updated_at VARCHAR(19);
            INSERT INTO customer_channels VALUES(509,10,'anytour','telegram','guest509','room509');
            UPDATE conversations SET customer_channel_id=509,external_chat_id='room509' WHERE id=509");
        $partial=$compare('during initial fill');
        preparedReplyCheck('An arrival during the sweep is visible before its first refresh',
            isset($partial[509],$partial[101]) && in_array(509,$liveIds(),true));
        preparedReplyCheck('Three bounded refreshes cover all 409 open dialogues including the arrival',
            $refresh()===200 && $refresh()===9 && $count()===409);
        $values=$pdo->query('SELECT conversation_id,expected_rub FROM manager3_idea_index')->fetchAll(PDO::FETCH_KEY_PAIR);
        preparedReplyCheck('Every eligible sale has a forecast, including the 407 quiet conversations',
            count(array_filter($values,'is_int'))===409 && $values[101]>$values[102]);
        $bands=$pdo->query('SELECT conversation_id,priority_band FROM manager3_idea_index')->fetchAll(PDO::FETCH_KEY_PAIR);
        preparedReplyCheck('Only qualified sales get a commercial band, including when a reply is urgent',
            (int)$bands[101]===1 && (int)$bands[509]===19 && (int)$bands[102]===255
            && $before[101]['sort'][0]===-$values[101] && $before[101]['sort'][1]===(int)$bands[101]);
        $slots=$calendar();
        preparedReplyCheck('Every indexed row has a reason and a schedule, including urgent replies and quiet non-sales',
            count(array_filter(array_column($slots,'review_reason')))===409
            && $slots[101]['review_reason']==='booking' && $slots[101]['review_unix']===Manager3SalesCoverage::next($now,true)
            && $slots[509]['review_reason']==='reply' && $slots[509]['review_unix']===$slots[101]['review_unix']
            && $slots[102]['review_reason']==='quiet' && $slots[102]['review_unix']===Manager3SalesCoverage::next($now,false)
            && !array_filter($slots,static fn($r)=>$r['next_check_unix']>$r['review_unix']));
        $ids=$liveIds();
        if (!$mysql) {
            // Count actual historical send inspections rather than asserting
            // on wall time. Leave the live tail and the decision SQL intact.
            $scans=0;
            $pdo->sqliteCreateFunction('count_reply_read',static function($meta)use(&$scans){
                ++$scans;
                return $meta;
            },1);
            $probe=str_replace('ro.metadata_json','count_reply_read(ro.metadata_json)',end($pdo->executed),$replaced);
            $readCount=static function()use($pdo,$probe,&$scans):int {
                $scans=0;
                $pdo->query($probe)->fetchAll();
                return $scans;
            };
            preparedReplyCheck('A covering last send avoids scanning reply history for every quiet row',
                $replaced>0 && $readCount()===0);
            // Reuse the counters against the live paths. A personal calendar may
            // need a row even when the tail conclusively settled the queue.
            $one=[['id'=>105]];
            $at=count($pdo->executed);
            Manager3IdeaObligations::read($pdo,2,'admin',$one);
            $obligations=$pdo->executed[$at];
            $at=count($pdo->executed);
            Manager3InboxPriority::evidence($pdo,$one,2,'admin',$now);
            $inbox=$pdo->executed[$at];
            $frontierReads=static function(string $sql,array $args)use($pdo,&$scans):array {
                $scans=0;
                $instrumented=str_replace('ro.metadata_json','count_reply_read(ro.metadata_json)',$sql,$count);
                if (!$count) throw new RuntimeException('missing_reply_probe');
                $query=$pdo->prepare($instrumented);
                $query->execute($args);
                $row=$query->fetch(PDO::FETCH_ASSOC);
                return [(int)$row['needed'],$scans>0];
            };
            $inboxArgs=[105,$utc($now-86400),105,$utc($now)];
            preparedReplyCheck('Both interactive lists skip the settled send history on a live row',
                $frontierReads($obligations,[105])===[0,false] && $frontierReads($inbox,$inboxArgs)===[0,false]);
        }
        preparedReplyCheck('Old answered sales need no team re-ranking but stay eligible for personal calendars',
            count(Manager3IdeaIndex::liveIds($pdo,1,'manager',$now))===409 &&
            count($ids)===2 && !array_diff([101,509],$ids));
        $compare('after the sweep',2,'admin',true);
        $complete=$compare('for the owner after the sweep');
        $message=$pdo->query('SELECT '.Manager3InboxSnapshot::messageColumns($pdo).',
            NULL AS next_deadline FROM messages m WHERE m.id=2000')->fetch(PDO::FETCH_ASSOC);
        [$question]=Manager3InboxSnapshot::deferral(1,'manager',$complete[509]+$message,null,$now);
        $pdo->mutate("INSERT INTO manager3_idea_deferrals VALUES(1,509,'$question',1,".($now+600).")");
        $owner=$compare('with an owner deferral');
        $admin=$compare('for a different viewer',2,'admin');
        preparedReplyCheck('Shared index preserves personal holds without applying them to other viewers',
            $owner[509]['deferral']['defer_until']===$now+600 && $admin[509]['deferral']['defer_until']===0);
        $reader=new DialogueReviewReadService($pdo,static fn()=>$now,static fn()=>str_repeat('k',32));
        $read=static fn(?string $cursor=null)=>$reader->inventory(2,str_repeat('a',32),
            $cursor===null?[]:['cursor'=>$cursor,'limit'=>1]);
        $directory=$read($read()['manager3_views']['start_cursor']);
        $view=$read($directory['manager3_views']['managers'][0]['ideas_cursor']);
        $hold=$read($view['next_cursor']);
        preparedReplyCheck('Personal deferral keeps a separate rank across review pages',
            $hold['coverage']['sections']===['deferred'] && $hold['coverage']['positions']===[1]
            && array_column($hold['dialogues'],'dialogue_id')===['509'] && !$hold['has_more']);
        $pdo->mutate("INSERT INTO lead_tasks VALUES(1,102,1,'open','".$utc($now+60)."');
            INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
            VALUES(2001,508,'inbound','customer','Готовы бронировать','".$utc($now-10)."','telegram',".$stamp($now-10).")");
        $reopened=$compare('after a new task and new inbound, before refresh');
        $compare('for the team after a new task and new inbound, before refresh',2,'admin');
        preparedReplyCheck('A task and a turn revive quiet rows immediately even with unchanged conversation timestamps',
            !array_diff([102,508],$liveIds()) && $reopened[102]['task_id']===1 && $reopened[508]['latest_message_id']===2001
            && $reopened[509]['deferral']['defer_until']===$now+600 && $pdo->sourceWriteAttempts===0 && $pdo->cacheWrites===0);
        $pdo->mutate("UPDATE conversations SET status='closed' WHERE id=103;
            UPDATE manager3_idea_index SET next_check_unix=$now WHERE conversation_id=104");
        preparedReplyCheck('Expiry is live at the exact boundary and a closed conversation leaves the live set',
            in_array(104,$liveIds(),true) && !in_array(103,$liveIds(),true));
        $refresh();
        $live=Manager3IdeaIndex::liveIds($pdo,2,'admin',$now,$stats);
        preparedReplyCheck('Closed scores are removed and expiring rows are re-evaluated',
            $count()===408 && $stats['index_rows']===408 && $stats['index_forecasted']===408
            && $stats['index_live']+$stats['index_skipped']===408 && !in_array(104,$live,true));
        $pdo->mutate("UPDATE manager3_idea_index SET version_id=1 WHERE conversation_id=104");
        preparedReplyCheck('A scoring change reopens a dormant index row until the new rules are applied',
            in_array(104,$liveIds(),true) && $refresh()===1 && !in_array(104,$liveIds(),true));
        $compare('after re-evaluation and closure',2,'admin');
        // A dormant row from before the rule change has no current arrival.
        // Its original booking request must survive both a cold and a warm read.
        $pdo->mutate("UPDATE messages SET text='Завтра забронирую' WHERE id=104;
            UPDATE manager3_idea_index SET version_id=1 WHERE conversation_id=104");
        $cold=$compare('unresolved decision after a scoring change',2,'admin');
        $refresh();
        $warm=$compare('unresolved decision after a full refresh',2,'admin');
        $owner=$compare('unresolved decision in the owner view');
        preparedReplyCheck('An old unresolved decision remains a private check across both roles and refreshes',
            in_array(104,$liveIds(),true) && ($warm[104]['idea']['sales_check']??null)==='checkout'
            && $warm[104]['idea_lane']==='sale' && $warm[104]['sort'][1]===8
            && $cold[104]['sort']===$warm[104]['sort'] && $owner[104]['sort']===$warm[104]['sort']
            && $warm[104]['turn']===null && !isset($warm[104]['idea']['since']));
        $pdo->mutate("UPDATE conversations SET lead_outcome='lost' WHERE id=104");
        $closed=$compare('the outcome precedes the next refresh',2,'admin');
        $refresh();
        preparedReplyCheck('A CRM outcome removes the check before and after the index catches up',
            !isset($closed[104]['idea']['sales_check']) && !in_array(104,$liveIds(),true));
        // Same IDs before and after the edit. The last output may predate
        // a handoff, or have been in flight when the next input arrived.
        $through=static fn(int $message,int $request)=>$stamp($old,[ManagerReplyQueueService::SEND_BOUNDARY=>
            ['version'=>1,'customer_message_id'=>$message,'request_event_id'=>$request]]);
        $pdo->mutate("UPDATE messages SET metadata_json=NULL WHERE id IN (1106,1108);
            UPDATE messages SET metadata_json=".$through(107,107)." WHERE id=1107;
            INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,created_at) VALUES
                (106,106,'waiting_manager','customer','".$utc($old-60)."'),
                (107,107,'waiting_manager','customer','".$utc($old-60)."'),
                (108,108,'waiting_manager','customer','".$utc($old-60)."')");
        $refresh();
        preparedReplyCheck('Both recorded and legacy replies cover earlier handoffs without invented clocks',
            !array_intersect([105,106,107,108,109],$liveIds()));
        $ownerIds=Manager3IdeaIndex::liveIds($pdo,1,'manager',$now);
        preparedReplyCheck('Unknown delivery clocks cannot trigger personal calendar scans',
            !array_intersect([106,108],$ownerIds) && in_array(107,$ownerIds,true));
        $edge=$now-Manager3IdeaValue::ACTIVITY_WINDOW;
        $pdo->mutate("UPDATE messages SET metadata_json=".$stamp($edge)." WHERE id=1110;
            UPDATE messages SET metadata_json=".$stamp($edge-1)." WHERE id=1111;
            UPDATE messages SET metadata_json='{}' WHERE id=1112");
        $teamIds=$liveIds();
        preparedReplyCheck('A newly edited team delivery reopens exactly at the activity window',
            in_array(110,$teamIds,true) && !array_intersect([111,112],$teamIds));
        $pdo->mutate("UPDATE messages SET metadata_json=".$through(0,0)." WHERE id=1105;
            UPDATE conversation_events SET created_at='".$utc($old+60)."' WHERE id=106;
            UPDATE messages SET metadata_json=".$through(107,0)." WHERE id=1107;
            UPDATE messages SET created_at=NULL WHERE id=1108;
            INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
            VALUES(850,109,'inbound','customer','Готовы бронировать','".$utc($old-1)."','telegram',".$stamp($old-1).")");
        $changed=$compare('after in-place edits, unknown clocks and a send race',2,'admin');
        preparedReplyCheck('A stale send boundary cannot hide an uncovered customer input or handoff',
            !array_diff([105,106,107,108,109],$liveIds()) && !array_diff([105,106,107,108,109],array_keys($changed)));
        if (!$mysql) preparedReplyCheck('An insufficient last send consults the canonical queue history',$readCount()>0);
        if (!$mysql) preparedReplyCheck('A changed frontier reopens both lists using the full queue history',
            $frontierReads($obligations,[105])===[1,true] && $frontierReads($inbox,$inboxArgs)===[1,true]);
        // The reply turns three days old between two ticks. The earlier
        // review must survive the technical refresh and still fire at 14:00.
        $day=intdiv($now+10800,86400)*86400-10800+86400;
        $start=$day+13*3600+60;
        $hour=$day+14*3600;
        $pdo->mutate("UPDATE conversations SET status='closed' WHERE id NOT IN (101,118,119,120,509);
            UPDATE messages SET metadata_json=".$stamp($start-3*86400+60)." WHERE id=2000;
            INSERT INTO messages VALUES(2118,118,'inbound','customer','Спасибо, не поедем','".$utc($start-60)."',
                'telegram',".$stamp($start-60).",'guest118','decline')");
        $refresh($start);
        $initial=$calendar();
        preparedReplyCheck('Refusal waits for a new event while the live reply keeps the next whole hour',
            $initial[118]['review_reason']==='declined' && $initial[118]['review_unix']===null
            && $initial[509]['review_unix']===$hour && $initial[509]['next_check_unix']===$start+300);
        $pdo->mutate("INSERT INTO messages VALUES(2120,120,'inbound','customer','Какие есть варианты?',
            '".$utc($start+30)."','telegram',".$stamp($start+30).",'guest120','ask')");
        $refresh($start+300);
        $later=$calendar();
        preparedReplyCheck('A five-minute refresh cannot postpone an earlier check when a reply ages out of urgency',
            $later[509]['review_reason']==='unanswered' && $later[509]['review_unix']===$hour);
        preparedReplyCheck('A new question advances a dormant check to an earlier hour',
            $initial[120]['review_unix']===$day+15*3600 && $later[120]['review_unix']===$hour);
        $answered=$stamp($start+360,[ManagerReplyQueueService::SEND_BOUNDARY=>
            ['version'=>1,'customer_message_id'=>2120,'request_event_id'=>0]]);
        $pdo->mutate("INSERT INTO messages VALUES(2121,120,'outbound','manager','Уточните даты поездки',
            '".$utc($start+360)."','telegram',$answered,'1','answer')");
        $refresh($start+360);
        preparedReplyCheck('A changed turn cannot inherit an old urgent appointment',
            $calendar()[120]['review_unix']===$day+15*3600);
        $refresh($hour-1);
        preparedReplyCheck('The index wakes at the exact review boundary without a new message',
            $calendar()[509]['next_check_unix']===$hour && $refresh($hour)>0
            && $calendar()[509]['review_unix']===$day+15*3600);
        $night=$day+86400;
        $refresh($night-60);
        $late=$calendar();
        preparedReplyCheck('Quiet rows still cross Moscow midnight before the next 11:00 check',
            $late[119]['next_check_unix']===$night && $late[119]['review_unix']===$night+11*3600
            && $refresh($night)>0 && $calendar()[119]['next_check_unix']===$night+21600);
    } finally {
        $pdo->mutate('DROP TABLE IF EXISTS manager3_idea_index');
        if ($mysql) $pdo->mutate('DROP TABLE IF EXISTS modeled_conversion_profile_versions,
            modeled_conversion_profile_sources, modeled_conversion_profiles_state');
    }
})();

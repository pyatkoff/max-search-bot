<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !function_exists('preparedReplyFixture')) exit;

(static function():void {
    require_once dirname(__DIR__,2).'/services/Manager3ForecastObservations.php';
    require_once dirname(__DIR__,2).'/services/Manager3IdeaFeed.php';
    $pdo=preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $now=strtotime('2026-12-26 12:00:00 UTC');
    $stamp=static fn(int $at,array $meta=[])=>$pdo->quote(json_encode(ConversationRecordClock::stamp($meta,$at)));
    $quote="✈️ из Казани → Египет, Хургада\n📅 15.01 на 🌙 7 ночей\n🌴 Test Bay 4*\n🛌 standard, 2 взрослых\n🍽 AI\n🔥 175 000 RUB";
    $boundary=[ManagerReplyQueueService::SEND_BOUNDARY=>['version'=>1,'customer_message_id'=>2,'request_event_id'=>0]];
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN lead_outcome VARCHAR(32);
        ALTER TABLE customer_channels ADD COLUMN external_chat_id VARCHAR(64);
        ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40);
        CREATE TABLE manager_send_attempts(conversation_id INTEGER,state VARCHAR(16),result_json TEXT,updated_at TEXT);
        INSERT INTO customer_channels VALUES(101,10,'anytour','telegram','guest','room');
        UPDATE conversations SET customer_channel_id=101,external_chat_id='room',last_message_at='2026-12-26 11:00:00';
        DELETE FROM messages WHERE id=1;
        UPDATE messages SET text='Вылет только из Самары.',sender_id='guest',created_at='2026-12-26 10:59:00',
            metadata_json=".$stamp($now-3660)." WHERE id=2;
        INSERT INTO messages VALUES(3,101,'outbound','manager',".$pdo->quote($quote).",'2026-12-26 11:00:00','telegram',"
            .$stamp($now-3600,$boundary).",'1','out');
        INSERT INTO lead_tasks VALUES(417,101,2,'open','2026-12-26 12:10:00')");
    ProjectAccessService::initializeReadOnly();
    $rows=$pdo->query('SELECT c.*,3 latest_message_id FROM conversations c')->fetchAll(PDO::FETCH_ASSOC);
    $project=static function(int $actor,int $offset=0) use ($pdo,&$rows,$now):array {
        $now+=$offset;
        if (!$actor) {
            [$signals,$packages]=Manager3ForecastObservations::inputs($pdo,$rows,$now);
        } else {
            $role=$actor===1?'manager':'admin';
            $work=Manager3IdeaObligations::read($pdo,$actor,$role,$rows,$now);
            $signals=Manager3IdeaSignals::actionable($pdo,$actor,$rows,$role,$work,$now);
            $packages=[];
            $reminders=Manager3IdeaReminders::forFeed($pdo,$actor,$role,$rows,$work,$now,$packages,$checks);
        }
        $values=Manager3IdeaValue::forecasts($pdo,$rows,$signals,$now,$settled,$packages);
        return [$values[101]??null,$work[101]['task_id']??null,$reminders[101]??null,$checks[101]??null];
    };
    $page=static fn(int $actor,int $offset=0)=>Manager3IdeaFeed::page($pdo,$actor,$actor===1?'manager':'admin',
        gmdate('Y-m-d H:i:s',$now+$offset))[0]??null;
    $sameSale=static function(int $offset=0) use ($page):bool {
        $manager=$page(1,$offset);
        $admin=$page(2,$offset);
        return ($manager['id']??null)===101 && ($admin['id']??null)===101
            && ($manager['idea_lane']??null)==='sale' && $manager['idea_lane']===($admin['idea_lane']??null)
            && $manager['sort']===$admin['sort'] && $manager['sort'][1]<0;
    };
    [$owner,$private,$action,$check]=$project(1);
    [$admin,$task,$hidden,$other]=$project(2);
    preparedReplyCheck('A task visible only to the supervisor cannot price the wrong departure city in any projection',
        $private===null && $task===417 && $hidden===null && ($action['idea']['sales_check']??null)==='origin'
        && ($owner['fit']??null)==='mismatch' && !isset($owner['priced'])
        && $owner===$admin && $owner===$project(0)[0] && $check===$other && $check===$action);

    preparedReplyCheck('The owner sees a correction and the admin sees a task at the same sales priority',
        $sameSale() && $page(1)['idea']['sales_check']==='origin' && $page(1)['task_id']===null
        && $page(2)['idea']['action']==='task' && $page(2)['task_id']===417);
    foreach (['2026-12-30 12:00:00','2026-11-25 12:00:00'] as $date) {
        $pdo->mutate("UPDATE lead_tasks SET due_at_utc='$date' WHERE id=417");
        preparedReplyCheck('A distant administrative task cannot bury a fresh sale in the backlog '.$date,$sameSale());
    }
    $pdo->mutate("INSERT INTO manager_task_promises VALUES(417,101,'send_selection')");
    preparedReplyCheck('A fresh offer mismatch retains its own priority without reviving an obsolete promise',
        $sameSale() && $page(2)['idea']['sales_check']==='origin' && !isset($page(2)['idea']['at']));
    $pdo->mutate("DELETE FROM manager_task_promises WHERE task_id=417;
        UPDATE lead_tasks SET due_at_utc='2026-12-26 12:10:00' WHERE id=417");
    $pdo->mutate("UPDATE messages SET text='Подберите тур в Египет с 15.01 на 7 ночей' WHERE id=2;
        UPDATE lead_tasks SET assigned_manager_id=1 WHERE id=417");
    $start=count($pdo->executed);
    [$owner,$task,$hidden,$check]=$project(1,86400);
    [$admin,,,$other]=$project(2,86400);
    $readback=$project(0,86400);
    $deliveryReads=array_filter(array_slice($pdo->executed,$start),
        static fn(string $sql)=>str_contains($sql,'m.id=page.overflow_id'));
    preparedReplyCheck('A verified match has one shared value and one delivery scan per role, independent of the visible task',
        $task===417 && $hidden===null && isset($check['idea']['offer_at']) && $check===$other
        && !isset($check['package']) && !empty($owner['priced']) && ($owner['fit']??null)==='match'
        && $owner===$admin && $owner===$readback[0] && count($deliveryReads)===3);
    preparedReplyCheck('Both pages keep the same commercial priority when a shared task owns the action',
        $sameSale(86400) && $page(1,86400)['task_id']===417 && $page(2,86400)['task_id']===417);
    $pdo->mutate("UPDATE messages SET text='Не пишите мне' WHERE id=2");
    preparedReplyCheck('A refusal with a visible task still withholds prices and sales checks everywhere',
        !array_filter(array_map(static fn(int $actor)=>$project($actor)[0], [1,2,0]))
        && $project(1)[3]===null && $project(2)[3]===null);

    $pdo->mutate("UPDATE lead_tasks SET due_at_utc='2026-12-19 12:00:00' WHERE id=417;
        INSERT INTO manager_task_promises VALUES(417,101,'send_selection');
        UPDATE conversations SET last_message_at='2026-12-19 11:00:00';
        UPDATE messages SET text='Спасибо',created_at='2026-12-19 10:59:00',metadata_json=".$stamp($now-7*86400-3660)." WHERE id=2;
        UPDATE messages SET text='Понял',created_at='2026-12-19 11:00:00',metadata_json=".$stamp($now-7*86400-3600,$boundary)." WHERE id=3");
    preparedReplyCheck('A promise alone expires at exactly one week, while the CRM task stays open',
        $page(1)===null && $page(2)===null && $pdo->query('SELECT status FROM lead_tasks WHERE id=417')->fetchColumn()==='open');
    $pdo->mutate("DELETE FROM manager_task_promises WHERE task_id=417;
        UPDATE conversations SET last_message_at='2026-12-26 10:59:00';
        UPDATE messages SET created_at='2026-12-26 10:59:00',metadata_json=".$stamp($now-3660)." WHERE id=2");
    $pdo->mutate("DELETE FROM lead_tasks WHERE id=417;
        DELETE FROM messages WHERE id=3;
        UPDATE messages SET text='Подберите тур в Египет на двоих' WHERE id=2;
        INSERT INTO sol_dialogue_assessments VALUES(2,101,".($now+1).",1,65,'normal','specific')");
    $rows[0]['latest_message_id']=2;
    $before=$project(1)[0];
    $after=$project(1,1)[0];
    preparedReplyCheck('A late assessment only affects a new cutoff and never part of a role or observation batch',
        ($before['source']??null)==='baseline' && $before===$project(2)[0] && $before===$project(0)[0]
        && ($after['source']??null)==='sol' && $after===$project(2,1)[0] && $after===$project(0,1)[0]
        && !$pdo->sourceWriteAttempts && !$pdo->cacheWrites && !$pdo->inTransaction());
})();

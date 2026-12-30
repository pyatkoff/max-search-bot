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

(static function():void {
    $pdo=preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $now=time();
    $stamp=static fn(int $ago,array $meta=[])=>$pdo->quote(json_encode(ConversationRecordClock::stamp($meta,$now-$ago)));
    $utc=static fn(int $ago)=>gmdate('Y-m-d H:i:s',$now-$ago);
    $boundary=[ManagerReplyQueueService::SEND_BOUNDARY=>['version'=>1,'customer_message_id'=>3,'request_event_id'=>0]];
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN lead_outcome VARCHAR(32);
        ALTER TABLE customer_channels ADD COLUMN external_chat_id VARCHAR(64);
        ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40);
        CREATE TABLE manager_send_attempts(conversation_id INTEGER,state VARCHAR(16),result_json TEXT,updated_at TEXT);
        INSERT INTO customer_channels VALUES(101,10,'anytour','telegram','guest','room');
        UPDATE conversations SET customer_channel_id=101,external_chat_id='room',last_message_at='".$utc(10)."';
        UPDATE messages SET text='Завтра забронирую этот отель.',sender_id='guest',created_at='".$utc(3700)."',
            metadata_json=".$stamp(3700)." WHERE id=2;
        INSERT INTO messages VALUES
            (3,101,'inbound','customer','📎 Фото','".$utc(3680)."','telegram',".$stamp(3680,['attachments'=>[['type'=>'photo']]]).",'guest','pic'),
            (4,101,'outbound','manager','Стоимость 190 000 RUB','".$utc(3600)."','telegram',".$stamp(3600,$boundary).",'1','quote'),
            (5,101,'inbound','customer','Спасибо!','".$utc(10)."','telegram',".$stamp(10).",'guest','thanks')");
    ProjectAccessService::initializeReadOnly();
    $page=static fn(int $actor,int $offset=0)=>Manager3IdeaFeed::page($pdo,$actor,$actor===1?'manager':'admin',
        gmdate('Y-m-d H:i:s',$now+$offset))[0]??null;
    $before=$page(1);
    $job=ManagerAutomaticDraftService::request(101,5);
    $run=ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>'no_contact','draft'=>null]);
    $rows=$pdo->query('SELECT c.*,5 latest_message_id FROM conversations c')->fetchAll(PDO::FETCH_ASSOC);
    $signals=Manager3IdeaSignals::read($pdo,1,$rows);
    preparedReplyCheck('Only the owner has a verified private no-contact recommendation after a thank-you',
        ($before['idea']['sales_check']??null)==='decision' && $run['state']==='ready'
        && ($signals[101]['next_action']??null)==='no_contact'
        && (Manager3IdeaSignals::read($pdo,2,$rows,'admin')[101]['next_action']??null)===null);
    $writes=$pdo->cacheWrites;
    $owner=$page(1);
    $admin=$page(2);
    preparedReplyCheck('A private reply hold after a quote cannot hide a separate dated internal booking check',
        ($owner['idea']['sales_check']??null)==='decision' && $owner['idea_lane']==='sale'
        && $owner['sort']===$admin['sort'] && $owner['sort']===$before['sort']
        && $owner['idea_next']==='review' && $owner['turn']===null && !$owner['idea']['ghost']
        && !isset($owner['deferral']) && !isset($page(1,2*86400)['idea']['sales_check'])
        && (Manager3IdeaSignals::read($pdo,1,$rows)[101]['next_action']??null)==='no_contact'
        && !$pdo->sourceWriteAttempts && $pdo->cacheWrites===$writes);
    $pdo->mutate("UPDATE messages SET external_message_id='' WHERE id=4");
    preparedReplyCheck('An unverified quote cannot promote a thank-you held by the owner',
        !empty($page(1)['idea']['backlog']) && !empty($page(2)['idea']['backlog']));
    $pdo->mutate("UPDATE messages SET external_message_id='quote' WHERE id=4;
        UPDATE messages SET text='Больше не пишите' WHERE id=5");
    preparedReplyCheck('An explicit refusal after the same price still blocks both projections',
        $page(1)===null && $page(2)===null);
})();

(static function():void {
    $pdo=preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN lead_outcome VARCHAR(32);
        ALTER TABLE customer_channels ADD COLUMN external_chat_id VARCHAR(64);
        INSERT INTO customer_channels VALUES(101,10,'anytour','telegram','guest','room');
        UPDATE conversations SET customer_channel_id=101,external_chat_id='room';
        DELETE FROM messages;
        DELETE FROM conversation_events;");
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    try {
        if ($mysql) $pdo->mutate(file_get_contents(dirname(__DIR__,2).'/migrations/066_modeled_conversion_profiles.sql'));
        else $pdo->mutate("CREATE TABLE modeled_conversion_profile_versions(id INTEGER PRIMARY KEY,project_key TEXT,platform TEXT,
            customer_key TEXT,conversation_id TEXT,journal_cursor INTEGER,observed_at_unix INTEGER,profile_json TEXT);
        CREATE INDEX ix_profile_scope_time ON modeled_conversion_profile_versions(project_key,platform,customer_key,conversation_id,id);
        CREATE TABLE modeled_conversion_profile_sources(project_key TEXT,source_kind TEXT,source_id INTEGER,
            platform TEXT,customer_key TEXT,conversation_id TEXT,journal_id INTEGER,source_status TEXT,PRIMARY KEY(project_key,source_kind,source_id));
        CREATE INDEX ix_profile_scope ON modeled_conversion_profile_sources(project_key,platform,customer_key,conversation_id,journal_id);");
        ProjectAccessService::initializeReadOnly();
        $now=strtotime('2026-10-20 12:00:00 UTC');
        $read=static function(int $offset=0,array $inputs=[]) use ($pdo,$now):array {
            $rows=$pdo->query("SELECT c.*,NULL latest_message_id FROM conversations c")->fetchAll(PDO::FETCH_ASSOC);
            $gaps=[];
            $values=Manager3IdeaValue::forecasts($pdo,$rows,$inputs,$now+$offset,$settled,[],$gaps);
            return [$values[101]??null,$gaps[101]??null];
        };
        $base=Manager3IdeaValue::general();
        preparedReplyCheck('Dates alone are not behavioural evidence',$read()===[$base,'no_input']);
        $pdo->mutate("INSERT INTO conversation_events VALUES(1,101,'waiting_manager','customer','{}','2026-10-19 10:01:00')");
        [$value,$before]=$read();
        preparedReplyCheck('A verified handoff survives an empty message import as a low-confidence estimate only',
            $before==='no_input' && ($value['refinement']??null)==='history' && $value['history_only']
            && $value['value_rub']<$base['value_rub'] && $value['value_rub']>$read(14*86400)[0]['value_rub']
            && !isset($value['priced']) && !isset($value['confirmed_request']));
        $pdo->mutate("INSERT INTO conversation_events VALUES(2,101,'manager_taken','manager','{}','2026-10-19 10:02:00')");
        preparedReplyCheck('Confirmed pickup differentiates an untouched handoff without inferring delivery',
            $read()[0]['value_rub']>$value['value_rub'] && $read()[0]['value_rub']<$base['value_rub']);
        preparedReplyCheck('No CRM refinement with an unbound signal or contact restriction',
            $read(0,[101=>[]])[0]===$base && $read(0,[101=>['restricted'=>true]])[0]===null);
        $pdo->mutate("UPDATE customer_channels SET external_chat_id='foreign'");
        preparedReplyCheck('No lifecycle estimate from an unrelated recipient',$read()[0]===$base);
        $pdo->mutate("UPDATE customer_channels SET external_chat_id='room';
            INSERT INTO conversation_events VALUES(3,101,'tour_booking_record','manager','{}','2026-10-19 10:03:00')");
        preparedReplyCheck('No CRM fallback across a recorded booking',$read()[0]===$base);
    } finally {
        if ($mysql) $pdo->mutate('DROP TABLE IF EXISTS modeled_conversion_profile_versions,
            modeled_conversion_profile_sources, modeled_conversion_profiles_state');
    }
})();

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
            && $manager['sort']===$admin['sort'] && $manager['sort'][0]<0;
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
    $midnight=(new DateTimeImmutable('@'.($now-3700)))->setTimezone(new DateTimeZone('Europe/Moscow'))
        ->setTime(0,0)->modify('+2 days')->getTimestamp()-$now;
    preparedReplyCheck('A private reply hold after a quote cannot hide a separate dated internal booking check',
        ($owner['idea']['sales_check']??null)==='decision' && $owner['idea_lane']==='sale'
        && $owner['sort']===$admin['sort'] && $owner['sort']===$before['sort']
        && $owner['idea_next']==='review' && $owner['turn']===null && !$owner['idea']['ghost']
        && !isset($owner['deferral']) && ($page(1,$midnight-1)['idea']['sales_check']??null)==='decision'
        && (Manager3IdeaSignals::read($pdo,1,$rows)[101]['next_action']??null)==='no_contact'
        && !$pdo->sourceWriteAttempts && $pdo->cacheWrites===$writes);
    $following=$page(1,$midnight);
    $global=$page(2,$midnight);
    $later=$page(1,$midnight+86400);
    $laterGlobal=$page(2,$midnight+86400);
    preparedReplyCheck('Both roles demote the unresolved internal check after the next Moscow day while the private hold stays intact',
        ($following['idea']['sales_check']??null)==='checkout' && $following['idea_lane']==='sale'
        && $following['idea']===$global['idea'] && $following['sort']===$global['sort']
        && $following['idea_next']==='review' && $following['turn']===null && !$following['idea']['ghost']
        && !isset($following['deferral']) && ($page(1,$midnight+86399)['idea']['sales_check']??null)==='checkout'
        && ($later['idea']??null)===$following['idea'] && $laterGlobal['idea']===$later['idea']
        && $later['idea_lane']==='sale' && $later['sort'][1]===7 && $later['sort']===$laterGlobal['sort']
        && $later['idea_next']==='review' && $later['turn']===null && !isset($later['deferral'])
        && (Manager3IdeaSignals::read($pdo,1,$rows)[101]['next_action']??null)==='no_contact'
        && !$pdo->sourceWriteAttempts && $pdo->cacheWrites===$writes);
    $pdo->mutate("UPDATE messages SET external_message_id='' WHERE id=4");
    preparedReplyCheck('An unverified quote cannot promote a thank-you held by the owner',
        !empty($page(1)['idea']['backlog']) && !empty($page(2)['idea']['backlog'])
        && !empty($page(1,$midnight)['idea']['backlog']) && !empty($page(2,$midnight)['idea']['backlog']));
    $pdo->mutate("UPDATE messages SET external_message_id='quote' WHERE id=4;
        UPDATE messages SET text='Больше не пишите' WHERE id=5");
    preparedReplyCheck('An explicit refusal after the same price still blocks both projections',
        $page(1)===null && $page(2)===null && $page(1,$midnight)===null && $page(2,$midnight)===null
        && $page(1,$midnight+86400)===null && $page(2,$midnight+86400)===null);
})();

(static function():void {
    $pdo=preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN lead_outcome VARCHAR(32);
        ALTER TABLE customer_channels ADD COLUMN external_chat_id VARCHAR(64);
        INSERT INTO customer_channels VALUES(101,10,'anytour','telegram','guest','room');
        UPDATE conversations SET customer_channel_id=101,external_chat_id='room';
        DELETE FROM messages;
        DELETE FROM conversation_events; ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40);");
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
        $pdo->mutate("CREATE TABLE manager_assignments(id INTEGER PRIMARY KEY,conversation_id INTEGER,manager_id INTEGER,
            assignment_type VARCHAR(32),assigned_at VARCHAR(19),released_at VARCHAR(19));
            INSERT INTO manager_assignments VALUES(1,101,1,'manual','2026-10-19 10:01:00',NULL)");
        preparedReplyCheck('A unique dated assignment supports only an operational estimate',
            ($read()[0]['refinement']??null)==='assigned' && $read()[0]['value_rub']<$base['value_rub']);
        $pdo->mutate("INSERT INTO manager_assignments VALUES(2,101,2,'manual','2026-10-19 10:05:00',NULL)");
        preparedReplyCheck('Conflicting owners cannot support a forecast',$read()[0]===$base);
        $pdo->mutate("UPDATE manager_assignments SET released_at='2026-10-19 10:06:00'");
        preparedReplyCheck('An inactive assignment never counts as engagement',$read()[0]===$base);
        $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at) VALUES(1,101,'waiting_manager','customer','{}','2026-10-19 10:01:00')");
        [$value,$before]=$read();
        preparedReplyCheck('A verified handoff survives an empty message import as a low-confidence estimate only',
            $before==='no_input' && ($value['refinement']??null)==='history' && $value['history_only']
            && $value['value_rub']<$base['value_rub'] && $value['value_rub']>$read(14*86400)[0]['value_rub']
            && !isset($value['priced']) && !isset($value['confirmed_request']));
        $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at) VALUES(2,101,'manager_taken','manager','{}','2026-10-19 10:02:00')");
        preparedReplyCheck('Confirmed pickup differentiates an untouched handoff without inferring delivery',
            $read()[0]['value_rub']>$value['value_rub'] && $read()[0]['value_rub']<$base['value_rub']);
        $item=['id'=>101,'status'=>'manager','customer_id'=>10,'manager_id'=>1,'customer_channel_id'=>101,
            'channel'=>'telegram','profile_id'=>null,'stage'=>'new','excluded'=>false,'source_id'=>0,
            'input_id'=>null,'inbound_id'=>null,'input_at'=>null,'latest_message_id'=>null,'last_channel'=>null];
        $direct=static fn(array $item,array $data=[],array $signals=[])=>Manager3LeadActivity::refine(
            $pdo,[101=>$item],$signals,[101=>$data+$base],$now)[101]??null;
        $detail=['offer_status'=>'unverified','offer_gap'=>'clock','sent_fit'=>'none'];
        preparedReplyCheck('Optional comparison fields cannot switch off the same CRM estimate in a private audit',
            $direct($item,$detail)==$detail+$direct($item));
        $pdo->mutate("INSERT INTO messages VALUES (17,101,'inbound','customer','Добрый день','2026-10-19 10:03:00','telegram','{}','guest','arrived')");
        $item=array_replace($item,['latest_message_id'=>17,'last_channel'=>'telegram','input_id'=>17,'inbound_id'=>17]);
        $same=[101=>['input_id'=>17,'input_at'=>null,'courtesy'=>false,'sol'=>null,'ready_to_book'=>false,'support'=>false]];
        preparedReplyCheck('Current undated queue metadata cannot mask an independently verified handoff',
            $direct($item,[],$same)===$direct($item) && $direct($item)!==null
            && $direct($item,[],[101=>['input_id'=>16]+$same[101]])===null);
        $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at) VALUES(12,101,'manager_reassigned','manager','{}','2026-10-19 10:05:00')");
        preparedReplyCheck('An assignment boundary clears previous customer and pickup activity',$direct($item)===null);
        $pdo->mutate("INSERT INTO conversation_events VALUES(13,101,'manager_message','manager','{}','2026-10-19 10:06:00','1')");
        $contact=$direct($item);
        preparedReplyCheck('A recorded CRM contact after reassignment allows only a weak activity discount',
            ($contact['refinement']??null)==='contact' && $contact['history_only'] && $contact['value_rub']<$value['value_rub']
            && !isset($contact['priced']) && !isset($contact['confirmed_request']));
        // A dated, independently rechecked inbound envelope survives an
        // incomplete event import. Its body cannot establish a deal or price.
        $pdo->mutate("DELETE FROM conversation_events;
            UPDATE conversations SET started_at='2026-08-01 08:00:00',last_message_at='2026-10-19 10:03:00'");
        $recent=$direct($item);
        preparedReplyCheck('Only recorded customer recency is usable without a CRM transition or delivery',
            ($recent['refinement']??null)==='recency' && !empty($recent['history_only'])
            && !isset($recent['confirmed_request']) && !isset($recent['priced'])
            && $recent['probability']>0 && $recent['probability']<$base['probability']
            && $direct($item,$detail)==$detail+$recent);
        $pdo->mutate("UPDATE messages SET created_at='2026-09-03 10:03:00';
            UPDATE conversations SET last_message_at='2026-09-03 10:03:00'");
        $old=$direct($item);
        preparedReplyCheck('A less recent inbound envelope is worth less, even when the owner sends later',
            ($old['refinement']??null)==='recency' && $old['probability']<$recent['probability']);
        $pdo->mutate("INSERT INTO messages VALUES(18,101,'outbound','manager','Отель 900 000 ₽',
            '2026-10-19 10:05:00','telegram','{}','1',NULL);
            UPDATE conversations SET last_message_at='2026-10-19 10:05:00'");
        $answered=array_replace($item,['latest_message_id'=>18]);
        $after=$direct($answered);
        preparedReplyCheck('A later reply cannot refresh demand or donate its terms to an older input',
            ($after['refinement']??null)==='recency' && $after['probability']<=$old['probability']
            && !isset($after['priced']) && !isset($after['sales_check']) && $direct($item)===null);
        $checkEnvelope=static function(array $row,array $signals=[]) use ($pdo,$now,$base):array {
            $notes=[];
            $out=Manager3LeadActivity::refine($pdo,[101=>$row],$signals,[101=>$base],$now,[],$notes);
            return [$out[101]??null,$notes[101]??null];
        };
        $staleHint=[101=>['evidence'=>['id'=>16,'at'=>$now-60*86400,'interest'=>'booking']]];
        $newerHint=[101=>['evidence'=>['id'=>18,'at'=>$now-30]]];
        preparedReplyCheck('An older standalone hint grants no urgency and no access to the prior trip',
            $checkEnvelope($answered,$staleHint)[0]===$after && $checkEnvelope($answered,$newerHint)===[null,'general_signal']);
        $pdo->mutate("UPDATE conversations SET channel='website';
            UPDATE messages SET channel='website'; UPDATE customer_channels SET channel='website'");
        $web=array_replace($answered,['channel'=>'website','last_channel'=>'website']);
        preparedReplyCheck('Website recency uses the same recipient and inbound proof with no content access',
            $checkEnvelope($web)[0]===$after);
        $pdo->mutate("UPDATE messages SET sender_id='2' WHERE id=18");
        preparedReplyCheck('A foreign manager cannot supply an owner response for the recency adjustment',
            $checkEnvelope($web)===[null,'general_link']);
        $pdo->mutate("UPDATE messages SET sender_id='1' WHERE id=18");
        $pdo->mutate("UPDATE conversations SET channel='telegram';
            UPDATE messages SET channel='telegram'; UPDATE customer_channels SET channel='telegram'");
        $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at)
            VALUES(15,101,'bot_started','system','{}','2026-09-03 20:00:00')");
        preparedReplyCheck('A same-day start cannot authenticate an earlier customer action',
            $checkEnvelope($answered)===[null,'general_boundary']);
        $pdo->mutate("DELETE FROM conversation_events WHERE id=15");
        foreach (['is_deleted','is_hidden','is_spam','is_bot'] as $flag) {
            $pdo->mutate("UPDATE messages SET metadata_json='{\"$flag\":true}' WHERE id=17");
            preparedReplyCheck("Recency ignores a marked $flag action",$direct($answered)===null);
        }
        $time=strtotime('2026-08-03 10:03:00 UTC');
        $stamp=json_encode(ConversationRecordClock::stamp([],$time));
        $pdo->mutate("UPDATE messages SET metadata_json='$stamp' WHERE id=17");
        $imported=$direct(array_replace($answered,['input_at'=>$time]));
        preparedReplyCheck('A new import cannot replace the original recency or change its pinned clock',
            ($imported['refinement']??null)==='recency' && $imported['probability']<$after['probability']
            && $checkEnvelope($answered)===[null,'general_date']);
        $pdo->mutate("UPDATE messages SET metadata_json='{}' WHERE id=17");
        $pdo->mutate("UPDATE messages SET sender_id='other' WHERE id=17");
        preparedReplyCheck('A foreign customer cannot supply an inactivity clock',$checkEnvelope($answered)===[null,'general_link']);
        $pdo->mutate("UPDATE messages SET sender_id='guest',created_at='2027-01-02 12:00:00' WHERE id=17");
        preparedReplyCheck('An impossible input date fails closed',$checkEnvelope($answered)===[null,'general_date']);
        $pdo->mutate("UPDATE messages SET created_at='2026-09-03 10:03:00' WHERE id=17");
        preparedReplyCheck('A hold on the current turn blocks even a structurally valid recency estimate',
            $direct($answered,[],[101=>['next_action'=>'no_contact']+$same[101]])===null);
        $pdo->mutate("DELETE FROM messages WHERE id=18;
            INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at)
            VALUES(1,101,'waiting_manager','customer','{}','2026-10-19 10:01:00')");
        $pdo->mutate("INSERT INTO modeled_conversion_profile_sources
            (project_key,source_kind,source_id,platform,customer_key,conversation_id,journal_id,source_status)
            VALUES('anytour','message',17,'telegram','10','101',1,'scope_excluded')");
        preparedReplyCheck('A denied subject prevents using operational history as well',$direct($item)===null);
        $pdo->mutate("DELETE FROM modeled_conversion_profile_sources;
            DELETE FROM messages; DELETE FROM conversation_events WHERE id>=12");
        preparedReplyCheck('No CRM refinement with an unbound signal or contact restriction',
            $read(0,[101=>[]])[0]===$base && $read(0,[101=>['restricted'=>true]])[0]===null);
        $pdo->mutate("UPDATE customer_channels SET external_chat_id='foreign'");
        preparedReplyCheck('No lifecycle estimate from an unrelated recipient',$read()[0]===$base);
        $pdo->mutate("UPDATE customer_channels SET external_chat_id='room';
            INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at) VALUES(3,101,'tour_booking_record','manager','{}','2026-10-19 10:03:00')");
        preparedReplyCheck('No CRM fallback across a recorded booking',$read()[0]===$base);
    } finally {
        if ($mysql) $pdo->mutate('DROP TABLE IF EXISTS modeled_conversion_profile_versions,
            modeled_conversion_profile_sources, modeled_conversion_profiles_state');
    }
})();

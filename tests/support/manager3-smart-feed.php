<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !function_exists('preparedReplyFixture')) exit;

(static function(): void {
    require_once dirname(__DIR__,2).'/services/Manager3InboxSnapshot.php';
    require_once dirname(__DIR__,2).'/services/Manager3IdeaFeed.php';
    $pdo = preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $pdo->mutate("ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40);
        CREATE TABLE manager_task_promises(task_id INTEGER PRIMARY KEY,conversation_id INTEGER,kind VARCHAR(32));
        CREATE INDEX ix_ideas_task ON lead_tasks(conversation_id,assigned_manager_id)");
    $ddl = file_get_contents(dirname(__DIR__,2).'/migrations/121_sol_dialogue_assessments.sql');
    if (!PreparedReplyPdo::$mysqlFixture) {
        $ddl = preg_replace(['/^ +KEY idx_sol_dialogue_window .*$/m','/ ENGINE=InnoDB[^;]+;/'],['',';'],$ddl);
    }
    $pdo->mutate($ddl);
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
        ($first['conversations'][0]['idea'] ?? null) === ['action'=>'check_offer','reason'=>'waiting','ghost'=>true,'since'=>$iso(-600)]
        && !str_contains(json_encode($first,JSON_UNESCAPED_UNICODE), 'синтетическая подсказка'));

    $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,metadata_json) VALUES
        (3,101,'inbound','customer','Другой состав','telegram',".$stamp(-90)."),
        (4,101,'inbound','customer','Двое детей','telegram',".$stamp(-60).");
        INSERT INTO sol_dialogue_assessments VALUES(2,101,$now,1,92,'high','booking')");
    $burst = $read()['conversations'];
    preparedReplyCheck('Ideas keeps one turn and its original wait, clearing stale Sol and Ghost on new input',
        count($burst) === 1 && $burst[0]['latest_message_id'] === 4 &&
        $burst[0]['idea'] === ['action'=>'reply','reason'=>'waiting','ghost'=>false,'since'=>$iso(-600)]);

    $pdo->mutate("INSERT INTO lead_tasks VALUES(1,101,1,'open','".$utc(-300)."'),(2,101,1,'open','".$utc(3600)."');
        INSERT INTO manager_task_promises VALUES(1,101,'send_calculation');
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel) VALUES
            (5,101,'outbound','manager','Смотрю','telegram'),(6,101,'inbound','customer','Спасибо','telegram')");
    $row = $read()['conversations'][0];
    preparedReplyCheck('Ideas preserves the earliest open promise through a status reply and thanks',
        $row['idea'] === ['action'=>'promise','reason'=>'overdue','ghost'=>false,'at'=>$iso(-300)]);
    $pdo->mutate("UPDATE lead_tasks SET status='done' WHERE id=1;
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel) VALUES
            (7,101,'outbound','manager','Отправлено','telegram')");
    $row = $read()['conversations'][0];
    preparedReplyCheck('Ideas removes answered questions but keeps the next plan',
        $row['idea'] === ['action'=>'task','reason'=>'planned','ghost'=>false,'at'=>$iso(3600)]);
    $at = static fn(int $delta) => Manager3IdeaFeed::page($pdo,1,'manager',$utc($delta))[0]['idea']['reason'];
    preparedReplyCheck('Ideas advances deadlines without a new message or clock write',
        $at(3000) === 'soon' && $at(3600) === 'due' && $at(3601) === 'overdue');
    $pdo->mutate("UPDATE lead_tasks SET status='done'");
    preparedReplyCheck('Ideas omits handled work', $read()['conversations'] === []);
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
    preparedReplyCheck('Ideas ranks the entire admitted cohort before the top 100, keeping urgent support above sales',
        !in_array(409, array_column($ordinary,'id'),true) && $page['has_more'] && count($ids) === 100
        && array_slice($ids,0,5) === [414,410,409,415,411] && !in_array(412,$ids,true) && !in_array(413,$ids,true));
    preparedReplyCheck('Ideas stays batched and read-only and keeps ordinary inbox order and projection intact',
        $queryCount < 100 && $pdo->cacheWrites === $writes && $pdo->sourceWriteAttempts === 0
        && preparedReplySourceState($pdo) === $before && Manager3InboxSnapshot::read($viewer)['conversations'] === $ordinary);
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

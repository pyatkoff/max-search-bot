<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../services/Manager3IdeaObligations.php';

function checkObligation(bool $condition, string $test): void
{
    if (!$condition) throw new RuntimeException($test);
}

$db = new class('sqlite::memory:') extends PDO {
    public int $reads = 0;
    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        if (str_starts_with($query, 'SELECT')) ++$this->reads;
        return parent::prepare($query, $options);
    }
};
$db->exec("CREATE TABLE conversations(id INTEGER PRIMARY KEY,project_key TEXT,status TEXT,manager_id INTEGER,channel TEXT);
    CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,
        text TEXT,metadata_json TEXT,created_at TEXT);
    CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,
        actor_type TEXT,payload_json TEXT,created_at TEXT);
    CREATE TABLE lead_tasks(id INTEGER PRIMARY KEY,conversation_id INTEGER,assigned_manager_id INTEGER,status TEXT,due_at_utc TEXT);
    CREATE TABLE manager_task_promises(task_id INTEGER UNIQUE,conversation_id INTEGER,kind TEXT);
    INSERT INTO conversations VALUES (1,'anytour','manager',7,'max'),(2,'anytour','manager',7,'telegram'),
        (3,'anytour','waiting_manager',NULL,'max'),(4,'anytour','manager',8,'max'),(5,'anytour','closed',7,'max'),
        (6,'other','manager',7,'max'),(7,'anytour','manager',7,'max');
    INSERT INTO lead_tasks VALUES (1,1,7,'done','2021-01-01 10:00:00'),(2,1,8,'open','2022-01-01 10:00:00'),
        (3,1,7,'open',NULL),(4,1,7,'open','2099-01-01 10:00:00'),(5,1,7,'open','2098-01-01 10:00:00'),
        (6,2,7,'open',NULL),(7,3,7,'open','2025-01-01 10:00:00');
    INSERT INTO manager_task_promises VALUES (1,1,'send_selection'),(2,1,'send_selection'),
        (4,1,'send_calculation'),(5,2,'send_selection'),(6,2,'send_selection'),(7,3,'other');
    ALTER TABLE conversations ADD COLUMN closed_at TEXT;
    ALTER TABLE conversations ADD COLUMN is_test INTEGER DEFAULT 0;
    INSERT INTO conversations VALUES (8,'anytour','manager',7,'max','2025-01-01',0),
        (9,'anytour','manager',7,'max',NULL,1),(10,'anytour','manager',NULL,'max',NULL,0);");
$message = $db->prepare("INSERT INTO messages VALUES (?,?,?,?,?,?,'2024-01-01 00:00:00')");
$event = $db->prepare("INSERT INTO conversation_events VALUES (?,?,?,?,?,'2024-01-01 00:00:00')");
$stamp = static fn(int $time) => json_encode(ConversationRecordClock::stamp([], $time), JSON_THROW_ON_ERROR);
$message->execute([1,1,'inbound','customer','Первый?', $stamp(1700000000)]);
$message->execute([2,1,'inbound','customer','Второй?', $stamp(1700000060)]);
$message->execute([3,1,'outbound','bot','Бот','{}']);
$message->execute([4,2,'inbound','customer','Нет отметки записи','{}']);
$event->execute([1,3,'waiting_manager','customer',$stamp(1700000120)]);
$read = static function(string $role='manager') use ($db): array {
    $rows = $db->query('SELECT * FROM conversations WHERE id<>7')->fetchAll(PDO::FETCH_ASSOC);
    $queries = $db->reads;
    $db->exec('PRAGMA query_only=ON');
    $result = Manager3IdeaObligations::read($db,7,$role,$rows);
    $db->exec('PRAGMA query_only=OFF');
    checkObligation($db->reads===$queries+1, 'batch query count');
    return $result;
};
checkObligation(Manager3IdeaObligations::read($db,7,'manager',[])===[] && !$db->reads, 'empty page');
$page = $read();
checkObligation(count($page)===3 && isset($page[1],$page[2],$page[3]), 'only admitted rows in scope');
checkObligation($page[1]===['needed'=>true,'since'=>1700000000,'restricted'=>false,
    'due'=>'2098-01-01 10:00:00','promise'=>false,'task_id'=>5], 'oldest unanswered and closest own task');
checkObligation($page[2]['needed'] && $page[2]['since']===null && $page[2]['due']===null
    && $page[2]['promise'] && $page[2]['task_id']===6, 'unmarked time and undated obligation');
checkObligation($page[3]['since']===1700000120 && !$page[3]['promise'], 'handoff receipt and unknown kind');
$all = $read('admin');
checkObligation($all[1]['task_id']===2 && $all[1]['promise'] && isset($all[4]), 'admin can see other assignees');

$db->exec("UPDATE lead_tasks SET status='done' WHERE id=5");
// The manager started sending before message 2 arrived.
$message->execute([5,1,'outbound','manager','Отправлено',json_encode([ManagerReplyQueueService::SEND_BOUNDARY=>
    ['version'=>1,'customer_message_id'=>1,'request_event_id'=>0]])]);
$row=$read()[1];
checkObligation($row['since']===1700000060 && $row['promise'] && $row['task_id']===4, 'late inbound and still open promise');
$event->execute([2,1,'manager_reply_queue','manager',json_encode(['current'=>['operation_id'=>'manual',
    'through_message_id'=>2,'through_request_event_id'=>0]])]);
$message->execute([6,1,'inbound','customer','Кнопка','{"type":"callback"}']);
$row=$read()[1];
checkObligation(!$row['needed'] && $row['since']===null && $row['promise'], 'manual resolution without task closure');
$message->execute([7,1,'inbound','customer','Новый вопрос?', $stamp(1700000240)]);
checkObligation($read()[1]['since']===1700000240, 'next question restores reply urgency');
$message->execute([8,1,'outbound','manager','Ответ','{}']);
checkObligation(!$read()[1]['needed'], 'historical manager answer resolves the question');
$event->execute([3,3,'manager_message_failed','manager','{"category":"suspended"}']);
$row=$read()[3];
checkObligation($row['restricted'] && !$row['needed'] && $row['task_id']===7, 'suspended channel retains task');
$event->execute([4,3,'bot_started','system','{}']);
checkObligation(!$read()[3]['restricted'], 'MAX restart restores the channel');
$message->execute([9,1,'inbound','customer','Пожалуйста, больше не пишите мне!', '{}']);
$row=$read()[1];
checkObligation($row['restricted'] && !$row['needed'] && $row['promise'], 'direct opt out suppresses reply only');
$message->execute([10,1,'inbound','customer','Не звоните, можно ответить в чате?', '{}']);
$row=$read()[1];
checkObligation(!$row['restricted'] && $row['needed'], 'phone preference is not a chat prohibition');
$message->execute([11,1,'inbound','customer','Не пишите', '{"forwarded":true}']);
checkObligation(!$read()[1]['restricted'], 'forward is not a direct instruction');
$message->execute([14,1,'inbound','customer','Спасибо! Прошу больше мне не писать.', '{"linked_message":{"type":"reply"}}']);
checkObligation($read()[1]['restricted'], 'a direct opt-out can reply to an earlier message');
$message->execute([15,1,'inbound','customer','Больше не пишите', '{"linked_message":{"type":"forward"}}']);
checkObligation(!$read()[1]['restricted'], 'a linked forward is not a direct opt-out');
$db->exec("UPDATE lead_tasks SET assigned_manager_id=8 WHERE id IN (3,4)");
$row=$read()[1];
checkObligation(!$row['promise'] && $row['task_id']===null && $row['due']===null, 'late reassignment');
$db->exec("UPDATE lead_tasks SET assigned_manager_id=7 WHERE id=4;
    INSERT INTO lead_tasks VALUES (8,1,7,'open','2099-01-01 10:00:00')");
checkObligation($read()[1]['task_id']===4, 'same deadline prefers a bound task');
$db->exec("UPDATE lead_tasks SET due_at_utc='2100-01-01 10:00:00' WHERE id=4");
$row=$read()[1];
checkObligation(!$row['promise'] && $row['task_id']===8, 'moving promise behind generic task');
$db->exec("DELETE FROM lead_tasks WHERE id IN (4,8)");
checkObligation(!$read()[1]['promise'], 'orphaned binding has no obligation');
$message->execute([12,3,'outbound','manager','Ответ','{}']);
$message->execute([13,3,'inbound','customer','Ещё вопрос?', $stamp(time()+3600)]);
checkObligation($read()[3]['since']===null && $read()[3]['needed'], 'future clock stays unranked');
echo "PASS Manager3 idea obligations, reply and contact boundaries\n";

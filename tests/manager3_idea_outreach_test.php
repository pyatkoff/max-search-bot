<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../services/Manager3IdeaOutreach.php';
require_once __DIR__.'/../services/Manager3IdeaReminders.php';
require_once __DIR__.'/../services/Manager3IdeaInterest.php';

function outreachCheck(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

$db = new class('sqlite::memory:') extends PDO {
    public int $reads = 0;
    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        if (str_starts_with($query, 'SELECT')) ++$this->reads;
        return parent::prepare($query, $options);
    }
};
$db->exec("CREATE TABLE conversations(id INTEGER PRIMARY KEY,project_key TEXT,status TEXT,manager_id INTEGER,
    channel TEXT,customer_id INTEGER,customer_channel_id INTEGER,source_id INTEGER,lead_stage_key TEXT,
    closed_at TEXT,is_test INTEGER DEFAULT 0,external_chat_id TEXT);
    CREATE TABLE customer_channels(id INTEGER PRIMARY KEY,customer_id INTEGER,project_key TEXT,
        channel TEXT,external_user_id TEXT,external_chat_id TEXT);
    CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,
        sender_id TEXT,external_message_id TEXT,channel TEXT,text TEXT,metadata_json TEXT);
    CREATE INDEX by_conversation ON messages(conversation_id,id);
    CREATE TABLE manager_send_attempts(conversation_id INTEGER,state TEXT,result_json TEXT,updated_at TEXT);
    INSERT INTO conversations VALUES (1,'anytour','manager',7,'max',31,23,4,'working',NULL,0,'chat'),
        (2,'anytour','manager',7,'telegram',32,24,5,'won',NULL,0,'same');
    INSERT INTO customer_channels VALUES (23,31,'anytour','max','member','chat'),
        (24,32,'anytour','telegram','guest','same');");
$now = strtotime('2026-12-20 09:00:00 UTC');
$rows = $db->query('SELECT * FROM conversations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$rows[0]['latest_message_id'] = 2;
$rows[1]['latest_message_id'] = 4;
$message = $db->prepare('INSERT INTO messages VALUES(?,?,?,?,?,?,?,?,?)');
$clock = static fn(int $at, array $extra=[]) => json_encode(ConversationRecordClock::stamp($extra,$at));
$message->execute([1,1,'inbound','customer','member','1','max','Интересует раннее бронирование в Турцию',$clock($now-400)]);
$message->execute([2,1,'outbound','manager','7','2','max','Понял, спасибо',$clock($now-300)]);
$message->execute([3,2,'inbound','customer','guest','3','telegram','Напишите мне о турах на НГ',$clock($now-200)]);
$message->execute([4,2,'outbound','manager','7','4','telegram','Как вы отдохнули?',$clock($now-100)]);
$read = static function(?array $batch=null) use ($db,&$rows,$now): array {
    $db->exec('PRAGMA query_only=ON');
    $out = Manager3IdeaOutreach::read($db,7,$batch ?? $rows,$now);
    $db->exec('PRAGMA query_only=OFF');
    return $out;
};
outreachCheck($read([])===[] && $db->reads===0,'no work');
$first = $read();
outreachCheck($db->reads===1 && count($first)===2,'bounded batch');
outreachCheck($first[1]===['last_touch'=>$now-300,'early_interest'=>$now-400,'new_year'=>null,
    'early_sent'=>null,'holiday_sent'=>null,'review_sent'=>null], 'literal interest, no text or IDs');
outreachCheck($first[2]['new_year']===$now-200 && $first[2]['review_sent']===$now-100,'holiday and asked review');
$db->exec('PRAGMA query_only=ON');
$day=86400;
outreachCheck(Manager3IdeaOutreach::read($db,7,$rows,$now-300+$day-1,$day)===[],
    'skip outreach history while the latest confirmed send is under 24 hours old');
outreachCheck(Manager3IdeaOutreach::read($db,7,$rows,$now-300+$day,$day)===[1=>$first[1]],
    'the one-day bound includes the exact second and preserves earlier contacts');
$db->exec('PRAGMA query_only=OFF');
$package="✈️ из Москвы → Египет, Хургада\n📅 12.01 на 🌙 7+1 ночей\n🌴 Test Bay 4*\n🛌 standard, 2 взрослых\n🍽 AI\n🔥 210\u{00a0}000 RUB";
$send=$db->prepare('UPDATE messages SET text=?,metadata_json=? WHERE id=2');
$send->execute([$package."\n".str_replace('210','180',$package),$clock($now-300)]);
outreachCheck(($read()[1]['package_rub']??0)===180000 && !empty($read()[1]['selection_sent']),
    'a direct winter package uses the lowest eligible party total, not the sum');
$db->exec("SAVEPOINT potential;
    ALTER TABLE conversations ADD COLUMN lead_outcome TEXT;
    CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,actor_type TEXT,payload_json TEXT);
    UPDATE messages SET text='Подберите тур в Египет на 7 ночей' WHERE id=1");
$send->execute([str_replace(['210','7+1'],['750','7'],$package),$clock($now-300)]);
$evidence=Manager3IdeaInterest::evidence($db->query('SELECT id input_id,text input_text,metadata_json input_meta
    FROM messages WHERE id=1')->fetch(PDO::FETCH_ASSOC));
$quiet=['needed'=>false,'restricted'=>false,'task_id'=>null,'evidence'=>$evidence];
$row=$rows[0]+['lead_outcome'=>'open'];
$late=$now-300+7*$day;
$estimates=[];
outreachCheck(Manager3IdeaReminders::read($db,7,[$row],[1=>$quiet],$late,$estimates)===[]
    && !empty($estimates[1]['potential']),'a full delivery outside the calendar window is a candidate only');
$estimate=$estimates[1];
$forecast=Manager3IdeaValue::forecasts($db,[$row],[1=>['evidence'=>$evidence]],$late,$settled,$estimates)[1];
outreachCheck(Manager3IdeaReminders::potential($row,$quiet,$forecast,$estimate,isset($settled[1]),$late)!==null
    && Manager3IdeaReminders::potential($row,$quiet,$forecast,$estimate,false,$now-400+14*$day+1)===null,
    'high-value matches can stay visible after a week, never beyond the original request window');
$db->exec("INSERT INTO conversation_events VALUES(1,1,'tour_booking_record','manager','{}')");
$estimates=[];
outreachCheck(Manager3IdeaReminders::read($db,7,[$row],[1=>$quiet],$late,$estimates)===[]
    && !$estimates,'a booking with uncertain status precludes even a potential review');
$db->exec('ROLLBACK TO potential; RELEASE potential');
$send->execute([str_replace('Test Bay','Test Bay, Южный берег',$package),$clock($now-300)]);
outreachCheck(($read()[1]['package_rub']??0)===210000,'a hotel can include a locality before its rating');
$send->execute([str_replace('Test Bay','Test Bay, цена за человека',$package),$clock($now-300)]);
outreachCheck(empty($read()[1]['selection_sent']),'a price qualifier cannot be discarded with a locality');
foreach (['20.12','19.12','31.02','12.01.2026','12.01.2031'] as $date) {
    $send->execute([str_replace('12.01',$date,$package),$clock($now-300)]);
    outreachCheck(empty($read()[1]['selection_sent']), 'no actionable departure '.$date);
}
foreach ([$package.' за человека',str_replace('RUB','USD',$package),'Возвращаюсь к вопросу'."\n".$package,
    'Тур отменён'."\n".$package,'🌴 Отель 4* за 210 000 RUB','Сняли с продажи'."\n".$package] as $body) {
    $send->execute([$body,$clock($now-300)]);
    outreachCheck(empty($read()[1]['selection_sent']), 'unverified or withdrawn package');
}
$send->execute([$package,$clock($now-300,['forwarded'=>true])]);
outreachCheck(empty($read()[1]['selection_sent']),'a forwarded quote cannot trigger review');
$send->execute(['Понял, спасибо',$clock($now-300)]);
$update = $db->prepare('UPDATE messages SET text=?,metadata_json=? WHERE id=1');
foreach (['Хочу тур в РБ','РБ','Что такое раннее бронирование?', 'На прошлый Новый год ездили в Египет',
    'Не хочу раннее бронирование', 'Если будут туры на НГ, то, возможно, подумаю',
    'Напишите о турах на НГ 2026', 'Бронируем на НГ-26', 'С Новым годом!', 'НГ', '«Хочу тур на НГ»', 'Нужны отзывы об отеле'] as $text) {
    $update->execute([$text,$clock($now-400)]);
    $entry = $read()[1] ?? [];
    outreachCheck(empty($entry['new_year'])
        && empty($entry['early_interest']) && empty($entry['review_sent']), 'ambiguous '.$text);
}
$update->execute(['Интересуют туры по РБ',$clock($now-400)]);
outreachCheck($read()[1]['early_interest']===$now-400,'explicit request for tours');
foreach (['Бронируем на НГ 2027', 'Хотим тур на Новый год', 'Подберите отдых на новогодние каникулы'] as $text) {
    $update->execute([$text,$clock($now-400)]);
    outreachCheck($read()[1]['new_year']===$now-400, 'explicit holiday '.$text);
}
$update->execute(['Бронируем на НГ 2027',$clock(strtotime('2025-12-31 20:59:59 UTC'))]);
outreachCheck(empty($read()[1]['new_year']),'previous season');
$update->execute(['Хотим тур на НГ',$clock(strtotime('2025-12-31 21:00:00 UTC'))]);
outreachCheck($read()[1]['new_year']===strtotime('2025-12-31 21:00:00 UTC'),'Moscow year boundary');
foreach (['linked_message','forwarded','is_deleted','is_bot','attachments'] as $key) {
    $update->execute(['Хотим тур на НГ',$clock($now-400,[$key=>true])]);
    outreachCheck(empty($read()[1]['new_year']),'exclude '.$key);
}
$update->execute(['Оставили отзыв, спасибо',$clock($now-400)]);
$db->exec("UPDATE messages SET text='Раннее бронирование и туры на Новый год' WHERE id=2");
$entry = $read()[1];
outreachCheck($entry['early_sent']===$now-300 && $entry['holiday_sent']===$now-300
    && $entry['review_sent']===$now-400 && !$entry['early_interest'] && !$entry['new_year'],'prior touches');
$update->execute(['Вернулись, всё очень понравилось!',$clock($now-400)]);
outreachCheck($read()[1]['review_sent']===$now-400,'trip feedback');
foreach (['Пожалуйста, больше не пишите мне!', 'Мы уже купили тур', 'Не присылайте мне предложения',
    'Мы передумали, спасибо', 'Не интересно', 'Отпишите от рассылки','Хочу отписаться'] as $text) {
    $update->execute([$text,$clock($now-400)]);
    outreachCheck(!isset($read()[1]),'stop '.$text);
}
$update->execute(['Интересует раннее бронирование',$clock($now-400)]);
foreach (["messages SET metadata_json='{}' WHERE id=2","messages SET external_message_id=NULL WHERE id=2",
    "messages SET sender_id='8' WHERE id=2","messages SET channel='telegram' WHERE id=1",
    "messages SET metadata_json=".$db->quote($clock($now+1))." WHERE id=2",
    "conversations SET manager_id=8 WHERE id=1","conversations SET source_id=5 WHERE id=1",
    "conversations SET is_test=1 WHERE id=1","conversations SET closed_at='2025-01-01' WHERE id=1",
    "customer_channels SET external_chat_id='another' WHERE id=23"] as $change) {
    $db->exec('SAVEPOINT state');
    $db->exec('UPDATE '.$change);
    outreachCheck(array_keys($read())===[2],'changed proof '.$change);
    $db->exec('ROLLBACK TO state; RELEASE state');
}
foreach (['processing','unknown','rejected'] as $state) {
    $db->exec("INSERT INTO manager_send_attempts(conversation_id,state) VALUES(1,'$state')");
    outreachCheck(array_keys($read())===[2],'do not retry '.$state);
    $db->exec('DELETE FROM manager_send_attempts');
}
foreach (['not_dispatched','attempt_context_changed','blocked'] as $category) {
    $db->prepare("INSERT INTO manager_send_attempts VALUES(1,'rejected',?,?)")->execute([
        json_encode(['failure'=>['category'=>$category]]),gmdate('Y-m-d H:i:s',$now-301)]);
    outreachCheck(isset($read()[1])===($category!=='blocked'),'newer successful native send '.$category);
    $db->exec("UPDATE manager_send_attempts SET updated_at='".gmdate('Y-m-d H:i:s',$now-300)."'");
    outreachCheck(!isset($read()[1]),'ambiguous chronology');
    $db->exec('DELETE FROM manager_send_attempts');
}
$update->execute(['Подумаю и отпишусь',$clock($now-400)]);
outreachCheck(isset($read()[1]),'will reply is not a refusal');
$update->execute(['Интересует раннее бронирование',$clock($now-400)]);
outreachCheck($read()[1]['early_sent']===null,'first discussion does not count as a reminder');
$message->execute([5,1,'inbound','customer','member','5','max','Не пишите мне',$clock($now-200)]);
outreachCheck(!isset($read()[1]),'tail changed');
$message->execute([6,1,'inbound','customer','member','6','max','Спасибо',$clock($now-150)]);
$message->execute([7,1,'outbound','manager','7','7','max','Понял',$clock($now-100)]);
$rows[0]['latest_message_id']=7;
outreachCheck(!isset($read()[1]),'older opt-out survives a courtesy');
$db->exec("UPDATE messages SET text='Не звоните мне' WHERE id=5;
    UPDATE messages SET text='Мы уже купили тур' WHERE id=3");
outreachCheck(array_keys($read())===[1,2],'no calls is not a chat ban, past purchase permits trip review');
$db->exec("UPDATE messages SET sender_id='8',text='Напоминаю о раннем бронировании' WHERE id=2");
$db->exec("UPDATE messages SET metadata_json=".$db->quote($clock($now-150,['attachments'=>[1]]))." WHERE id=6");
outreachCheck($read()[1]['early_sent']===$now-300,'former owner reminder survives a later attachment');
$rows[0]['lead_outcome']='won';
$db->exec("UPDATE messages SET text='Мы уже купили тур' WHERE id=5");
outreachCheck(isset($read()[1]),'confirmed sale outcome permits trip review');
$db->exec("UPDATE messages SET text='Не звоните мне' WHERE id=5");
unset($rows[0]['lead_outcome']);
$message->execute([8,1,'inbound','customer','member','8','max','Спасибо',$clock($now-80)]);
$rows[0]['latest_message_id']=8;
outreachCheck(!isset($read()[1]),'manual no-reply must not become outreach');
$db->exec('UPDATE messages SET metadata_json='.$db->quote($clock($now-400*86400)).' WHERE conversation_id=1');
for ($i=9; $i<=74; $i++) {
    $message->execute([$i,1,'inbound','customer','member',(string)$i,'max','Тур',$clock($now-399*86400)]);
}
$message->execute([75,1,'inbound','customer','member','75','max','Хотим тур на Новый год',$clock($now-50)]);
$message->execute([76,1,'outbound','manager','7','76','max','Уточню',$clock($now-20)]);
$rows[0]['latest_message_id']=76;
outreachCheck($read()[1]['new_year']===$now-50,'past trip does not obscure a recent request');
$db->exec("UPDATE messages SET text='БОЛЬШЕ НЕ ПИШИТЕ' WHERE id=1");
outreachCheck(!isset($read()[1]),'old stop survives the lookback');
$db->exec("UPDATE messages SET text='Тур' WHERE id=1; UPDATE messages SET metadata_json="
    .$db->quote($clock($now-1000))." WHERE conversation_id=1 AND id<75");
outreachCheck(!isset($read()[1]),'incomplete recent history');

// A customer who cancelled the wait and kept shopping is not asking for a reply.
// Exercise the real read ACL and native button/receipt formats, with no writes.
require_once __DIR__.'/../services/NativeReviewEvidence.php';
(new ReflectionProperty(ConversationDb::class,'pdo'))->setValue(null,$db);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
$db->exec("ALTER TABLE conversations ADD COLUMN lead_outcome TEXT;
    ALTER TABLE conversations ADD COLUMN last_message_at TEXT;
    ALTER TABLE conversations ADD COLUMN started_at TEXT;
    CREATE TABLE projects(id INTEGER PRIMARY KEY,project_key TEXT,display_name TEXT,is_active INTEGER);
    CREATE TABLE managers(id INTEGER PRIMARY KEY,login TEXT,display_name TEXT,role TEXT,email TEXT,is_active INTEGER,is_working INTEGER);
    CREATE TABLE manager_projects(manager_id INTEGER,project_id INTEGER);
    CREATE TABLE manager_regional_access(manager_id INTEGER,project_id INTEGER,regional_scope_required INTEGER);
    CREATE TABLE conversation_sources(id INTEGER PRIMARY KEY,primary_group_id INTEGER,fallback_mode TEXT,
        fallback_group_id INTEGER,fallback_after_minutes INTEGER,is_active INTEGER);
    CREATE TABLE manager_group_members(manager_id INTEGER,group_id INTEGER);
    CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,
        actor_type TEXT,actor_id TEXT,payload_json TEXT,created_at TEXT);
    CREATE INDEX idx_conversation_events_type ON conversation_events(event_type,created_at);
    CREATE INDEX idx_conversation_events_conversation ON conversation_events(conversation_id,id);
    INSERT INTO managers VALUES(7,'test','Test','manager',NULL,1,0),(8,'owner','Owner','admin',NULL,1,1);
    INSERT INTO manager_projects VALUES(7,1),(8,1);
    INSERT INTO conversation_sources VALUES(4,4,'none',NULL,0,1),(5,5,'none',NULL,0,1);
    INSERT INTO manager_group_members VALUES(7,4)");
$db->prepare("INSERT INTO projects VALUES(1,'anytour',?,1)")->execute([ProjectConfig::get('brand.name','anytour')]);
$event=$db->prepare("INSERT INTO conversation_events VALUES(?,?,?,'customer',NULL,?,?)");
$result=TourResultsService::messageText();
foreach ([3=>'max',4=>'telegram'] as $id=>$channel) {
    $start=$id*100;
    $time=$now-100+$id;
    $db->exec("INSERT INTO conversations VALUES($id,'anytour','ai',NULL,'$channel',$id,$id,$id+1,'new',NULL,0,'chat$id','open',NULL,NULL);
        INSERT INTO customer_channels VALUES($id,$id,'anytour','$channel','member$id','chat$id')");
    foreach (['waiting_manager'=>['source'=>'manager_dispatch','trip_after_message_id'=>$start],
        'ai_resumed'=>['reason'=>'handoff_cancelled']] as $type=>$fields) {
        $offset=$type==='ai_resumed'?2:0;
        $event->execute([$start+$offset,$id,$type,$clock($time+$offset,$fields),gmdate('Y-m-d H:i:s',$time+$offset)]);
    }
    $message->execute([$start,$id,'inbound','customer',"member$id",'x',$channel,
        $id===3?'Подключите менеджера':'g1_0123abcd_manager_request',$clock($time,['type'=>$id===3?'message':'callback'])]);
    $message->execute([$start+1,$id,'outbound','ai',null,null,$channel,ManagerRequestService::onlineMessageText(),
        $clock($time+1,['has_buttons'=>true])]);
    $message->execute([$start+2,$id,'inbound','customer',"member$id",'y',$channel,
        $id===3?'back_check':'tours_checked',$clock($time+2,['type'=>'callback'])]);
    if ($id===3) $message->execute([$start+3,$id,'inbound','customer',"member$id",'z',$channel,
        'g1_0123abcd_show_tours',$clock($time+3,['type'=>'callback'])]);
    else $message->execute([$start+3,$id,'outbound','ai',null,null,$channel,$result,
        $clock($time+3,['has_buttons'=>true,'quality_reply'=>['version'=>1,'kind'=>'search_results',
            'text_sha256'=>hash('sha256',$result),'search_button'=>true]])]);
}
$search=static function(int $actor=7,string $role='manager',int $later=0) use ($db,$now): array {
    $db->exec('PRAGMA query_only=ON');
    try { return Manager3SelfSearch::rows($db,$actor,$role,$now+$later); }
    finally { $db->exec('PRAGMA query_only=OFF'); }
};
$max=['id'=>3,'channel'=>'max','at'=>gmdate('Y-m-d\TH:i:s\Z',$now-94)];
$tg=['id'=>4,'channel'=>'telegram','at'=>gmdate('Y-m-d\TH:i:s\Z',$now-93)];
outreachCheck($search()===[$max] && $search(8,'admin')===[$tg,$max],'returned search is private, scoped and newest first');
outreachCheck($search(7,'admin')===[] && $search(99)===[] && $search(later:7*86400-98)===[$max]
    && $search(later:7*86400-97)===[],'role and weekly boundary');
// MAX may label the enclosing button message as bot-authored. Keep the
// external callback receipt, customer identity and a separate search result.
$db->exec('SAVEPOINT parent_bot');
$marked=static fn(int $at)=>$clock($at,['type'=>'callback','source_key'=>'max:default','is_bot'=>true]);
$mark=$db->prepare('UPDATE messages SET metadata_json=? WHERE id=?');
foreach ([302,303] as $mid) $mark->execute([$marked($now-97+$mid-300),$mid]);
outreachCheck($search()===[],'ambiguous MAX button alone is not customer input');
$receipt=$clock($now-93,['has_buttons'=>true,'quality_reply'=>['version'=>1,'kind'=>'search_results',
    'text_sha256'=>hash('sha256',$result),'search_button'=>true]]);
$message->execute([304,3,'outbound','ai',null,null,'max',$result,$receipt]);
$sent=['id'=>3,'channel'=>'max','at'=>gmdate('Y-m-d\TH:i:s\Z',$now-93)];
outreachCheck($search()===[$sent],'MAX return from text handoff survives parent bot flag with a verified result');
$mark->execute([$marked($now-97),300]);
$db->exec("UPDATE messages SET text='source_choice_manager' WHERE id=300");
outreachCheck($search()===[$sent],'verified MAX manager control and subsequent search');
foreach ([
    "UPDATE messages SET sender_id='other' WHERE id=302",
    "UPDATE messages SET external_message_id=NULL WHERE id=303",
    "UPDATE messages SET metadata_json=json_remove(metadata_json,'$.source_key') WHERE id=302",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$.type','message') WHERE id=300",
    "UPDATE messages SET text='other' WHERE id=300",
    "UPDATE messages SET text='not_a_control' WHERE id=303",
    "UPDATE messages SET text='copied result' WHERE id=304",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$.is_bot',json('true')) WHERE id=304",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$.linked_message',json_object('type','forward')) WHERE id=303",
] as $change) {
    $db->exec("SAVEPOINT negative; $change");
    outreachCheck($search()===[],'do not trust unrelated bot, control or sender');
    $db->exec('ROLLBACK TO negative; RELEASE negative');
}
// A second press on the MAX entry while waiting is recorded before the
// dispatcher ignores it. Only a separate verified result proves the search.
$db->exec("SAVEPOINT again; DELETE FROM messages WHERE id=301");
$message->execute([301,3,'inbound','customer','member3','again','max','source_choice_manager',$marked($now-96)]);
outreachCheck($search()===[$sent],'same entry pressed while waiting does not erase the later verified search');
$db->exec("UPDATE messages SET text='source_choice_ai' WHERE id=301");
outreachCheck($search()===[$sent],'the alternative entry also requires a cancellation and a confirmed search');
foreach ([
    "UPDATE messages SET text='unchecked_button' WHERE id=301",
    "UPDATE messages SET sender_id='other' WHERE id=301",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$.source_key','different') WHERE id=301",
    "DELETE FROM messages WHERE id=302",
    "DELETE FROM messages WHERE id=303",
    "DELETE FROM messages WHERE id=304",
    "UPDATE messages SET text='other' WHERE id=304",
] as $change) {
    $db->exec("SAVEPOINT neg; $change");
    outreachCheck($search()===[],'a repeated entry needs the same source, actor and separate result');
    $db->exec('ROLLBACK TO neg; RELEASE neg');
}
$db->exec('ROLLBACK TO again; RELEASE again');
$db->exec('ROLLBACK TO parent_bot; RELEASE parent_bot');
$db->exec("SAVEPOINT tg_bot; UPDATE messages SET metadata_json=json_set(metadata_json,'$.is_bot',json('true')) WHERE id=402");
outreachCheck($search(8,'admin')===[$max],'MAX parent exception never changes Telegram');
$db->exec('ROLLBACK TO tg_bot; RELEASE tg_bot');
foreach ([
    ['back_check'],
    ['edit_params','back_check'],
    ['edit_params','edit_date','month_change_04.2027','pick_date_18.04.2027'],
    ['edit_params','edit_meal','meal_5']
] as $navigation) {
    $db->exec('SAVEPOINT edit');
    $mid=304;
    foreach ($navigation as $action) {
        $message->execute([$mid,3,'inbound','customer','member3','n'.$mid,'max',$action==='edit_params'?'g1_0123abcd_edit_params':$action,
            $clock($now-93,['type'=>'callback'])]);
        ++$mid;
    }
    outreachCheck($search()===[],'editing parameters does not itself prove a new search');
    $message->execute([$mid,3,'inbound','customer','member3','t','max','g1_0123abcd_show_tours',
        $clock($now-92,['type'=>'callback'])]);
    outreachCheck($search()===[array_replace($sent,['at'=>gmdate('Y-m-d\TH:i:s\Z',$now-92)])],
        'renewed search after a parameter edit is visible once');
    $db->exec('ROLLBACK TO edit; RELEASE edit');
}
$db->exec('SAVEPOINT later_reply');
$reply=$clock($now-93,['type'=>'message','linked_message'=>['type'=>'reply']]);
$message->execute([304,3,'inbound','customer','member3','budget','max','До 100 тысяч на всех',$reply]);
outreachCheck($search()===[$max],'a later direct reply does not erase the existing search or change its age');
$db->exec("UPDATE messages SET text='Не пишите мне' WHERE id=304");
outreachCheck($search()===[],'later decline still closes the earlier search');
$db->exec('ROLLBACK TO later_reply; RELEASE later_reply');
// The conversational questionnaire has no wizard_value_applied events.
// Test actual follow-up prompts and separate replies after a verified return.
require_once __DIR__.'/../services/MissingFieldQuestionService.php';
$db->exec("SAVEPOINT questionnaire; DELETE FROM messages WHERE id=303");
$mark->execute([$marked($now-95),302]);
$mid=301;
foreach (['city'=>'Пермь','country'=>'Египет','adults'=>'3'] as $name=>$answer) {
    $mid+=2;
    $when=$now-396+$mid;
    $message->execute([$mid,3,'outbound','ai',null,null,'max',MissingFieldQuestionService::question($name),$clock($when,[])]);
    $message->execute([$mid+1,3,'inbound','customer','member3','field'.$mid,'max',$answer,
        $clock($when+1,['type'=>'message','source_key'=>'max:default'])]);
    if ($name!=='adults') outreachCheck($search()===[],'one or two inferred answers alone are insufficient');
}
$partial=['id'=>3,'channel'=>'max','at'=>gmdate('Y-m-d\TH:i:s\Z',$when+1)];
outreachCheck($search()===[$partial],'three different precise question-answer pairs resume observation without wizard receipts');
foreach ([
    "UPDATE messages SET text='Общий вопрос' WHERE id=305",
    "UPDATE messages SET sender_id='other' WHERE id=306",
    "UPDATE messages SET external_message_id=NULL WHERE id=306",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$.source_key','different') WHERE id=306",
    "UPDATE messages SET text='Спасибо' WHERE id=304",
    "UPDATE messages SET text='Понятно' WHERE id=306",
    "UPDATE messages SET text='Спасибо' WHERE id=308",
    "UPDATE messages SET text=(SELECT text FROM messages WHERE id=303) WHERE id=305",
    "INSERT INTO messages SELECT 309,3,'inbound','customer','member3','stop','max','Не пишите мне',metadata_json FROM messages WHERE id=308",
    "INSERT INTO messages SELECT 309,3,'inbound','customer','member3','edit','max','edit_params',metadata_json FROM messages WHERE id=302",
] as $change) {
    $db->exec("SAVEPOINT neg; $change");
    outreachCheck($search()===[],'partial search requires adjacent evidence from one customer without a reset or opt-out');
    $db->exec('ROLLBACK TO neg; RELEASE neg');
}
$db->exec('ROLLBACK TO questionnaire; RELEASE questionnaire');
// Continued search before the results page. Require two different customer
// inputs and two different applied fields after the documented cancellation.
$db->exec('SAVEPOINT wizard; DELETE FROM messages WHERE id=303');
foreach ([303=>['city','Казань','2'],304=>['adults','2','2']] as $id=>[$field,$text,$value]) {
    $time=$now-396+$id;
    $message->execute([$id,3,'inbound','customer','member3','s'.$id,'max',$text,$clock($time,['type'=>'message'])]);
    $applied=$clock($time,['version'=>1,'origin'=>'existing_wizard_step_application','input_message_id'=>(string)$id,
        'input_kind'=>'message','input_text_sha256'=>hash('sha256',$text),'field'=>$field,'storage_value'=>$value]);
    $db->prepare("INSERT INTO conversation_events VALUES(?,3,'wizard_value_applied','system',NULL,?,?)")
        ->execute([$id,$applied,gmdate('Y-m-d H:i:s',$time)]);
    if ($id===303) outreachCheck($search()===[],'one field does not prove a continuing search');
}
outreachCheck($search()===[array_replace($max,['at'=>gmdate('Y-m-d\TH:i:s\Z',$now-92)])],
    'two recorded wizard applications after return establish an in-progress search');
foreach ([
    "UPDATE messages SET text='другой ввод' WHERE id=303",
    "UPDATE conversation_events SET actor_type='customer' WHERE id=303",
    "UPDATE conversation_events SET payload_json=json_set(payload_json,'$.field','city') WHERE id=304",
    "UPDATE conversation_events SET payload_json=json_set(payload_json,'$.input_message_id','303') WHERE id=304",
    "INSERT INTO messages SELECT 305,3,'inbound','customer','member3','x','max','Уже купили тур',metadata_json FROM messages WHERE id=304",
] as $change) {
    $db->exec("SAVEPOINT invalid; $change");
    outreachCheck($search()===[],'missing evidence or a later refusal suppresses a partial wizard search');
    $db->exec('ROLLBACK TO invalid; RELEASE invalid');
}
$db->exec('ROLLBACK TO wizard; RELEASE wizard');
foreach ([
    "DELETE FROM messages WHERE id=303",
    "UPDATE messages SET text='show_tours' WHERE id=302",
    "UPDATE messages SET sender_id='other' WHERE id=303",
    "UPDATE messages SET text='restart' WHERE id=303",
    "UPDATE messages SET text='Не пишите мне' WHERE id=300",
    "UPDATE messages SET text='Помощь менеджера не нужна' WHERE id=300",
    "UPDATE messages SET text='Уже всё оформили' WHERE id=300",
    "UPDATE customer_channels SET external_chat_id='another' WHERE id=3",
    "UPDATE messages SET metadata_json='{}' WHERE id=303",
    "UPDATE conversations SET is_test=1 WHERE id=3",
    "DELETE FROM conversations WHERE id=2; DELETE FROM messages WHERE conversation_id=2;
        UPDATE conversations SET id=2 WHERE id=3; UPDATE messages SET conversation_id=2 WHERE conversation_id=3;
        UPDATE conversation_events SET conversation_id=2 WHERE conversation_id=3",
    "UPDATE conversations SET manager_id=7 WHERE id=3",
    "UPDATE conversations SET status='waiting_manager' WHERE id=3",
    "UPDATE conversations SET lead_outcome='won' WHERE id=3",
    "UPDATE conversation_events SET actor_type='system' WHERE id=302",
    "UPDATE conversation_events SET payload_json='{}' WHERE id=302",
    "UPDATE conversation_events SET payload_json=json_set(payload_json,'$.reason','other') WHERE id=302",
    "INSERT INTO manager_send_attempts(conversation_id,state) VALUES(3,'pending')",
    "UPDATE conversation_events SET payload_json=json_set(payload_json,'$.trip_after_message_id',400) WHERE id=300",
    "INSERT INTO conversation_events SELECT 304,3,'bot_started','system',NULL,payload_json,created_at FROM conversation_events WHERE id=302",
    "INSERT INTO messages SELECT 304,3,'outbound','manager','7','reply','max','Ответ',metadata_json FROM messages WHERE id=303",
    "INSERT INTO messages SELECT 304,3,'inbound','customer','member3','no','max','Уже купили тур',json_set(metadata_json,'$.type','message') FROM messages WHERE id=303",
    "DELETE FROM manager_group_members",
    "UPDATE managers SET is_active=0 WHERE id=7",
] as $change) {
    $db->exec("SAVEPOINT change; $change");
    outreachCheck($search()===[],'uncertain or obsolete search suppressed: '.$change);
    $db->exec('ROLLBACK TO change; RELEASE change');
}
$db->exec("UPDATE messages SET text='Просто текст без подтверждения' WHERE id=403");
outreachCheck($search(8,'admin')===[$max],'do not trust a copied result marker after a message edit');
$db->exec('UPDATE messages SET text='.$db->quote($result).' WHERE id=403');
for ($i=5;$i<=209;++$i) {
    $start=$i*100;
    $db->exec("INSERT INTO conversations SELECT $i,project_key,status,manager_id,channel,customer_id,
            customer_channel_id,source_id,lead_stage_key,closed_at,is_test,external_chat_id,lead_outcome,last_message_at,started_at
            FROM conversations WHERE id=3;
        INSERT INTO conversation_events SELECT id-300+$start,$i,event_type,actor_type,actor_id,
            CASE WHEN id=300 THEN json_set(payload_json,'$.trip_after_message_id',$start) ELSE payload_json END,created_at
            FROM conversation_events WHERE conversation_id=3;
        INSERT INTO messages SELECT id-300+$start,$i,direction,sender_type,sender_id,external_message_id,channel,text,metadata_json
            FROM messages WHERE conversation_id=3");
}
$db->reads=0;
$batch=$search();
outreachCheck(count($batch)===206 && $batch[0]['id']===209 && $batch[205]===$max && $db->reads<=12,
    'scope and message reads are batched past 200, with stable tie order');
echo "PASS Manager3 outreach evidence, opt-outs, ownership, prior contacts and season\n";

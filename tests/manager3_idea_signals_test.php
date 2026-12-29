<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__.'/../services/Manager3IdeaSignals.php';

final class IdeaSignalsDb extends PDO
{
    public int $calls = 0;
    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        ++$this->calls;
        return parent::prepare($query,$options);
    }
}

function signalsCheck(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

$pdo = new IdeaSignalsDb('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE conversations(id INTEGER PRIMARY KEY,project_key TEXT,channel TEXT,status TEXT,
        manager_id INTEGER,is_test INTEGER DEFAULT 0,closed_at TEXT,source_id INTEGER,customer_id INTEGER,customer_channel_id INTEGER);
    CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,
        sender_id TEXT,text TEXT,created_at TEXT,channel TEXT,metadata_json TEXT);
    CREATE INDEX by_conversation ON messages(conversation_id,id);
    CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,actor_id INTEGER,payload_json TEXT);
    CREATE INDEX by_event ON conversation_events(conversation_id,id);
    CREATE TABLE manager_personal_workspace_states(manager_id INTEGER PRIMARY KEY,state_json TEXT);
    CREATE TABLE manager_preparation_queue_policies(project_key TEXT PRIMARY KEY,rule_json TEXT);
    CREATE TABLE manager_prepared_replies(job_id TEXT PRIMARY KEY,conversation_id INTEGER,manager_id INTEGER,
        project_key TEXT,context_revision TEXT,instruction_revision TEXT,latest_message_id INTEGER,status TEXT,
        proposal_json TEXT,proposal_sha256 TEXT,created_at TEXT,prepared_at TEXT,expires_at TEXT,
        customer_input_revision TEXT,purpose TEXT,preparation_policy_revision TEXT,ghost_id TEXT,
        requested_by_manager_id INTEGER,viewer_access_revision TEXT)");
$ddl = file_get_contents(__DIR__.'/../migrations/121_sol_dialogue_assessments.sql');
$pdo->exec(preg_replace(['/^ +KEY idx_sol_dialogue_window .*$/m','/ ENGINE=InnoDB[^;]+;/'],['',';'],$ddl));

$now = time()-7200;
$stamp = static fn(array $meta=[])=>json_encode(ConversationRecordClock::stamp($meta,$now),JSON_THROW_ON_ERROR);
$add = static function(int $cid,int $id,string $text,array $meta=[],string $sender='customer') use($pdo,$stamp,$now): void {
    $q = $pdo->prepare("INSERT INTO messages VALUES(?,?,?,?,NULL,?,?,'max',?)");
    $q->execute([$id,$cid,$sender==='customer'?'inbound':'outbound',$sender,$text,gmdate('Y-m-d H:i:s',$now),$stamp($meta)]);
};
$score = static function(int $cid,int $id) use($pdo,$now): void {
    $pdo->prepare("INSERT INTO sol_dialogue_assessments VALUES(?,?,?,1,83,'high','booking')")->execute([$id,$cid,$now]);
};
$ghost = static function(int $cid,int $owner=7,bool $draft=true) use($pdo,$now): string {
    $source = ManagerPreparationEligibility::ghostSource($pdo,$cid);
    $id = $source['id'];
    $job = ManagerPreparedReplyService::automaticJobId($cid,$id);
    $proposal = ManagerAiDraftProposal::json(['ok'=>true,'should_draft'=>$draft,'draft'=>$draft?'PRIVATE_DRAFT':null,
        'next_action'=>$draft?'prepare_selection':'no_contact','reason'=>'PRIVATE_REASON','checks'=>[],
        'evidence_message_ids'=>[$id],'history_incomplete'=>false]);
    $hash = hash('sha256',$proposal);
    $pdo->prepare("INSERT INTO manager_prepared_replies VALUES(?,?,?,'anytour',?,?,?,'ready',?,?,?,?,?,?,'background',NULL,?,NULL,NULL)")
        ->execute([$job,$cid,$owner,str_repeat('b',64),hash('sha256',ManagerAiDraftService::instructions()),$id,$proposal,$hash,
            gmdate('Y-m-d H:i:s',$now),gmdate('Y-m-d H:i:s',$now+5),gmdate('Y-m-d H:i:s',$now+3605),$source['revision'],
            ManagerPreparedReplyService::ghostId($job,$hash)]);
    return $job;
};
$rows = static fn()=>$pdo->query("SELECT c.*,(SELECT MAX(m.id) FROM messages m WHERE m.conversation_id=c.id) latest_message_id
    FROM conversations c ORDER BY c.id")->fetchAll(PDO::FETCH_ASSOC);
$read = static function(?array $page=null) use($rows,$pdo): array {
    $page ??= $rows();
    $pdo->calls = 0;
    $pdo->exec('PRAGMA query_only=ON');
    try { return Manager3IdeaSignals::read($pdo,7,$page); }
    finally { $pdo->exec('PRAGMA query_only=OFF'); }
};

for ($cid=1;$cid<=100;$cid++) {
    $pdo->exec("INSERT INTO conversations(id,project_key,channel,status,manager_id,customer_id) VALUES($cid,'anytour','max','manager',7,$cid)");
    $add($cid,$cid*1000,'PRIVATE_INPUT');
    $score($cid,$cid*1000);
}
$ghost(1);
$one = $read([$rows()[0]]);
$count = $pdo->calls;
signalsCheck($one[1]['ghost_ready'] && $one[1]['next_action']==='prepare_selection' && $one[1]['sol']['purchase_30d_pct']===83,
    'current ready proposal and matched forecast survive historical preview expiry');
$many = $read();
signalsCheck(count($many)===100 && $pdo->calls===$count && $count<=5 && !str_contains(json_encode($many),'PRIVATE_'),
    'constant read count and no text in ranking inputs');
signalsCheck(!$many[2]['ghost_ready'] && $many[2]['next_action']===null,'missing draft neutral');
$ghost(2,7,false);
$ghost(3,8);
$ghost(4);
$pdo->exec("UPDATE manager_prepared_replies SET proposal_json='{}' WHERE conversation_id=4");
$ghost(5);
$pdo->exec("UPDATE messages SET text='edited' WHERE id=5000");
$pdo->exec("UPDATE conversations SET manager_id=8 WHERE id=6;
    UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=7;
    UPDATE conversations SET is_test=1 WHERE id=8;
    UPDATE conversations SET closed_at='closed' WHERE id=9;
    UPDATE sol_dialogue_assessments SET priority='bad' WHERE conversation_id=10;
    UPDATE sol_dialogue_assessments SET recorded_at_unix=recorded_at_unix-1 WHERE conversation_id=11;
    UPDATE sol_dialogue_assessments SET version=2 WHERE conversation_id=12;
    UPDATE sol_dialogue_assessments SET recorded_at_unix=recorded_at_unix+10000 WHERE conversation_id=13;
    UPDATE sol_dialogue_assessments SET conversation_id=1 WHERE conversation_id=14");
$ghost(7,0);
$page = $rows();
$add(15,15001,'new input');
$add(16,16001,'answered',[],'manager');
$add(17,17001,'button',['type'=>'callback']);
$add(18,18001,'обычный ответ',['ghost_bot_reply_for'=>18000],'ai');
$add(19,19001,'СПАСИБО большое! …');
$add(20,20001,'Благодарю. Сколько стоит?');
$add(21,21001,'и вам',['attachments'=>[['type'=>'image']]]);
$add(22,22001,'спасибо'.str_repeat(' ',250).'ещё вопрос');
$add(23,23001,'и вам');
$add(24,24001,'/start campaign');
$ghost(29);
$ghost(30);
$ghost(31);
$ghost(32);
$pdo->exec("UPDATE manager_prepared_replies SET instruction_revision=context_revision WHERE conversation_id=29;
    UPDATE manager_prepared_replies SET ghost_id=context_revision WHERE conversation_id=30;
    UPDATE manager_prepared_replies SET status='pending' WHERE conversation_id=31;
    UPDATE manager_prepared_replies SET latest_message_id=1234 WHERE conversation_id=32");
signalsCheck(!isset($read($page)[15]),'stale page rejected on a same-second arrival');
$r = $read();
signalsCheck(!$r[2]['ghost_ready'] && $r[2]['next_action']==='no_contact','a refusal is not a ready answer');
signalsCheck(!$r[3]['ghost_ready'] && !$r[4]['ghost_ready'] && !$r[5]['ghost_ready'],'foreign, corrupt and edited receipts ignored');
signalsCheck($r[7]['sol']['priority']==='high' && !$r[7]['ghost_ready'],'queue gets forecast only');
foreach ([6,8,9,16,17,18,24] as $cid) signalsCheck(!isset($r[$cid]),'ineligible source '.$cid);
foreach (range(10,15) as $cid) signalsCheck($r[$cid]['sol']===null,'stale or malformed prediction '.$cid);
foreach (range(29,32) as $cid) signalsCheck(!$r[$cid]['ghost_ready'],'stale or invalid receipt '.$cid);
foreach ([19=>true,20=>false,21=>false,22=>false,23=>true] as $cid=>$value) signalsCheck($r[$cid]['courtesy']===$value,'courtesy '.$cid);

$ack = static fn(int $id)=>['ghost_handoff_ack_for'=>$id,'has_buttons'=>true];
$job = $ghost(25,0);
$add(25,25001,'handoff',$ack(25000),'ai');
$event = static function(int $cid,string $type,array $meta) use($pdo,$stamp): void {
    $pdo->prepare('INSERT INTO conversation_events(conversation_id,event_type,actor_id,payload_json) VALUES(?,?,7,?)')
        ->execute([$cid,$type,$stamp($meta)]);
};
$event(25,'manager_waiting_ghost_at_take',['job_id'=>$job]);
$add(26,26001,'second');
$ghost(26);
$add(26,26002,'delayed',$ack(26000),'ai');
$event(26,'waiting_manager',['source'=>'manager_dispatch','trip_after_message_id'=>26000]);
$add(27,27001,'second');
$add(27,27002,'delayed',$ack(27000),'ai');
$add(28,28001,'reply',[],'manager');
$add(28,28002,'new customer');
$add(28,28003,'delayed',$ack(28000),'ai');
$event(28,'waiting_manager',['source'=>'manager_dispatch','trip_after_message_id'=>28000]);
$r = $read();
signalsCheck($r[25]['ghost_ready'] && $r[25]['sol']['priority']==='high' && $r[25]['input_id']===25000,'verified take and greeting');
signalsCheck($r[26]['ghost_ready'] && $r[26]['sol']===null && $r[26]['input_id']===26001,'burst uses newest turn only');
signalsCheck(!isset($r[27]) && !isset($r[28]),'unverified or interrupted handoff');
$policy = ManagerPreparationPolicy::apply(null,['scope'=>'all','enabled'=>false]);
$pdo->prepare("INSERT INTO manager_preparation_queue_policies VALUES('anytour',?)")->execute([json_encode($policy)]);
$r = $read();
signalsCheck(!$r[25]['ghost_ready'] && $r[26]['ghost_ready'],'queue policy remains binding after take');
$pdo->exec('DELETE FROM manager_preparation_queue_policies');
$event(25,'manager_reassigned',[]);
signalsCheck(!$read()[25]['ghost_ready'],'later assignment invalidates a queue receipt');
$pdo->prepare('INSERT INTO manager_personal_workspace_states VALUES(7,?)')->execute([json_encode(['ai_preparation'=>$policy])]);
signalsCheck(!$read()[1]['ghost_ready'],'disabled preparation policy');
$pdo->exec('DELETE FROM manager_personal_workspace_states; DROP TABLE sol_dialogue_assessments');
$r = $read();
signalsCheck($r[1]['sol']===null && $r[1]['ghost_ready'],'missing optional forecast store does not suppress Ghost');
$pdo->exec('DROP TABLE manager_prepared_replies');
signalsCheck($read()[1]['input_id']===1000,'missing Ghost storage preserves current customer turn');
foreach ([33=>'Готовы бронировать!',34=>'Давайте забронируем этот тур',35=>'Я готова оплатить.',
    36=>'Мы не готовы бронировать',37=>'Готовы бронировать?',38=>'Бронируйте, если цена не вырастет',
    39=>'Бронируйте!',40=>'Как забронировать?',41=>'«Бронируйте!»',42=>'Давайте оформлять тур',
    43=>'Готовы внести предоплату!',44=>'Оформляем документы?'] as $cid=>$text) {
    $add($cid,$cid*1000+1,$text,$cid===39 ? ['forwarded'=>true] : []);
}
$signals = $read();
foreach (['Ищем на троих. Завтра хочу забронировать тур','В среду забронирую. Нужен прямой рейс.',
    'Во вторник мы забронируем этот вариант!'] as $sentence) {
    signalsCheck(Manager3IdeaSignals::intent($sentence,[])['ready_to_book'],'dated decision');
    foreach ([['forwarded'=>true],['type'=>'callback'],['is_bot'=>true]] as $bad) {
        signalsCheck(!Manager3IdeaSignals::intent($sentence,$bad)['ready_to_book'],'untrusted dated decision');
    }
}
foreach (['В среду забронирую?', 'В среду забронирую. Если успею.', 'Завтра забронирую. Хотя нет.',
    'Я передумала. Завтра забронирую.', 'Он сказал. Завтра забронирую.', '«В среду забронирую»',
    'В среду забронирую у других', 'В среду забронирую. Но не этот тур',
    'Завтра забронирую. '.str_repeat('а',241)] as $sentence) {
    signalsCheck(!Manager3IdeaSignals::intent($sentence,[])['ready_to_book'],'no clear commitment');
}
foreach (['С 23 марта на 7-8 ночей','С 31 февраля на 8 ночей','С 12 января','Если с 12 января на 6 ночей'] as $k=>$text) {
    $hint=Manager3IdeaInterest::evidence(['input_id'=>11,'input_text'=>$text,
        'input_meta'=>json_encode(ConversationRecordClock::stamp([],strtotime('2026-12-10 UTC')))]);
    signalsCheck(($hint['interest']==='request')===($k===0),'date and nights only '.$k);
}
foreach (range(33,44) as $cid) {
    signalsCheck(($signals[$cid]['ready_to_book'] ?? null) === ($cid<=35 || $cid===42 || $cid===43),'explicit booking only '.$cid);
}
foreach ([45=>'Срочно, вылет через час, что делать?',46=>'Наш рейс отменили!',47=>'Нас не заселяют в отель',
    48=>'Срочно нужна подборка в Турцию',49=>'Срочно, вылет через час',50=>'Не опаздываем на рейс',
    51=>'Готова забронировать второй вариант. Как оплатить?',52=>'Готовы бронировать, если подешевеет',
    53=>'Как оплатить?',54=>'Готовы забронировать первый вариант?',
    55=>'Нас не заселяют в отель. '.str_repeat('Подробности. ',80),
    56=>'Бронируйте!'.str_repeat(' ',240).'Если не подорожало.',57=>'Рейс отменили, но уже всё решили',
    58=>'Рейс отменили в прошлом году',59=>'Не заселяют — так пишут в отзывах'] as $cid=>$text) {
    $add($cid,$cid*1000+1,$text,$cid===49 ? ['forwarded'=>true] : []);
}
$signals = $read();
foreach (range(45,59) as $cid) {
    signalsCheck($signals[$cid]['support']===($cid<=47 || $cid===55),'urgent support fallback '.$cid);
    signalsCheck($signals[$cid]['ready_to_book']===($cid===51),'direct purchase with payment question '.$cid);
}
echo "PASS Manager3 current-turn ranking signals, takeover proof, privacy, batch and optional stores\n";

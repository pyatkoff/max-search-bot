<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../services/Manager3IdeaOutreach.php';
require_once __DIR__.'/../services/Manager3IdeaReminders.php';
require_once __DIR__.'/../services/Manager3IdeaInterest.php';

// Synthetic conversations. Exercise the same native send, veto and option parser as the feed.
$db=new PDO('sqlite::memory:');
$db->exec("CREATE TABLE conversations(id INTEGER PRIMARY KEY,project_key TEXT,status TEXT,manager_id INTEGER,
    channel TEXT,customer_id INTEGER,customer_channel_id INTEGER,source_id INTEGER,lead_stage_key TEXT,
    closed_at TEXT,is_test INTEGER DEFAULT 0,external_chat_id TEXT);
    CREATE TABLE customer_channels(id INTEGER PRIMARY KEY,customer_id INTEGER,project_key TEXT,
        channel TEXT,external_user_id TEXT,external_chat_id TEXT);
    CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,
        sender_id TEXT,external_message_id TEXT,channel TEXT,text TEXT,metadata_json TEXT);
    CREATE TABLE manager_send_attempts(conversation_id INTEGER,state TEXT,result_json TEXT,updated_at TEXT);
    INSERT INTO conversations VALUES (1,'anytour','manager',7,'max',31,23,4,'working',NULL,0,'chat');
    INSERT INTO customer_channels VALUES (23,31,'anytour','max','member','chat');");
$row=$db->query('SELECT * FROM conversations')->fetch(PDO::FETCH_ASSOC);
$now=strtotime('2026-12-26 12:00:00 UTC');
$insert=$db->prepare("INSERT INTO messages VALUES(?,1,?,?,?,?,'max',?,?)");
$read=static function(array $turns,int $age=30,bool $forecast=true) use($db,$insert,$now,$row):array {
    $db->exec('DELETE FROM messages');
    $row['latest_message_id']=count($turns);
    foreach ($turns as $i=>$turn) {
        [$speaker,$text]=$turn;
        $at=$now-$age-(count($turns)-1-$i)*120-($turn[3] ?? 0);
        $customer=$speaker==='customer';
        $insert->execute([$i+1,$customer?'inbound':'outbound',$speaker,$turn[4] ?? ($customer?'member':'7'),
            'native-'.($i+1),$text,json_encode(ConversationRecordClock::stamp($turn[2] ?? [],$at))]);
    }
    $db->exec('PRAGMA query_only=ON');
    $result=Manager3IdeaOutreach::read($db,7,[$row],$now,0,$forecast);
    $db->exec('PRAGMA query_only=OFF');
    if (isset($result[1]['gap_state']) || isset($result[1]['form_state'])) throw new RuntimeException('private state escaped');
    return $result[1] ?? [];
};
$check=static function(array $turns,?string $expected,string $name,int $age=30) use($read):void {
    if (($read($turns,$age)['offer_gap'] ?? null)!==$expected) throw new RuntimeException($name);
    echo "PASS $name\n";
};
$two="✈️ из Казани → Египет, Хургада\n📅 15.01 на 🌙 7 ночей\n🌴 Test Bay 4*\n🛌 standard, 2 взрослых\n🍽 AI\n🔥 175 000 RUB";
$four=str_replace(['2 взрослых','175 000'],['4 взрослых','320 000'],$two);
$other=str_replace('из Казани','из Самары',$two);
$no=['customer','Живём в Самаре. Из Казани вообще не вариант)) Можно рассмотреть только завтраки.'];
$adults=['customer','4 взрослых'];
$next=[$adults,['manager','Вылет из Москвы?'],['customer','Из Казани'],['manager',$four],['customer','А на этот отель?']];
$check([$no,['manager',$two]],'origin','explicit rejected origin in a compound message');
$check([[$no[0],$no[1],['is_hidden'=>true]],['manager',$two]],null,'hidden route correction');
$check([[$no[0],$no[1],[],4*3600],['manager',$two]],'origin','same-day answer after four hours');
$check([[$no[0],$no[1],[],86400],['manager',$two]],null,'stale route correction');
$check([$no,['manager',$other]],null,'corrected origin');
$check([$no,['manager',$two."\n".$other]],null,'one usable origin');
$fixed=['customer','Вылет только из Самары.'];
$check([$fixed,['manager',$two]],'origin','only requested origin differs');
$check([$fixed,['manager',$other]],null,'requested origin matches');
$check([$fixed,['manager',$other."\n".$two]],null,'one requested origin in a mixed selection');
$check([$fixed,['customer','Можно из Казани'],['manager',$two]],null,'later choice overrides the origin');
$check([['customer','Только из СПб'],['manager',str_replace('из Казани','из Санкт-Петербурга',$two)]],
    null,'equivalent city names');
foreach (['Мы живём в Самаре','Вылет из Самары?','Только из Самары или Москвы','Вылет только из Неведомого'] as $i=>$text) {
    $check([['customer',$text],['manager',$two]],null,'no unambiguous city requirement '.$i);
}
$timetable="\nAir Test 15 янв 02:20 Казань ➙ 11:10 Хургада\nAir Test 22 янв 04:10 Хургада ➙ 12:40 Казань";
$stamp=$timetable."\n25.12 · 11:49";
$second=str_replace(['Test Bay','175 000'],['North Beach & Spa','183 000'],$two);
$spring=str_replace('15.01','10.05',$two."\n".$second."\n".$other);
$correct=str_replace('15.01','10.03',$two);
$date=['customer','Египет с 10 марта 2 взрослых и ребенок'];
$updated=[['customer','Египет с 10 мая',[],2*86400],['manager',$spring,[],2*86400],
    ['system','Заявка получена',[],13*3600],[$date[0],$date[1],[],13*3600],
    ['manager',$timetable],['manager',$spring,['_manager_reply_boundary'=>['version'=>1,'customer_message_id'=>4,'request_event_id'=>0]]]];
$check($updated,'date','a repeated quote is for the old month after a direct request and a flight schedule',5*3600);
$check([['customer','На Шри-Ланку с 12.02.2027'],['manager',str_replace('Египет, Хургада','Шри-Ланка, Коломбо',$spring)]],
    'date','a different destination and numeric request with a year');
$current=$row+['latest_message_id'=>6,'lead_outcome'=>null];
$review=(new ReflectionMethod(Manager3IdeaReminders::class,'salesCheck'))->invoke(null,$current,$read($updated,5*3600));
if ($review['idea']!==['action'=>'check_offer','reason'=>'review','ghost'=>false,'sales_check'=>'date']
    || $review['turn']!==null || $review['idea_next']!=='review' || isset($review['package']['rub']) || isset($review['package']['options'])) {
    throw new RuntimeException('check the departure privately without granting contact or a price');
}
$db->exec('ALTER TABLE conversations ADD COLUMN lead_outcome TEXT; CREATE TABLE conversation_events(conversation_id INTEGER,event_type TEXT)');
$request=$db->query('SELECT id input_id,text input_text,metadata_json input_meta FROM messages WHERE id=4')->fetch(PDO::FETCH_ASSOC);
$input=Manager3IdeaInterest::evidence($request);
$estimate=static fn()=>Manager3IdeaValue::forecasts($db,[$current],[1=>['evidence'=>$input]],$now,$done,[1=>$review['package']])[1];
$value=$estimate();
if (($value['sales_check'] ?? null)!=='date' || ($value['fit'] ?? null)!=='mismatch' || isset($value['priced'])) {
    throw new RuntimeException('a date mismatch survives the delivery check without pricing the wrong dates');
}
$db->exec("UPDATE messages SET metadata_json=json_set(metadata_json,'$._manager_reply_boundary.customer_message_id',1) WHERE id=6");
if (isset($estimate()['sales_check'])) throw new RuntimeException('a receipt for a former request cannot prove a discrepancy');
foreach ([$correct,$spring."\n".$correct,str_replace('10.05','11.03',$spring),
    str_replace('Египет, Хургада','Турция, Анталья',$spring),$spring."\n✈️ из Казани → Египет",
    $spring."\n".str_replace('RUB','USD',$correct),"Вместо марта предлагаю май\n".$spring,
    $spring."\n🌴 Extra hotel 4*",$spring.$stamp] as $i=>$selection) {
    $check([$date,['manager',$selection]],null,'matching, nearby, alternative or incomplete dates '.$i);
}
$stampedDate=['date'=>$now+10*86400,'destination'=>'Египет','count'=>2,'sent'=>$now-30,'stamped'=>true];
if (Manager3OfferGap::detect($stampedDate,[['amount'=>100000,'departure'=>$now+70*86400,'destination'=>'Египет']],$now)!==null) {
    throw new RuntimeException('the narrow origin-only footer exemption cannot restore missing dates');
}
foreach (['Египет примерно с 10 марта','Египет с 10 марта или 10 мая','Египет с 10 по 20 марта',
    'Не Египет с 10 марта','Египет с 30 февраля','Египет с 10 мая','В Египет после 10 марта',
    '«Египет с 10 марта»','Обратно с 10 марта','Египет с 10 декабря 2026'] as $i=>$question) {
    $check([['customer',$question],['manager',$spring]],null,'inconclusive departure '.$i);
}
foreach ([['manager','Другой месяц подходит?'],['manager',$correct],['manager',$timetable,[],0,'8'],
    ['customer','Лучше май'],['manager',$timetable,['edited_at'=>true]],['manager',$timetable."\nА если в мае?"]] as $i=>$between) {
    $check([$date,$between,['manager',$spring]],null,'intervening message cancels the comparison '.$i);
}
$check([[$date[0],$date[1],[],1800],['manager',$timetable,[],181],['manager',$spring]],null,'detached timetable');
$check([$date,['manager',$timetable],['manager',$timetable],['manager',$spring]],null,'extra deliveries prevent a date check');
$check([['customer','Не пишите мне'],$date,['manager',$spring]],null,'no date check after an opt out');
$check([[$date[0],$date[1],[],86400],['manager',$spring]],null,'reply too late for a new check');
$check($updated,null,'old month discrepancy no longer urgent',3*86400);
$stamped=$two."\n".$second.$stamp;
$check([$no,['manager',$stamped]],'origin','all routes rejected despite a trailing chat time');
$observed=$read([$no,['manager',$stamped]]);
if (count($observed['options'])!==1 || $observed['package_rub']!==175000) throw new RuntimeException('no price recovery');
$check([$no,['manager',$two."\n".$other.$stamp]],null,'last route from another city with same footer');
$check([$no,['manager',$stamped."\n✈️ из Самары → Египет"]],null,'additional conflicting route without price');
$check([$no,['manager',$two."\n".str_replace('15.01','20.12',$second).$stamp]],null,'conflicting calendar');
$check([$no,['manager',$two."\n".str_replace('RUB','USD',$second).$stamp]],null,'uncertain package despite timestamp');
$check([$no,['manager',str_replace('25.12 · 11:49','25.12 рейс в 11:49',$stamped)]],null,'an actual conflicting date');
$check([$adults,['manager',$stamped]],null,'origin exception cannot establish party');
$check([$no,['customer','Передумали, можно из Казани'],['manager',$two]],null,'new decision');
$check([...$next,['manager',$two]],'party','new hotel quote ignores explicit party across a city clarification');
$check([...$next,['manager',$four]],null,'same exchange with corrected party');
$prior=array_slice($next,0,-1);
$reply=['linked_message'=>['type'=>'reply']];
$photo=['attachments'=>[['type'=>'image']]];
foreach ([$reply,$photo,$reply+$photo] as $i=>$meta) {
    $check([...$prior,['customer','А на этот отель?',$meta],['manager',$two]],'party','explicit request in caption '.$i);
    $check([...$prior,['customer','А на этот отель?',$meta],['manager',$four]],null,'corrected caption request '.$i);
    $check([...$prior,['customer','?',$meta],['manager',$two]],null,'attachment alone cannot request another quote '.$i);
    $check([['customer','4 взрослых',$meta],['manager',$two]],null,'attachment cannot establish party '.$i);
}
foreach ([['linked_message'=>['type'=>'forward']],['is_forwarded'=>true]+$photo,['forward_origin'=>true]+$reply] as $i=>$meta) {
    $check([...$prior,['customer','А на этот отель?',$meta],['manager',$two]],null,'forwarded inquiry '.$i);
}
$check([$adults,['manager',$two."\n".$four]],null,'one valid option for the party');
$check([$adults,['manager',$four],['manager',$two]],null,'do not interpret a second part of a send as a replacement');
$check([$adults,['manager',str_replace('2 взрослых','2 взрослых 2 ребёнка',$two)]],null,'uncertain child pricing');
$check([$adults,['manager',"Цена за один номер\n".$two]],null,'split by room');
$check([$adults,['manager',$two."\n".str_replace('2 взрослых','3 взрослых',$two)]],null,'mixed parties');
$check([$adults,['customer','Давайте пока на двоих'],['manager',$two]],null,'changed party');
$check([$adults,['manager','Вылет из Москвы?',[],0,'8'],['customer','Из Казани'],['manager',$two]],null,'prior manager');
$check([['customer','4 взрослых',[],7300],['manager',$two]],null,'no old request carryover');
$check([$adults,['manager',$two]],null,'no stale urgency',3*86400);
$check([$adults,['manager',str_replace('15.01','20.12',$two)]],null,'past departure');
$check([$adults,['manager',$two."\n".str_replace('RUB','USD',$four)]],null,'incomplete option cannot prove a mismatch');
$check([['customer','Не пишите мне'],$adults,['manager',$two]],null,'contact restriction retained');
foreach (['Если из Казани не вариант, предложите другой город','Из Казани не вариант?',
    'Из Казани не вариант зимой','«Из Казани не вариант»','Из Казани можно','4','На 4 ночи',
    'Два номера по 2 взрослых','4 взрослых или 2','Были 4 взрослых'] as $i=>$text) {
    $check([['customer',$text],['manager',$two]],null,'ambiguous request '.$i);
}
foreach (['is_deleted','is_bot','is_spam','forwarded','is_forwarded','forward_origin','attachments','linked_message','edited_at'] as $flag) {
    $check([['customer','4 взрослых',[$flag=>true]],['manager',$two]],null,'invalid customer source '.$flag);
}
$check([['customer','4 взрослых',['type'=>'callback']],['manager',$two]],null,'callback is not the requester');
$navigation=['customer','Вернуться',['type'=>'callback','is_bot'=>true]];
$request=['customer','Мы территориально находимся в Омске. Из Москвы вообще не вариант)) Подойдут только завтраки',[],13860];
$fromMoscow=str_replace('из Казани','из Москвы',$stamped);
$route=$read([[$navigation[0],$navigation[1],$navigation[2],13860],$request,['manager',$fromMoscow,
    ['_manager_reply_boundary'=>['version'=>1,'customer_message_id'=>2,'request_event_id'=>0]]]]);
if (($route['offer_gap'] ?? null)!=='origin' || empty($route['estimate_only']) || empty($route['contact_blocked'])
    || isset($route['selection_sent']) || count($route['options'])!==1) throw new RuntimeException('MAX receipt and route');
echo "PASS MAX navigation, explicit rejected city, two offers with a chat footer and a native receipt\n";
$blocked=$read([$navigation,$adults,['manager',$two]]);
if (($blocked['offer_gap'] ?? null)!=='party' || empty($blocked['contact_blocked'])
    || empty($blocked['estimate_only']) || isset($blocked['selection_sent']) || isset($blocked['options'][0]['origin'])) {
    throw new RuntimeException('earlier navigation may retain a private check but cannot grant a reminder');
}
echo "PASS navigation followed by an explicit new request leaves contact blocked\n";
$check([$adults,$navigation,['manager',$two]],null,'navigation alone cannot prove a new request');
$check([$adults,['manager',$two,['forwarded'=>true]]],null,'forwarded quote');
$check([$adults,['manager',$two,[],0,'8']],null,'wrong last sender');
$check([$adults,['manager',$two]],'party','a single confirmed current send is sufficient');
$check([$adults,['manager',$two],['manager','Готово']],null,'no promotion after a subsequent message');
if (isset($read([$adults,['manager',$two]],30,false)['offer_gap'])) throw new RuntimeException('legacy reminder changed');

// The preliminary test cannot authorize a review. Only a second independent
// read matching each admitted question and answer can confirm its city.
$itinerary=['Какая ориентировочная дата вылета?','15.01.2027','Куда хотите поехать?','Египет',
    'Из какого города вам удобно вылететь?','Самара','Сколько будет взрослых туристов?','2',
    'Будут дети? Если да — сколько?','Нет','На сколько ночей планируете поездку?','7'];
$questionnaire=$verifiedRows=$verifiedRefs=[];
foreach ($itinerary as $index=>$body) {
    $who=$index%2 ? 'customer' : 'ai';
    $questionnaire[]=[$who,$body];
    $verifiedRows[]=['at'=>$now-1800+$index*120,'journal_id'=>$index+1,'body'=>$body,'meta'=>'{}',
        'sender_type'=>$who,'direction'=>$index%2 ? 'inbound' : 'outbound'];
    if ($index%2) $verifiedRefs['message:journal:'.($index+1)]=true;
}
$provisional=$read([...$questionnaire,['manager',$two."\n".$second]]);
if (empty($provisional['form_city']) || isset($provisional['offer_gap']) || isset($provisional['options'][0]['origin'])) {
    throw new RuntimeException('form requires independent validation');
}
$review=(new ReflectionMethod(Manager3IdeaReminders::class,'salesCheck'))->invoke(null,['id'=>1,'latest_message_id'=>13],$provisional);
$pairs=new ReflectionMethod(Manager3TripAnswers::class,'pairs');
$verified=$pairs->invoke(null,array_reverse($verifiedRows),$verifiedRefs);
if (($verified['city_key'] ?? null)!==$provisional['form_city'] || ($review['package']['form_city'] ?? null)!==$verified['city_key']
    || ($review['package']['sales_check'] ?? null)!=='origin' || isset($review['package']['rub']) || isset($review['idea']['form_city'])) {
    throw new RuntimeException('form key is private and a mismatched quote never supplies a price');
}
echo "PASS city from complete verified questionnaire compared with every offered route\n";
unset($verifiedRefs['message:journal:6']);
if (isset($pairs->invoke(null,array_reverse($verifiedRows),$verifiedRefs)['city_key'])
    || isset($pairs->invoke(null,array_reverse($verifiedRows),null)['city_key'])) throw new RuntimeException('removed city');
echo "PASS absent or revoked city evidence cannot confirm a form\n";
foreach ([$other,$other."\n".$two,$stamped,$two."\n".str_replace('RUB','USD',$second),
    str_replace('из Казани','из Неведомого',$two),$two."\n✈️ из Самары → Египет"] as $i=>$selection) {
    if (isset($read([...$questionnaire,['manager',$selection]])['form_city'])) throw new RuntimeException('inconclusive routes '.$i);
    echo "PASS no form candidate for matching, incomplete or uncertain routes $i\n";
}
$oldForm=$questionnaire;
$oldForm[1][3]=7201;
foreach ([$oldForm,[...$questionnaire,['customer','Казань']], [...$questionnaire,$navigation],
    [...$questionnaire,['manager','Вылет из Казани?'],['customer','Да']],array_slice($questionnaire,4)] as $i=>$messages) {
    if (isset($read([...$messages,['manager',$two]])['form_city'])) throw new RuntimeException('changed answer '.$i);
    echo "PASS no stale or changed answer $i\n";
}
if (isset($read([...$questionnaire,['manager',$two]],86400)['form_city'])
    || isset($read([...$questionnaire,['manager',$two]],30,false)['form_city'])) throw new RuntimeException('legacy form candidate');

$turkey=str_replace(['из Казани','Египет, Хургада','Test Bay','175 000'],['из Москвы','Турция, Анталья','Blue Beach','105 000'],$two);
$mixed=$read([['customer','Подберите тур в Египет'],['manager',$two."\n".$turkey]])['options'];
if (array_column($mixed,'destination')!==['Египет','Турция']
    || array_column($mixed,'city_key')!==[Manager3OfferGap::cityKey('Казань'),Manager3OfferGap::cityKey('Москва')]
    || isset($mixed[0]['origin']) || isset($mixed[1]['origin'])) throw new RuntimeException('mixed route mapping');
$wanted=['destination'=>'Египет','min_nights'=>7,'max_nights'=>7];
$selected=Manager3TripFit::compare($wanted,$mixed,$now);
if ($selected['fit']!=='match' || $selected['amount']!==175000) throw new RuntimeException('mixed package chosen');
echo "PASS two complete routes keep their own country, departure and total\n";
if (!Manager3IdeaOutreach::matchesQuote($two."\n".$turkey,$mixed,$now-30,$now)
    || Manager3IdeaOutreach::matchesQuote($two."\n".$turkey."\n🌴 Extra hotel 4*",$mixed,$now-30,$now)
    || Manager3IdeaOutreach::matchesQuote($two."\n".$turkey."\nСамара → Египет",$mixed,$now-30,$now)) {
    throw new RuntimeException('partial matches cannot establish a full copy');
}
echo "PASS incomplete rows and extra routes prevent a sparse quote comparison\n";
foreach ([$two."\n".str_replace('RUB','USD',$turkey),$two."\n".$turkey."\n✈️ из Уфы → Египет",
    $two."\n".str_replace('Турция, Анталья','Неизвестный курорт',$turkey),
    $two."\n".$turkey."\n🔥 17 000 RUB"] as $i=>$mixedText) {
    $quoted=$read([['customer','Подберите тур в Египет'],['manager',$mixedText]])['options'] ?? [];
    if (!$quoted || array_filter(array_column($quoted,'destination'))) throw new RuntimeException('ambiguous mixed offer '.$i);
    echo "PASS do not infer a country from an incomplete batch $i\n";
}

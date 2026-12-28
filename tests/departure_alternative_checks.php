<?php
declare(strict_types=1);

// Use the native date/city fixture with the actual qualification, queue and return paths.
require_once $tmp.'/services/TourSearchHandoffService.php';
foreach (['Вылет 01.02 или 02.02 на 10 дней?', 'Вылет 01.02 или 02.02 на 10 ночей',
          'Вылет 01.02 по 02.02 на 10 дней', 'Вылет 01.02, обратно 02.02 на 10 дней',
          'Вылет 01.02 или 02.02 на 10 дней с детьми', '9 или 10 ночей'] as $other) {
    $check('day suffix only qualifies a complete alternative: '.$other,DateParser::departurePair($other),null);
}
$check('an invalid second flight cannot release the first',
    DateParser::departurePair('Вылет 01.02 или 31.02 на 10 дней'),[]);
foreach ([['max',false],['telegram',false],['max',true],['telegram',true]] as [$platform,$call]) {
    $index=(int)($platform==='telegram');
    $user=$chatBase+($call?1948:1944)+$index;
    $chat=$platform==='max'?-$user:$user;
    $chats[]=$chat;
    $enter($platform,$user,$publications[$platform]['start_payload']);
    $q=$pdo->prepare('SELECT id FROM conversations WHERE channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
    $q->execute([$platform,(string)$chat]);
    $id=(int)$q->fetchColumn();
    $tap=static function(string $data) use($platform,$chat,$user,&$mid): void {
        (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
            'callback_data'=>$data,'callback_id'=>'alternatives.'.(++$mid),'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
    };
    $tap('hotel_intent_same:'.SourceHotelIntentService::current($id)['token']);
    MaxSearchApi::$needs[$chat]=[66=>'4',70=>'4',71=>'7'];
    MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
    AiInvocationService::$calls=[];
    // Keep the yearless February example in the future throughout the year.
    $flightYear=$index ? $year : (int)date('Y')+(int)(date('n')>2);
    $month=new DateTimeImmutable("$flightYear-02-01");
    if (!$index && date('n')==='2') $month=$month->modify('+1 month');
    $suffix=$month->format($index ? 'm.Y' : 'm');
    $from=$month->format('d.m.Y');
    $to=$month->modify($index ? '+3 days' : '+1 day')->format('d.m.Y');
    $pair=['from'=>$from,'to'=>$to,'kind'=>'either'];
    $native($platform,$user,++$mid,"01.$suffix по 10.$suffix");
    $check($platform.' asks which interpretation of the original period applies',
        PendingMonthStore::get($chat)['departure_choice']['kind']??null,'undecided');
    $second=$index ? '04' : '02';
    $native($platform,$user,++$mid,"Вылет 01.$suffix или $second.$suffix на 10 дней");
    $check($platform.' two alternative flights supersede the period without inferring hotel nights',
        [PendingMonthStore::currentChoice($chat,''),MaxSearchApi::getAiMissingFields($chat,true),
         end($sent)['text'],AiInvocationService::$calls],
        [$pair,['city','adults','children','nights','date'],MissingFieldQuestionService::question('city'),[]]);
    $native($platform,$user,++$mid,'Самара');
    $native($platform,$user,++$mid,'2 взрослых без детей');
    $native($platform,$user,++$mid,'9 или 10 ночей');
    $brief=static fn()=>ManagerHandoffContextService::build(MaxSearchApi::getAiSearchContext($chat),[],[],$chat);
    $check($platform.' both flights and hotel nights reach one manager request',
        [ConversationControlService::statusByChat($platform,$chat)['status'],
         (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$id} AND event_type='manager_request'")->fetchColumn(),
         str_contains($brief(),"Вылет: $from или $to"),str_contains($brief(),'Ночей: 9–10'),
         MaxSearchApi::getAiMissingFields($chat,true)],['waiting_manager',1,true,true,['date']]);
    $tap('back_check');
    $check($platform.' return asks for a preview from exactly the two flights',
        [str_contains(end($sent)['text'],"$from или $to"),end($sent)['buttons'],isset(MaxSearchApi::$needs[$chat][73])],
        [true,[],false]);
    if ($call) {
        $customerBrief=static fn()=>ManagerHandoffContextService::build(MaxSearchApi::getAiSearchContext($chat),
            $pdo->query("SELECT direction,sender_type,text FROM messages WHERE conversation_id=$id ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),[],$chat);
        V2FeatureGate::resetForTests(['ai_v2'=>['manager_request'=>true]]);
        $before=count($sent);
        $native($platform,$user,++$mid,'Звонить с 16:00');
        $check($platform.' the call request interrupts the preview without selecting a flight',
            [ConversationControlService::statusByChat($platform,$chat)['status'],count($sent)-$before,
             str_contains(end($sent)['text'],'Запрос передан менеджеру'),PendingMonthStore::currentChoice($chat,''),
             MaxSearchApi::getAiMissingFields($chat,true),str_contains($customerBrief(),'Пожелание по связи: Звонить с 16:00')],
            ['waiting_manager',1,true,$pair,['date'],true]);
        $native($platform,$user,++$mid,"Вылет только $to");
        $summary=$customerBrief();
        $check($platform.' a later date correction does not replace the contact window',
            [count($sent)-$before,str_contains($summary,"Дополнение туриста: Вылет только $to"),
             str_contains($summary,'Пожелание по связи: Звонить с 16:00')],[1,true,true]);
        V2FeatureGate::resetForTests();
        continue;
    }
    if ($index) {
        $native($platform,$user,++$mid,'02.02');
        $check('no intervening flight can be previewed',MaxSearchApi::getAiMissingFields($chat,true),['date']);
    }
    $before=count($sent);
    $native($platform,$user,++$mid,substr($from,0,5));
    $check($platform.' preview retains the alternatives in both summaries',
        [str_contains($sent[$before]['text']??'',"$from или $to"),str_contains($brief(),"Вылет: $from или $to"),
         MaxSearchApi::getAiSearchContext($chat)['date']??null],[true,true,$from]);
    $native($platform,$user,++$mid,'Только '.substr($to,0,5));
    $query=TourSearchHandoffService::queryFromSavedData(MaxSearchApi::getSavedData($chat),MaxSearchApi::statusMap());
    $iso=(new DateTimeImmutable($to))->format('Y-m-d');
    $check($platform.' only the replacement flight remains for search and manager',
        [$query['dateFrom'],$query['dateTo'],$query['daysFrom'],$query['daysTill'],PendingMonthStore::get($chat),
         str_contains($brief(),$from),str_contains($brief(),$to)],[$iso,$iso,9,10,[],false,true]);
}

<?php
declare(strict_types=1);
require_once __DIR__ . '/fixtures/channel_post_entry_fixture.php';
require_once dirname(__DIR__) . '/services/DiagnosticLogger.php';
$diagnosticFile = tempnam(sys_get_temp_dir(), 'channel-post-entry-');
if ($diagnosticFile === false) throw new RuntimeException('fixture_diagnostic_file_unavailable');
DiagnosticLogger::setFile($diagnosticFile);
[$pdo, $registry, $publications] = createChannelPostEntryFixture();
$passed = 0; $failed = 0; $trafficFiles = []; $sent = []; $applicationMessages = [];
function cpeCheck(string $name, $actual, $expected = true): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; echo 'PASS  ' . $name . PHP_EOL; }
    else { $failed++; echo 'FAIL  ' . $name . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual) . PHP_EOL; }
}
function cpeConversation(string $platform, int $user): array {
    global $pdo;
    $q = $pdo->prepare('SELECT * FROM conversations WHERE project_key=? AND channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
    $q->execute(['anytour', $platform, (string)($platform === 'max' ? -$user : $user)]); return $q->fetch() ?: [];
}
function cpeSeed(string $platform, int $user, string $status = 'ai', ?int $manager = null, ?int $source = null): array {
    $source ??= $platform === 'max' ? 1 : 3;
    $incoming = ['platform' => $platform, 'type' => 'message', 'source_key' => $source === 1 ? 'max:anytour-main' : ($source === 3 ? 'telegram:anytour-main' : ($platform === 'max' ? 'max_anytour_msk1' : 'tg_anytour_msk')), 'message_id' => 'fixture.seed.' . $user, 'text' => 'Earlier customer text', 'user' => ['chat_id' => $platform === 'max' ? -$user : $user, 'external_user_id' => $user, 'first_name' => 'Fixture', 'last_name' => 'Tourist']];
    ConversationRecorder::inbound($incoming);
    global $pdo;
    $q = $pdo->prepare('UPDATE conversations SET status=?,manager_id=?,source_id=?,entry_channel=? WHERE project_key=? AND channel=? AND external_chat_id=?');
    $q->execute([$status, $manager, $source, 'previous-entry', 'anytour', $platform, (string)($platform === 'max' ? -$user : $user)]);
    return cpeConversation($platform, $user);
}
function cpeMessages(int $conversation): array {
    global $pdo; $q = $pdo->prepare('SELECT * FROM messages WHERE conversation_id=? ORDER BY id'); $q->execute([$conversation]); return $q->fetchAll();
}
function cpeEventCount(int $conversation, string $type): int {
    global $pdo; $q = $pdo->prepare('SELECT COUNT(*) FROM conversation_events WHERE conversation_id=? AND event_type=?'); $q->execute([$conversation, $type]); return (int)$q->fetchColumn();
}
function cpeStartMax(int $user, string $payload, int $event = 1, ?MaxMessengerAdapter $adapter = null): void {
    global $trafficFiles, $maxMessenger;
    IntegrationRegistry::useMessenger($adapter??$maxMessenger);
    $trafficFiles[TrafficAttributionService::file(dirname(__DIR__), -$user)] = true;
    MaxUpdateHandler::handleStarted(['update_type' => 'bot_started', 'timestamp' => 1791960000000 + $event, 'payload' => $payload, 'user' => ['user_id' => $user, 'name' => 'Fixture Tourist']]);
}
function cpeStartTelegram(int $user, string $payload, IncomingUpdateDispatcher $dispatcher, TelegramMessengerAdapter $messenger, int $event = 1): bool {
    return TelegramWebhookHandler::dispatchUpdate(['update_id' => 710000 + $event, 'message' => ['message_id' => 710000 + $event, 'from' => ['id' => $user, 'first_name' => 'Fixture', 'last_name' => 'Tourist'], 'chat' => ['id' => $user, 'type' => 'private'], 'text' => '/start ' . $payload]], $dispatcher, $messenger);
}
function cpeStart(string $platform, int $user, string $payload, int $event): void {
    global $dispatcher, $messenger;
    if ($platform === 'max') cpeStartMax($user, $payload, $event);
    else cpeStartTelegram($user, $payload, $dispatcher, $messenger, $event);
}
function cpeButtons(array $payload): array {
    $markup = $payload['reply_markup'] ?? [];
    if (is_string($markup)) $markup = json_decode($markup, true);
    return $payload['buttons'] ?? $markup['inline_keyboard'] ?? [];
}
function cpeManagerNotices(string $platform, int $id, array $prior, int $offset, int $expected): bool {
    global $sent;
    $history = cpeMessages($id);
    if (count($sent) !== $offset + $expected || count($history) !== count($prior) + $expected
        || array_slice($history, 0, count($prior)) !== $prior) return false;
    foreach (array_slice($sent, $offset) as $i => $send) {
        $payload = $send['payload'];
        $row = $history[count($prior) + $i];
        $text = $payload['text'] ?? '';
        if ($send['method'] !== ($platform === 'max' ? 'max.send' : 'sendMessage')
            || isset($payload['buttons']) || isset($payload['reply_markup'])
            || !preg_match('/менеджер/iu', $text) || preg_match('/здравствуйте|\?/iu', $text)
            || $row['direction'] !== 'outbound' || $row['channel'] !== $platform
            || $row['sender_type'] !== 'system' || $row['text'] !== $text) return false;
    }
    return true;
}
final class CpeDispatcher extends IncomingUpdateDispatcher {
    public int $dispatchCount = 0;
    public function dispatch(?array $incoming): bool { $this->dispatchCount++; return parent::dispatch($incoming); }
}
$messenger = new TelegramMessengerAdapter(static function (string $method, array $payload) use (&$sent): bool { $sent[] = compact('method', 'payload'); return true; }, 'system');
$maxMessenger = new MaxMessengerAdapter(
    static function ($chat, string $text) use (&$sent): bool { $sent[] = ['method' => 'max.send', 'payload' => compact('chat', 'text')]; return true; },
    static function ($chat, string $text, array $buttons) use (&$sent): bool { $sent[] = ['method' => 'max.sendWithButtons', 'payload' => compact('chat', 'text', 'buttons')]; return true; },
    'system'
);
IntegrationRegistry::useMessenger($messenger);
$application = new DialogueApplication(static function ($message, $incoming) use (&$applicationMessages): void { $applicationMessages[] = $incoming; });
$dispatcher = new CpeDispatcher($application);

try {
    $entryConfig=ProjectConfig::all();
    ProjectConfig::resetForTests(array_replace($entryConfig,['search'=>['base_domain'=>'https://review.example.test']]));
    $reviewMax=new MaxMessengerAdapter(null,static function($chat,$text,$buttons) use (&$sent): bool {
        $sent[]=['method'=>'max.sendWithButtons','payload'=>compact('chat','text','buttons')];
        return true;
    });
    $reviewTelegram=new TelegramMessengerAdapter(static function($method,$payload) use (&$sent): bool {
        $sent[]=compact('method','payload');
        return true;
    });
    foreach (['max','telegram'] as $index=>$platform) {
        $user=98910000+$index; $chat=$platform==='max'?-$user:$user;
        MaxSearchApi::$missingNeeds[$chat]=['date'];
        if ($platform==='max') cpeStartMax($user,$publications[$platform]['start_payload'],820+$index,$reviewMax);
        else cpeStartTelegram($user,$publications[$platform]['start_payload'],$dispatcher,$reviewTelegram,820+$index);
        $id=(int)cpeConversation($platform,$user)['id'];
        $initial=array_values(array_filter(cpeMessages($id),static fn($m)=>$m['direction']==='outbound'));
        $initialMeta=json_decode($initial[0]['metadata_json']??'{}',true);
        $proof=NativeReviewEvidence::reply($platform,$initial[0]['text']??'',$initialMeta);
        cpeCheck('source greeting keeps the actual trigger in its own mirror: '.$platform,
            [$proof['trigger']??null,$proof['missing']??null],[$platform==='max'?'bot_started':'start',['date']]);
        cpeCheck('no audit receipt on the wire: '.$platform,str_contains(json_encode(end($sent)),'quality_reply'),false);
        IntegrationRegistry::useMessenger($platform==='max'?$reviewMax:$reviewTelegram);
        $url=ProjectConfig::searchUrl(['country'=>4,'from'=>5]);
        $model=['text'=>TourResultsService::messageText(),'claim_url'=>$url,'buttons'=>[[ButtonFactory::url('Варианты',$url)]]];
        DialogueView::tourResults($chat,$model);
        $rows=cpeMessages($id);
        $last=end($rows);
        $meta=json_decode($last['metadata_json'],true);
        cpeCheck('successful result receipt omits the target: '.$platform,
            [NativeReviewEvidence::reply($platform,$last['text'],$meta)['search_button']??null,
                str_contains($last['metadata_json'],'review.example.test'),str_contains(json_encode(end($sent)),'quality_reply')],[true,false,false]);
        IntegrationRegistry::useMessenger($platform==='max'
            ?new MaxMessengerAdapter(null,static fn()=>false):new TelegramMessengerAdapter(static fn()=>false));
        cpeCheck('failed transmission has no success evidence: '.$platform,
            [DialogueView::tourResults($chat,$model),count(cpeMessages($id))],[false,count($rows)]);
    }
    ProjectConfig::resetForTests($entryConfig);
    IntegrationRegistry::useMessenger($messenger);
    // Synthetic reference resolution: a follow-up comparison must receive the
    // immediately preceding choice, without importing another source entry.
    foreach (['max', 'telegram'] as $index=>$platform) {
        $user = 98779500 + $index; $chat = $platform === 'max' ? -$user : $user;
        MaxSearchApi::$needContexts[$chat]=['country'=>'Турция','date'=>'15.06.2027','adults'=>2,'children'=>0,'nights'=>'7'];
        MaxSearchApi::$missingNeeds[$chat]=['city'];
        if ($platform === 'max') cpeStartMax($user, $publications[$platform]['start_payload'], 850+$index);
        else cpeStartTelegram($user, $publications[$platform]['start_payload'], $dispatcher, $messenger, 850+$index);
        $conversation = cpeConversation($platform, $user); $id = (int)$conversation['id'];
        foreach (cpeMessages($id) as $oldMessage) {
            $meta=json_decode((string)$oldMessage['metadata_json'],true);
            $meta=ConversationRecordClock::stamp(is_array($meta)?$meta:[],1767225600);
            $pdo->prepare('UPDATE messages SET metadata_json=? WHERE id=?')->execute([json_encode($meta),$oldMessage['id']]);
        }
        $pdo->prepare("UPDATE post_entries SET created_at='2026-01-02 00:00:00' WHERE conversation_id=?")->execute([$id]);
        $input = ['platform'=>$platform, 'type'=>'message', 'text'=>'Казань или Самара',
            'message_id'=>'reference.cities.'.$user, 'user'=>['chat_id'=>$chat, 'external_user_id'=>$user]];
        ConversationRecorder::inbound($input);
        ConversationRecorder::outbound($platform, $chat, 'Вы указали два города вылета. Какой из них взять для первого подбора?');
        $input['message_id']='reference.followup.'.$user; $input['text']='Какой будет дешевле?';
        ConversationRecorder::inbound($input); SourceHandlingService::handle($input);
        $expected = ['messages'=>[
            ['role'=>'customer', 'text'=>'Казань или Самара'],
            ['role'=>'assistant', 'text'=>'Вы указали два города вылета. Какой из них взять для первого подбора?'],
        ], 'complete_history'=>false];
        $beforeRead=[count(cpeMessages($id)),cpeEventCount($id,'manager_request'),cpeConversation($platform,$user)['status']];
        cpeCheck('follow-up keeps the two departures and exact prior question: '.$platform,
            SourceHandlingService::recentDialogueContext($chat), $expected);
        cpeCheck('reference read does not write transcript or handoff: '.$platform,
            [count(cpeMessages($id)),cpeEventCount($id,'manager_request'),cpeConversation($platform,$user)['status']],$beforeRead);
        cpeCheck('reference context cannot cross chat: '.$platform,
            SourceHandlingService::recentDialogueContext($chat-5000), []);
        $oldConfig = ProjectConfig::all(); $foreignConfig = $oldConfig; $foreignConfig['id']='other';
        ProjectConfig::resetForTests($foreignConfig);
        cpeCheck('reference context cannot cross project: '.$platform, SourceHandlingService::recentDialogueContext($chat), []);
        ProjectConfig::resetForTests($oldConfig);
        $pdo->prepare("UPDATE conversations SET status='manager',manager_id=9 WHERE id=?")->execute([$id]);
        cpeCheck('manager ownership suppresses reference reads: '.$platform, SourceHandlingService::recentDialogueContext($chat), []);
        $pdo->prepare("UPDATE conversations SET status='ai',manager_id=NULL WHERE id=?")->execute([$id]);
        $newer = $input; $newer['message_id'].='.newer'; $newer['text']='Из Самары';
        ConversationRecorder::inbound($newer);
        cpeCheck('late inference cannot read across a newer input: '.$platform,
            SourceHandlingService::recentDialogueContext($chat), []);
        // Start a new exact current turn; a manager, contact, callback, forward,
        // attachment or oversized message is a boundary, never a skipped record.
        foreach ([
            ['outbound','manager','Служебный ответ','{}'],
            ['inbound','customer','70000000000','{"type":"contact"}'],
            ['inbound','customer','old_callback','{"type":"callback"}'],
            ['inbound','customer','Чужой текст','{"type":"message","linked_message":{"type":"forward"}}'],
            ['inbound','customer','Фото','{"type":"message","attachments":[{"type":"image"}]}'],
            ['inbound','customer','/start old','{"type":"message"}'],
            ['inbound','customer',str_repeat('x',2001),'{"type":"message"}'],
        ] as $barrierIndex=>$barrier) {
            $pdo->prepare('INSERT INTO messages (conversation_id,channel,direction,sender_type,text,metadata_json) VALUES (?,?,?,?,?,?)')
                ->execute([$id,$platform,$barrier[0],$barrier[1],$barrier[2],$barrier[3]]);
            $next = $input; $next['message_id'].='.barrier.'.$barrierIndex;
            ConversationRecorder::inbound($next); SourceHandlingService::handle($next);
            cpeCheck('reference boundary '.$barrierIndex.' does not recover an old subject: '.$platform,
                SourceHandlingService::recentDialogueContext($chat), []);
        }
        // A native reply identifies its subject even outside the four-message tail.
        $quoted = $input;
        $quoted['message_id'] = 'mid.quote-'.$user;
        $quoted['text'] = '03.02.2027–09.02.20127';
        ConversationRecorder::inbound($quoted);
        for ($i=0;$i<5;$i++) ConversationRecorder::outbound($platform,$chat,'Короткая реплика после дат '.$i);
        $reply = $input;
        $reply['message_id'] = 'mid.reply-'.$user;
        $reply['text'] = 'Вот';
        $reply['linked_message'] = $platform === 'max'
            ? MaxIncomingAdapter::linkedMessage(['message'=>['link'=>['type'=>'reply', 'message'=>['mid'=>$quoted['message_id']]]]])
            : ['type'=>'reply', 'mid'=>$quoted['message_id']];
        ConversationRecorder::inbound($reply); SourceHandlingService::handle($reply);
        $reference = SourceHandlingService::recentDialogueContext($chat);
        cpeCheck('native reply reads the saved quoted text outside the tail: '.$platform,
            $reference['reply_to']??null, ['role'=>'customer', 'text'=>$quoted['text']]);
        cpeCheck('native reply retains the same four-message bound: '.$platform,
            count($reference['messages']??[]), 4);
        $reply['message_id'] .= '-missing';
        $reply['linked_message']['mid'] = 'mid.unknown';
        $reply['linked_message']['text'] = 'Текст из входящих метаданных';
        ConversationRecorder::inbound($reply); SourceHandlingService::handle($reply);
        cpeCheck('unknown reply target cannot inject metadata text: '.$platform,
            SourceHandlingService::recentDialogueContext($chat), []);
        // Ordinary adjacent turns are bounded at four records, in transcript order.
        for ($i=0;$i<6;$i++) ConversationRecorder::outbound($platform,$chat,'Короткая реплика '.$i);
        $bounded = $input; $bounded['message_id'].='.bounded';
        ConversationRecorder::inbound($bounded); SourceHandlingService::handle($bounded);
        cpeCheck('recent context retains only four complete nearest records: '.$platform,
            array_column(SourceHandlingService::recentDialogueContext($chat)['messages']??[], 'text'),
            ['Короткая реплика 2','Короткая реплика 3','Короткая реплика 4','Короткая реплика 5']);
        $entry=$pdo->query('SELECT * FROM post_entries WHERE conversation_id='.$id.' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $currentMessage=$pdo->query("SELECT metadata_json FROM messages WHERE conversation_id=".$id." AND direction='inbound' ORDER BY id DESC LIMIT 1")->fetchColumn();
        $sameSecond=gmdate('Y-m-d H:i:s',ConversationRecordClock::read((string)$currentMessage));
        $pdo->prepare('UPDATE post_entries SET created_at=? WHERE conversation_id=?')->execute([$sameSecond,$id]);
        cpeCheck('same-second source entry cannot prove the preceding subject: '.$platform,
            SourceHandlingService::recentDialogueContext($chat), []);
        $pdo->prepare('UPDATE post_entries SET created_at=? WHERE conversation_id=?')->execute([$entry['created_at'],$id]);
        $pdo->prepare('INSERT INTO post_entries (conversation_id,publication_id,version_id,entry_key,created_at) VALUES (?,?,?,?,?)')
            ->execute([$id,$entry['publication_id'],$entry['version_id'],'reference.reentry.'.$user,'2026-01-03 00:00:00']);
        cpeCheck('cached publication cannot cross a later source entry: '.$platform,
            SourceHandlingService::recentDialogueContext($chat), []);
    }

    foreach (['max', 'telegram'] as $platform) {
        $payload = $publications[$platform]['start_payload'];
        cpeCheck($platform . ' token resolves exact canonical bot/project/platform', ChannelPostEntryService::resolve($platform, $payload)['publication_id'] ?? null, $publications[$platform]['publication_id']);
        cpeCheck($platform . ' malformed p token fails closed', ChannelPostEntryService::resolve($platform, 'p_bad'), null);
        cpeCheck($platform . ' foreign platform token cannot resolve', ChannelPostEntryService::resolve($platform === 'max' ? 'telegram' : 'max', $payload), null);
    }
    $normalConfig = ProjectConfig::all(); $wrongConfig = $normalConfig; $wrongConfig['channel_posts']['max']['bot_key'] = 'wrong_bot'; $wrongConfig['channel_posts']['max']['bot_url'] = 'https://max.ru/wrong_bot';
    ProjectConfig::resetForTests($wrongConfig);
    cpeCheck('wrong canonical MAX bot cannot resolve token', ChannelPostEntryService::resolve('max', $publications['max']['start_payload']), null);
    ProjectConfig::resetForTests($normalConfig);
    $wrongConfig = $normalConfig; $wrongConfig['id'] = 'other'; ProjectConfig::resetForTests($wrongConfig);
    cpeCheck('foreign project cannot resolve known post token', ChannelPostEntryService::resolve('max', $publications['max']['start_payload']), null);
    ProjectConfig::resetForTests($normalConfig);
    $wrongConfig = $normalConfig; $wrongConfig['channel_posts']['telegram']['bot_key'] = 'Wrong_bot'; $wrongConfig['channel_posts']['telegram']['bot_url'] = 'https://t.me/Wrong_bot';
    ProjectConfig::resetForTests($wrongConfig);
    cpeCheck('wrong canonical Telegram bot cannot resolve token', ChannelPostEntryService::resolve('telegram', $publications['telegram']['start_payload']), null);
    ProjectConfig::resetForTests($normalConfig);
    cpeCheck('Telegram addressed start extracts opaque token', ChannelPostEntryService::telegramPayload(['text' => '/start@Any_tour_bot ' . $publications['telegram']['start_payload']]), $publications['telegram']['start_payload']);

    $user = 98773101; $payload = $publications['max']['start_payload'];
    cpeStartMax($user, $payload);
    $new = cpeConversation('max', $user);
    cpeCheck('new MAX post entry qualifies before manager queue', $new['status'] ?? null, 'ai');
    cpeCheck('new MAX post entry creates no premature handoff', cpeEventCount((int)$new['id'],'manager_request'), 0);
    cpeCheck('new MAX post entry binds post source', (int)($new['source_id'] ?? 0), 2);
    cpeCheck('new MAX post entry records immutable version pointer', $registry->managerContext((int)$new['id'], 'anytour')['current']['version_id'] ?? null, $publications['max']['version_id']);
    cpeCheck('MAX start event creates no invented customer message', count(array_filter(cpeMessages((int)$new['id']), static fn($m) => $m['direction'] === 'inbound')), 0);
    cpeCheck('MAX post entry never resets questionnaire', MaxSearchApi::$resets, []);

    $user = 98773102; $payload = $publications['telegram']['start_payload'];
    $appsBefore = count($applicationMessages);
    cpeStartTelegram($user, $payload, $dispatcher, $messenger, 2);
    $new = cpeConversation('telegram', $user);
    cpeCheck('new TG post entry qualifies before manager queue', $new['status'] ?? null, 'ai');
    cpeCheck('new TG post entry creates no premature handoff', cpeEventCount((int)$new['id'],'manager_request'), 0);
    cpeCheck('new TG post entry binds post source', (int)($new['source_id'] ?? 0), 4);
    cpeCheck('new TG post start is consumed without invented tourist words', count($applicationMessages), $appsBefore);
    cpeCheck('new TG post entry records immutable version pointer', $registry->managerContext((int)$new['id'], 'anytour')['current']['version_id'] ?? null, $publications['telegram']['version_id']);

    // Current post introduction is a presentation contract, not a trip default.
    cpeCheck('unknown publication has no invented hotel',SourceQualificationPrompt::publicationContext(null),[]);
    $foreign=$publications['max'];$foreign['project_key']='other';
    cpeCheck('foreign publication has no hotel greeting',SourceQualificationPrompt::publicationContext($foreign),[]);
    $heading=$publications['max'];$heading['snapshot']['text']="✈️ Rixos Premium Seagate 5★\nТур с перелётом";
    cpeCheck('hotel heading drops presentation emoji and stars',SourceQualificationPrompt::publicationContext($heading)['hotel_name']??null,'Rixos Premium Seagate');
    $heading['snapshot']['text']="🏖 Side Star Resort 5★ | Турция, Сиде\nОтдых для семьи";
    cpeCheck('compact hotel title keeps only hotel name',SourceQualificationPrompt::publicationContext($heading)['hotel_name']??null,'Side Star Resort');
    $heading['snapshot']['text']="Тур с перелётом в Египет\nRixos Premium Seagate";
    cpeCheck('ordinary caption never guesses a hotel from a later line',SourceQualificationPrompt::publicationContext($heading)['hotel_name']??null,'');
    $copy=SourceQualificationPrompt::text(['date','adults','children'],'Rixos Premium Seagate');
    cpeCheck('new hotel asks dates and explicit party',str_contains($copy,'Rixos Premium Seagate')&&str_contains($copy,'Когда планируете отдых?')&&!str_contains($copy,'Сколько взрослых и детей'),true);
    $copy=SourceQualificationPrompt::text(['country'],'Side Star Resort');
    cpeCheck('unresolved country stays actionable after hotel choice',str_contains($copy,'Уточните страну поездки')&&!str_contains($copy,'Что хотите уточнить'),true);
    $copy=SourceQualificationPrompt::text(['date'],'Rixos Premium Seagate');
    cpeCheck('known party is not asked again',str_contains($copy,'взросл')||str_contains($copy,'дет'),false);
    $copy=SourceQualificationPrompt::text(['adults','children'],'Rixos Premium Seagate');
    cpeCheck('known date is not asked again',str_contains($copy,'дат')||str_contains($copy,'вылета'),false);
    $copy=SourceQualificationPrompt::text(['adults'],'Rixos Premium Seagate');
    cpeCheck('known zero children asks only the missing adult count',str_ends_with($copy,MissingFieldQuestionService::question('adults'))&&!str_contains($copy,'Будут дети')&&!str_contains($copy,'возраст'),true);
    $copy=SourceQualificationPrompt::text(['child_ages'],'Rixos Premium Seagate');
    cpeCheck('known adults and child count asks only ages',str_contains($copy,'Сколько лет детям?')&&!str_contains($copy,'взросл')&&!str_contains($copy,'дат'),true);
    cpeCheck('hotel name is escaped for messenger HTML',str_contains(SourceQualificationPrompt::text(['date'],'Rixos <Family> & Spa'),'Rixos &lt;Family&gt; &amp; Spa'),true);
    cpeCheck('complete known trip does not restart date questions',str_contains(SourceQualificationPrompt::text([],'Rixos Premium Seagate'),'дат'),false);

    foreach(['max','telegram'] as $index=>$platform){
        $basePost=$publications[$platform];$user=88877100+$index;$chat=$platform==='max'?-$user:$user;
        $known=['city'=>'Москва','country'=>'Египет','adults'=>2,'children'=>0,'nights'=>'5'];
        MaxSearchApi::$needContexts[$chat]=$known;MaxSearchApi::$missingNeeds[$chat]=['date'];
        $legacyTitle=SourceQualificationPrompt::publicationContext([
            ...$basePost, 'snapshot'=>['text'=>"✈️ Туры в Papillon Zeugma с перелётом\n📍 Белек, Турция."],
        ]);
        cpeCheck('existing flight-suffix heading still resolves the hotel: '.$platform,$legacyTitle['hotel_name']??'','Papillon Zeugma');
        $named=[];
        foreach(['Rixos Premium Seagate','Papillon Zeugma'] as $variant=>$hotel){
            $message=$platform==='max'?'mid.greeting.'.($variant+1):(string)(951+$variant);
            $url=$platform==='max'?'https://max.ru/c/-80095447388179/greeting'.($variant+1):'https://t.me/c/1234567890/'.$message;
            $caption=$variant===0?"✈️ ".$hotel." 5★\nТур с перелётом":"✈️ Туры в ".$hotel." с перелётом\n📍 Белек, Турция.";
            $named[]=$registry->registerPublication('anytour',$platform,$basePost['bot_key'],$basePost['channel_id'],$message,
                ['text'=>$caption,'format'=>'native','post_url'=>$url]);
        }
        $beforeSent=count($sent);$beforeResets=count(MaxSearchApi::$resets);$beforeApplied=count(MaxSearchApi::$needApplications);
        if($platform==='max')cpeStartMax($user,$named[0]['start_payload'],8800+$index,$reviewMax);
        else cpeStartTelegram($user,$named[0]['start_payload'],$dispatcher,$reviewTelegram,8800+$index);
        $text=$sent[$beforeSent]['payload']['text']??'';
        $rows=cpeMessages((int)cpeConversation($platform,$user)['id']);
        $stored=end($rows);
        $proof=NativeReviewEvidence::reply($platform,$text,json_decode($stored['metadata_json'],true));
        cpeCheck('hotel choice screen keeps its own start evidence: '.$platform,
            $proof['trigger']??null,$platform==='max'?'bot_started':'start');
        cpeCheck('actual current post names hotel before entry ledger write: '.$platform,str_contains($text,'Rixos Premium Seagate'),true);
        cpeCheck('current hotel entry asks intent before trip details: '.$platform,str_contains($text,'или подобрать другой отель?')&&!str_contains($text,'Когда планируете')&&!str_contains($text,'взросл'),true);
        cpeCheck('post dates and party do not mutate tourist needs: '.$platform,[MaxSearchApi::$needContexts[$chat],count(MaxSearchApi::$needApplications),count(MaxSearchApi::$resets)],[$known,$beforeApplied,$beforeResets]);
        $id=(int)cpeConversation($platform,$user)['id'];
        $old=cpeButtons($sent[$beforeSent]['payload'])[0][0]['callback_data']??'';
        $click=['platform'=>$platform,'type'=>'callback','user'=>['chat_id'=>$chat,'external_user_id'=>$user]];
        $before=count($sent);
        cpeStart($platform,$user,$named[0]['start_payload'],12000+$index);
        $answer=$sent[$before]['payload']??[];
        $buttons=cpeButtons($answer);
        $fresh=$buttons[0][0]['callback_data']??'';
        cpeCheck('new start on pending post offers a fresh choice once: '.$platform,
            count($sent)===$before+1 && str_contains($answer['text']??'','Rixos Premium Seagate')
            && !str_contains($answer['text'],'Здравствуйте') && $old!=='' && $fresh!=='' && $fresh!==$old
            && array_column(array_merge(...$buttons),'text')===['В этот отель','Подобрать другой','Позвать менеджера']);
        if($old!=='')$dispatcher->dispatch($click+['callback_data'=>$old,'callback_id'=>'post.old.keyboard.'.$user]);
        cpeCheck('superseded same-post keyboard has no effect: '.$platform,
            [count($sent)-$before,SourceHotelIntentService::current($id)['choice']??null],[1,'pending']);
        $before=count($sent);
        cpeStart($platform,$user,$named[1]['start_payload'],16000+$index);
        $answer=$sent[$before]['payload']??[];
        $current=cpeButtons($answer)[0][0]['callback_data']??'';
        cpeCheck('different current post introduces its own hotel once: '.$platform,
            count($sent)===$before+1 && str_contains($answer['text']??'','Papillon Zeugma')
            && !str_contains($answer['text'],'Rixos Premium Seagate') && !str_contains($answer['text'],'Здравствуйте')
            && $current!=='' && $current!==$fresh && (SourceHotelIntentService::projection($id)['status']??null)==='unconfirmed');
        // The middle event was never delivered. A ledger duplicate check alone cannot reject it.
        $prior=SourceHotelIntentService::current($id);
        cpeStart($platform,$user,$named[1]['start_payload'],16000+$index);
        cpeStart($platform,$user,$named[0]['start_payload'],14000+$index);
        cpeStart($platform,$user,$named[0]['start_payload'],12000+$index);
        cpeCheck('duplicate and delayed starts cannot answer, rotate buttons or roll back the current post: '.$platform,
            [count($sent)-$before,SourceHotelIntentService::current($id)===$prior,
                $registry->managerContext($id,'anytour')['current']['version_id']??null],[1,true,$named[1]['version_id']]);
        if($fresh!=='')$dispatcher->dispatch($click+['callback_data'=>$fresh,'callback_id'=>'post.old.card.'.$user]);
        cpeCheck('previous post keyboard cannot choose the current hotel: '.$platform,
            [count($sent)-$before,SourceHotelIntentService::current($id)['choice']??null],[1,'pending']);
        if($current!=='')$dispatcher->dispatch($click+['callback_data'=>$current,'callback_id'=>'post.new.card.'.$user]);
        cpeCheck('current keyboard remains usable after duplicate and late starts: '.$platform,
            [count($sent)-$before,SourceHotelIntentService::projection($id)['status']??null,
                SourceHotelIntentService::projection($id)['source_hotel_name']??null],[2,'post_hotel','Papillon Zeugma']);
        $before=count($sent);
        cpeStart($platform,$user,$named[0]['start_payload'],20000+$index);
        $answer=$sent[$before]['payload']??[];
        cpeCheck('a different hotel after selection needs its own consent: '.$platform,
            count($sent)===$before+1 && str_contains($answer['text']??'','Rixos Premium Seagate')
            && !str_contains($answer['text'],'Papillon Zeugma') && !str_contains($answer['text'],'Здравствуйте')
            && !empty(cpeButtons($answer)[0][0]['callback_data']) && (SourceHotelIntentService::projection($id)['status']??null)==='unconfirmed');
        cpeStart($platform,$user,$named[1]['start_payload'],24000+$index);
        $text=$sent[$before+1]['payload']['text']??'';
        cpeCheck('reopening the selected hotel after browsing resumes the missing field: '.$platform,
            count($sent)===$before+2 && str_contains($text,'Papillon Zeugma') && str_contains($text,'дат')
            && !str_contains($text,'Здравствуйте') && (SourceHotelIntentService::projection($id)['status']??null)==='post_hotel');
        cpeCheck('switching hotels preserves explicit needs without applications or resets: '.$platform,
            [MaxSearchApi::$needContexts[$chat],count(MaxSearchApi::$needApplications),count(MaxSearchApi::$resets)],
            [$known,$beforeApplied,$beforeResets]);
        $pdo->prepare("UPDATE conversations SET status='waiting_manager' WHERE id=?")->execute([$id]);
        $ownedSent=count($sent); $messages=cpeMessages($id);
        cpeStart($platform,$user,$named[0]['start_payload'],28000+$index);
        cpeCheck('waiting hotel entry only acknowledges the existing handoff: '.$platform,
            cpeManagerNotices($platform,$id,$messages,$ownedSent,1));
        cpeCheck('contextual greeting never queues manager prematurely: '.$platform,cpeEventCount($id,'manager_request'),0);

        $plain=$registry->registerPublication('anytour',$platform,$basePost['bot_key'],$basePost['channel_id'],
            $platform==='max'?'mid.plain.fixture':'953',['text'=>"Туры с перелётом\nОтдых на море",'format'=>'native']);
        $user=88877200+$index; $chat=$platform==='max'?-$user:$user;
        MaxSearchApi::$needContexts[$chat]=$known; MaxSearchApi::$missingNeeds[$chat]=['date'];
        $before=count($sent);
        cpeStart($platform,$user,$plain['start_payload'],32000+$index);
        $id=(int)cpeConversation($platform,$user)['id'];
        cpeStart($platform,$user,$plain['start_payload'],36000+$index);
        $answer=$sent[$before+1]['payload']??[];
        cpeCheck('return to plain publication asks the missing field without an invented hotel: '.$platform,
            count($sent)===$before+2 && str_contains($answer['text']??'','дат') && !str_contains($answer['text'],'Здравствуйте')
            && (cpeButtons($answer)[0][0]['callback_data']??null)==='source_choice_manager'
            && SourceHotelIntentService::projection($id)===[] && MaxSearchApi::$needContexts[$chat]===$known);
        cpeStart($platform,$user,$plain['start_payload'],36000+$index);
        cpeStart($platform,$user,$plain['start_payload'],34000+$index);
        cpeCheck('duplicate and delayed plain starts stay quiet without a handoff: '.$platform,
            [count($sent)-$before,cpeEventCount($id,'manager_request')],[2,0]);
        cpeStart($platform,$user,$named[0]['start_payload'],40000+$index);
        $keyboard=cpeButtons(end($sent)['payload']);
        $selected=$keyboard[0][0]['callback_data']??'';
        if($selected!=='')$dispatcher->dispatch(['platform'=>$platform,'type'=>'callback','user'=>['chat_id'=>$chat,'external_user_id'=>$user],
            'callback_data'=>$selected,'callback_id'=>'plain.switch.'.$index]);
        cpeCheck('hotel selected before plain return: '.$platform,SourceHotelIntentService::projection($id)['status']??null,'post_hotel');
        $count=count($sent);
        cpeStart($platform,$user,$plain['start_payload'],44000+$index);
        cpeCheck('plain return retires only the previous hotel intent: '.$platform,
            [count($sent)-$count,SourceHotelIntentService::projection($id),MaxSearchApi::$needContexts[$chat]],[1,[],$known]);
        $count=count($sent);
        $prior=cpeMessages($id);
        if($platform==='max'){
            MaxUpdateHandler::handleStarted(['update_type'=>'bot_started','user'=>['user_id'=>$user],'user_id'=>$user+1,
                'payload'=>$plain['start_payload'],'timestamp'=>1791960050000]);
        } else {
            TelegramWebhookHandler::dispatchUpdate(['update_id'=>770100,'message'=>['message_id'=>770100,'from'=>['id'=>$user],
                'chat'=>['id'=>$user,'type'=>'private'],'text'=>'/start '.$plain['start_payload'],'forward_origin'=>['type'=>'user']]],$dispatcher,$messenger);
        }
        cpeCheck('unverified start cannot replace the last visit: '.$platform,count($sent)===$count && $prior===cpeMessages($id));

    }

    require_once dirname(__DIR__).'/services/ManagerCallbackPresentationService.php';
    foreach(['trip'=>'Даты поездки','window'=>'Любой вылет'] as $kind=>$title) {
        $action='g1_1234abcd_hotel_intent_'.$kind.':'.str_repeat('c',32);
        $label=ManagerCallbackPresentationService::fromMessage(['direction'=>'inbound','sender_type'=>'customer','text'=>$action],['type'=>'callback']);
        cpeCheck('date action is readable without a raw key: '.$kind,
            [strlen($action)<=64,$label['label']??null,$label['raw_payload']??null],[true,'Нажата кнопка «'.$title.'»','']);
    }

    // Tagged MAX MiniApp returns must also respect the existing owner.
    $user=88877612; $chat=-$user; $basePost=$publications['max'];
    $known=['city'=>'Казань','adults'=>2,'children'=>0,'nights'=>'9'];
    MaxSearchApi::$needContexts[$chat]=$known;
    MaxSearchApi::$missingNeeds[$chat]=['country','date'];
    $tags=[];
    foreach(['Hotel North','Hotel South'] as $i=>$name){
        $post=$registry->registerPublication('anytour','max',$basePost['bot_key'],$basePost['channel_id'],
            'mid.return.'.$i,['text'=>"🏖 ".$name." 5★\nУсловия из рекламы",'format'=>'native']);
        $tags[]='m2h_'.substr($post['start_payload'],2).'_'.str_repeat((string)$i,30);
    }
    $before=count($sent);
    cpeStartMax($user,$tags[0],11000);
    $id=(int)cpeConversation('max',$user)['id'];
    $old=$sent[$before]['payload']['buttons'][0][0]['callback_data']??'';
    cpeCheck('first tagged MiniApp start keeps the greeting',str_contains($sent[$before]['payload']['text']??'','Здравствуйте')&&$old!=='');
    cpeStartMax($user,$tags[0],21000);
    $return=$sent[$before+1]['payload']??[];
    $same=$return['buttons'][0][0]['callback_data']??'';
    cpeCheck('fresh return offers a short actionable choice without greeting',
        count($sent)===$before+2 && str_contains($return['text']??'','Hotel North') && !str_contains($return['text'],'Здравствуйте')
        && $same!=='' && $same!==$old && ($return['buttons'][2][0]['callback_data']??'')==='source_choice_manager');
    cpeStartMax($user,$tags[0],21000);
    cpeStartMax($user,$tags[0],11000);
    cpeCheck('duplicate and delayed starts are quiet',count($sent),$before+2);
    $click=['platform'=>'max','type'=>'callback','user'=>['chat_id'=>$chat,'external_user_id'=>$user]];
    $dispatcher->dispatch($click+['callback_data'=>$old,'callback_id'=>'old.keyboard']);
    cpeCheck('pre-return keyboard cannot select the hotel',SourceHotelIntentService::current($id)['choice']??null,'pending');
    $dispatcher->dispatch($click+['callback_data'=>$same,'callback_id'=>'fresh.keyboard']);
    $before=count($sent);
    cpeStartMax($user,$tags[0],31000);
    $answer=$sent[$before]['payload']??[];
    cpeCheck('confirmed MiniApp return continues with missing dates',
        count($sent)===$before+1 && str_contains($answer['text']??'','Hotel North') && str_contains($answer['text'],'дат')
        && str_contains($answer['text'],'2 взр.') && str_contains($answer['text'],'9 ноч.')
        && !str_contains($answer['text'],'Здравствуйте') && !str_contains($answer['text'],'другой отель?'));
    require_once dirname(__DIR__).'/services/PendingMonthStore.php';
    require_once dirname(__DIR__).'/services/NativeDateService.php';
    MaxSearchApi::$missingNeeds[$chat]=['country','date','adults'];
    $year=(int)date('Y')+1;
    try {
        PendingMonthStore::set($chat,6,$year,true,['from'=>'10.06.'.$year,'to'=>'19.06.'.$year,'kind'=>'window']);
        cpeStartMax($user,$tags[0],41000);
        $answer=$sent[$before+1]['payload']??[];
        cpeCheck('return respects a confirmed window and asks the next missing field',str_contains($answer['text']??'','взросл')
            && !str_contains($answer['text'],'Когда планируете'));
    } finally { PendingMonthStore::clear($chat); }
    cpeStartMax($user,$tags[1],51000);
    $answer=$sent[$before+2]['payload']??[];
    cpeCheck('different tagged hotel is offered without adopting it',
        str_contains($answer['text']??'','Hotel South') && !str_contains($answer['text'],'Здравствуйте')
        && (SourceHotelIntentService::projection($id)['status']??null)==='unconfirmed');
    cpeStartMax($user,$tags[0],53000);
    cpeCheck('opening another card alone does not erase the previous selection',
        SourceHotelIntentService::projection($id)['status']??null,'post_hotel');
    cpeStartMax($user,$tags[1],55000);
    $answer=end($sent)['payload']??[];
    $dispatcher->dispatch($click+['callback_data'=>$answer['buttons'][0][0]['callback_data']??'','callback_id'=>'changed.hotel']);
    cpeCheck('only current selection changes intent and preserves needs',
        [SourceHotelIntentService::projection($id)['source_hotel_name']??null,SourceHotelIntentService::projection($id)['status']??null,
            MaxSearchApi::$needContexts[$chat],cpeEventCount($id,'manager_request')],['Hotel South','post_hotel',$known,0]);
    foreach(['waiting_manager','manager'] as $i=>$owner){
        $pdo->prepare('UPDATE conversations SET status=?,manager_id=? WHERE id=?')->execute([$owner,$i?9:null,$id]);
        $before=count($sent); $messages=cpeMessages($id);
        $native=61000+4000*$i;
        cpeStartMax($user,$tags[0],$native);
        cpeCheck('tagged return sends one manager notice without buttons: '.$owner,
            cpeManagerNotices('max',$id,$messages,$before,1));
        cpeStartMax($user,$tags[0],$native);
        cpeStartMax($user,$tags[0],$native-2000);
        $row=cpeConversation('max',$user);
        cpeCheck('tagged duplicate and late starts preserve owner without repeating the notice: '.$owner,
            [$row['status'],(int)$row['manager_id'],cpeManagerNotices('max',$id,$messages,$before,1),
                MaxSearchApi::$needContexts[$chat],cpeEventCount($id,'manager_request')],[$owner,$i?9:0,true,$known,0]);
    }

    // Hotel choice is persisted independently of the source and canonical trip values.
    require_once dirname(__DIR__).'/services/ManagerHandoffEventContextService.php';
    foreach(['max','telegram'] as $index=>$platform){
        $basePost=$publications[$platform];
        $post=$registry->registerPublication('anytour',$platform,$basePost['bot_key'],$basePost['channel_id'],
            $platform==='max'?'mid.intent.fixture':'989',
            ['text'=>"🏖 Side Star Resort 5★ | Турция, Сиде\nМосква, 7 ночей, рекламная цена.",'format'=>'native']);
        foreach(['same','other'] as $choiceIndex=>$choice){
            $user=88878100+$index*10+$choiceIndex;$chat=$platform==='max'?-$user:$user;
            $needs=['city'=>'Казань','adults'=>2,'children'=>0,'nights'=>'9','date'=>'10.01.2027','budget'=>['max'=>200000,'currency'=>'RUB']];
            MaxSearchApi::$needContexts[$chat]=$needs;MaxSearchApi::$missingNeeds[$chat]=$choice==='same'?['country','date']:['country'];
            $sentBefore=count($sent);
            if($platform==='max')cpeStartMax($user,$post['start_payload'],8900+$index*10+$choiceIndex);
            else cpeStartTelegram($user,$post['start_payload'],$dispatcher,$messenger,8900+$index*10+$choiceIndex);
            $c=cpeConversation($platform,$user);$id=(int)$c['id'];
            $state=SourceHotelIntentService::current($id);$buttons=SourceHotelIntentService::buttons($state);
            $transportButtons=cpeButtons($sent[$sentBefore]['payload']??[]);
            cpeCheck('two actual transport choices: '.$platform.'/'.$choice,array_column(array_merge(...$transportButtons),'text'),['В этот отель','Подобрать другой']);
            cpeCheck('entry remains unconfirmed: '.$platform.'/'.$choice,SourceHotelIntentService::projection($id)['status']??null,'unconfirmed');
            cpeCheck('publication alone does not satisfy destination intent: '.$platform.'/'.$choice,
                in_array('country',MaxSearchApi::getAiMissingFields($chat),true),true);
            $payload=$buttons[$choice==='same'?0:1][0]['callback_data'];
            cpeCheck('choice fits Telegram payload limit: '.$platform.'/'.$choice,strlen($payload)<=64,true);
            $incoming=['platform'=>$platform,'type'=>'callback','callback_data'=>$payload,'callback_id'=>'intent.callback.'.$user,
                'user'=>['chat_id'=>$chat,'external_user_id'=>$user]];
            $before=count($sent);$dispatcher->dispatch($incoming);
            cpeCheck('choice persists for reload and manager: '.$platform.'/'.$choice,SourceHotelIntentService::projection($id)['status']??null,$choice==='same'?'post_hotel':'custom_request');
            cpeCheck('choice preserves all explicit trip needs: '.$platform.'/'.$choice,MaxSearchApi::$needContexts[$chat],$needs);
            cpeCheck('choice asks just the next useful question: '.$platform.'/'.$choice,
                $choice==='same'?str_contains($sent[$before]['payload']['text']??'','Когда планируете отдых?'):($sent[$before]['payload']['text']??'')==='Куда хотите поехать?',true);
            cpeCheck('choice creates no premature manager request: '.$platform.'/'.$choice,cpeEventCount($id,'manager_request'),0);
            cpeCheck('only an explicit same-hotel choice supplies destination intent: '.$platform.'/'.$choice,
                in_array('country',MaxSearchApi::getAiMissingFields($chat),true),$choice!=='same');
            cpeCheck('site search still requires an actual country: '.$platform.'/'.$choice,
                in_array('country',MaxSearchApi::getAiMissingFields($chat,true),true),true);
            $before=count($sent);$dispatcher->dispatch($incoming);
            cpeCheck('duplicate button neither repeats question nor changes intent: '.$platform.'/'.$choice,[count($sent),SourceHotelIntentService::projection($id)['status']??null],[$before,$choice==='same'?'post_hotel':'custom_request']);
            $label=ManagerCallbackPresentationService::fromMessage(['direction'=>'inbound','sender_type'=>'customer','text'=>$payload],['type'=>'callback']);
            cpeCheck('manager sees button label without opaque token: '.$platform.'/'.$choice,[$label['label']??null,$label['raw_payload']??null],['Нажата кнопка «'.($choice==='same'?'В этот отель':'Подобрать другой').'»','']);
            $manager=ManagerHandoffEventContextService::latestManagerRequest($id);
            cpeCheck('manager can see selection before handoff: '.$platform.'/'.$choice,$manager['hotel_request_intent']['status']??null,$choice==='same'?'post_hotel':'custom_request');
            $textInput=['platform'=>$platform,'type'=>'message','text'=>'На 9 ночей','message_id'=>'intent.need.'.$user,'user'=>$incoming['user']];
            SourceHandlingService::handle($textInput);$context=SourceHandlingService::sourcePostContext($chat);
            cpeCheck('bot receives explicit hotel intent: '.$platform.'/'.$choice,$context['hotel_request_intent']['status']??null,$choice==='same'?'post_hotel':'custom_request');
            if($choice==='other'){
                cpeCheck('custom request excludes advert defaults: '.$platform,isset($context['text'])||isset($context['title']),false);
                $textInput['text']='А в том отеле бассейн есть?';SourceHandlingService::handle($textInput);
                $reference=SourceHandlingService::sourcePostContext($chat);
                cpeCheck('custom request can still ask about historical post: '.$platform,
                    [isset($reference['text']),$reference['reference_only']??false,$reference['hotel_request_intent']['status']??null],[true,true,'custom_request']);
            }
            $before=count($sent);
            cpeStart($platform,$user,$post['start_payload'],18940+$index*10+$choiceIndex);
            $answer=$sent[$before]['payload']??[];
            $text=$answer['text']??'';
            cpeCheck('fresh return resumes the explicit request once: '.$platform.'/'.$choice,
                count($sent)===$before+1 && !str_contains($text,'Здравствуйте') && !str_contains($text,'или подобрать другой отель?')
                && ($choice==='same'
                    ? str_contains($text,'Side Star Resort') && str_contains($text,'дат') && str_contains($text,'2 взр.') && str_contains($text,'9 ноч.')
                    : str_contains($text,'пожеланиям') && !str_contains($text,'тур в Side Star Resort'))
                && array_column(array_merge(...cpeButtons($answer)),'callback_data')===['source_choice_manager']);
            $before=count($sent);
            $stale=$incoming;
            $stale['callback_id'].='.prior';
            $stale['callback_data']=$buttons[$choice==='same'?1:0][0]['callback_data'];
            $dispatcher->dispatch($stale);
            cpeCheck('old sibling button cannot undo a resumed choice: '.$platform.'/'.$choice,
                [count($sent),SourceHotelIntentService::projection($id)['status']??null,MaxSearchApi::$needContexts[$chat],
                    cpeEventCount($id,'manager_request')],[$before,$choice==='same'?'post_hotel':'custom_request',$needs,0]);
            $pdo->prepare("UPDATE conversations SET status='waiting_manager' WHERE id=?")->execute([$id]);
            cpeCheck('handoff owner invalidates the earlier qualification projection: '.$platform.'/'.$choice,
                in_array('country',MaxSearchApi::getAiMissingFields($chat),true),true);
            $dispatcher->dispatch($incoming);
            cpeCheck('manager ownership blocks old buttons: '.$platform.'/'.$choice,[count($sent),cpeConversation($platform,$user)['status']],[$before,'waiting_manager']);
        }

        // A correction belongs to its original post and to an active AI qualification.
        foreach (['new_post','waiting_manager','manager','active'] as $variant=>$owner) {
            $user=88878400+$index*10+$variant; $chat=$platform==='max'?-$user:$user;
            MaxSearchApi::$needContexts[$chat]=['city'=>'Казань','date'=>'10.01.2027','nights'=>'9','budget'=>['max'=>200000,'currency'=>'RUB']];
            MaxSearchApi::$missingNeeds[$chat]=['country','adults'];
            if($platform==='max') cpeStartMax($user,$post['start_payload'],9400+$variant);
            else cpeStartTelegram($user,$post['start_payload'],$dispatcher,$messenger,9400+$variant);
            $id=(int)cpeConversation($platform,$user)['id'];
            $buttons=SourceHotelIntentService::buttons(SourceHotelIntentService::current($id));
            $click=['platform'=>$platform,'type'=>'callback','callback_data'=>$buttons[0][0]['callback_data'],
                'callback_id'=>'hotel.first.'.$user,'user'=>['chat_id'=>$chat,'external_user_id'=>$user]];
            $dispatcher->dispatch($click);
            $needs=MaxSearchApi::$needContexts[$chat];
            if($owner==='new_post'){
                $before=count($sent);
                cpeStart($platform,$user,$basePost['start_payload'],13500+$index);
                $answer=$sent[$before]['payload']??[];
                $newButtons=cpeButtons($answer);
                $newChoice=$newButtons[0][0]['callback_data']??'';
                cpeCheck('new post offers its own fresh unresolved choice before any correction: '.$platform,
                    count($sent)===$before+1 && str_contains($answer['text']??'',$platform.' исходный тур')
                    && !str_contains($answer['text'],'Side Star Resort') && !str_contains($answer['text'],'Здравствуйте')
                    && $newChoice!=='' && $newChoice!==$click['callback_data']
                    && ($newButtons[1][0]['text']??null)==='Подобрать другой'
                    && (SourceHotelIntentService::projection($id)['status']??null)==='unconfirmed');
            } elseif($owner!=='active') {
                $pdo->prepare("UPDATE conversations SET status=?,manager_id=? WHERE id=?")->execute([$owner,$owner==='manager'?9:null,$id]);
            }
            $before=count($sent);
            $click['callback_data']=$buttons[1][0]['callback_data']; $click['callback_id']='hotel.change.'.$user;
            $dispatcher->dispatch($click);
            $after=cpeConversation($platform,$user);
            $manager=ManagerHandoffEventContextService::latestManagerRequest($id);
            cpeCheck('only current unowned hotel can change: '.$platform.'/'.$owner,
                [count($sent)-$before,$manager['hotel_request_intent']['status']??null,$after['status'],(int)$after['manager_id'],
                    cpeEventCount($id,'manager_request'),MaxSearchApi::$needContexts[$chat]],
                [$owner==='active'?1:0,$owner==='active'?'custom_request':($owner==='new_post'?'unconfirmed':'post_hotel'),
                    in_array($owner,['active','new_post'],true)?'ai':$owner,$owner==='manager'?9:0,0,$needs]);
            if($owner==='new_post' && $newChoice!==''){
                $click['callback_data']=$newChoice; $click['callback_id']='hotel.current.'.$user;
                $dispatcher->dispatch($click);
                $selected=SourceHotelIntentService::projection($id);
                cpeCheck('new keyboard selects only the new publication after stale correction: '.$platform,
                    [count($sent)-$before,$selected['status']??null,$selected['version_id']??null,
                        MaxSearchApi::$needContexts[$chat],cpeEventCount($id,'manager_request')],
                    [1,'post_hotel',$basePost['version_id'],$needs,0]);
            }
            if($owner==='active'){
                $context=SourceHandlingService::sourcePostContext($chat);
                cpeCheck('correction removes advert defaults without dropping attribution: '.$platform,
                    [$context['hotel_request_intent']['status']??null,isset($context['title'])||isset($context['text']),
                        $context['hotel_request_intent']['source_hotel_name']??null],['custom_request',false,'Side Star Resort']);
                $click['callback_data']='source_choice_manager';$click['callback_id']='hotel.manager.'.$user;
                $dispatcher->dispatch($click); $dispatcher->dispatch($click);
                cpeCheck('one canonical handoff with the new intent: '.$platform,
                    [cpeConversation($platform,$user)['status'],cpeEventCount($id,'manager_request'),
                        ManagerHandoffEventContextService::latestManagerRequest($id)['hotel_request_intent']['status']??null],
                    ['waiting_manager',1,'custom_request']);
            }
        }

        $user=88878200+$index;$chat=$platform==='max'?-$user:$user;
        MaxSearchApi::$needContexts[$chat]=['city'=>'Казань','adults'=>2,'children'=>0,'country'=>'Турция','nights'=>'9'];
        MaxSearchApi::$missingNeeds[$chat]=['date'];MaxSearchApi::$missingAfterApply[$chat]=[];
        if($platform==='max')cpeStartMax($user,$post['start_payload'],8990+$index);
        else cpeStartTelegram($user,$post['start_payload'],$dispatcher,$messenger,8990+$index);
        $c=cpeConversation($platform,$user);$id=(int)$c['id'];$pending=SourceHotelIntentService::current($id);
        $seen=[];
        $app=new DialogueApplication(static function($message,$incoming)use(&$seen,$chat):void{
            $seen[]=$incoming['text'];
            AiNeedCompletionService::applyAndAdvance($chat,['date'=>'10.01.2027'],['source_need_fields'=>['date']]);
        });
        $input=['platform'=>$platform,'type'=>'message','text'=>'10 января 2027','message_id'=>'intent.text.'.$user,
            'user'=>['chat_id'=>$chat,'external_user_id'=>$user]];
        $before=count($sent);(new CpeDispatcher($app))->dispatch($input);
        cpeCheck('non-choice text reaches canonical collector intact: '.$platform,$seen,['10 января 2027']);
        cpeCheck('dates do not imply hotel consent: '.$platform,[SourceHotelIntentService::projection($id)['status']??null,cpeConversation($platform,$user)['status'],MaxSearchApi::$needContexts[$chat]['date']],['unconfirmed','ai','10.01.2027']);
        cpeCheck('unresolved hotel asks one short choice after retaining needs: '.$platform,[count($sent)-$before,str_contains($sent[$before]['payload']['text']??'','или подобрать другой отель?')],[1,true]);
        $input['text']='Нет, под свой запрос, хотим Таиланд';$input['message_id'].='.other';
        ConversationRecorder::inbound($input);
        cpeCheck('free text does not get swallowed by hotel choice: '.$platform,SourceHandlingService::handle($input),false);
        cpeCheck('free text switches selection without extra click: '.$platform,SourceHotelIntentService::projection($id)['status']??null,'custom_request');
        cpeCheck('free-text choice invalidates earlier question buttons: '.$platform,SourceHotelIntentService::choose($id,['choice'=>'same','token'=>$pending['token']]),[]);
        cpeCheck('declining another field cannot silently change selection: '.$platform,SourceHotelIntentService::fromText($id,'да'),[]);
        // Keep this request incomplete while checking changes/replays of intent.
        // A confirmed hotel now supplies destination intent for a complete handoff.
        unset(MaxSearchApi::$needContexts[$chat]['date']);
        MaxSearchApi::$missingNeeds[$chat]=['country','date'];
        $first=$input;$first['message_id'].='.first';$first['text']='Хочу в этот отель';
        ConversationRecorder::inbound($first);SourceHandlingService::handle($first);
        $second=$first;$second['message_id'].='.second';$second['text']='Подберите другой отель';
        ConversationRecorder::inbound($second);SourceHandlingService::handle($second);
        ConversationRecorder::inbound($first);SourceHandlingService::handle($first);
        cpeCheck('replayed older text cannot undo newer selection: '.$platform,SourceHotelIntentService::projection($id)['status']??null,'custom_request');
        (new CallbackController())->handle(['from'=>['id'=>$chat],'data'=>'restart','_platform'=>$platform]);
        cpeCheck('new ordinary start invalidates old hotel choice: '.$platform,SourceHotelIntentService::projection($id),[]);
        cpeCheck('old button cannot restore cleared choice: '.$platform,SourceHotelIntentService::choose($id,['choice'=>'same','token'=>$pending['token']]),[]);
    }
    // A current collected request completes after its delayed hotel choice, once.
    foreach(['max','telegram'] as $index=>$platform){
        $post=$registry->registerPublication('anytour',$platform,$publications[$platform]['bot_key'],$publications[$platform]['channel_id'],
            $platform==='max'?'mid.intent.complete':'990',['text'=>'🏖 Side Star Resort 5★','format'=>'native']);
        foreach(['button','text','button_country'] as $variant=>$kind){
            $user=88878300+$index*10+$variant;$chat=$platform==='max'?-$user:$user;
            MaxSearchApi::$needContexts[$chat]=['city'=>'Казань','country'=>'Турция','adults'=>2,'children'=>0,'nights'=>'9'];
            MaxSearchApi::$missingNeeds[$chat]=['date'];MaxSearchApi::$missingAfterApply[$chat]=[];
            if($kind==='button_country'){
                unset(MaxSearchApi::$needContexts[$chat]['country']);
                MaxSearchApi::$missingNeeds[$chat]=['date','country'];MaxSearchApi::$missingAfterApply[$chat]=['country'];
            }
            if($platform==='max')cpeStartMax($user,$post['start_payload'],9100+$index*10+$variant);
            else cpeStartTelegram($user,$post['start_payload'],$dispatcher,$messenger,9100+$index*10+$variant);
            $id=(int)cpeConversation($platform,$user)['id'];
            $input=['platform'=>$platform,'type'=>'message','text'=>'10 января 2027','message_id'=>'complete.date.'.$user,
                'user'=>['chat_id'=>$chat,'external_user_id'=>$user]];
            ConversationRecorder::inbound($input);SourceHandlingService::handle($input);
            AiNeedCompletionService::applyAndAdvance($chat,['date'=>'10.01.2027'],['source_need_fields'=>['date']]);
            $state=SourceHotelIntentService::current($id);
            cpeCheck('only accepted current needs permit delayed completion: '.$platform.'/'.$kind,$state['needs_progressed']??false,true);
            $beforeChoice=count($sent);
            if($kind!=='text'){
                $input['type']='callback';$input['callback_data']='hotel_intent_same:'.$state['token'];$input['callback_id']='complete.click.'.$user;
                unset($input['message_id'],$input['text']);$dispatcher->dispatch($input);
            }else{
                $input['message_id'].='.confirm';$input['text']='Да, в этот отель';
                $dispatcher->dispatch($input);
            }
            if($kind==='button_country'){
                cpeCheck('confirmed hotel completes qualified needs without asking its country again: '.$platform,
                    [cpeConversation($platform,$user)['status'],cpeEventCount($id,'manager_request'),
                        str_contains($sent[$beforeChoice]['payload']['text']??'','Уточните страну поездки')],['waiting_manager',1,false]);
                cpeCheck('hotel confirmation never invents a canonical country: '.$platform,
                    MaxSearchApi::$needContexts[$chat]['country']??null,null);
            }else{
                cpeCheck('finished request does not restart questionnaire after hotel choice: '.$platform.'/'.$kind,
                    [cpeConversation($platform,$user)['status'],cpeEventCount($id,'manager_request')],['waiting_manager',1]);
            }
        }
    }
    foreach([
        ['Да, в этот отель, в мае на двоих',true,'same'],
        ['Нет, хотим Таиланд из Москвы',true,'other'],
        ['В мае на двоих',true,null],['Есть ли в этом отеле бассейн?',true,null],
        ['Да',false,null],['Нет',false,null],['Другой отель не нужен',true,null],
        ['Хочу в Side Star Resort, другой отель не интересует',true,null],
        ['Не хочу другой отель',true,null],['Другой отель не рассматриваю',true,null],
        ['Не этот отель',true,'other'],
        ['Этот отель дорогой',true,null],['Этот отель не подходит',true,'other'],
        ['Подберите Rixos Premium Seagate',true,'other'],
        ['Подобрать другой отель',false,'other'],['Хочу в Side Star Resort',true,'same'],
    ] as [$text,$pending,$expected])cpeCheck('explicit hotel words: '.$text,SourceHotelIntentService::interpret($text,'Side Star Resort',$pending),$expected);

    // Real entry/source/application/progression/handoff owners, with only the
    // existing legacy need-storage and transport boundaries replaced by fixtures.
    foreach(['max','telegram'] as $index=>$platform){
        $user=98778000+$index;$chat=$platform==='max'?-$user:$user;
        $known=['city'=>'Казань','country'=>'Турция','adults'=>2,'children'=>0,'nights'=>'7'];
        MaxSearchApi::$needContexts[$chat]=$known;MaxSearchApi::$missingNeeds[$chat]=['date'];
        $sendBefore=count($sent);$resetsBefore=count(MaxSearchApi::$resets);
        if($platform==='max')cpeStartMax($user,$publications[$platform]['start_payload'],400+$index);
        else cpeStartTelegram($user,$publications[$platform]['start_payload'],$dispatcher,$messenger,400+$index);
        $before=cpeConversation($platform,$user);$id=(int)$before['id'];
        cpeCheck('named entry asks explicit hotel intent before needs: '.$platform,str_contains($sent[$sendBefore]['payload']['text']??'','или подобрать другой отель?'),true);
        $intent=SourceHotelIntentService::current($id);$sendBefore=count($sent);
        $dispatcher->dispatch(['platform'=>$platform,'type'=>'callback','callback_data'=>'hotel_intent_same:'.$intent['token'],
            'callback_id'=>'fixture.qualified.choice.'.$user,'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
        cpeCheck('qualification asks the one missing date: '.$platform,str_contains($sent[$sendBefore]['payload']['text']??'','Когда планируете отдых?'),true);
        cpeCheck('qualification does not promise a manager before needs: '.$platform,str_contains($sent[$sendBefore]['payload']['text']??'','Менеджер'),false);
        cpeCheck('qualification preserves current collected needs: '.$platform,MaxSearchApi::$needContexts[$chat],$known);
        cpeCheck('qualification leaves canonical ownership unqueued: '.$platform,[$before['status'],cpeEventCount($id,'manager_request')],['ai',0]);
        $sendBefore=count($sent);
        cpeStart($platform,$user,$publications[$platform]['start_payload'],4410+$index);
        $text=$sent[$sendBefore]['payload']['text']??'';
        cpeCheck('qualification resumes with one missing date and no reset: '.$platform,
            [count($sent),count(MaxSearchApi::$resets),MaxSearchApi::$needContexts[$chat],cpeEventCount($id,'manager_request'),
                str_contains($text,'дат'),str_contains($text,'Здравствуйте')],[$sendBefore+1,$resetsBefore,$known,0,true,false]);
        $postSeen=[];
        $qualApplication=new DialogueApplication(static function($message,$incoming)use(&$postSeen,$chat):void{
            $postSeen=SourceHandlingService::sourcePostContext($chat);
            AiNeedCompletionService::applyAndAdvance($chat,['date'=>'10.01.2027'],['source_need_fields'=>['date']]);
        });
        $qualDispatcher=new CpeDispatcher($qualApplication);
        MaxSearchApi::$missingAfterApply[$chat]=[];
        IntegrationRegistry::useMessenger($platform==='max'?$maxMessenger:$messenger);
        $incoming=['platform'=>$platform,'type'=>'message','source_key'=>$before['entry_channel'],'message_id'=>'fixture.qualified.'.$user,'text'=>'10 января 2027',
            'user'=>['chat_id'=>$chat,'external_user_id'=>$user,'first_name'=>'Fixture']];
        $sendBefore=count($sent);
        $qualDispatcher->dispatch($incoming);
        $after=cpeConversation($platform,$user);
        cpeCheck('real reply completes needs and queues exactly once: '.$platform,[$after['status'],cpeEventCount($id,'manager_request')],['waiting_manager',1]);
        $confirmation=$sent[$sendBefore]['payload']??[];
        $text=$confirmation['text']??'';
        cpeCheck('one completed intake explains the checks without starting a search: '.$platform,
            [count($sent)-$sendBefore,cpeEventCount($id,'waiting_manager'),str_contains($text,'варианты по вашим условиям'),
             str_contains($text,'итоговую стоимость за всех туристов'),str_contains($text,'возможные доплаты'),
             array_column(array_merge(...cpeButtons($confirmation)),'callback_data')],
            [1,1,true,true,true,['back_check']]);
        cpeCheck('qualification preserves exact post context for the collector: '.$platform,[$postSeen['publication_id']??null,$postSeen['version_id']??null,$postSeen['text']??null],[$publications[$platform]['publication_id'],$publications[$platform]['version_id'],$platform.' исходный тур']);
        cpeCheck('qualification context has no invented media or live price: '.$platform,[isset($postSeen['media_url']),isset($postSeen['price']),$postSeen['historical_publication']??false],[false,false,true]);
        cpeCheck('qualification preserves routing source at handoff: '.$platform,$after['source_id'],$before['source_id']);
        $sendBefore=count($sent);$incoming['message_id'].='.next';$incoming['text']='Спасибо';$qualDispatcher->dispatch($incoming);
        cpeCheck('after qualification bot remains quiet with existing owner: '.$platform,[count($sent),cpeEventCount($id,'manager_request')],[$sendBefore,1]);

        $oldUser=$user+10;$oldChat=$platform==='max'?-$oldUser:$oldUser;
        MaxSearchApi::$needContexts[$oldChat]=$known+['date'=>'10.01.2027'];MaxSearchApi::$missingNeeds[$oldChat]=[];
        if($platform==='max')cpeStartMax($oldUser,$publications[$platform]['start_payload'],420+$index);
        else cpeStartTelegram($oldUser,$publications[$platform]['start_payload'],$dispatcher,$messenger,420+$index);
        $old=cpeConversation($platform,$oldUser);
        cpeCheck('empty start never adopts old complete trip: '.$platform,[$old['status'],cpeEventCount((int)$old['id'],'manager_request')],['ai',0]);
        $faq=['platform'=>$platform,'type'=>'message','text'=>'Есть ли песчаный вход?','user'=>['chat_id'=>$oldChat,'external_user_id'=>$oldUser]];
        cpeCheck('hotel question remains with canonical text interpretation: '.$platform,SourceHandlingService::handle($faq),false);
        cpeCheck('unchanged old trip cannot complete from a hotel question: '.$platform,SourceHandlingService::completeQualification($oldChat),false);
        MaxSearchApi::$rejectNeedApplication[$oldChat]=true;
        AiNeedCompletionService::applyAndAdvance($oldChat,['date'=>'invalid'],['source_need_fields'=>['date']]);
        cpeCheck('rejected need cannot authorize a handoff: '.$platform,cpeConversation($platform,$oldUser)['status'],'ai');
        unset(MaxSearchApi::$rejectNeedApplication[$oldChat]);
        SourceHandlingService::handle($faq);
        MaxSearchApi::$rejectedNeedFields[$oldChat]=['nights'];
        AiNeedCompletionService::applyAndAdvance($oldChat,['nights'=>'invalid','city'=>'Москва'],['source_need_fields'=>['nights']]);
        cpeCheck('unrelated default cannot validate a rejected raw need: '.$platform,
            [MaxSearchApi::$needContexts[$oldChat]['city'],cpeConversation($platform,$oldUser)['status']],['Москва','ai']);
        unset(MaxSearchApi::$rejectedNeedFields[$oldChat]);
        $oldIntent=SourceHotelIntentService::current((int)$old['id']);
        cpeCheck('rejected raw need and unrelated default never mark current progress: '.$platform,
            $oldIntent['needs_progressed']??null,false);
        $beforeOldChoice=count($sent);
        $dispatcher->dispatch(['platform'=>$platform,'type'=>'callback','callback_data'=>'hotel_intent_same:'.$oldIntent['token'],
            'callback_id'=>'fixture.old-trip.choice.'.$oldUser,'user'=>['chat_id'=>$oldChat,'external_user_id'=>$oldUser]]);
        cpeCheck('hotel choice cannot adopt old trip after rejected current need: '.$platform,
            [cpeConversation($platform,$oldUser)['status'],cpeEventCount((int)$old['id'],'manager_request'),
                str_contains($sent[$beforeOldChoice]['payload']['text']??'','Когда планируете отдых?')],['ai',0,true]);

        // Explicit text continues through the canonical manager-intent owner.
        // The source policy itself must not treat a mention or refusal as a call.
        foreach(['менеджер, не нужен','менеджер не нужен','Позовите менеджера, я ему расскажу'] as $phrase){
            $faq['text']=$phrase;
            cpeCheck('source policy defers text intent without premature queue: '.$platform.' / '.$phrase,SourceHandlingService::handle($faq),false);
        }
        IntegrationRegistry::useMessenger($platform==='max'?$maxMessenger:$messenger);
        V2FeatureGate::resetForTests(['ai_v2'=>['manager_request'=>true]]);
        $managerShadow=['decision'=>['action'=>RulesEngine::MANAGER],'extracted'=>['intent'=>'manager_request'],'new_state'=>[]];
        $managerMessage=DialogueController::messageEnvelope($faq);
        V2EarlyActionHandler::handle($oldChat,$managerMessage,$managerShadow);
        cpeCheck('canonical manager request keeps actual messenger: '.$platform,cpeConversation($platform,$oldUser)['status'],'waiting_manager');
        V2FeatureGate::resetForTests(null);
    }

    foreach(['max','telegram'] as $index=>$platform){
        $user=98778100+$index; $payload=$publications[$platform]['start_payload'];
        $attempts=0;
        $fail=static function()use(&$attempts):bool{ $attempts++; return false; };
        $failedStart=static function(int $event)use($platform,$user,$payload,$dispatcher,$fail):void{
            if($platform==='max')cpeStartMax($user,$payload,$event,new MaxMessengerAdapter($fail,$fail,'system'));
            else cpeStartTelegram($user,$payload,$dispatcher,new TelegramMessengerAdapter($fail,'system'),$event);
        };
        $failedStart(450+$index);
        $failedIntro=cpeConversation($platform,$user); $id=(int)$failedIntro['id'];
        $outbound=static fn():array=>array_filter(cpeMessages($id),static fn($m)=>$m['direction']==='outbound');
        cpeCheck('failed qualification greeting leaves needs active without queue or delivery: '.$platform,
            [$attempts,$failedIntro['status'],count($outbound()),cpeEventCount($id,'manager_request')],[1,'ai',0,0]);
        $sendBefore=count($sent);
        cpeStart($platform,$user,$payload,6450+$index);
        cpeCheck('fresh start recovers an undelivered first question: '.$platform,
            [count($sent)-$sendBefore,count($outbound())],[1,1]);
        cpeStart($platform,$user,$payload,6450+$index);
        cpeCheck('technical replay of a recovered question is quiet: '.$platform,count($sent),$sendBefore+1);
        $failedStart(10450+$index);
        cpeCheck('failed return creates no successful outbound record: '.$platform,[$attempts,count($outbound())],[2,1]);
        cpeStart($platform,$user,$payload,14450+$index);
        cpeCheck('next fresh return retries the actionable choice once: '.$platform,
            count($sent)===$sendBefore+2 && count($outbound())===2
            && !empty(cpeButtons($sent[$sendBefore+1]['payload'])[0][0]['callback_data'])
            && !str_contains($sent[$sendBefore+1]['payload']['text'],'Здравствуйте') && cpeEventCount($id,'manager_request')===0);
    }

    // Only an actual existing MAX handoff can prove preserved request context.
    $proofUser=98779111;$proofChat=-$proofUser;$proofBefore=cpeSeed('max',$proofUser,'manager',7);
    $proofId=(int)$proofBefore['id'];$proofPost=ChannelPostEntryService::resolve('max',$publications['max']['start_payload']);
    $proofNeeds=['city'=>'Казань','country'=>'Египет','date'=>'10.12.2026','adults'=>2,'children'=>0,'nights'=>'7'];
    MaxSearchApi::$needContexts[$proofChat]=$proofNeeds;
    $proofMessages=cpeMessages($proofId);$proofSent=count($sent);$proofResets=count(MaxSearchApi::$resets);$proofApps=count($applicationMessages);
    $proofRequests=[cpeEventCount($proofId,'waiting_manager'),cpeEventCount($proofId,'manager_request')];
    $proofStarts=cpeEventCount($proofId,'bot_started');$proofEntries=cpeEventCount($proofId,'channel_post_entry');
    cpeStartMax($proofUser,$publications['max']['start_payload'],8501);
    $proofReceipt=MaxStartSourcePolicy::preservedEntryReceipt();
    $proofStart=$pdo->query("SELECT id,actor_type,payload_json FROM conversation_events WHERE conversation_id=".$proofId." AND event_type='bot_started' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $proofEntry=$pdo->query("SELECT id,actor_type,payload_json FROM conversation_events WHERE conversation_id=".$proofId." AND event_type='channel_post_entry' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $proofStartPayload=json_decode((string)$proofStart['payload_json'],true,32,JSON_THROW_ON_ERROR);
    $proofEntryPayload=json_decode((string)$proofEntry['payload_json'],true,32,JSON_THROW_ON_ERROR);
    $proofMarker=['version'=>1,'origin'=>'max_start_source_policy','reason'=>'existing_handoff_without_reset','conversation_id'=>(string)$proofId];
    cpeCheck('MAX policy returns only the exact successfully inserted native start receipt',$proofReceipt,
        ['version'=>1,'conversation_id'=>(string)$proofId,'start_event_id'=>(string)$proofStart['id'],'source_key'=>$proofPost['source_key']]);
    cpeCheck('MAX start marker proves the same existing handoff without a new request',
        [$proofStart['actor_type'],$proofStartPayload['source_key']??null,$proofStartPayload['context_preserved']??null],
        ['system',$proofPost['source_key'],$proofMarker]);
    cpeCheck('matching post capsule points to that exact native start with canonical recording clocks',
        [$proofEntry['actor_type'],$proofEntryPayload['context_preserved']??null,
            is_int(ConversationRecordClock::read((string)$proofStart['payload_json'])),
            is_int(ConversationRecordClock::read((string)$proofEntry['payload_json']))],
        ['customer',$proofMarker+['start_event_id'=>(string)$proofStart['id']],true,true]);
    $proofAfter=cpeConversation('max',$proofUser);
    cpeCheck('preservation proof leaves owner, needs and prior transcript intact with one status notice',
        [[$proofAfter['manager_id'],$proofAfter['status'],$proofAfter['source_id']],MaxSearchApi::$needContexts[$proofChat],
            cpeManagerNotices('max',$proofId,$proofMessages,$proofSent,1),count(MaxSearchApi::$resets),count($applicationMessages),
            [cpeEventCount($proofId,'waiting_manager'),cpeEventCount($proofId,'manager_request')],
            [cpeEventCount($proofId,'bot_started'),cpeEventCount($proofId,'channel_post_entry')]],
        [[$proofBefore['manager_id'],$proofBefore['status'],$proofBefore['source_id']],$proofNeeds,
            true,$proofResets,$proofApps,$proofRequests,[$proofStarts+1,$proofEntries+1]]);
    $proofPostRows=static fn():array=>$pdo->query("SELECT id,payload_json FROM conversation_events WHERE conversation_id=".$proofId." AND event_type='channel_post_entry' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $proofPostBeforeDuplicate=$proofPostRows();
    cpeStartMax($proofUser,$publications['max']['start_payload'],8501);
    cpeCheck('a duplicate native post entry never relabels its existing capsule',$proofPostRows(),$proofPostBeforeDuplicate);
    cpeCheck('a duplicate MAX manager start sends no second notice',cpeManagerNotices('max',$proofId,$proofMessages,$proofSent,1));

    // A prior unmarked entry stays byte-identical even if a later valid receipt is supplied.
    $oldEntry=$registry->recordEntry($proofId,$proofPost,'proof.unmarked.existing');
    $oldEntryEvent=$pdo->query("SELECT id,payload_json FROM conversation_events WHERE conversation_id=".$proofId." AND event_type='channel_post_entry' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $oldEntryPayload=json_decode((string)$oldEntryEvent['payload_json'],true,32,JSON_THROW_ON_ERROR);
    cpeCheck('ordinary entry payload keeps the original four keys and bytes',
        (string)$oldEntryEvent['payload_json'],
        json_encode(['entry_id'=>$oldEntry['entry_id'],'publication_id'=>(int)$proofPost['publication_id'],
            'version_id'=>(int)$proofPost['version_id'],'source_key'=>$proofPost['source_key']],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    $oldEntryDuplicate=ChannelPostEntryService::record('max',$proofChat,$proofPost,'proof.unmarked.existing',MaxStartSourcePolicy::preservedEntryReceipt());
    $oldEntryRead=$pdo->query("SELECT id,payload_json FROM conversation_events WHERE id=".(int)$oldEntryEvent['id'])->fetch(PDO::FETCH_ASSOC);
    cpeCheck('later preservation proof neither mutates nor marks an old duplicate entry',
        [$oldEntryDuplicate['entry_id']??null,$oldEntryRead],[$oldEntry['entry_id'],$oldEntryEvent]);

    foreach(['missing','conversation','source','version','event_id','extra']as$invalidProofKind){
        $invalidProof=$proofReceipt;
        if($invalidProofKind==='missing')$invalidProof=null;
        elseif($invalidProofKind==='conversation')$invalidProof['conversation_id']=(string)($proofId+100000);
        elseif($invalidProofKind==='source')$invalidProof['source_key']='max:foreign';
        elseif($invalidProofKind==='version')$invalidProof['version']=2;
        elseif($invalidProofKind==='event_id')$invalidProof['start_event_id']='0';
        else $invalidProof['foreign_project']='other';
        $ordinaryEntry=ChannelPostEntryService::record('max',$proofChat,$proofPost,'proof.invalid.'.$invalidProofKind,$invalidProof);
        $ordinaryPayload=(string)$pdo->query("SELECT payload_json FROM conversation_events WHERE conversation_id=".$proofId." AND event_type='channel_post_entry' ORDER BY id DESC LIMIT 1")->fetchColumn();
        $ordinaryData=json_decode($ordinaryPayload,true,32,JSON_THROW_ON_ERROR);
        cpeCheck('invalid or absent request-local proof keeps ordinary post recording '.$invalidProofKind,
            [is_array($ordinaryEntry),count($ordinaryData),isset($ordinaryData['context_preserved']),ConversationRecordClock::read($ordinaryPayload)],
            [true,4,false,null]);
        if($invalidProof!==null){
            $directEntry=$registry->recordEntry($proofId,$proofPost,'proof.registry.invalid.'.$invalidProofKind,false,$invalidProof);
            $directRaw=(string)$pdo->query("SELECT payload_json FROM conversation_events WHERE conversation_id=".$proofId." AND event_type='channel_post_entry' ORDER BY id DESC LIMIT 1")->fetchColumn();
            $directData=json_decode($directRaw,true,32,JSON_THROW_ON_ERROR);
            cpeCheck('registry independently refuses a mismatched preservation receipt '.$invalidProofKind,
                [is_array($directEntry),count($directData),isset($directData['context_preserved']),ConversationRecordClock::read($directRaw)],
                [true,4,false,null]);
        }
    }
    MaxStartSourcePolicy::apply(['platform'=>'telegram'],'max_anytour_msk1');
    cpeCheck('every policy application clears the previous request-local receipt',MaxStartSourcePolicy::preservedEntryReceipt(),null);
    cpeStartMax($proofUser,$publications['max']['start_payload'],12501);
    cpeCheck('ordinary-start reset fixture has a previous successful receipt',is_array(MaxStartSourcePolicy::preservedEntryReceipt()),true);
    cpeStartMax(98779112,$publications['max']['start_payload'],8502);
    $ordinaryStartConversation=cpeConversation('max',98779112);$ordinaryId=(int)$ordinaryStartConversation['id'];
    $ordinaryStartRaw=(string)$pdo->query("SELECT payload_json FROM conversation_events WHERE conversation_id=".$ordinaryId." AND event_type='bot_started' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $ordinaryPostRaw=(string)$pdo->query("SELECT payload_json FROM conversation_events WHERE conversation_id=".$ordinaryId." AND event_type='channel_post_entry' ORDER BY id DESC LIMIT 1")->fetchColumn();
    cpeCheck('a new start cannot inherit a prior preservation proof',
        [MaxStartSourcePolicy::preservedEntryReceipt(),isset(json_decode($ordinaryStartRaw,true)['context_preserved']),
            isset(json_decode($ordinaryPostRaw,true)['context_preserved']),ConversationRecordClock::read($ordinaryPostRaw)],
        [null,false,false,null]);

    // A failed start insert cannot lend an older successful receipt to its post entry.
    cpeStartMax($proofUser,$publications['max']['start_payload'],16501);
    cpeCheck('failed-start reset fixture has a previous successful receipt',is_array(MaxStartSourcePolicy::preservedEntryReceipt()),true);
    $failureSent=count($sent);$failureStarts=cpeEventCount($proofId,'bot_started');$failureMessages=cpeMessages($proofId);
    $pdo->exec("CREATE TEMP TRIGGER cpe_preserved_start_failure BEFORE INSERT ON conversation_events WHEN NEW.conversation_id=".$proofId." AND NEW.event_type='bot_started' BEGIN SELECT RAISE(FAIL,'synthetic_start_insert_failure'); END");
    try{cpeStartMax($proofUser,$publications['max']['start_payload'],20501);}
    finally{$pdo->exec('DROP TRIGGER cpe_preserved_start_failure');}
    $failedProofPostRaw=(string)$pdo->query("SELECT payload_json FROM conversation_events WHERE conversation_id=".$proofId." AND event_type='channel_post_entry' ORDER BY id DESC LIMIT 1")->fetchColumn();
    cpeCheck('a failed native start insert supplies no preservation proof but ordinary post recording continues',
        [MaxStartSourcePolicy::preservedEntryReceipt(),isset(json_decode($failedProofPostRaw,true)['context_preserved']),
            ConversationRecordClock::read($failedProofPostRaw),count($sent),cpeMessages($proofId),cpeEventCount($proofId,'bot_started')],
        [null,false,null,$failureSent,$failureMessages,$failureStarts]);

    // Other projects retain their existing quiet start event without AnyTour metadata.
    cpeStartMax($proofUser,$publications['max']['start_payload'],24501);
    cpeCheck('foreign-project reset fixture has a previous successful receipt',is_array(MaxStartSourcePolicy::preservedEntryReceipt()),true);
    $proofConfig=ProjectConfig::all();$foreignProofConfig=$proofConfig;$foreignProofConfig['id']='other';
    ProjectConfig::resetForTests($foreignProofConfig);
    try{
        $foreignInput=['platform'=>'max','type'=>'message','source_key'=>'other_max','message_id'=>'foreign.proof.seed',
            'text'=>'Existing foreign dialogue','user'=>['chat_id'=>-98779113,'external_user_id'=>'98779113']];
        ConversationRecorder::inbound($foreignInput);
        $foreignId=(int)$pdo->query("SELECT id FROM conversations WHERE project_key='other' AND external_chat_id='-98779113' ORDER BY id DESC LIMIT 1")->fetchColumn();
        cpeCheck('foreign proof fixture owns a distinct project conversation',$foreignId>0,true);
        $pdo->prepare("UPDATE conversations SET status='manager',manager_id=7,source_id=8 WHERE id=?")->execute([$foreignId]);
        $foreignInput['type']='bot_started';MaxStartSourcePolicy::apply($foreignInput,'other_max');
        $foreignRaw=(string)$pdo->query("SELECT payload_json FROM conversation_events WHERE conversation_id=".$foreignId." AND event_type='bot_started' ORDER BY id DESC LIMIT 1")->fetchColumn();
        cpeCheck('a foreign quiet handoff never receives an AnyTour preservation receipt or marker',
            [MaxStartSourcePolicy::preservedEntryReceipt(),isset(json_decode($foreignRaw,true)['context_preserved'])],[null,false]);
    }finally{ProjectConfig::resetForTests($proofConfig);}

    $event = 20;
    foreach (['max', 'telegram'] as $platform) foreach (['manager', 'waiting_manager', 'ai'] as $status) {
        $user = 98773200 + $event++; $before = cpeSeed($platform, $user, $status, $status === 'waiting_manager' ? null : 7);
        $id = (int)$before['id']; $messages = cpeMessages($id); $sendCount = count($sent); $dispatchCount = $dispatcher->dispatchCount;
        $queueEvents = cpeEventCount($id, 'waiting_manager'); $requests = cpeEventCount($id, 'manager_request');
        $writes = count(MaxSearchApi::$statusWrites); $resets = count(MaxSearchApi::$resets);
        $paid = ['yclid' => '1234567890123456', 'region_id' => '213', 'campaign_id' => '714260445'];
        if ($platform === 'max') {
            $trafficFiles[TrafficAttributionService::file(dirname(__DIR__), -$user)] = true;
            TrafficAttributionService::save(dirname(__DIR__), -$user, $paid['yclid'], $paid['region_id'], $paid['campaign_id'], 'previous-paid', 'max:anytour-main');
        }
        $native = $event++;
        $payload = $publications[$platform]['start_payload'];
        cpeStart($platform, $user, $payload, $native);
        cpeCheck('owned post start sends one recorded manager notice: ' . $platform . ' / ' . $status,
            cpeManagerNotices($platform, $id, $messages, $sendCount, 1));
        cpeStart($platform, $user, $payload, $native + 4000);
        cpeCheck('fresh owned return sends one more notice: ' . $platform . ' / ' . $status,
            cpeManagerNotices($platform, $id, $messages, $sendCount, 2));
        cpeStart($platform, $user, $payload, $native + 4000);
        cpeStart($platform, $user, $payload, $native + 2000);
        $after = cpeConversation($platform, $user); $label = $platform . ' / ' . $status;
        cpeCheck('owned post start preserves manager/status/source: ' . $label, [$after['manager_id'], $after['status'], $after['source_id']], [$before['manager_id'], $before['status'], $before['source_id']]);
        cpeCheck('owned post start refreshes entry attribution: ' . $label, $after['entry_channel'], $platform === 'max' ? 'max_anytour_msk1' : 'tg_anytour_msk');
        cpeCheck('duplicate and delayed owned starts do not repeat notices: ' . $label,
            cpeManagerNotices($platform, $id, $messages, $sendCount, 2));
        cpeCheck('owned starts never reset or change the search status: ' . $label,
            [count(MaxSearchApi::$statusWrites),count(MaxSearchApi::$resets)],[$writes,$resets]);
        cpeCheck('owned post start does not create another request: ' . $label, [cpeEventCount($id, 'waiting_manager'), cpeEventCount($id, 'manager_request')], [$queueEvents, $requests]);
        cpeCheck('owned post start records source post: ' . $label, $registry->managerContext($id, 'anytour')['current']['publication_id'] ?? null, $publications[$platform]['publication_id']);
        if ($platform === 'telegram') cpeCheck('owned TG start avoids dispatcher/push path: ' . $label, $dispatcher->dispatchCount, $dispatchCount);
        else {
            $meta = TrafficAttributionService::get(dirname(__DIR__), -$user);
            cpeCheck('owned MAX post start preserves prior paid attribution: ' . $label, [$meta['yclid'], $meta['region_id'], $meta['campaign_id']], array_values($paid));
        }
        $messages = cpeMessages($id); $sendCount = count($sent);
        cpeStart($platform, $user, 'p_unavailable', $native + 8000);
        $invalid = cpeConversation($platform, $user);
        cpeCheck('unavailable post start preserves ownership: ' . $label, [$invalid['manager_id'], $invalid['status'], $invalid['source_id']], [$before['manager_id'], $before['status'], $before['source_id']]);
        cpeCheck('unavailable post start remains silent: ' . $label, count($sent), $sendCount);
        cpeCheck('unavailable post start preserves transcript: ' . $label, cpeMessages($id), $messages);
        $unavailableContext = $registry->managerContext($id, 'anytour');
        cpeCheck('unavailable post clears stale current context: ' . $label, !empty($unavailableContext['current']['unavailable']) && $unavailableContext['current']['version_id'] === null);
        cpeCheck('unavailable post keeps earlier publication in history: ' . $label, $unavailableContext['history'][0]['publication_id'] ?? null, $publications[$platform]['publication_id']);
        if ($platform === 'telegram') cpeCheck('unavailable TG start avoids dispatcher/push path: ' . $label, $dispatcher->dispatchCount, $dispatchCount);
        else {
            $meta = TrafficAttributionService::get(dirname(__DIR__), -$user);
            cpeCheck('invalid MAX post start retains prior paid attribution: ' . $label, [$meta['yclid'], $meta['region_id'], $meta['campaign_id']], array_values($paid));
        }
        if ($status !== 'ai') {
            cpeStart($platform, $user, $platform === 'max' ? 'max_anytour_msk1' : 'tg_anytour_msk', $native + 12000);
            cpeCheck('owned source start without a publication remains silent: ' . $label,
                [count($sent), cpeConversation($platform,$user)['status'], cpeEventCount($id,'manager_request')],
                [$sendCount,$status,$requests]);
        }
    }

    foreach (['p_bad!', 'p_' . str_repeat('A', 80)] as $badPayload) {
        $user = 98773800 + $event++; $owned = cpeSeed('telegram', $user, 'manager', 7);
        $messages = cpeMessages((int)$owned['id']); $before = $dispatcher->dispatchCount;
        cpeStartTelegram($user, $badPayload, $dispatcher, $messenger, $event++);
        cpeCheck('malformed reserved TG post payload remains quiet: ' . strlen($badPayload), $dispatcher->dispatchCount, $before);
        cpeCheck('malformed reserved TG post payload keeps transcript: ' . strlen($badPayload), cpeMessages((int)$owned['id']), $messages);
    }

    $user = 98774001; $owned = cpeSeed('max', $user, 'manager', 7);
    $trafficFiles[TrafficAttributionService::file(dirname(__DIR__), -$user)] = true;
    TrafficAttributionService::save(dirname(__DIR__), -$user, '1234567890123456', '213', '714260445', 'previous-paid', 'max:anytour-main');
    cpeStartMax($user, $publications['max']['start_payload'], $event++);
    $sendCount = count($sent); $appsBefore = count($applicationMessages);
    $incoming = MaxIncomingAdapter::fromUpdate(['update_type' => 'message_created', 'message' => ['sender' => ['user_id' => $user, 'name' => 'Fixture Tourist'], 'recipient' => ['chat_type' => 'dialog'], 'body' => ['mid' => 'mid.ordinary-question', 'text' => 'А на другие даты с ребёнком?']]]);
    $dispatcher->dispatch($incoming);
    $afterQuestion = cpeConversation('max', $user);
    cpeCheck('deferred MAX attribution sync preserves original assigned routing source', $afterQuestion['source_id'], $owned['source_id']);
    cpeCheck('deferred MAX question preserves assigned manager/status', [$afterQuestion['manager_id'], $afterQuestion['status']], [$owned['manager_id'], $owned['status']]);
    cpeCheck('deferred MAX question gets no automatic bot reply', count($sent), $sendCount);
    cpeCheck('deferred MAX question stays outside AI application', count($applicationMessages), $appsBefore);
    cpeCheck('deferred MAX ordinary question is recorded exactly once', count(array_filter(cpeMessages((int)$owned['id']), static fn($m) => $m['external_message_id'] === 'mid.ordinary-question')), 1);
    cpeCheck('deferred MAX question still points to clicked source post', $registry->managerContext((int)$owned['id'], 'anytour')['current']['publication_id'], $publications['max']['publication_id']);
    cpeCheck('deferred MAX paid IDs preserved in canonical conversation', [$afterQuestion['attribution_region'], $afterQuestion['attribution_campaign']], ['213', '714260445']);

    // Start at the real publication entry, then send a normal native question.
    // The source policy must yield to the existing manager-owned dispatcher.
    foreach (['max', 'telegram'] as $platform) foreach (['waiting_manager', 'manager'] as $status) {
        $user = 98775000 + $event++;
        if ($platform === 'max') cpeStartMax($user, $publications[$platform]['start_payload'], $event++);
        else cpeStartTelegram($user, $publications[$platform]['start_payload'], $dispatcher, $messenger, $event++);
        $before = cpeConversation($platform, $user); $id = (int)$before['id'];
        cpeCheck('paired post entry starts qualification: ' . $platform . ' / ' . $status, $before['status'], 'ai');
        IntegrationRegistry::useMessenger($platform==='max'?$maxMessenger:$messenger);
        $dispatcher->dispatch(['platform'=>$platform,'type'=>'callback','callback_data'=>'source_choice_manager',
            'user'=>['chat_id'=>$platform==='max'?-$user:$user,'external_user_id'=>$user]]);
        cpeCheck('explicit manager choice bypasses remaining needs: ' . $platform,cpeConversation($platform,$user)['status'],'waiting_manager');
        cpeCheck('an explicit manager request keeps the original acknowledgement: '.$platform,
            in_array(end($sent)['payload']['text']??'',[ManagerRequestService::onlineMessageText(),ManagerRequestService::outsideHoursMessageText()],true));
        if ($status === 'manager') $pdo->prepare("UPDATE conversations SET status='manager',manager_id=7 WHERE id=?")->execute([$id]);
        $before = cpeConversation($platform, $user);
        $postContext = $registry->managerContext($id, 'anytour');
        $queueEvents = cpeEventCount($id, 'waiting_manager'); $requests = cpeEventCount($id, 'manager_request');
        $sendCount = count($sent); $appsBefore = count($applicationMessages); $resetsBefore = count(MaxSearchApi::$resets);
        clearstatcache(true, $diagnosticFile); $logOffset = (int)filesize($diagnosticFile);
        $text = 'А на другие даты с ребёнком?'; $nativeId = $platform === 'max' ? 'mid.paired-question.' . $user : (string)(720000 + $event++);
        if ($platform === 'max') {
            $incoming = MaxIncomingAdapter::fromUpdate(['update_type' => 'message_created', 'message' => ['sender' => ['user_id' => $user, 'name' => 'Fixture Tourist'], 'recipient' => ['chat_type' => 'dialog'], 'body' => ['mid' => $nativeId, 'text' => $text]]]);
            $dispatcher->dispatch($incoming);
        } else {
            TelegramWebhookHandler::dispatchUpdate(['update_id' => 720000 + $event++, 'message' => ['message_id' => (int)$nativeId, 'from' => ['id' => $user, 'first_name' => 'Fixture', 'last_name' => 'Tourist'], 'chat' => ['id' => $user, 'type' => 'private'], 'text' => $text]], $dispatcher, $messenger);
        }
        $events = [];
        foreach (explode("\n", (string)file_get_contents($diagnosticFile, false, null, $logOffset)) as $line) {
            $row = json_decode($line, true);
            if (($row['component'] ?? '') === 'incoming_dispatch') $events[] = $row['event'];
        }
        $after = cpeConversation($platform, $user); $label = $platform . ' / ' . $status;
        cpeCheck('post question reaches canonical manager notification path: ' . $label, $events, ['manager_owned']);
        cpeCheck('post question stays quiet and outside AI: ' . $label, [count($sent), count($applicationMessages), count(MaxSearchApi::$resets)], [$sendCount, $appsBefore, $resetsBefore]);
        cpeCheck('post question preserves manager status and routing: ' . $label, [$after['manager_id'], $after['status'], $after['source_id'], $after['entry_channel']], [$before['manager_id'], $before['status'], $before['source_id'], $before['entry_channel']]);
        cpeCheck('post question preserves exact immutable context: ' . $label, $registry->managerContext($id, 'anytour'), $postContext);
        cpeCheck('post question creates no repeated handoff: ' . $label, [cpeEventCount($id, 'waiting_manager'), cpeEventCount($id, 'manager_request')], [$queueEvents, $requests]);
        $messages = array_values(array_filter(cpeMessages($id), static fn($m) => $m['external_message_id'] === $nativeId));
        cpeCheck('post question records exact native text once: ' . $label, array_map(static fn($m) => [$m['channel'], $m['direction'], $m['sender_type'], $m['text']], $messages), [[$platform, 'inbound', 'customer', $text]]);
    }

    foreach (['max', 'telegram'] as $platform) foreach (['back_check', 'tours_checked'] as $payload) {
        $user = 98776000 + $event++; $callbacks = []; $resumedMessages = [];
        $resumeApplication = new DialogueApplication(
            static function ($message, $incoming) use (&$resumedMessages): void { $resumedMessages[] = $incoming; },
            static function ($query, $incoming) use (&$callbacks): void { $callbacks[] = $incoming; }
        );
        $resumeDispatcher = new CpeDispatcher($resumeApplication);
        if ($platform === 'max') cpeStartMax($user, $publications[$platform]['start_payload'], $event++);
        else cpeStartTelegram($user, $publications[$platform]['start_payload'], $resumeDispatcher, $messenger, $event++);
        IntegrationRegistry::useMessenger($platform==='max'?$maxMessenger:$messenger);
        $resumeDispatcher->dispatch(['platform'=>$platform,'type'=>'callback','callback_data'=>'source_choice_manager',
            'user'=>['chat_id'=>$platform==='max'?-$user:$user,'external_user_id'=>$user]]);
        $before = cpeConversation($platform, $user); $id = (int)$before['id'];
        $postContext = $registry->managerContext($id, 'anytour'); $sendCount = count($sent);
        $incoming = ['platform' => $platform, 'type' => 'callback', 'callback_data' => $payload,
            'user' => ['chat_id' => $platform === 'max' ? -$user : $user, 'external_user_id' => $user]];
        $resumeDispatcher->dispatch($incoming);
        $after = cpeConversation($platform, $user); $label = $platform . ' / ' . $payload;
        cpeCheck('explicit return keeps canonical resume behavior: ' . $label, [$after['status'], $after['manager_id'], count($callbacks), cpeEventCount($id, 'ai_resumed')], ['ai', null, 1, 1]);
        $q = $pdo->prepare("SELECT payload_json FROM conversation_events WHERE conversation_id=? AND event_type='source_handling_choice' ORDER BY id DESC LIMIT 1"); $q->execute([$id]);
        $choice = json_decode((string)$q->fetchColumn(), true);
        cpeCheck('explicit return saves self-service choice before routing: ' . $label, array_intersect_key($choice, array_flip(['choice', 'reason'])), ['choice' => 'ai', 'reason' => 'handoff_back']);
        $incoming['type'] = 'message'; unset($incoming['callback_data']); $incoming['text'] = 'Уточню новые даты'; $incoming['message_id'] = 'fixture.resumed.' . $user;
        $resumeDispatcher->dispatch($incoming);
        cpeCheck('message after explicit return reaches self-service once: ' . $label, $resumedMessages, [$incoming]);
        cpeCheck('explicit return preserves post and routing without another greeting: ' . $label, [$registry->managerContext($id, 'anytour'), $after['source_id'], count($sent)], [$postContext, $before['source_id'], $sendCount]);
    }

    foreach (['max', 'telegram'] as $index => $platform) {
        $user = 98774100 + $index; $owned = cpeSeed($platform, $user, 'manager', 7);
        $id = (int)$owned['id']; $payload = $publications[$platform]['start_payload'];
        $firstEvent = $event++;
        if ($platform === 'max') cpeStartMax($user, $payload, $firstEvent);
        else cpeStartTelegram($user, $payload, $dispatcher, $messenger, $firstEvent);
        $beforeVersion = $registry->managerContext($id, 'anytour')['current'];
        $changed = $registry->registerPublication('anytour', $platform, $platform === 'max' ? 'id9704048781_1_bot' : 'Any_tour_bot', $platform === 'max' ? '-80095447388179' : '-1001234567890', $platform === 'max' ? 'mid.fixture-entry' : '31', ['text' => $platform . ' новая цена и даты', 'format' => 'native', 'published_at' => '2026-10-14 08:00:00', 'edited_at' => '2026-10-14 09:00:00']);
        cpeCheck('saved manager context remains pinned after SMM edit: ' . $platform, $registry->managerContext($id, 'anytour')['current']['version_id'], $beforeVersion['version_id']);
        $secondEvent = $event++;
        if ($platform === 'max') cpeStartMax($user, $payload, $secondEvent);
        else cpeStartTelegram($user, $payload, $dispatcher, $messenger, $secondEvent);
        $context = $registry->managerContext($id, 'anytour');
        cpeCheck('fresh entry points to latest content version: ' . $platform, $context['current']['version_id'], $changed['version_id']);
        cpeCheck('earlier entry retains original post snapshot: ' . $platform, $context['history'][0]['text'], $platform . ' исходный тур');
        $q = $pdo->prepare('SELECT COUNT(*) FROM post_entries WHERE conversation_id=?'); $q->execute([$id]); $entryCount = (int)$q->fetchColumn();
        if ($platform === 'max') cpeStartMax($user, $payload, $secondEvent);
        else cpeStartTelegram($user, $payload, $dispatcher, $messenger, $secondEvent);
        $q->execute([$id]);
        cpeCheck('same authenticated start replay creates no duplicate context: ' . $platform, (int)$q->fetchColumn(), $entryCount);
        cpeCheck('context revision never changes assigned routing ownership: ' . $platform, [cpeConversation($platform, $user)['source_id'], cpeConversation($platform, $user)['manager_id']], [$owned['source_id'], $owned['manager_id']]);
    }

    foreach (['max', 'telegram'] as $platform) {
        $user = 98773500 + $event++; $before = cpeSeed($platform, $user);
        ConversationRecorder::eventByChat($platform, $platform === 'max' ? -$user : $user, 'source_handling_choice', ['choice' => 'ai']);
        $appsBefore = count($applicationMessages);
        if ($platform === 'max') cpeStartMax($user, $publications[$platform]['start_payload'], $event++);
        else cpeStartTelegram($user, $publications[$platform]['start_payload'], $dispatcher, $messenger, $event++);
        $after = cpeConversation($platform, $user);
        cpeCheck('explicit post begins fresh qualification without queue: ' . $platform, $after['status'], 'ai');
        cpeCheck('explicit post rebinds unowned source: ' . $platform, (int)$after['source_id'], $platform === 'max' ? 2 : 4);
        cpeCheck('explicit post does not dispatch AI application: ' . $platform, count($applicationMessages), $appsBefore);
    }

    $paidSource='1234567890123456_entry_max_anytour_msk1_region_213_campaign_42';
    $user=98773906;
    $before=count($sent);
    cpeStartMax($user,$paidSource,25000);
    cpeStartMax($user,$paidSource,29000);
    cpeStartMax($user,$paidSource,29000);
    cpeCheck('direct paid MAX source resumes once per fresh native visit',
        count($sent)===$before+2 && !str_contains(end($sent)['payload']['text'],'Здравствуйте'));
    $user=98773907;
    $owned=cpeSeed('max',$user,'manager',7);
    $id=(int)$owned['id'];
    $before=count($sent); $messages=cpeMessages($id);
    cpeStartMax($user,$paidSource,32000);
    cpeStartMax($user,$paidSource,32000);
    $meta=TrafficAttributionService::get(dirname(__DIR__),-$user);
    cpeCheck('explicit paid source respects existing MAX manager and preserves the advertising click',
        cpeManagerNotices('max',$id,$messages,$before,1) && $meta['yclid']==='1234567890123456'
        && $meta['entry_channel']!=='max_anytour_msk1' && cpeConversation('max',$user)['source_id']===$owned['source_id']
        && cpeEventCount($id,'manager_request')===0);

    // The non-post fallback now executes the real shared controller/view. Keep
    // attribution observable through the rendered Mini App URL and traffic store.
    $paidConfig = $normalConfig;
    $paidConfig['messenger']['miniapp_bot_url'] = 'https://max.ru/fixture_subscription_bot';
    ProjectConfig::resetForTests($paidConfig);
    $before = count($sent); $writesBefore = count(MaxSearchApi::$statusWrites); $resetsBefore = count(MaxSearchApi::$resets);
    cpeStartMax(98773901, '123456789_213_campaign_42', $event++);
    cpeCheck('legacy paid MAX non-post start reaches shared renderer once', count($sent), $before + 1);
    cpeCheck('legacy paid MAX start preserves subscription screen', $sent[$before]['payload']['buttons'][0][0]['text'] ?? null, '🔥 Подписаться на канал');
    cpeCheck('legacy paid MAX renderer receives exact payload', $sent[$before]['payload']['buttons'][0][0]['url'] ?? null,
        'https://max.ru/fixture_subscription_bot?startapp=123456789_region_213_campaign_42');
    cpeCheck('legacy paid MAX start writes only canonical start state', array_slice(MaxSearchApi::$statusWrites, $writesBefore), [[-98773901, MaxSearchApi::$statusStart]]);
    cpeCheck('legacy paid MAX start resets questionnaire once', array_slice(MaxSearchApi::$resets, $resetsBefore), [-98773901]);
    $paidMeta = MaxSearchApi::getTrafficMeta(-98773901);
    cpeCheck('legacy paid MAX payload unchanged', [$paidMeta['yclid'], $paidMeta['region_id'], $paidMeta['campaign_id']], ['123456789', '213', '42']);
    cpeCheck('legacy paid MAX search introduction retains existing schedule', end(MaxSearchApi::$searchIntros), [-98773901, 60]);
    ProjectConfig::resetForTests($normalConfig);
    $before = count($applicationMessages); cpeStartTelegram(98773902, 'legacy_unknown', $dispatcher, $messenger, $event++);
    cpeCheck('legacy TG non-post start still reaches original application', count($applicationMessages), $before + 1);
    cpeCheck('legacy TG non-post source still default', $applicationMessages[$before]['source_key'], 'telegram:anytour-main');
    cpeCheck('no accidental source configuration additions', (int)$pdo->query('SELECT COUNT(*) FROM conversation_sources')->fetchColumn(), 9);

    $postFixtures = require __DIR__ . '/fixtures/channel_post_automation.php';
    foreach (['max', 'telegram'] as $platform) {
        $message = $postFixtures[$platform];
        if ($platform === 'max') $message['body']['mid'] = 'mid.runtime-storage-retry';
        else $message['message_id'] = 733;
        $update = $platform === 'max'
            ? ['update_type' => 'message_created', 'timestamp' => 1791961000000, 'message' => $message]
            : ['update_id' => 733, 'channel_post' => $message];
        $pdo->exec('ALTER TABLE post_publications RENAME TO post_publications_unavailable');
        $failedReceipt = ChannelPostRuntime::receive($platform, $update);
        cpeCheck($platform . ' active channel storage outage remains recognized', $failedReceipt['recognized']);
        cpeCheck($platform . ' active channel storage outage does not report queued success', $failedReceipt['queued'], false);
        cpeCheck($platform . ' runtime marks transient storage failure for provider retry', ChannelPostRuntime::storageFailed($platform));
        $pdo->exec('ALTER TABLE post_publications_unavailable RENAME TO post_publications');
        $restored = ChannelPostRuntime::receive($platform, $update);
        cpeCheck($platform . ' same channel envelope queues after database recovery', $restored['queued']);
        cpeCheck($platform . ' successful recovery clears storage failure flag', ChannelPostRuntime::storageFailed($platform), false);
        $token = $registry->publication($restored['publication_id'])['start_payload'];
        $again = ChannelPostRuntime::receive($platform, $update);
        cpeCheck($platform . ' provider retry retains stable publication/version', [$again['publication_id'], $again['version_id']], [$restored['publication_id'], $restored['version_id']]);
        cpeCheck($platform . ' provider retry retains stable opaque token', $registry->publication($again['publication_id'])['start_payload'], $token);
    }

    $pdo->exec("UPDATE conversation_sources SET handling_mode='ai' WHERE id=2");
    cpeCheck('AI-only publication source cannot route to manager', ChannelPostEntryService::resolve('max', $publications['max']['start_payload']), null);
    $pdo->exec("UPDATE conversation_sources SET handling_mode='manager',is_active=0 WHERE id=2");
    cpeCheck('retired publication source fails closed', ChannelPostEntryService::resolve('max', $publications['max']['start_payload']), null);
} catch (Throwable $error) {
    $failed++; echo 'FAIL  entry integration exception: ' . $error->getMessage() . PHP_EOL;
} finally {
    foreach (array_keys($trafficFiles) as $file) { @unlink($file); @unlink($file . '.tmp'); }
    DiagnosticLogger::setFile(''); @unlink($diagnosticFile);
    ConversationDb::resetForTests(); IntegrationRegistry::resetForTests(); ProjectConfig::resetForTests(null);
}

// A CLI recovery runner deployed under the document root must exit before it
// loads configuration when requested over HTTP, even with apply-like arguments.
$serverRoot = sys_get_temp_dir() . '/channel-post-worker-http-' . bin2hex(random_bytes(8));
$server = null;
try {
    mkdir($serverRoot, 0700); mkdir($serverRoot . '/tools', 0700);
    copy(dirname(__DIR__) . '/tools/channel_post_worker.php', $serverRoot . '/tools/channel_post_worker.php');
    file_put_contents($serverRoot . '/config.php', '<?php file_put_contents(__DIR__."/config-loaded","yes"); throw new RuntimeException("fixture config must not load over HTTP");');
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if (!$socket) throw new RuntimeException('fixture_http_socket_unavailable');
    $address = stream_socket_get_name($socket, false); fclose($socket);
    mkdir($serverRoot . '/private-tmp', 0700);
    $server = proc_open([PHP_BINARY, '-d', 'sys_temp_dir=' . $serverRoot . '/private-tmp', '-S', $address, '-t', $serverRoot], [0 => ['pipe', 'r'], 1 => ['file', $serverRoot . '/server.log', 'a'], 2 => ['file', $serverRoot . '/server.log', 'a']], $pipes);
    if (!is_resource($server)) throw new RuntimeException('fixture_http_server_unavailable');
    fclose($pipes[0]);
    for ($i = 0; $i < 30; $i++) { $ready = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1); if ($ready) { fclose($ready); break; } usleep(50000); }
    $body = file_get_contents('http://' . $address . '/tools/channel_post_worker.php?--platform=max&--run', false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 2]]));
    cpeCheck('CLI worker requested over HTTP returns 404', strpos($http_response_header[0] ?? '', '404') !== false);
    cpeCheck('CLI worker HTTP guard runs before configuration/secrets loading', is_file($serverRoot . '/config-loaded'), false);
    cpeCheck('CLI worker HTTP rejection exposes no output', $body, '');

    $bootstrap = '<?php require_once ' . var_export(__DIR__ . '/fixtures/channel_post_entry_fixture.php', true) . '; [$fixturePdo]=createChannelPostEntryFixture(); $fixturePdo->exec("ALTER TABLE post_publications RENAME TO post_publications_unavailable");';
    file_put_contents($serverRoot . '/max-storage-webhook.php', $bootstrap . ' define("MAX_SEARCH_WEBHOOK_SECRET","fixture-max-secret"); MaxUpdateHandler::handle();');
    $httpFixtures = require __DIR__ . '/fixtures/channel_post_automation.php';
    $maxEnvelope = ['update_type' => 'message_created', 'timestamp' => 1791962000000, 'message' => $httpFixtures['max']];
    $maxEnvelope['message']['body']['mid'] = 'mid.http-storage-retry';
    $context = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\nX-Max-Bot-Api-Secret: fixture-max-secret\r\n", 'content' => json_encode($maxEnvelope), 'ignore_errors' => true, 'timeout' => 3]]);
    $maxBody = file_get_contents('http://' . $address . '/max-storage-webhook.php', false, $context);
    cpeCheck('actual MAX channel webhook storage outage returns retryable 503', strpos($http_response_header[0] ?? '', '503') !== false);
    cpeCheck('actual MAX storage failure exposes only safe retry body', $maxBody, 'retry');
    cpeCheck('MAX channel storage failure occurs before personal dedupe claim', is_file($serverRoot . '/private-tmp/max-search-bot-update-dedupe.json'), false);
    $maxBody = file_get_contents('http://' . $address . '/max-storage-webhook.php', false, $context);
    cpeCheck('MAX retry remains retryable instead of being swallowed as duplicate', strpos($http_response_header[0] ?? '', '503') !== false && $maxBody === 'retry');
    cpeCheck('MAX repeated failed channel delivery never consumes personal claim', is_file($serverRoot . '/private-tmp/max-search-bot-update-dedupe.json'), false);

    // Execute the authenticated MAX entry against real handlers and a disposable SQLite database.
    file_put_contents($serverRoot.'/max2-hotel.php', '<?php define("CPE_MAX2_TEST",true); require '
        .var_export(__DIR__.'/fixtures/max2_hotel_entry.php',true).';');
    $token = str_repeat('aB-_', 6);
    $tagged = 'm2h_'.$token.'_'.str_repeat('ac01b9', 5);
    $hotelCases = ['valid','alternate','ordinary','supplement','supplement_wrong_post','wrong_actor','wrong_post','test_actor','write_error','duplicate',
        'already_used','other_conversation','actor_conflict','conflict','truncated','whitespace','bot','different_user','message'];
    foreach ($hotelCases as $idx=>$scenario) {
        $u = ['update_type'=>'bot_started','timestamp'=>1791962001000+$idx,'user'=>['user_id'=>98779589]];
        $u[$scenario==='alternate'?'start_payload':'payload'] = $scenario==='ordinary'?'p_'.$token:$tagged;
        if ($scenario==='bot') $u['user']['is_bot']=true;
        if ($scenario==='different_user') $u['user_id']=98779590;
        if ($scenario==='message') $u['message']=['body'=>[]];
        if ($scenario==='conflict') $u['start_payload']='p_'.$token;
        if ($scenario==='truncated') $u['payload']=substr($tagged,0,-1);
        if ($scenario==='whitespace') $u['payload'].="\n";
        $context = stream_context_create(['http'=>['method'=>'POST', 'header'=>"Content-Type: application/json\r\nX-Max-Bot-Api-Secret: fixture-max-secret\r\n",
            'content'=>json_encode($u),'ignore_errors'=>true,'timeout'=>3]]);
        $result = json_decode((string)file_get_contents('http://'.$address.'/max2-hotel.php?case='.$scenario,false,$context),true);
        $rejected = in_array($scenario,['conflict','truncated','whitespace','bot','different_user','message'],true);
        $prior = in_array($scenario,['already_used','other_conversation','actor_conflict'],true);
        $expect = in_array($scenario,['valid','alternate','supplement'],true)?'new':($prior?'unchanged':'none');
        cpeCheck('MAX2 hotel entry '.$scenario, ($result['safe']??false) && ($result[$expect]??false)
            && ($result[$rejected?'rejected':'canonical']??false));
        if ($scenario==='valid') {
            $again = file_get_contents('http://'.$address.'/max2-hotel.php?case=valid',false,$context);
            cpeCheck('MAX2 hotel duplicate webhook stops before processing', $again==='ok');
        }
    }

    mkdir($serverRoot . '/services', 0700); mkdir($serverRoot . '/handlers', 0700);
    file_put_contents($serverRoot . '/config.php', $bootstrap . ' define("TELEGRAM_WEBHOOK_SECRET","fixture-tg-secret");');
    file_put_contents($serverRoot . '/services/RuntimeBootstrap.php', '<?php class RuntimeBootstrap { public static function boot($root):void {} }');
    file_put_contents($serverRoot . '/maxsearchclass.php', '<?php // Legacy boundary already injected by the integration fixture.');
    file_put_contents($serverRoot . '/handlers/TelegramWebhookHandler.php', '<?php require_once ' . var_export(dirname(__DIR__) . '/handlers/TelegramWebhookHandler.php', true) . ';');
    copy(dirname(__DIR__) . '/telegram_webhook.php', $serverRoot . '/telegram-storage-webhook.php');
    $tgEnvelope = ['update_id' => 734, 'channel_post' => $httpFixtures['telegram']];
    $context = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\nX-Telegram-Bot-Api-Secret-Token: fixture-tg-secret\r\n", 'content' => json_encode($tgEnvelope), 'ignore_errors' => true, 'timeout' => 3]]);
    $tgBody = file_get_contents('http://' . $address . '/telegram-storage-webhook.php', false, $context);
    cpeCheck('actual Telegram outer webhook storage outage returns retryable 500', strpos($http_response_header[0] ?? '', '500') !== false);
    cpeCheck('Telegram storage outage returns safe failure rather than acknowledgement', json_decode((string)$tgBody, true), ['ok' => false, 'error' => 'internal_error']);
} catch (Throwable $error) {
    $failed++; echo 'FAIL  worker HTTP guard fixture: ' . $error->getMessage() . PHP_EOL;
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    if (is_dir($serverRoot)) {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($serverRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $file) { if ($file->isDir()) @rmdir($file->getPathname()); else @unlink($file->getPathname()); }
        @rmdir($serverRoot);
    }
}
echo 'Channel post entry: ' . $passed . ' passed, ' . $failed . ' failed' . PHP_EOL;
exit($failed === 0 ? 0 : 1);

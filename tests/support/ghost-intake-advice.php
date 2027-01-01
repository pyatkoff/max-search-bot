<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__,2).'/services/MissingFieldQuestionService.php';
require_once dirname(__DIR__,2).'/services/SourceQualificationPrompt.php';

(static function(): void {
    $ask = static fn(string $field, array $options = []) => MissingFieldQuestionService::question($field,$options);
    $post = "💰 От 142 500 ₽ за двоих\n✈️ Вылет из Казани 03.11.2030 · 6 ночей\n👥 2 взрослых";
    $month = date('n') === '4' ? 'мае' : 'апреле';
    $genitive = $month === 'мае' ? 'мая' : 'апреля';
    $intake = [
        ['ai',$ask('date')],['customer','В '.$month],
        ['ai',$ask('city')],['customer','Омск'],
        ['ai',$ask('country')],['customer','Вьетнам'],
        ['ai',$ask('adults')],['customer','2'],
        ['ai',$ask('children')],['customer','Нет'],
        ['ai',$ask('nights')],['customer','8-10'],
    ];
    $price = [...$intake,['ai',ManagerRequestService::onlineMessageText()],['customer','Цена']];
    $dates = [...$intake,['ai',$ask('date',['departure_month'=>$month])],['customer','14-17']];
    $recap = "Правильно понимаю, что вылет из Омска во Вьетнам с 14 по 17 $genitive на 8–10 ночей?";
    $run = static function(array $turns, string $action, ?string $draft, ?string $advert = null, bool $backup = false, bool $fast=true, bool $beforeHandoff=false, ?string $choice=null): array {
        $waiting = $advert !== null && !$beforeHandoff;
        $channel = $advert !== null && $choice===null ? 'telegram' : 'max';
        $pdo = preparedReplyFixture($channel);
        $pdo->mutate("DELETE FROM messages; UPDATE conversations SET manager_id=NULL,status='"
            .($waiting ? 'waiting_manager' : 'ai')."' WHERE id=101");
        if ($advert !== null) {
            $snapshot = $pdo->quote(json_encode(['title'=>'Тур на двоих','text'=>$advert], JSON_THROW_ON_ERROR));
            $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN source_key TEXT;
                ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
                ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32);
                UPDATE managers SET login='Manager' WHERE id=2;
                CREATE TEMPORARY TABLE post_channels(id INTEGER,project_id INTEGER,platform TEXT,channel_id TEXT,display_name TEXT);
                CREATE TEMPORARY TABLE post_publications(id INTEGER,post_channel_id INTEGER,source_id INTEGER,external_message_id TEXT);
                CREATE TEMPORARY TABLE post_versions(id INTEGER,publication_id INTEGER,version_number INTEGER,snapshot_json TEXT);
                CREATE TEMPORARY TABLE post_entries(id INTEGER,conversation_id INTEGER,publication_id INTEGER,version_id INTEGER,availability_reason TEXT,created_at TEXT);
                INSERT INTO post_channels VALUES(1,1,'$channel','synthetic-channel','Synthetic');
                INSERT INTO post_publications VALUES(1,1,0,'synthetic-post');
                INSERT INTO post_entries VALUES(1,101,1,1,'','2026-02-10 15:00:00');
                INSERT INTO post_versions VALUES(1,1,1,$snapshot)");
        }
        if ($choice!==null) {
            foreach (ConversationDb::missingConfig() as $key) define($key,'synthetic-fixture');
            $pdo->mutate("ALTER TABLE conversations ADD COLUMN metadata_json TEXT;
                UPDATE conversations SET source_id=1 WHERE id=101;
                UPDATE post_publications SET source_id=1 WHERE id=1");
            $pdo->guard=false;
            try {
                $state=SourceHotelIntentService::begin(101,['platform'=>$channel,'source_id'=>1,'publication_id'=>1,
                    'version_id'=>1,'hotel_name'=>'Example Blue Resort']);
                $tap=SourceHotelIntentService::buttons($state)[0][0]['callback_data'];
                if ($choice==='pending') $tap='hotel_intent_same:'.str_repeat('f',32);
                $turns[1][1]=$tap;
                $applied=SourceHotelIntentService::choose(101,SourceHotelIntentService::callback($tap),'first');
                preparedReplyCheck('only a current hotel button is applied',(bool)$applied===($choice!=='pending'));
                if ($choice==='other') SourceHotelIntentService::choose(101,['choice'=>'other','token'=>$state['token']],'second');
            } finally { $pdo->guard=true; }
            if ($choice==='stale') $pdo->mutate("INSERT INTO post_versions VALUES(2,1,2,$snapshot);
                INSERT INTO post_entries VALUES(2,101,1,2,'','2026-02-11 15:00:00')");
        }
        $now = ManagerGhostTriggerLatency::now();
        $stamp = ManagerAutomaticDraftDispatch::stampWebhookMessage(
            ['type'=>'message','_ghost_quiet_ms'=>0,'_ghost_before_handoff'=>!$waiting],$now-1,$now-2);
        $last = count($turns);
        foreach ($turns as $i=>[$role,$text]) {
            $id = $i+1;
            $direction = $role==='customer' ? 'inbound' : 'outbound';
            $meta = $pdo->quote(json_encode($id===$last ? $stamp : ['type'=>$turns[$i][2] ?? 'message'],JSON_THROW_ON_ERROR));
            $pdo->mutate("INSERT INTO messages VALUES($id,101,'$direction','$role',".$pdo->quote($text)
                .",'".gmdate('Y-m-d H:i:s')."','$channel',$meta,NULL,'synthetic-$id')");
        }
        $before = preparedReplySourceState($pdo);
        $job = ManagerAutomaticDraftService::request(101,$last);
        $reply = ['draft'=>$draft,'next_action'=>$action];
        if (!$fast) $reply += ['ok'=>true,'should_draft'=>$draft!==null,'manager_promises'=>[],
            'reason'=>'Обычный режим.','checks'=>[],'history_incomplete'=>false,'evidence_message_ids'=>[$last]];
        $rules = null;
        $sol = static function($instructions,$packet) use (&$context,&$rules,$reply,$backup) {
            $rules = $instructions;
            $context = $packet;
            return $backup ? [] : $reply;
        };
        $result = ManagerAutomaticDraftService::run($job,$fast,$sol,static fn()=>$reply+['rationale'=>'Проверка условий.']);
        $stored = json_decode($pdo->query('SELECT proposal_json FROM manager_prepared_replies')->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
        $kind = $pdo->query('SELECT result_kind FROM manager_ghost_modes')->fetchColumn();
        $links = (int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_reply_input_links')->fetchColumn();
        preparedReplyCheck('private intake advice uses one job and never sends or reassigns',
            $result['state']==='ready' && $result['calls']===($backup ? 2 : (int)isset($context))
            && ManagerAutomaticDraftService::run($job,$fast,$sol,static fn()=>null)['calls']===0
            && $before===preparedReplySourceState($pdo) && !$pdo->sourceWriteAttempts);
        if ($waiting) {
            $snapshot = ManagerAiDraftContextService::viewerSnapshot(101,2);
            $audit = ManagerAutomaticDraftService::auditSuggestion(101,$snapshot);
            preparedReplyCheck('unassigned private draft stays available only to an authorized viewer',
                ($audit['draft'] ?? null)===$stored['draft'] && ManagerAutomaticDraftService::suggestion(101,1,$last)===null);
        }
        if ($choice!==null && $kind==='sol') {
            $row=$pdo->query('SELECT job_id AS preparation_job_id,project_key,conversation_id,latest_message_id,
                instruction_revision,proposal_json FROM manager_prepared_replies')->fetch();
            $receipt=ManagerPreparedInputService::read($pdo,$row);
            preparedReplyCheck('saved input matches the hotel evidence actually supplied to Sol',
                ($receipt['prepared_packet']['context']??null)===$context
                && $receipt['prepared_packet']['instructions']===$rules.ManagerDraftClient::AUTOMATIC_FAST_SUFFIX);
        }
        return compact('result','stored','kind','links','context','rules');
    };

    $year = (int)date('Y')+1;
    $hotel = 'Example Blue Resort';
    $sequence = [
        ['ai',"Тур в $hotel или другой отель?"],['customer','','callback'],
        ['ai',"Подбираем тур в $hotel. Когда планируете отдых?"],['customer',"14 июня $year"],
        ['ai',$ask('city')],['customer','Омск'],['ai',$ask('adults')],['customer','2'],
        ['ai',$ask('children')],['customer','Нет'],['ai',$ask('nights')],['customer','8'],
    ];
    $repeat = "Здравствуйте! Тур на 8 ночей из Омска с вылетом 14 июня на двоих взрослых рассматриваете именно в $hotel или подойдут и другие отели?";
    $choiceRun = static fn(string $choice,?string $draft,string $action='clarify',bool $backup=false)=>
        $run($sequence,$action,$draft,$hotel,$backup,beforeHandoff:true,choice:$choice);
    $same = $choiceRun('same',$repeat);
    preparedReplyCheck('MAX current hotel choice survives all five trip answers in the provider request',
        ($same['context']['hotel_request_intent']??null)===['status'=>'post_hotel','source_hotel_name'=>$hotel,'version_id'=>1]
        && str_contains($same['rules'],'hotel_request_intent') && !str_contains($same['rules'],$hotel)
        && !preg_match('/[a-f0-9]{32}|input_id/',json_encode($same['context']['hotel_request_intent'])));
    preparedReplyCheck('one redundant hotel choice after intake leads to a concrete price and availability check',
        $same['stored']['next_action']==='check_offer' && $same['kind']==='fallback' && !$same['links']
        && !str_contains($same['stored']['draft'],'?') && str_contains($same['stored']['draft'],'доплат')
        && in_array(2,$same['stored']['evidence_message_ids'],true) && $same['stored']['checks']);
    $synthetic=$same['context'];
    $plain=ManagerAiDraftService::prepareInput($synthetic);
    preparedReplyCheck('a caller-supplied hotel choice cannot replace server evidence',
        isset($plain['context']) && !isset($plain['context']['hotel_request_intent']));
    $correct=static fn(array $context,string $draft)=>ManagerGhostIntakeAdvice::selectedHotel($context,12,
        ['should_draft'=>true,'next_action'=>'clarify','draft'=>$draft,'checks'=>[],'manager_promises'=>[]]);
    $withPhoto=$synthetic;
    $withPhoto['photo_evidence']=[['kind'=>'origin_post','entry_id'=>1,'version_id'=>1,'status'=>'unavailable']];
    $withPhoto['origin_posts']['current']['media_unread']=true;
    preparedReplyCheck('unread post image is not needed to honor an applied choice',
        ($correct($withPhoto,$repeat)['next_action']??null)==='check_offer'
        && ($correct($withPhoto,"Вас интересует только «{$hotel}» или можно рассмотреть и другие отели?")['next_action']??null)==='check_offer');
    $withPhoto['photo_evidence'][]=['kind'=>'message','message_id'=>12,'status'=>'attached'];
    $changed=$synthetic;
    $changed['messages'][11]['text']='8 ночей, но теперь интересует другой отель';
    $incomplete=$synthetic;
    $incomplete['history_incomplete']=true;
    $missing=$synthetic;
    unset($missing['messages'][3]);
    preparedReplyCheck('customer attachment, correction, missing evidence and combined questions require review',
        $correct($withPhoto,$repeat)===null && $correct($changed,$repeat)===null
        && $correct($incomplete,$repeat)===null && $correct($missing,$repeat)===null
        && $correct($synthetic,$repeat.' Какой бюджет?')===null);
    preparedReplyCheck('a backup duplicate also moves to an offer check',
        $choiceRun('same',$repeat,backup:true)['stored']['next_action']==='check_offer');
    $later=$run([...$sequence,['customer','Хотим во Вьетнам в феврале']],'clarify','Откуда планируете вылетать?',
        "Турция. $hotel. Вылет 5 июня.",beforeHandoff:true,choice:'same');
    preparedReplyCheck('a new country and month detach the earlier hotel before generation',
        isset($later['context']['origin_posts']['current']['requires_explicit_reuse_for_message_id'])
        && !isset($later['context']['hotel_request_intent']));
    $useful = 'Какой общий бюджет на двоих для этого отеля?';
    $good = $choiceRun('same',$useful);
    preparedReplyCheck('a useful first budget question and explicit silence survive the hotel choice',
        $good['stored']['draft']===$useful && $good['kind']==='sol'
        && $choiceRun('same',null,'no_contact')['stored']['next_action']==='no_contact');
    foreach (['pending'=>'unconfirmed','other'=>'custom_request','stale'=>null] as $choice=>$expectedStatus) {
        $unselected=$choiceRun($choice,$repeat);
        preparedReplyCheck("MAX $choice cannot authorize the original hotel check",
            ($unselected['context']['hotel_request_intent']['status']??null)===$expectedStatus
            && $unselected['stored']['draft']===$repeat && $unselected['kind']==='sol');
    }
    $sourceAsk = SourceQualificationPrompt::text(['date']);
    $start = [['customer','/start p_demo_post','start'],['ai',$sourceAsk]];
    $pair = [...$start,['customer',"с 12.06.$year по 20.06.$year"]];
    $unrelated = 'Из какого города планируете вылет? Вас интересует именно отель из публикации?';
    $first = $run($pair,'clarify',$unrelated,$post,beforeHandoff:true);
    $expected = $first['stored']['draft'] ?? '';
    preparedReplyCheck('an opening date pair needs one question about its meaning before the city or advertised hotel',
        $first['result']===['state'=>'ready','calls'=>1,'fallback'=>1] && $first['kind']==='fallback' && !$first['links']
        && $first['stored']['next_action']==='clarify' && $first['stored']['evidence_message_ids']===[2,3]
        && str_contains($expected,'12.06') && str_contains($expected,'20.06') && str_contains($expected,'поездки')
        && str_contains($expected,'вылететь') && substr_count($expected,'?')===1
        && !preg_match('~город|отел|публикац|ноч|сдвиг|бюджет~iu',$expected));
    $other = [...$start,['customer',"12–20 июня $year"]];
    $backup = $run($other,'clarify','Откуда вылетаете и интересует ли вас отель из поста?',$post,backup:true,beforeHandoff:true);
    preparedReplyCheck('an equally ambiguous named month stays a single clarification after backup',
        $backup['result']['calls']===2 && $backup['kind']==='fallback' && $backup['stored']['draft']===$expected);
    $short = [['customer','/start p_demo_post'],['ai',$sourceAsk],['customer',"4-12.06.$year"]];
    $adQuestion = "На 4–12 июня $year года вас интересует именно Example Blue Hotel Resort and Spa 5* из поста? Из какого города планируете вылетать?";
    $shortSaved = $run($short,'clarify',$adQuestion,$post,beforeHandoff:true);
    preparedReplyCheck('a shared numeric month is not an implicit choice of flight, property or travel period',
        $shortSaved['kind']==='fallback' && $shortSaved['stored']['next_action']==='clarify'
        && str_contains($shortSaved['stored']['draft'],"04.06.{$year}–12.06.{$year}")
        && str_contains($shortSaved['stored']['draft'],'поездки') && str_contains($shortSaved['stored']['draft'],'вылететь')
        && substr_count($shortSaved['stored']['draft'],'?')===1 && !$shortSaved['links']);
    foreach ([
        'departure'=>[...$start,['customer',"Вылет 12–20 июня $year"]],
        'hard return'=>[...$start,['customer',"12 июня $year, возврат 20 июня $year"]],
        'two choices'=>[...$start,['customer',"12 или 20 июня $year"]],
        'outbound prompt'=>[$start[0],['ai',$ask('date')],$pair[2]],
        'fixed trip prompt'=>[$start[0],['ai','Назовите даты вылета и возвращения.'],$pair[2]],
        'previous choice'=>[$start[0],['customer','Нажата кнопка «Любой вылет»','callback'],$start[1],$pair[2]],
    ] as $case=>$turns) {
        $saved = $run($turns,'clarify',$unrelated,$post,beforeHandoff:true);
        preparedReplyCheck('preserve the existing date interpretation for '.$case,
            $saved['kind']==='sol' && $saved['stored']['draft']===$unrelated && $saved['links']===1);
    }
    foreach (['Это даты всей поездки или вылета?', 'В отеле есть бассейн. '.$unrelated,
        'Вас интересует именно страховка из поста? Из какого города планируете вылет?',
        'Вас интересует именно отель из поста? Из какого города планируете вылет и когда нужно вернуться?',
        'Есть ли прямой рейс из вашего города?', null] as $answer) {
        $saved = $run($pair,$answer===null?'no_contact':'clarify',$answer,$post,beforeHandoff:true);
        preparedReplyCheck('a date question, useful reply or no-contact decision survives the opening interval',
            $saved['stored']['draft']===$answer && !$saved['result']['fallback'] && $saved['links']===1);
    }
    $gate = new ReflectionMethod(ManagerAutomaticDraftService::class,'adjustedReply');
    $matching = $first['context'];
    $matching['origin_posts']['current']['media_count'] = 1;
    $matching['photo_evidence'] = [['kind'=>'origin_post','status'=>'attached','entry_id'=>1,'version_id'=>1,'image_index'=>1]];
    $draft = array_replace($first['stored'],['draft'=>$unrelated,'evidence_message_ids'=>[3]]);
    $correctPair = static fn(array $changes=[])=>$gate->invoke(null,array_replace_recursive($matching,$changes),3,$draft,1);
    preparedReplyCheck('an attached advertisement does not establish a date choice',($correctPair()['draft'] ?? null)===$expected);
    $next = $year+1;
    $cross = $correctPair(['messages'=>[2=>['text'=>'29.12 – 07.01.'.substr((string)$next,-2)]]]);
    preparedReplyCheck('an explicit short year anchors a cross-year interval without dropping the year',
        str_starts_with($cross['draft'] ?? '',"29.12.{$year}–07.01.{$next} "));
    $implicit = $correctPair(['messages'=>[2=>['text'=>'29.12 – 07.01']]]);
    preparedReplyCheck('do not turn an inferred year into a confirmed fact',
        $implicit===null || str_starts_with($implicit['draft'],'29.12–07.01 '));
    foreach ([
        'wrong photo'=>['photo_evidence'=>[['version_id'=>2]]],
        'prior post'=>['origin_posts'=>['history'=>[['version_id'=>2]]]],
        'unavailable post'=>['origin_posts'=>['current'=>['unavailable'=>true]]],
        'partial history'=>['history_incomplete'=>true],
        'linked reply'=>['messages'=>[2=>['media_unread'=>true]]],
        'date button'=>['messages'=>[['event_type'=>'callback','text'=>'Нажата кнопка «Даты поездки»']]],
        'invalid date'=>['messages'=>[2=>['text'=>"31.06.$year – 02.07.$year"]]],
        'mixed request'=>['messages'=>[2=>['text'=>"С 12 по 20 июня $year, на 5 ночей"]]],
    ] as $case=>$changes) {
        preparedReplyCheck('opening period stays with contextual review for '.$case,$correctPair($changes)===null);
    }

    $offer = $run($price,'check_offer',null,$post);
    $completed = $price;
    $completed[12][1] = strip_tags(ManagerRequestService::outsideHoursMessageText(true));
    $next = $run($completed,'check_offer',null,$post);
    preparedReplyCheck('a price follow-up after the plain completed intake still uses the original post',
        $next['kind']==='fallback' && $next['stored']['draft']===$offer['stored']['draft']);
    $window = $run($dates,'clarify',$recap);
    $quote = $offer['stored']['draft'] ?? '';
    $text = $window['stored']['draft'] ?? '';
    preparedReplyCheck('only the current publication grounds the reason for a new quote',
        $offer['context']['origin_posts']['status']==='available' && str_contains($quote,'Казани')
        && str_contains($quote,'Омска') && preg_match('/пересчит|отдельн.+расч[её]т/u',$quote)
        && !preg_match('/₽|142|проверю|уточню|подберу|есть места|\?/iu',$quote));
    preparedReplyCheck('a direct reply to the departure question fixes the window separately from hotel nights',
        str_contains($text,"с 14 по 17 $genitive") && str_contains($text,'8–10 ночей')
        && !preg_match('~подтверд|правильно|верно|дат[ыу]|сколько ночей~iu',$text));
    foreach ([$offer,$window,$run($dates,'clarify',$recap,backup:true)] as $case) {
        preparedReplyCheck('private correction is never attributed to the original model',
            $case['kind']==='fallback' && $case['result']['fallback']===1 && !$case['links']
            && $case['stored']['manager_promises']===[] && in_array(14,$case['stored']['evidence_message_ids'],true));
    }

    $button = $price;
    $button[3] = ['customer','pick_city_21','callback'];
    $button[12][1] = strip_tags(ManagerRequestService::outsideHoursMessageText());
    $button[13][1] = 'Стоимость';
    $general = $run($button,'check_offer',null,$post);
    preparedReplyCheck('a click does not establish a different city or a verified current amount',
        $general['kind']==='fallback' && !$general['links'] && str_contains($general['stored']['draft'],'пересчитать')
        && !preg_match('~\d|₽|Казан|Омск|есть места|проверю~iu',$general['stored']['draft']));
    foreach ([
        'ordinary mode'=>$run($price,'check_offer',null,$post,fast:false),
        'no contact'=>$run($price,'no_contact',null,$post),
        'no advertised price'=>$run($price,'check_offer',null,'Вылет из Казани'),
        'manager present'=>$run([['manager','Ответ по вашему отелю.'],...$price],'check_offer',null,$post),
        'prior opt-out'=>$run([['customer','Пожалуйста, не пишите.'],...$price],'check_offer',null,$post),
    ] as $label=>$case) {
        preparedReplyCheck('no new quote for '.$label,$case['kind']==='no_draft' && $case['stored']['draft']===null
            && $case['result']['calls']===1 && !$case['result']['fallback'] && $case['links']===1);
    }
    $stop = $price;
    $stop[13][1] = 'Не пишите мне';
    $declined = $run($stop,'check_offer',null,$post);
    preparedReplyCheck('explicit stop still skips all providers',$declined['stored']['next_action']==='no_contact'
        && $declined['kind']==='no_draft' && !$declined['result']['calls'] && !$declined['links']);
    $useful = 'Для какого номера проверить итоговую стоимость?';
    $preserved = $run($price,'check_offer',$useful,$post);
    preparedReplyCheck('keep a useful price question',$preserved['stored']['draft']===$useful && $preserved['kind']==='sol');
    $ordinary = $run($dates,'clarify',$recap,fast:false);
    preparedReplyCheck('ordinary mode keeps a model clarification',$ordinary['kind']==='sol'
        && $ordinary['stored']['draft']===$recap && $ordinary['links']===1);

    $context = $offer['context'];
    preparedReplyCheck('a technical failure cannot replace a missing offer decision with a price recap',
        ManagerGhostQuickReply::afterEmptyCheck($context,14,safetyOnly:true,allowChildQuestion:true)===null);
    foreach (['unavailable'=>true,'text_truncated'=>true,'version_id'=>null] as $key=>$value) {
        $invalid = $context;
        $invalid['origin_posts']['current'][$key] = $value;
        preparedReplyCheck('reject unverified post '.$key,ManagerGhostQuickReply::afterEmptyCheck($invalid,14)===null);
    }
    $invalid = $context;
    $invalid['messages'][12]['text'] = ManagerRequestService::sourceEntryMessageText(true);
    preparedReplyCheck('a greeting is not a confirmed handoff',ManagerGhostQuickReply::afterEmptyCheck($invalid,14)===null);
    foreach (['Хватит!','Отпишите меня.','Удалите данные, пожалуйста!','Уберите мой номер','Я передумал','Стоп!!!','Уже купили тур.'] as $stop) {
        $invalid = $context;
        $invalid['messages'][9]['text'] = $stop;
        preparedReplyCheck('an earlier refusal blocks the generic fallback '.$stop,
            ManagerGhostQuickReply::afterEmptyCheck($invalid,14)===null);
    }
    $invalid = $context;
    $invalid['messages'][11]['event_type'] = 'callback';
    $invalid['messages'][11]['text'] = 'Нажата кнопка: restart';
    $invalid['ghost_trip_state']['boundary_message_id'] = 12;
    preparedReplyCheck('restart cannot revive an earlier advertisement',ManagerGhostQuickReply::afterEmptyCheck($invalid,14)===null);
    $invalid['messages'][11]['text'] = 'Нажата кнопка: manager_request';
    $neutral = ManagerGhostQuickReply::afterEmptyCheck($invalid,14);
    preparedReplyCheck('ordinary handoff click cannot prove a previous origin',
        $neutral!==null && !preg_match('~Казан|Омск~iu',$neutral['draft']));
    $invalid['messages'][11] = ['id'=>12,'sender_type'=>'customer','text'=>'/start p_other','event_type'=>'message'];
    preparedReplyCheck('typed restart cannot re-use the previous publication',
        ManagerGhostQuickReply::afterEmptyCheck($invalid,14)===null);
    $context = $window['context'];
    $model = array_replace($window['stored'],['next_action'=>'clarify','draft'=>$recap]);
    $correct = static fn(array $c,string $draft)=>ManagerGhostIntakeAdvice::departureWindow($c,14,array_replace($model,['draft'=>$draft]));
    $invalid = $context;
    $invalid['ghost_trip_state']['boundary_message_id'] = 6;
    preparedReplyCheck('a new trip cannot inherit a departure month',$correct($invalid,$recap)===null);
    $region = $context;
    $region['messages'][5]['text'] = 'Пхукет';
    $region['messages'][7]['text'] = 'Двое взрослых';
    $region['messages'][12]['text'] = $ask('date',['departure_month'=>$month,'confirmed_country'=>'Таиланд']);
    preparedReplyCheck('an exact regional recap can preserve the same window without quoting a place',
        ($correct($region,"С 14 по 17 $genitive — это даты вылета из Омска на Пхукет на 8-10 ночей?")['draft'] ?? null)===$text);
    foreach ([
        [13,'14–17?'],[13,'17-14'],[13,'31–35'],[13,'14–17 ночей'],[13,'14 или 17'],[13,'14-17, не пишите'],
        [12,'Напишите даты всей поездки.'],[12,'Вылет в июле. Когда удобно?'],[1,'В июле'],[1,'Пока не знаю'],
        [11,'С 8 по 10'],[11,'8–10 дней'],[11,'8–10 дн.'],[11,'8–10д'],[11,'8–10 ДН,'],
        [11,'Не 8–10, а 12 ночей'],[9,'Больше не пишите'],
    ] as [$i,$replacement]) {
        $invalid = $context;
        $invalid['messages'][$i]['text'] = $replacement;
        preparedReplyCheck('never infer a departure window from '.$replacement,$correct($invalid,$recap)===null);
    }
    foreach ([
        str_replace('14 по 17','14 по 19',$recap),
        str_replace('8–10','9–11',$recap),
        str_replace('Омска','Уфы',$recap),
        str_replace('?',', или 17-го нужно вернуться?',$recap),
        $recap.' А какой бюджет?',
        "Вылет с 14 по 17 $genitive утром подойдёт?",
    ] as $other) {
        preparedReplyCheck('keep a materially different question '.$other,$correct($context,$other)===null);
    }
    foreach ([1=>'ночь',2=>'ночи',4=>'ночи',11=>'ночей',21=>'ночь'] as $n=>$unit) {
        $one = $context;
        $one['messages'][11]['text'] = (string)$n;
        $short = $correct($one,"Вылет с 14 по 17 $genitive, всё верно?");
        preparedReplyCheck('short recap preserves duration '.$n,str_contains($short['draft'] ?? '',"на $n $unit"));
    }
    $budget = $dates;
    array_splice($budget,12,0,[['customer','Бюджет 285000 рублей на всех']]);
    $budget[14][1] = 'с 14 по 17';
    $known = $run($budget,'clarify',mb_strtolower($recap));
    preparedReplyCheck('same window with prior budget does not restart intake',
        $known['stored']['draft']===$text && $known['stored']['next_action']==='prepare_selection' && $known['kind']==='fallback');
})();

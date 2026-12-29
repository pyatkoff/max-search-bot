<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/services/Manager3ConversationSnapshot.php';

// Check what a model reply adds or misses after a plain-text quote.
(static function():void {
    $offer="Лазурный мыс 4* — 7 ночей, 94 000 ₽\nСосновый сад 5* — 8 ночей, 105 000 ₽";
    $dates='Для Лазурного мыса вылет 12 мая, для Соснового сада — 14 мая.';
    $ask='Пришлите, пожалуйста, ссылки на эти отели.';
    $answered='Ссылки на отели нужно сверить по курорту. '.$dates;
    $hotel='Отель Берилл?';
    $guess='Отеля Berill Palm Resort в подборке не было. Нужно проверить наличие и цену с доплатами на двоих.';
    foreach(['max','telegram'] as $channel)foreach([
        [$ask,$dates,'links'],
        ['Ссылки на отэли можно, пожалуйста?',$dates,'links'],
        ['Можете прислать ссылки на отели?','Лазурный мыс — 12 мая, Сосновый сад — 14 мая.','links'],
        [$ask,$answered],
        ['Можно ссылку на оплату?',$dates],
        [$ask,null],
        'quoted hotel'=>[$hotel,'По Berill Palm Resort нужно проверить наличие и цену.',null,str_replace('Лазурный мыс','Berill Palm Resort',$offer)],
        'confirmation'=>[$hotel,'Вы имеете в виду Berill Palm Resort?'],
        'full name'=>['Отель Berill Palm Resort?',$guess],
        'other question'=>['Отель Берилл у моря?',$guess],
        'no contact'=>[$hotel,null],
        'unverified name'=>[$hotel,$guess,'hotel'],
        'unverified name with prefix'=>['А отель Берилл?',$guess,'hotel'],
        'unrelated question'=>[$hotel,$guess.' Считать на двоих?','hotel'],
        'unsupported absence'=>[$hotel,'Берилл Пальм в списке нет. Нужен отдельный расчёт.','hotel'],
        'uncertain identity'=>[$hotel,'Подскажите, это Berill Palm Resort или другой отель?'],
        'verified first word only'=>[$hotel,$guess,'hotel',str_replace('Лазурный мыс','Berill Park Hotel',$offer)],
    ] as $i=>$case){
        [$input,$reply]=$case;
        $correction=$case[2]??null;
        $pdo=preparedReplyFixture($channel);
        $now=ManagerGhostTriggerLatency::now();
        $meta=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$now-1,$now-2);
        $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
            ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32);
            UPDATE conversations SET lead_stage_key='new' WHERE id=101;
            UPDATE messages SET text=".$pdo->quote($case[3]??$offer)." WHERE id=1;
            UPDATE messages SET text=".$pdo->quote($input).",metadata_json=".$pdo->quote(json_encode($meta,JSON_THROW_ON_ERROR))." WHERE id=2");
        $before=preparedReplySourceState($pdo);
        $job=ManagerAutomaticDraftService::request(101,2);
        $run=ManagerAutomaticDraftService::run($job,true,static fn()=>[
            'next_action'=>$reply===null?'no_contact':'check_offer','draft'=>$reply,
        ],static fn()=>null);
        $draft=ManagerAutomaticDraftService::suggestion(101,1,2)['draft']??null;
        $other=Manager3ConversationSnapshot::read(101,static fn():int=>1)['ghost_audit']['draft']??null;
        $matches=match($correction){
            'links'=>preg_match('/ссылк.*курорт/iu',$draft??'')&&str_ends_with($draft,$reply)
                &&!preg_match('~https?://|пришлю|отправлю~iu',$draft),
            'hotel'=>preg_match('/полн\p{L}* назван|ссылк/iu',$draft??'')&&preg_match('/\?|пришлите|уточните|подскажите/iu',$draft)
                &&!preg_match('~Berill|Palm|Resort|на двоих|https?://~iu',$draft),
            null=>$draft===$reply,
        };
        preparedReplyCheck("Ghost text offer follow-up in both readers $channel $i",
            $run===['state'=>'ready','calls'=>1,'fallback'=>(int)($correction!==null)]&&$draft===$other&&$matches
            &&$pdo->query('SELECT result_kind FROM manager_ghost_modes')->fetchColumn()===($reply===null?'no_draft':($correction?'fallback':'sol'))
            &&$before===preparedReplySourceState($pdo));
    }

    $context=['messages'=>[
        ['id'=>1,'sender_type'=>'customer','text'=>'/start','event_type'=>'start'],
        ['id'=>3,'sender_type'=>'manager','text'=>$offer],
        ['id'=>4,'sender_type'=>'customer','text'=>'Можно ссылку на отель?'],
    ],'as_of_message_id'=>4,'history_incomplete'=>false,'media_unread'=>false,'selections_link_unread'=>false,
        'ghost_trip_state'=>['crm_stage'=>'new','boundary_message_id'=>1,'sent_card_message_ids'=>[],'sent_link_message_ids'=>[]],
        'origin_posts'=>['status'=>'available','current'=>['entry_id'=>61,'version_id'=>62,'text'=>'Весенние туры',
            'unavailable'=>false,'text_truncated'=>false,'media_count'=>1,'media_unread'=>false]],
        'photo_evidence'=>[['kind'=>'origin_post','status'=>'attached','entry_id'=>61,'version_id'=>62,'image_index'=>1]]];
    $adjust=static fn(array $c)=>ManagerGhostQuickReply::hotelFollowup($c,4,preparedReplyProposal([
        'next_action'=>'check_offer','draft'=>$dates,'checks'=>[],'evidence_message_ids'=>[4],
    ]),1);
    $fixed=$adjust($context);
    $previous=$context;
    $previous['messages'][2]['text']=$hotel;
    $previous['origin_posts']['current']['text']='Berill Palm Resort';
    $previous['messages'][0]=['id'=>1,'sender_type'=>'customer','text'=>'Нужен Berill Palm Resort.'];
    $verifyName=static fn(array $c)=>ManagerGhostQuickReply::hotelFollowup($c,4,preparedReplyProposal([
        'next_action'=>'check_offer','draft'=>$guess,'checks'=>[],'evidence_message_ids'=>[4],
    ]),1);
    preparedReplyCheck('a different trip and a publication cannot resolve a new short name',
        str_contains($verifyName($previous)['draft']??'','полное название'));
    $previous['messages'][0]['id']=2;
    preparedReplyCheck('a full name from the current customer request prevents a repeat question',
        $verifyName($previous)===null);
    preparedReplyCheck('Ghost links use the text pair only alongside the matching entry photo',
        ($fixed['evidence_message_ids']??[])===[3,4]&&str_contains($fixed['checks'][0]??'','проверенные ссылки')
        &&str_ends_with($fixed['draft'],$dates)&&ManagerAiDraftProposal::valid($fixed,[3=>true,4=>true]));
    foreach([
        ['photo_evidence'=>[['version_id'=>63]]],
        ['photo_evidence'=>[['kind'=>'message']]],
        ['ghost_trip_state'=>['boundary_message_id'=>3]],
        ['ghost_trip_state'=>['sent_link_message_ids'=>[3]]],
        ['messages'=>[1=>['text_truncated'=>true]]],
        ['messages'=>[1=>['text'=>'Обычное приветствие']]],
        ['messages'=>[1=>['text'=>'Возврат за отель 4* за 2 ночи — 5500 ₽']]],
        ['messages'=>[1=>['text'=>$offer.' hotel2.example']]],
        ['messages'=>[1=>['text'=>$offer.' https://hotel.example']]],
        ['messages'=>[2=>['text'=>'Ссылки на отели не присылайте.']]],
        ['history_incomplete'=>true],['as_of_message_id'=>5],
    ] as $i=>$change){
        preparedReplyCheck("Ghost links leave ambiguous or stale evidence alone $i",$adjust(array_replace_recursive($context,$change))===null);
    }
})();

// Drive real private completion and both authorized readers from the same inbound receipt.
(static function():void {
    $intro='Как вам подборка?';
    $booking='Готовы бронировать второй вариант. Как оплатить?';
    $price='У первого варианта цена на сегодня актуальна?';
    $transfer='Трансфер включён в эту стоимость?';
    $departure='Вылет 22 февраля.';
    $correction='Нет, нужен вылет со 2 января.';
    foreach([
        [$intro,$booking,'второму варианту'],
        [$intro,'Как проходит покупка?','отдельное подтверждение туроператора'],
        [$intro,$price,'первому варианту'],
        ['Предложение отправлено.',$transfer,'трансфер'],
        [$departure,$correction,'со 2 января'],
        ['Здравствуйте!','Когда придёт возврат предоплаты за отменённый тур?','возврат'],
        ['Здравствуйте!','Какая страховка нужна для поездки с ребёнком 8 лет?','ребёнка','clarify'],
        ['Здравствуйте!','Подскажите, какой медицинский полис нужен для поездки?','в какую страну','clarify'],
    ] as $i=>$case){
        [$prev,$input,$part]=$case;
        $fallbackAction=$case[3]??'check_offer';
        foreach(['telegram','max'] as $channel)foreach(['empty','timeout'] as $condition){
            $pdo=preparedReplyFixture($channel);
            $now=ManagerGhostTriggerLatency::now();
            $meta=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$now-1,$now-2);
            $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
                ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32);
                UPDATE messages SET text=".$pdo->quote($prev)." WHERE id=1;
                UPDATE messages SET text=".$pdo->quote($input).",metadata_json=".$pdo->quote(json_encode($meta,JSON_THROW_ON_ERROR))." WHERE id=2");
            $before=preparedReplySourceState($pdo);
            $job=ManagerAutomaticDraftService::request(101,2);
            $run=ManagerAutomaticDraftService::run($job,true,static fn()=>$condition==='empty'
                ?['next_action'=>'check_offer','draft'=>null]:['_error'=>'provider_timeout'],static fn()=>null);
            $m2=ManagerAutomaticDraftService::suggestion(101,1,2);
            $m3=Manager3ConversationSnapshot::read(101,static fn():int=>1)['ghost_audit']??null;
            $draft=$m2['draft']??'';
            preparedReplyCheck("grounded reply in both readers $channel $i $condition",
                $run===['state'=>'ready','calls'=>1,'fallback'=>1]&&str_contains(mb_strtolower($draft),$part)
                &&!preg_match('/₽|паспорт|забронировал|переведите|пришлю|уточню|ожидайте|бюджет|22 февраля/iu',$draft)
                &&$draft===($m3['draft']??null)&&$m2['ghost_id']===$m3['ghost_id']&&$m2['next_action']===($condition==='timeout'?$fallbackAction:'check_offer')
                &&$pdo->query('SELECT result_kind FROM manager_ghost_modes')->fetchColumn()==='fallback'
                &&ManagerAutomaticDraftService::suggestion(101,2,2)===null&&$before===preparedReplySourceState($pdo));
        }
    }

    $packet=static function(string $prompt,string ...$inputs):array{
        $rows=[['id'=>1,'text'=>$prompt,'sender_type'=>'manager']];
        foreach($inputs as $input)$rows[]=['id'=>count($rows)+1,'text'=>$input,'sender_type'=>'customer'];
        return ['messages'=>$rows,'as_of_message_id'=>count($rows),'history_incomplete'=>false,'media_unread'=>false,
            'selections_link_unread'=>false,'ghost_trip_state'=>['crm_stage'=>'offer_sent']];
    };
    $ask=static fn(array $p)=>ManagerGhostQuickReply::proposal($p,$p['as_of_message_id']);
    foreach([
        [$intro,['Как купить?'],'Какой вариант'],
        [$intro,['Как проходит покупка тура?'],'Какой вариант'],
        [$intro,['Как можно купить этот тур?'],'Какой вариант'],
        [$intro,['Как забронировать второй вариант?'],'второму варианту'],
        [$intro,['Первый вариант.','Как его купить?'],'первому варианту'],
        ['Тур на 7 ночей, цена 115 000 ₽',['Как забронировать тур?'],null],
        [$intro,['Бронируем!'],'Какой вариант'],
        [$intro,['Готовы бронировать вариант №3.'],'третьему варианту'],
        [$intro,['Готов купить тур.'],'Какой вариант'],
        [$intro,[$booking],'второму варианту'],
    ] as $i=>[$prompt,$seq,$choice]){
        $p=$packet($prompt,...$seq);
        $candidate=ManagerGhostQuickReply::candidate($p,$p['as_of_message_id']);
        $reply=$candidate['proposal']??[];
        $draft=$reply['draft']??'';
        preparedReplyCheck("purchase steps are grounded in the offer and stay fallback-only $i",
            ($candidate['immediate']??null)===false&&$reply['next_action']==='check_offer'
            &&$reply['evidence_message_ids']===range(1,count($seq)+1)
            &&($choice===null||str_contains($draft,$choice))&&substr_count($draft,'?')===(int)($choice==='Какой вариант')
            &&preg_match('/состав.*мест.*итогов.*цен.*доплат/iu',$draft)
            &&str_contains($draft,'договор')&&str_contains($draft,'оплаты и отмены')
            &&str_contains($draft,'отдельное подтверждение туроператора')&&str_contains($draft,'сверьте документы')
            &&!preg_match('/у нас|пришлите|паспорт|переведите|оплатите|забронирую|места есть|₽|https?:/iu',$draft));
    }
    $payment=$ask($packet($intro,'Как оплатить?'))['draft']??'';
    preparedReplyCheck('payment alone keeps the existing payment guidance',
        str_contains($payment,'способ оплаты и реквизиты')&&!str_contains($payment,'туроператора'));
    foreach([
        [$intro,['Готовы бронировать второй вариант.','Как оплатить?'],'второму варианту'],
        [$intro,['Хочу забронировать вариант №3'],'третьему варианту'],
        [$intro,['Бронируем!'],'мест'],
        [$intro,['Первый вариант.','Цена актуальна?'],'первому варианту'],
        [$departure,['У вас не те','С 02.01'],'со 2 января'],
        [$departure,['Вылет только 02.01'],'только 2 января'],
        [$departure,['Нужен вылет с 15 июня'],'с 15 июня'],
    ] as $i=>[$prompt,$seq,$fragment]){
        $p=$packet($prompt,...$seq);
        $reply=$ask($p);
        preparedReplyCheck("preserve last correction and selection across input boundaries $i",
            str_contains(mb_strtolower($reply['draft']??''),$fragment)&&$reply['evidence_message_ids']===range(1,count($seq)+1));
    }
    foreach([
        [$intro,'Не готовы бронировать второй вариант'],[$intro,'Готовы бронировать второй вариант, если есть скидка'],
        [$intro,'Как оплатить? Нужна рассрочка'],[$intro,'Цена актуальна? Не пишите мне'],[$intro,'Готовы бронировать первый или второй вариант'],
        [$intro,'Уже оплатили второй вариант. Как оплатить?'],[$intro,'Пришлите реквизиты'],[$intro,'Бронируем?'],
        [$intro,'Как купить только билет?'],[$intro,'Как забронировать тур, если цена снизится?'],
        [$intro,'Как купить первый или второй вариант?'],[$intro,'Не пишите мне.','Как купить?'],
        [$intro,'Как купить тур в рассрочку?'],[$intro,'Как проходит покупка? А возврат?'],
        ['Здравствуйте!','Как забронировать тур?'],['Бронь подтверждена.','Как купить?'],
        [$departure,'Нет, нужен вылет со 31 февраля.'],[$departure,'Нужен вылет с 02.01 или 04.01'],
        [$departure,'А вылет со 2 января?'],['Когда возвращаетесь?','С 02.01'],[$intro,'Трансфер включён в эту стоимость? И багаж?'],
        ['Уже оформили возврат.','Когда придёт возврат предоплаты за отменённый тур?'],
        ['Уже оплачено.',$booking],['Бронь подтверждена.',$price],
        [$intro,'Не пишите мне.','Как оплатить?'],[$intro,'Нет, не второй.','Как оплатить?']
    ] as $i=>$turn){
        preparedReplyCheck("no assumption or unverified agreement $i",$ask($packet(...$turn))===null);
    }
    $insurance='Какая страховка нужна для поездки с детьми?';
    foreach([
        ['Здравствуйте!',$insurance,true],
        ['Вылет в Египет.',$insurance,false],
        ['Здравствуйте!','Какая страховка нужна для поездки с ребёнком в Китай?',false],
        ['Здравствуйте!','Какая страховка нужна для поездки с ребёнком? Не пишите мне.',false],
        ['Здравствуйте!','Какие исключения есть в моём договоре страхования?',false],
        ['Здравствуйте!','Какая страховка нужна для поездки с ребёнком 8 лет для занятий спортом?',false],
    ] as $i=>[$opening,$question,$available]){
        $p=$packet($opening,$question);
        $p['ghost_trip_state']['crm_stage']='new';
        $r=ManagerGhostQuickReply::candidate($p,2);
        preparedReplyCheck("policy terms, known destinations and exclusions require context $i",
            $available?isset($r['after_empty'])&&str_contains($r['after_empty']['draft'],'всех детей'):$r===null);
    }
    $base=$packet($intro,$booking);
    foreach([['media_unread'=>true],['history_incomplete'=>true],['selections_link_unread'=>true],
        ['photo_evidence'=>['available'=>1]],['ghost_trip_state'=>['crm_stage'=>'won']],
        ['ghost_trip_state'=>['crm_stage'=>'booking']],['ghost_trip_state'=>['crm_stage'=>'working','boundary_message_id'=>1]],
        ['request_profile'=>['status'=>'needs_review']]] as $i=>$override){
        preparedReplyCheck("unresolved or superseded offer $i",$ask(array_replace($base,$override))===null);
    }
    preparedReplyCheck('no reuse over contact decision or images',
        ManagerGhostQuickReply::proposal($base,2,'no_contact')===null&&ManagerGhostQuickReply::proposal($base,2,null,1)===null);
})();

(static function():void {
    $sample=['history_incomplete'=>false,'media_unread'=>false,'selections_link_unread'=>false,
        'ghost_trip_state'=>['crm_stage'=>'new'],'as_of_message_id'=>2,
        'messages'=>[['sender_type'=>'manager','id'=>1,'text'=>'На сколько ночей планируете поездку?'],
                     ['sender_type'=>'customer','id'=>2,'text'=>'На 10 вместо 7 ночей.']]];
    foreach([false,true] as $dated){
        $packet=$sample;
        if($dated)$packet['messages'][0]=['id'=>1,'sender_type'=>'customer','text'=>'Подберите тур в Турцию с 5 июня на 7 ночей'];
        $draft=ManagerGhostQuickReply::proposal($packet,2)['draft']??'';
        preparedReplyCheck('duration correction accounts for return flight, asks for a date only when missing '.(int)$dated,
            str_contains($draft,'10 ночей')&&str_contains($draft,'обратн')&&str_contains($draft,'тур')
            &&(str_contains($draft,'?')!==$dated));
    }
    $sample['ghost_trip_state']=['crm_stage'=>'offer_sent','sent_card_message_ids'=>[1]];
    $sample['messages'][1]['text']='Трансфер включён в эту стоимость?';
    foreach(['Перелёт, трансфер и страховка включены.'=>'трансфер указан',
        'Включено: Групповой трансфер'=>'групповой трансфер',
        'Включено: Трансфер. Уточнить доплату за трансфер.'=>null,'Трансфер не включён.'=>null] as $line=>$expected){
        $sample['messages'][0]['text']="Отель\nот 150 000 ₽ за двоих\n📅 12–19 июня 2027 · 7 ночей\n✈️ Казань · 2 взрослых\n🛏️ Standard\n🍽️ HB\n$line\n\nАктуальность цены не проверена.";
        $draft=ManagerGhostQuickReply::proposal($sample,2)['draft']??null;
        preparedReplyCheck('use only unambiguous sent card inclusions '.$line,$expected===null?$draft===null:
            str_contains(mb_strtolower($draft??''),$expected)&&str_contains($draft,'карточке'));
        $unsent=$sample;
        $unsent['ghost_trip_state']['sent_card_message_ids']=[];
        preparedReplyCheck('unsent text resembling a tour card never establishes transfer inclusion '.$line,
            ManagerGhostQuickReply::proposal($unsent,2)===null);
    }
})();

(static function():void {
    $packet=['history_incomplete'=>false,'media_unread'=>false,'selections_link_unread'=>false,
        'ghost_trip_state'=>['crm_stage'=>'offer_sent'],'as_of_message_id'=>3,
        'messages'=>[['sender_type'=>'manager','id'=>1,'text'=>'Бронь подтверждена.'],
                     ['sender_type'=>'manager','id'=>2,'text'=>'Тур на 7 ночей, цена 115 000 ₽'],
                     ['sender_type'=>'customer','id'=>3,'text'=>'Готовы бронировать второй вариант. Как оплатить?']]];
    foreach(['Бронь подтверждена.','Заказ уже оплачен.','Не пишите мне больше.','Проверю наличие и сообщу.'] as $earlier){
        $packet['messages'][0]['text']=$earlier;
        preparedReplyCheck('an older commitment cannot be ignored via the quote path '.$earlier,
            ManagerGhostQuickReply::candidate($packet,3)===null);
    }
    array_shift($packet['messages']);
    $packet['messages'][0]['text']='Как вам подборка?';
    $packet['messages'][1]['text']='Бронируем!';
    $draft=ManagerGhostQuickReply::proposal($packet,3)['draft']??'';
    preparedReplyCheck('ask which of several options to book when no choice is known',
        str_contains($draft,'Какой вариант')&&str_contains($draft,'мест'));
    $packet['messages'][0]['text']='Тур на 7 ночей, цена 115 000 ₽';
    preparedReplyCheck('a single exact quote does not need another variant question',
        !str_contains(ManagerGhostQuickReply::proposal($packet,3)['draft']??'','Какой вариант'));

    foreach(['Уточню.','Поняла, сейчас проверю и вернусь к вам!','Одну минуту, пожалуйста.','Сейчас посмотрю…',
        'Сейчас проверю. На какие даты нужен расчёт?'] as $i=>$answer){
        $pdo=preparedReplyFixture();
        $now=ManagerGhostTriggerLatency::now();
        $stamp=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$now-1,$now-2);
        $pdo->mutate("UPDATE messages SET text='Как вам подборка?' WHERE id=1;
            UPDATE messages SET text='У первого варианта цена на сегодня актуальна?',metadata_json=".$pdo->quote(json_encode($stamp,JSON_THROW_ON_ERROR))." WHERE id=2");
        $job=ManagerAutomaticDraftService::request(101,2);
        $run=ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>'check_offer','draft'=>$answer],static fn()=>null);
        $draft=ManagerAutomaticDraftService::suggestion(101,1,2)['draft']??'';
        preparedReplyCheck('never replace a useful question or publish a holding phrase '.$i,
            $run['calls']===1&&($i===4?$draft===$answer:str_contains($draft,'первому варианту')));
    }
})();

(static function():void {
    // The guest supplies the ordinal. A sent selection link does not establish a current price.
    foreach(['observed','unread'] as $state){
        $pdo=preparedReplyFixture();
        $pdo->mutate("UPDATE messages SET text='Варианты https://qui-quo.ru/AAAA-0001' WHERE id=1;
            UPDATE messages SET text='Готовы бронировать второй вариант. Как оплатить?' WHERE id=2");
        $job=ManagerAutomaticDraftService::request(101,2);
        $reads=0;
        $transport=static function(array $urls)use(&$reads):array{
            ++$reads;
            $html='<div class="tour"><b class="name">Synthetic Hotel</b><div class="details"><span class="room">2 взрослых, стандарт</span><span class="nights">7 ночей</span><span class="price">190000 RUB</span></div><div class="details"><span class="room">2 взрослых, улучшенный</span><span class="price">210000 RUB</span></div></div>';
            return [$urls[0]=>['status'=>200,'type'=>'text/html','html'=>$html]];
        };
        $until=ManagerGhostTriggerLatency::now()+($state==='observed'?500:-1);
        $packet=ManagerPreparedReplyService::context($job,$transport,true,true,$until);
        $ctx=ManagerGhostTripState::enrich($pdo,$packet,2)['context'];
        $draft=ManagerGhostQuickReply::proposal($ctx,2)['draft']??'';
        preparedReplyCheck('selection only supplies the turn, no stale price or provider work outside deadline '.$state,
            $reads===(int)($state==='observed')&&($ctx['selection_snapshots'][0]['state']??null)===$state
            &&str_contains($draft,'второму варианту')&&!preg_match('/Synthetic|190|210|подтверждены/iu',$draft));
        $ctx['ghost_trip_state']['sent_link_message_ids']=[];
        preparedReplyCheck('unbound selection marker cannot supply the prior turn '.$state,
            ManagerGhostQuickReply::candidate($ctx,2)===null);
    }
})();

(static function():void {
    foreach([
        ['Могу прислать договор.','Как убедиться, что вы не мошенники?',3600,'получателя платежа'],
        ['Могу прислать договор.','Как убедиться, что вы не мошенники?',5,'получателя платежа'],
        ['Как вам подборка?','Как оплатить?',3600,'Какой вариант вы выбрали?'],
        ['Как вам подборка?','Готовы бронировать второй вариант. Как оплатить?',5,'сверить с договором'],
        ['Как вам подборка?','Не пишите мне больше.',3600,null],
    ] as $i=>[$prev,$input,$age,$expected]){
        $pdo=preparedReplyFixture();
        $now=ManagerGhostTriggerLatency::now();
        $stamp=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$now-1,$now-$age);
        $pdo->mutate("UPDATE messages SET text=".$pdo->quote($prev)." WHERE id=1;
            UPDATE messages SET text=".$pdo->quote($input).",metadata_json=".$pdo->quote(json_encode($stamp,JSON_THROW_ON_ERROR))." WHERE id=2");
        $job=ManagerAutomaticDraftService::request(101,2);
        $run=ManagerAutomaticDraftService::run($job,true,static fn()=>['_error'=>'provider_timeout'],static fn()=>null);
        $draft=ManagerAutomaticDraftService::suggestion(101,1,2)['draft']??null;
        preparedReplyCheck('trusted fallback applies after a timeout or delayed startup '.$i,
            $run['state']==='ready'&&$run['calls']===(int)($age<3500)
            &&($expected===null?$draft===null:str_contains($draft??'',$expected)));
    }
})();

<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli')exit(1);

(static function():void {
    $budget='Хотим отдохнуть у моря в июне или июле, бюджет максимум 246 000 на двоих.';
    $route='Поняла: вылет из Омска в июне. На девять ночей, двое взрослых';
    $draft=$route.', до 246 000 ₽ за двоих.';
    $context=['as_of_message_id'=>5,'history_incomplete'=>false,'media_unread'=>false,'selections_link_unread'=>false,
        'ghost_trip_state'=>['crm_stage'=>'clarifying','boundary_message_id'=>1],
        'messages'=>[
            ['id'=>1,'sender_type'=>'customer','text'=>'/start'],
            ['id'=>2,'sender_type'=>'customer','text'=>$budget],
            ['id'=>3,'sender_type'=>'customer','text'=>'Вылетаем из Омска, девять ночей, двое взрослых.'],
            ['id'=>4,'sender_type'=>'ai','text'=>'Когда хотите вылететь?'],
            ['id'=>5,'sender_type'=>'customer','text'=>'В начале июня.'],
        ]];
    $gate=new ReflectionMethod(ManagerAutomaticDraftService::class,'adjustedReply');
    $adjust=static fn(array $changes=[],?string $reply=null)=>$gate->invoke(null,array_replace_recursive($context,$changes),5,
        preparedReplyProposal(['next_action'=>'prepare_selection','draft'=>$reply??$draft,'evidence_message_ids'=>[5]]),0);
    $fixed=$adjust();
    preparedReplyCheck('Ghost budget asks only about missing currency after a date reply',
        ($fixed['next_action']??'')==='clarify'&&str_contains($fixed['draft'],'на двоих')
        &&preg_match('/валют/iu',$fixed['draft'])&&substr_count($fixed['draft'],'?')===1
        &&!preg_match('/₽|руб|на всех|человека|тысяч/iu',$fixed['draft'])&&$fixed['evidence_message_ids']===[2,5]);
    foreach(['city'=>['Омска','Москвы'],'day'=>['в июне','27 июня'],'nights'=>['девять','шестнадцать'],
        'fare'=>['двое взрослых','двое взрослых, бизнес-класс включён']] as $label=>[$from,$to]){
        $changed=$adjust(['messages'=>[4=>['text'=>'Вылет 5 июня.']]],str_replace($from,$to,$draft));
        preparedReplyCheck("Ghost budget never echoes an unsupported $label",
            ($changed['draft']??null)===$fixed['draft']&&!str_contains($changed['draft'],$to));
    }
    $window=$adjust(['messages'=>[4=>['text'=>'Вылет в промежутке с 28.06 по 03.07.']]],
        str_replace(['в июне','двое взрослых'],['с 28 июня по 3 июля','для двоих взрослых с завтраками'],$draft));
    preparedReplyCheck('Ghost budget compares numeric dates with the months of the recap',
        ($window['next_action']??'')==='clarify'&&preg_match('/валют/iu',$window['draft']));
    foreach([
        'currency in request'=>['messages'=>[1=>['text'=>str_replace('000','000 рублей',$budget)]]],
        'later currency'=>['messages'=>[2=>['text'=>'Считаем в рублях.']]],
        'foreign currency'=>['messages'=>[2=>['text'=>'Считаем в дирхамах.']]],
        'hypothetical example'=>['messages'=>[1=>['text'=>'Например, бюджет максимум 246 000 на двоих.']]],
        'incompatible dates'=>['messages'=>[4=>['text'=>'В августе']]],
        'destination, not month'=>['messages'=>[4=>['text'=>'На Майорку']]],
        'revised budget'=>['messages'=>[2=>['text'=>'Теперь до 280 тысяч.']]],
        'short correction'=>['messages'=>[2=>['text'=>'До 280']]],
        'change of trip'=>['messages'=>[4=>['text'=>'Передумали, теперь другая поездка в июне.']]],
        'conditional'=>['messages'=>[1=>['text'=>'Если бюджет до 246 000 на двоих.']]],
        'prior trip'=>['ghost_trip_state'=>['boundary_message_id'=>3]],
        'manager reply'=>['messages'=>[3=>['sender_type'=>'manager']]],
        'incomplete history'=>['history_incomplete'=>true],
        'new question'=>['messages'=>[4=>['text'=>'А что входит в тур?']]],
        'changed party on the same date'=>['messages'=>[4=>['text'=>'5 июня, лечу одна.']]],
        'implicit flight question'=>['messages'=>[4=>['text'=>'Напишите, есть ли рейс 5 июня']]],
        'new condition'=>['messages'=>[4=>['text'=>'Вылет 5 июня, только без пересадок']]],
        'no date answer'=>['messages'=>[4=>['text'=>'В июне уже не можем']]],
    ] as $label=>$change){
        preparedReplyCheck("Ghost budget skips earlier amount with $label",$adjust($change)===null);
    }
    foreach(['confirmation'=>rtrim($draft,'.').'?', 'different amount'=>str_replace('246','255',$draft),
        'availability claim'=>str_replace('в июне','в июне гарантирован, места есть',$draft),
        'inconsistent party'=>str_replace('двое взрослых','трое взрослых',$draft),
        'different party'=>str_replace('двоих','троих',$draft),'other answer'=>$draft.' Пришлю список завтра.'] as $label=>$reply){
        preparedReplyCheck("Ghost budget preserves earlier amount with $label",$adjust([],$reply)===null);
    }
})();

(static function():void {
    $bare='Бюджет 185000';
    $recap='Спасибо! Ориентир до 185 000 ₽ на двоих, 8 ночей с вылетом из Омска.';
    $long='Спасибо! Ориентир по бюджету 185 000 ₽ на двоих на тур в Испанию на 8–9 ночей с вылетом из Омска 12 мая 2030 года.';
    $flight='Из какого города вам удобно вылететь?';
    $scaled='Поняла, до 175 000 ₽ на всех. '.$flight;
    $clarifiesScale=static fn(string $draft):bool=>str_contains($draft,$flight)
        &&preg_match('/полн|целиком|без сокращений|тысяч/iu',$draft)
        &&preg_match('/валют/iu',$draft)&&preg_match('/на (?:одного|человека|каждого)/iu',$draft)
        &&preg_match('/общ|всех|всю поездку/iu',$draft)&&!preg_match('/\d|₽/u',$draft);
    $cases=[
        // Cover both production channels and the backup without duplicating every control.
        'amount only'=>['max',false,$bare,$recap,'prepare_selection','both'],
        'backup amount only'=>['telegram',true,$bare,$recap,'clarify','both'],
        'currency supplied'=>['telegram',false,$bare.' рублей',$recap,'prepare_selection','basis'],
        'callback labelled'=>['max',false,$bare,$long,'prepare_selection','both'],
        'callback bare number'=>['telegram',false,'185000',$long,'prepare_selection',null],
        'callback useful detail'=>['max',false,$bare,$long.' В расчёте важно сравнить доплату за багаж.','prepare_selection',null],
        'prior basis'=>['telegram',false,$bare,'Ориентир до 185 000 ₽ на человека.','prepare_selection',null],
        'manager question'=>['max',false,$bare,$recap,'prepare_selection',null],
        'fully specified'=>['max',false,$bare.' рублей на всех',$recap,'prepare_selection',null],
        'confirmation'=>['telegram',false,$bare,'Верно, что 185 000 ₽ — бюджет на двоих?','clarify',null],
        'useful answer'=>['max',false,$bare,'Если 185 000 ₽ на двоих, сравнивайте итоговые цены с обязательными доплатами.','answer_question',null],
        'no contact'=>['telegram',false,$bare,null,'no_contact',null],
        'scale and city'=>['max',false,'До 175',$scaled,'clarify','scale'],
        'backup scale and city'=>['telegram',true,'До 175',$scaled,'clarify','scale'],
    ];
    foreach($cases as $label=>[$channel,$backup,$amount,$raw,$action,$expected]){
        $pdo=preparedReplyFixture($channel);
        $pdo->mutate("UPDATE conversations SET lead_stage_key='clarifying' WHERE id=101");
        $pdo->mutate('DELETE FROM messages');
        $now=ManagerGhostTriggerLatency::now();
        $stamp=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$now-1,$now-2);
        $turns=[['customer',$expected==='scale'?'Два взрослых, 8 ночей.':'Из Омска на двоих, 8 ночей.']];
        if($label==='prior basis')$turns[]=['customer','В расчёте на одного'];
        $turns[]=$label==='manager question'
            ?['manager','Какой бюджет в рублях на двоих?']
            :['ai','Какой бюджет планируете на всех или на человека?'];
        $callback=str_starts_with($label,'callback');
        if($callback)$turns[]=['customer','show_tours'];
        $turns[]=['customer',$amount];
        $last=count($turns);
        foreach($turns as $i=>[$sender,$text]){
            $id=$i+1;
            $direction=$sender==='customer'?'inbound':'outbound';
            $meta=$id===$last?$stamp:['type'=>$callback&&$id===$last-1?'callback':'message'];
            $pdo->mutate("INSERT INTO messages VALUES($id,101,'$direction','$sender',".$pdo->quote($text).",'".gmdate('Y-m-d H:i:s')."','$channel',".$pdo->quote(json_encode($meta,JSON_THROW_ON_ERROR)).",NULL,'synthetic$id')");
        }
        $before=preparedReplySourceState($pdo);
        $job=ManagerAutomaticDraftService::request(101,$last);
        $reply=['draft'=>$raw,'next_action'=>$action];
        $sol=static function($rules,$context)use(&$boundary,$backup,$reply){
            $boundary=$context['ghost_trip_state']['boundary_message_id']??null;
            return $backup?[]:$reply;
        };
        $run=ManagerAutomaticDraftService::run($job,true,$sol,
            static fn()=>$reply+['rationale'=>'Проверка бюджета.']);
        $suggestion=ManagerAutomaticDraftService::suggestion(101,1,$last);
        $draft=$suggestion['draft']??null;
        $other=Manager3ConversationSnapshot::read(101,static fn():int=>1)['ghost_audit']['draft']??null;
        $stored=json_decode($pdo->query('SELECT proposal_json FROM manager_prepared_replies')->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
        $local=$expected!==null;
        preparedReplyCheck("Ghost budget $label clarifies only unresolved terms or preserves the decision",
            $draft===$other&&$draft===$stored['draft']&&$stored['next_action']===($local?'clarify':$action)
            &&(!$callback||$boundary===$last-1)
            &&(!$local||$stored['evidence_message_ids']===($callback?[$last]:[$last-1,$last]))
            &&($local?is_string($draft)&&str_contains($draft,'?')&&!preg_match('/\d/u',$draft)
                &&preg_match('/на (?:одного|человека|каждого)/iu',$draft)
                &&preg_match('/общ|всех|двоих|всю поездку/iu',$draft)
                &&(bool)preg_match('/валют/iu',$draft)===in_array($expected,['both','scale'],true)
                &&($expected!=='scale'||$clarifiesScale($draft))
                :$draft===$raw));
        $kind=$pdo->query('SELECT result_kind FROM manager_ghost_modes')->fetchColumn();
        preparedReplyCheck("Ghost budget $label preserves authorship and source state",
            $run===['state'=>'ready','calls'=>$backup?2:1,'fallback'=>(int)$local]
            &&$kind===($local?'fallback':($raw===null?'no_draft':'sol'))
            &&(int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_reply_input_links')->fetchColumn()===($local?0:1)
            &&$pdo->sourceWriteAttempts===0&&$before===preparedReplySourceState($pdo));
    }

    // Exercise the same correction gate with synthetic attachment metadata and no media I/O.
    $context=['as_of_message_id'=>6,'history_incomplete'=>false,'media_unread'=>false,'selections_link_unread'=>false,
        'ghost_trip_state'=>['crm_stage'=>'clarifying','boundary_message_id'=>3,'sent_card_message_ids'=>[],'sent_link_message_ids'=>[]],
        'origin_posts'=>['status'=>'available','current'=>['entry_id'=>61,'version_id'=>62,'text'=>'Пляжный отдых',
            'unavailable'=>false,'text_truncated'=>false,'media_count'=>1,'media_unread'=>false]],
        'photo_evidence'=>[['kind'=>'origin_post','status'=>'attached','entry_id'=>61,'version_id'=>62,'image_index'=>1]],
        'messages'=>[
            ['id'=>1,'sender_type'=>'customer','text'=>'Два взрослых, 8 ночей.'],
            ['id'=>2,'sender_type'=>'ai','text'=>'Какой примерный бюджет? Например, до 240 тыс. или до 95 тыс. на человека.'],
            ['id'=>3,'sender_type'=>'customer','text'=>'Нажата кнопка: show_tours','event_type'=>'callback'],
            ['id'=>4,'sender_type'=>'ai','text'=>'Параметры сохранены.'],
            ['id'=>5,'sender_type'=>'ai','text'=>'Поиск туров открыт.'],
            ['id'=>6,'sender_type'=>'customer','text'=>'До 175'],
        ]];
    $gate=new ReflectionMethod(ManagerAutomaticDraftService::class,'adjustedReply');
    $adjust=static fn(array $changes=[],?string $draft=null,int $count=1)=>$gate->invoke(null,
        array_replace_recursive($context,$changes),6,preparedReplyProposal(['draft'=>$draft??$scaled,'evidence_message_ids'=>[6]]),$count);
    $fixed=$adjust(['messages'=>[5=>['text'=>$bare]]],'Ориентир по бюджету 185 000 ₽ на двоих.');
    preparedReplyCheck('Ghost budget does not take currency or basis from a matching post photo',
        ($fixed['next_action']??'')==='clarify'&&str_contains($fixed['draft'],'?')&&!preg_match('/\d|₽/u',$fixed['draft'])
        &&preg_match('/валют/iu',$fixed['draft'])&&preg_match('/на человека/iu',$fixed['draft'])
        &&preg_match('/общ|всех/iu',$fixed['draft'])&&$fixed['evidence_message_ids']===[6]);
    $fixed=$adjust();
    preparedReplyCheck('Ghost budget keeps the departure question when the scale was guessed after a callback',
        ($fixed['next_action']??'')==='clarify'&&$clarifiesScale($fixed['draft'])
        &&in_array(6,$fixed['evidence_message_ids'],true)&&min($fixed['evidence_message_ids'])>3);
    $known=$adjust(['messages'=>[3=>['sender_type'=>'customer','text'=>'Вылет из Казани.'],
        4=>['text'=>'Бюджет на всех или на человека?']],
        'request_state'=>['geography'=>[['message_id'=>4,'departure_city'=>'Казань']]]]);
    preparedReplyCheck('Ghost budget does not ask again about a confirmed departure city',
        ($known['next_action']??'')==='clarify'&&!str_contains($known['draft'],$flight)&&preg_match('/валют/iu',$known['draft']));
    $customerPhoto=['kind'=>'message','message_id'=>6,'attachment'=>0,'status'=>'attached','image_index'=>1];
    foreach([
        'customer photo'=>['photo_evidence'=>[$customerPhoto+['entry_id'=>null,'version_id'=>null]]],
        'stale photo'=>['photo_evidence'=>[['version_id'=>63]]],
        'different amount'=>['messages'=>[5=>['text'=>'До 190']]],
        'restart'=>['messages'=>[2=>['text'=>'Нажата кнопка: restart']]],
        'unrelated prompt'=>['messages'=>[1=>['text'=>'Какой месяц подходит?']]],
        'new question'=>['messages'=>[4=>['text'=>'До какого числа?']]],
        'unread photo'=>['origin_posts'=>['current'=>['media_unread'=>true]]],
        'unknown attachment'=>['photo_evidence'=>[['status'=>'unavailable']]],
    ] as $label=>$change){
        preparedReplyCheck("Ghost budget leaves $label alone",$adjust($change)===null);
    }
    $customerPhoto['image_index']=2;
    foreach(['До 175 на всех','До 175 на человека'] as $amount){
        $known=$adjust(['messages'=>[5=>['text'=>$amount]]],'Бюджет до 175 000 ₽ на всех.');
        preparedReplyCheck('Ghost budget asks only for the full amount and currency with explicit basis '.$amount,
            ($known['next_action']??'')==='clarify'&&preg_match('/полн/iu',$known['draft'])
            &&preg_match('/валют/iu',$known['draft'])&&!preg_match('/на всех|человек|₽|\d/iu',$known['draft']));
    }
    $plain=$adjust([],'Бюджет до 175 000 ₽ на всех.');
    preparedReplyCheck('Ghost budget handles a statement without a greeting',
        ($plain['next_action']??'')==='clarify'&&preg_match('/валют/iu',$plain['draft'])&&str_contains($plain['draft'],'на человека'));
    preparedReplyCheck('Ghost budget ignores inconsistent image counts',$adjust([],null,0)===null);
    preparedReplyCheck('Ghost budget leaves a possible day of the month alone',
        $adjust(['messages'=>[4=>['text'=>'Бюджет на всех или на человека пока неизвестен. До какого числа вы свободны?'],
            5=>['text'=>'До 17']]],str_replace('175','17',$scaled))===null);
    preparedReplyCheck('Ghost budget leaves multiple images alone',$adjust(['photo_evidence'=>[1=>$customerPhoto]],$scaled,2)===null);
    preparedReplyCheck('Ghost budget preserves a confirmation question with a matching post photo',
        $adjust([],'Правильно понимаю, до 175 000 ₽ на всех? '.$flight)===null);
})();

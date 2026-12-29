<?php
declare(strict_types=1);

(static function():void {
    $pdo=preparedReplyFixture();
    $pdo->mutate("UPDATE messages SET id=10 WHERE id=2");
    $wire=static function(array $turns,?array $post=null,?array $later=null)use($pdo):array{
        $rows=[];
        $id=10-count($turns);
        if($later)$turns[]=$later;
        foreach($turns as [$sender,$text]){
            $click=$sender==='callback';
            $rows[]=['id'=>++$id,'direction'=>$sender==='ai'?'outbound':'inbound',
                'sender_type'=>$click?'customer':$sender,'text'=>$text,'created_at'=>'2026-10-19 10:00:00',
                'metadata_json'=>$click?'{"type":"callback"}':'{}'];
        }
        $history=ManagerGhostHistory::project($pdo,101,['rows'=>$rows,'latest'=>$id,'more'=>false],false);
        $context=ManagerAiDraftService::fastContext(ManagerAiDraftService::prepareInput($history['context'])['context']);
        if($post)$context['origin_posts']=['status'=>'available','current'=>$post,'history'=>[]];
        $packet=ManagerGhostTripState::enrich($pdo,['instructions'=>ManagerAiDraftService::instructions($context,true),'context'=>$context],10);
        $body=ManagerDraftClient::automaticBody($packet['instructions'],$packet['context'],[],true);
        return json_decode(end($body['input'])['content'][0]['text'],true,64,JSON_THROW_ON_ERROR);
    };
    $party=[['ai','Куда хотите поехать?'],['callback','g1_cafed00d_pick_country_9'],['ai','Сколько взрослых?'],
        ['callback','adults_2'],['ai','Введите возраст ребёнка'],['customer','8 лет']];
    $current=$wire($party);
    preparedReplyCheck('a complete bot intake leaves the first human turn on the latest customer message',
        ($current['ghost_trip_state']['customer_turn']??null)===['from'=>10,'first_manager_reply'=>true]);
    $pdo->mutate("UPDATE messages SET id=8 WHERE id=1");
    $turns=[['manager','Какой возраст будет у ребёнка на поездку?'],['customer','Восемь лет.'],
        ['customer','Сумма была за всю семью?']];
    $follow=$wire($turns);
    preparedReplyCheck('keep consecutive corrections and questions together after a real manager turn',
        ($follow['ghost_trip_state']['customer_turn']??null)===['from'=>9,'after_manager'=>8]
        &&array_column($follow['messages'],'text')===array_column($turns,1));
    foreach([['ai','Подбор передан'],['callback','adults_2'],['customer','/start']] as $interrupt){
        $split=$wire([$turns[0],$interrupt,$turns[2]]);
        preparedReplyCheck('a reply anchor cannot cross another speaker, entry or callback',
            !isset($split['ghost_trip_state']['customer_turn']));
    }
    $notice=['system','Служебное уведомление'];
    $pdo->mutate("UPDATE messages SET id=6 WHERE id=8");
    $separate=$wire([$turns[0],$notice,$turns[1],$turns[2],['customer','Сдвинем на неделю.']]);
    preparedReplyCheck('a system notice starts an independent customer turn without consent or a greeting',
        ($separate['ghost_trip_state']['customer_turn']??null)===['from'=>8]
        &&$separate['messages'][1]['sender_type']==='system'
        &&end($separate['messages'])['id']===10);
    $pdo->mutate("UPDATE messages SET id=8 WHERE id=6");
    $single=$wire([$turns[0],$notice,$turns[1]]);
    preparedReplyCheck('one customer message after a system notice retains the direct-answer guidance',
        ($single['ghost_trip_state']['customer_turn']??null)===['from'=>10]);
    $pdo->mutate("UPDATE messages SET id=7 WHERE id=8");
    foreach([[['customer','/start'],$notice],[$notice,['customer','/start']]] as $entry){
        $reset=$wire([$turns[0],...$entry,$turns[1]]);
        preparedReplyCheck('system notice does not bring back a manager across a new entry',
            !isset($reset['ghost_trip_state']['customer_turn']));
    }
    $pdo->mutate("UPDATE messages SET id=1 WHERE id=7");
    preparedReplyCheck('a system notice does not authenticate a projected manager',
        !isset($wire([$turns[0],$notice,$turns[1]])['ghost_trip_state']['customer_turn']));
    preparedReplyCheck('a projected speaker alone cannot establish the previous outbound',
        !isset($wire($turns)['ghost_trip_state']['customer_turn']));
    preparedReplyCheck('Ghost keeps a named country click through subsequent party steps without claiming acceptance',
        ($current['messages'][1]['click']??null)===['kind'=>'callback','basis'=>'recorded_click','action'=>'pick_country','country'=>'ОАЭ']
        &&!str_contains(json_encode($current),'cafed00d'));
    foreach([['customer','Нажата кнопка: pick_country_9'],['callback','pick_country_99999'],['callback','pick_country_9_bad'],
        ['callback','g1_cafed00d_pick_country_9 ']] as $fake){
        $party[1]=$fake;
        preparedReplyCheck('unverified or literal callback cannot supply a country',!isset($wire($party)['messages'][1]['click']));
    }

    $old=[['callback','pick_country_1'],['callback','nights_9_11'],['callback','pick_date_18.08.2027'],
        ['callback','show_tours'],['customer','Сколько стоит страховка?'],['ai','Зависит от покрытия.']];
    $request=['customer','На двоих ищем тур в Таиланд в ноябре или декабре.'];
    $new=$wire([...$old,$request]);
    preparedReplyCheck('another destination and period do not inherit nights from the earlier search',
        ($new['messages'][1]['requires_explicit_reuse_for_message_id']??null)===10
        &&end($new['messages'])['text']===$request[1]);
    $post=['entry_id'=>11,'version_id'=>7,'title'=>'Турция','text'=>'Вылет 5 июня. Завтраки и ужины.',
        'unavailable'=>false,'text_truncated'=>false,'current_price_verified'=>false];
    $followup=[['customer','Хотим во Вьетнам в феврале'],['ai','На сколько ночей?'],['customer','Восемь или девять']];
    $other=$wire($followup,$post);
    preparedReplyCheck('a duration follow-up keeps the new request separate from the entry post meal',
        ($other['origin_posts']['current']['requires_explicit_reuse_for_message_id']??null)===8
        &&$other['origin_posts']['current']['text']===$post['text']&&$other['messages'][2]['text']==='Восемь или девять');
    $backup=static function(array $context): array {
        $request=json_decode(ManagerQwenShadowService::automaticFallbackPayload($context,false),true,64,JSON_THROW_ON_ERROR);
        return json_decode($request['messages'][1]['content'],true,64,JSON_THROW_ON_ERROR);
    };
    preparedReplyCheck('text fallback preserves the named click and distinguishes earlier terms without exporting IDs',
        $backup($current)['messages'][1]['text']==='Нажата кнопка выбора страны «ОАЭ»'
        &&($backup($new)['messages'][1]['requires_explicit_reuse']??null)===true
        &&($backup($other)['origin_post']['requires_explicit_reuse']??null)===true
        &&!str_contains(json_encode($backup($other)),'message_id'));
    $current['messages'][1]['click']['country']='PRIVATE';
    preparedReplyCheck('text fallback never copies arbitrary click metadata',!str_contains(json_encode($backup($current)),'PRIVATE'));
    foreach(['Лучше в ноябре','В Египет в ноябре','В Таиланд в августе','В Таиланд на июль-август',
        'В Таиланд в ноябре на столько же ночей'] as $edit){
        $same=$wire([...$old,['customer',$edit]]);
        preparedReplyCheck('one-field edit or explicit reuse keeps the earlier duration available',
            !isset($same['messages'][1]['requires_explicit_reuse_for_message_id']));
    }
    $unrelated=[...$old,['customer','Когда вылет?']];
    $unrelated[2]=['callback','hotel_intent_trip:'.str_repeat('ab',16)];
    preparedReplyCheck('a period meaning click without calendar date or a later request cannot establish another season',
        !isset($wire([...$unrelated,$request])['messages'][1]['requires_explicit_reuse_for_message_id'])
        &&!isset($wire([...$old,['customer','Когда вылет?']],null,$request)['messages'][1]['requires_explicit_reuse_for_message_id']));
    $laterDate=[$old[0],$old[1],$request,$old[2],['customer','Когда вылет?']];
    preparedReplyCheck('a date picked after the request cannot complete an earlier search retroactively',
        !isset($wire($laterDate)['messages'][1]['requires_explicit_reuse_for_message_id']));
    preparedReplyCheck('a later explicit reference or a fresh entry cancels a previous difference from the post',
        $wire([...$followup,['customer','Питание как в посте']],$post)['origin_posts']['current']===$post
        &&$wire([...$followup,['customer','/start'],['customer','Турция в июне']],$post)['origin_posts']['current']===$post);
    $followup[0]=['customer','А во Вьетнам в феврале с таким же питанием, как в посте?'];
    preparedReplyCheck('the tourist can expressly refer back to the post on another route',
        $wire($followup,$post)['origin_posts']['current']===$post&&$pdo->sourceWriteAttempts===0);
})();

(static function():void {
    $pdo=preparedReplyFixture();
    $now=(int)(microtime(true)*1000);
    $stamp=json_encode(ManagerAutomaticDraftDispatch::stampWebhookMessage(
        ['type'=>'message','_ghost_quiet_ms'=>0],$now-10,$now-20),JSON_THROW_ON_ERROR);
    $draft=json_encode(['offers'=>[
        ['id'=>str_repeat('a',32),'selected'=>true,'hotel'=>'Synthetic Hotel','amount'=>'120000'],
        ['id'=>str_repeat('b',32),'selected'=>false,'hotel'=>'Excluded','amount'=>'150000'],
        ['id'=>str_repeat('c',32),'selected'=>true,'hotel'=>'No price'],
    ]],JSON_THROW_ON_ERROR);
    $publication=str_repeat('d',32);
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN customer_channel_id INTEGER;
        CREATE TEMPORARY TABLE customer_channels(id INTEGER,customer_id INTEGER,project_key TEXT,channel TEXT,external_chat_id TEXT,external_user_id TEXT);
        INSERT INTO customer_channels VALUES(17,10,'anytour','telegram','chat123','user123');
        UPDATE conversations SET customer_channel_id=17,external_chat_id='chat123',lead_stage_key='offer_sent' WHERE id=101;
        CREATE TEMPORARY TABLE manager_tour_selection_drafts(conversation_id INTEGER,version INTEGER,draft_json TEXT,updated_at TEXT);
        INSERT INTO manager_tour_selection_drafts VALUES(101,1,'$draft','2026-10-19 10:00:00');
        CREATE TEMPORARY TABLE manager_tour_selection_publications(conversation_id INTEGER,publication_id TEXT,binding_json TEXT);
        INSERT INTO manager_tour_selection_publications VALUES(101,'$publication','{\"project_key\":\"anytour\",\"channel\":\"telegram\",\"external_chat_id\":\"chat123\",\"external_user_id\":\"user123\"}');
        CREATE TEMPORARY TABLE manager_tour_selection_cards(publication_id TEXT,offer_id INTEGER);
        INSERT INTO manager_tour_selection_cards VALUES('$publication',44);
        CREATE TEMPORARY TABLE manager_tour_selection_deliveries(conversation_id INTEGER,offer_id INTEGER,state TEXT,receipt_json TEXT);
        INSERT INTO manager_tour_selection_deliveries VALUES(101,44,'delivered','{\"native\":{\"mid\":\"native1\"},\"identity\":{\"chat\":\"chat123\",\"user\":\"user123\"}}');
        CREATE TEMPORARY TABLE manager_promise_selection_intents(conversation_id INTEGER,publication_id TEXT,trip_id TEXT,state TEXT);
        UPDATE messages SET id=3,text='Первый вариант',external_message_id='native1',
            metadata_json='{\"project_key\":\"anytour\",\"tour_selection\":\"$publication\",\"tour_offer_id\":44,\"_manager_reply_boundary\":{\"version\":1,\"customer_message_id\":1}}' WHERE id=1;
        UPDATE messages SET id=4,text='Что входит в первый вариант?',metadata_json='$stamp' WHERE id=2;
        INSERT INTO messages VALUES(1,101,'inbound','customer','Турция до 150000 рублей','2026-10-19 09:59:00','telegram',NULL,'user123','previous')");
    $job=ManagerAutomaticDraftService::request(101,4);
    $seen=[];
    $run=ManagerAutomaticDraftService::run($job,true,static function(string $instructions,array $context)use(&$seen):array{
        $seen=compact('instructions','context');
        return ['next_action'=>'check_offer','draft'=>'В первом варианте есть описание отеля.'];
    });
    $state=$seen['context']['ghost_trip_state']??[];
    preparedReplyCheck('immediate Sol links the question to the card and keeps the response focused',
        ($state['customer_turn']??null)===['from'=>4,'after_manager'=>3]
        &&str_contains($seen['instructions'],'customer_turn')
        &&str_contains($seen['instructions'],'по тому же запросу')
        &&str_contains($seen['instructions'],'не переноси прежнее предложение')
        &&str_contains($seen['instructions'],'один решающий вопрос')
        &&str_contains($seen['instructions'],'на кого была указана сумма')
        &&str_contains($seen['instructions'],'сверка исходного предложения')
        &&str_contains($seen['instructions'],'не доказывает текущую цену и наличие')
        &&!str_contains(ManagerAiDraftService::instructions(),'customer_turn'));
    preparedReplyCheck('immediate Ghost sees CRM stage, prices on enabled drafts and actual sent cards separately',
        $run['state']==='ready'&&$run['calls']===1&&($state['crm_stage']??null)==='offer_sent'
        &&$state['priced_draft_variants']===[1]&&$state['sent_card_message_ids']===[3]
        &&$state['sent_link_message_ids']===[]&&$state['current_price_verified']===false
        &&str_contains($seen['instructions'],'ghost_trip_state')&&str_contains($seen['instructions'],'бюджет')
        &&str_contains($seen['instructions'],'числом ночей из анкеты этой же поездки')
        &&str_contains($seen['instructions'],'ссылки на предложенные отели')&&str_contains($seen['instructions'],'Не выдумывай ссылки')
        &&str_contains($seen['instructions'],'новое условие')&&str_contains($seen['instructions'],'не повод для пустого draft')
        &&!str_contains(json_encode($seen),'chat123')&&!str_contains(json_encode($seen),$publication));
    $q=$pdo->prepare('SELECT job_id AS preparation_job_id,project_key,conversation_id,latest_message_id,instruction_revision,proposal_json FROM manager_prepared_replies WHERE job_id=?');
    $q->execute([$job]);
    $receipt=ManagerPreparedInputService::read($pdo,$q->fetch(PDO::FETCH_ASSOC));
    preparedReplyCheck('private receipt has the same trip projection, no replay or source edits',
        ($receipt['prepared_packet']['context']??null)===$seen['context']
        &&($receipt['prepared_packet']['instructions']??null)===$seen['instructions'].ManagerDraftClient::AUTOMATIC_FAST_SUFFIX
        &&!str_contains($seen['instructions'],'nine schema fields')
        &&ManagerAutomaticDraftService::request(101,4)===$job
        &&$pdo->sourceWriteAttempts===0);
    $base=['instructions'=>ManagerAiDraftService::instructions([],true),'context'=>array_diff_key($seen['context'],['ghost_trip_state'=>1])];
    $project=static fn(array $p)=>ManagerGhostTripState::enrich($pdo,$p,4)['context']['ghost_trip_state']??[];
    $max=$base;
    $partial=$base;
    $partial['context']['messages']=array_slice($partial['context']['messages'],-1);
    $partial['context']['history_incomplete']=true;
    preparedReplyCheck('an incomplete history cannot establish a first greeting',
        !isset($project($partial)['customer_turn']));
    $laterTail=$base;
    $laterTail['context']['messages'][]=['id'=>5,'sender_type'=>'customer','event_type'=>'message','text'=>'Уточню ещё одно условие'];
    $laterTail['context']['as_of_message_id']=5;
    preparedReplyCheck('a future message cannot be part of a previous turn',
        !isset($project($laterTail)['customer_turn']));
    $truncated=$base;
    $truncated['context']['messages'][2]['text_truncated']=true;
    $truncated['context']['history_incomplete']=true;
    preparedReplyCheck('a fragment of a correction cannot anchor a customer turn',
        !isset($project($truncated)['customer_turn']));
    $notice=$base;
    $notice['context']['messages'][1]['sender_type']='system';
    preparedReplyCheck('a system label does not consume the first manager reply in a complete history',
        ($project($notice)['customer_turn']??null)===['from'=>4,'first_manager_reply'=>true]);
    $size=static fn(array $p):int=>strlen(json_encode(ManagerDraftClient::automaticBody(
        $p['instructions'],$p['context'],[],true),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    $near=$base;
    $near['instructions'].=str_repeat('x',ManagerDraftClient::MAX_REQUEST_BYTES-$size(ManagerGhostTripState::enrich($pdo,$base,4))+1);
    $limited=ManagerGhostTripState::enrich($pdo,$near,4);
    preparedReplyCheck('turn hints yield to the previous trip evidence even one byte over the wire limit',
        $size($limited)<=ManagerDraftClient::MAX_REQUEST_BYTES
        &&$limited['context']['ghost_trip_state']===array_diff_key($state,['customer_turn'=>1])
        &&!str_contains($limited['instructions'],'customer_turn')
        &&$limited['context']['messages']===$base['context']['messages']);
    foreach([true,false] as $foreground){
        $body=ManagerDraftClient::automaticBody($seen['instructions'],$seen['context'],[],true,$foreground);
        $payload=json_decode(end($body['input'])['content'][0]['text'],true,64,JSON_THROW_ON_ERROR);
        preparedReplyCheck('foreground and background use the same anchored customer turn and no new provider call',
            $body['service_tier']===($foreground?'fast':'default')
            &&$payload['ghost_trip_state']['customer_turn']===$state['customer_turn']
            &&str_contains($body['input'][1]['content'][0]['text'],'customer_turn')
            &&$payload['ghost_trip_state']['current_price_verified']===false);
    }
    $max['instructions'].=str_repeat('x',ManagerDraftClient::MAX_REQUEST_BYTES-$size($max));
    preparedReplyCheck('a full packet can omit the live suffix without dropping the input or exceeding the wire limit',
        $size($max)===ManagerDraftClient::MAX_REQUEST_BYTES&&ManagerGhostTripState::enrich($pdo,$max,4)===$max);
    $withLinks=$base;
    $withLinks['context']['selection_snapshots']=[['source'=>'qui_quo_public_selection','state'=>'unread','source_messages'=>[
        ['message_id'=>3,'sender_type'=>'manager'],['message_id'=>4,'sender_type'=>'customer'],['message_id'=>55,'sender_type'=>'manager']]]];
    preparedReplyCheck('only retained manager selection links are evidence, not customer links or an unseen page price',
        $project($withLinks)['sent_link_message_ids']===[3]);
    $withLinks['context']['request_profile']=['status'=>'needs_review','boundary_message_id'=>1,'saved_at'=>'2026-10-19 09:59:30','trip_id'=>str_repeat('f',32)];
    $followUp=$project($withLinks);
    preparedReplyCheck('a follow-up keeps previous evidence inside the same trip',
        $followUp['sent_card_message_ids']===[3]&&$followUp['priced_draft_variants']===[1]);
    $withLinks['context']['request_profile']['boundary_message_id']=4;
    $withLinks['context']['request_profile']['saved_at']='2026-10-19 11:00:00';
    $later=$project($withLinks);
    preparedReplyCheck('trip boundary excludes older deliveries, links and working prices',
        $later['sent_card_message_ids']===[]&&$later['sent_link_message_ids']===[]&&$later['priced_draft_variants']===[]
        &&!isset($later['customer_turn']));
    $newEntry=$base;
    $newEntry['context']['messages'][2]['event_type']='unknown';
    $entry=$project($newEntry);
    preparedReplyCheck('a new entry cannot silently revive a previous trip',
        $entry['sent_card_message_ids']===[]&&$entry['priced_draft_variants']===[]);
    $pdo->mutate("UPDATE manager_tour_selection_deliveries SET state='known'");
    preparedReplyCheck('neither a CRM label nor an unverified card proves delivery',$project($base)['sent_card_message_ids']===[]);
    $pdo->mutate("UPDATE manager_tour_selection_deliveries SET state='delivered'; UPDATE customer_channels SET external_user_id='other'");
    preparedReplyCheck('an old customer binding cannot confirm a card',$project($base)['sent_card_message_ids']===[]);
    $pdo->mutate("UPDATE customer_channels SET external_user_id='user123'; INSERT INTO manager_promise_selection_intents VALUES(101,'$publication','other_trip','completed')");
    preparedReplyCheck('a publication explicitly associated with another trip stays out',$project($base)['sent_card_message_ids']===[]);
    $base['instructions'].=str_repeat('x',ManagerDraftClient::MAX_REQUEST_BYTES);
    preparedReplyCheck('trip hints never crowd the provider packet past its existing budget',$project($base)===[]);
})();

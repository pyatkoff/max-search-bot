<?php
declare(strict_types=1);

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
    preparedReplyCheck('immediate Ghost sees CRM stage, prices on enabled drafts and actual sent cards separately',
        $run['state']==='ready'&&$run['calls']===1&&($state['crm_stage']??null)==='offer_sent'
        &&$state['priced_draft_variants']===[1]&&$state['sent_card_message_ids']===[3]
        &&$state['sent_link_message_ids']===[]&&$state['current_price_verified']===false
        &&str_contains($seen['instructions'],'ghost_trip_state')&&str_contains($seen['instructions'],'бюджет')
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
    $size=static fn(array $p):int=>strlen(json_encode(ManagerDraftClient::automaticBody(
        $p['instructions'],$p['context'],[],true),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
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
        $later['sent_card_message_ids']===[]&&$later['sent_link_message_ids']===[]&&$later['priced_draft_variants']===[]);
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

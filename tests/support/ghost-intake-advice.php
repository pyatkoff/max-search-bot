<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__,2).'/services/MissingFieldQuestionService.php';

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
    $run = static function(array $turns, string $action, ?string $draft, ?string $advert = null, bool $backup = false, bool $fast=true): array {
        $waiting = $advert !== null;
        $channel = $waiting ? 'telegram' : 'max';
        $pdo = preparedReplyFixture($channel);
        $pdo->mutate("DELETE FROM messages; UPDATE conversations SET manager_id=NULL,status='"
            .($waiting ? 'waiting_manager' : 'ai')."' WHERE id=101");
        if ($waiting) {
            $snapshot = $pdo->quote(json_encode(['title'=>'Тур на двоих','text'=>$advert], JSON_THROW_ON_ERROR));
            $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN source_key TEXT;
                ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
                ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32);
                UPDATE managers SET login='Manager' WHERE id=2;
                CREATE TEMPORARY TABLE post_channels(id INTEGER,project_id INTEGER,platform TEXT,channel_id TEXT,display_name TEXT);
                CREATE TEMPORARY TABLE post_publications(id INTEGER,post_channel_id INTEGER,source_id INTEGER,external_message_id TEXT);
                CREATE TEMPORARY TABLE post_versions(id INTEGER,publication_id INTEGER,version_number INTEGER,snapshot_json TEXT);
                CREATE TEMPORARY TABLE post_entries(id INTEGER,conversation_id INTEGER,publication_id INTEGER,version_id INTEGER,availability_reason TEXT,created_at TEXT);
                INSERT INTO post_channels VALUES(1,1,'telegram','synthetic-channel','Synthetic');
                INSERT INTO post_publications VALUES(1,1,0,'synthetic-post');
                INSERT INTO post_entries VALUES(1,101,1,1,'','2026-02-10 15:00:00');
                INSERT INTO post_versions VALUES(1,1,1,$snapshot)");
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
        $sol = static function($instructions,$packet) use (&$context,$reply,$backup) {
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
        return compact('result','stored','kind','links','context');
    };

    $offer = $run($price,'check_offer',null,$post);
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

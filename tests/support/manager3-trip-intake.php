<?php
declare(strict_types=1);
// Synthetic histories only. Reuse the same journal, forecasts and admission fixture.
(static function()use($pdo,$forecast,$journalAnswers,$after,$work,$now,$at,$freeze,$parseRange,$rangeForm,$d1):void {
    $q=ModeledConversionQuestionnaireContext::QUESTIONS;
    $infant=array_merge(array_slice($rangeForm,0,11),['1','Сколько лет детям?','2 года 8 месяцев'],array_slice($rangeForm,12));
    $dates=['from'=>$d1,'until'=>$d1];
    valueCheck($parseRange($infant)===$dates,'years and months are one child in a confirmed travel window');
    foreach (['2 года 12 месяцев','2 года 8 месяцев, 3','3 или 8 месяцев','2 года 8 месяцев отказ'] as $bad) {
        valueCheck(!$parseRange(array_replace($infant,[13=>$bad])),'a malformed age cannot validate a family');
    }
    valueCheck(!$parseRange(array_replace($infant,[11=>'2'])),'an age in months cannot supply an additional child');
    foreach (array_keys($infant) as $i) valueCheck(!$parseRange($infant,$i),'all form pairs including infant and dates are immutable');
    $day=(new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0);
    $left=$day->modify('+3 days')->format('d.m.Y');
    $right=$day->modify('+10 days')->format('d.m.Y');
    $form=array_replace($infant,[1=>"$left-$right",2=>str_replace(['04.01.2032','11.01.2032'],[$left,$right],$infant[2])]);
    $cities='Варианты вылета — Казань, Самара, Уфа. Для первого поиска на сайте нужен один город. С какого начнём? '
        .'Чтобы сравнить все варианты, напишите «Позвать менеджера».';
    $forms=[
        'family period'=>$form,
        'family without conjunction'=>array_merge(array_slice($form,0,9),['2 взрослых 1 ребёнок'],array_slice($form,12)),
        'selected city and day'=>[$cities,'Уфа',$q['country'],'Египет',$q['adults'],'2',$q['children'],'Нет',
            $q['nights'],'8','Вылет в марте. Когда определитесь с днём, напишите число для поиска на сайте.','18'],
        'family after selection'=>[$q['city'],'Казань',$q['adults'],'2',$q['children'],'1','Сколько лет детям?','6',$q['nights'],'8'],
        'combined party'=>array_merge(array_slice($form,0,9),['3 взрослых и 1 ребёнок'],array_slice($form,12)),
        'country clarification'=>[$form[0],$left,$q['city'],'Казань',$q['country'],$left,'В какую страну хотите поехать?',
            'Испания',$q['adults'],'1',$q['children'],'Нет',$q['nights'],'9'],
        'alternatives'=>[$form[0],$left,$q['city'],'Самара',$q['country'],'Индия, Египет',$q['adults'],'2',$q['children'],'Нет',$q['nights'],'6-8'],
        'first destination'=>[$form[0],$left,$q['city'],'Казань',$q['country'],'Индия, Вьетнам',
            'Какое из двух направлений проверить первым? Напишите название.','Вьетнам',
            $q['adults'],'3',$q['children'],'Нет',$q['nights'],'8'],
        'hotel intake'=>["Помогу подобрать тур в Sunrise Example.\n\nКогда планируете отдых? Можно указать примерные даты.",
            $left,$q['city'],'Уфа',$q['adults'],'1',$q['children'],'Нет',$q['nights'],'9'],
        'named hotel'=>array_replace($rangeForm,[1=>"$left-$right",2=>$form[2],7=>'Sun Island Resort 4*']),
        'unmapped resort'=>array_replace($rangeForm,[1=>"$left-$right",2=>$form[2],3=>'Любой вылет',7=>'Кашкайш']),
        'trip without nights'=>array_merge(array_slice($form,0,3),["Вылет $left и вернуться $right"],array_slice($rangeForm,4,8)),
        'corrected duration'=>['Напишите, какой тур вы ищете — можно обычными словами.',"Есть туры в Испанию на $left для двоих?",
            'Для проверки цены тура нужны данные. Из какого города вам удобно вылететь?','Сочи.',$q['nights'],'9 дней',
            'Вы указали срок поездки в днях. Сколько ночей нужно в отеле? Напишите, например, «6 ночей».','7'],
        'month window'=>[$q['city'],'Казань','В какую страну хотите поехать?','Индия','Сколько взрослых поедет?','2',
            $q['children'],'1','Сколько лет детям?','9 лет',$q['nights'],'6-8',
            'Вылет в июле. Когда определитесь с днём, напишите число для поиска на сайте.','9–20'],
    ];
    $salesKey=new ReflectionMethod(Manager3IdeaFeed::class,'salesKey');
    foreach ($forms as $case=>$series) {
        $pdo->exec('SAVEPOINT requested');
        $tail=$journalAnswers(array_combine(range(101-count($series),100),$series));
        $pdo->exec("ALTER TABLE messages ADD COLUMN sender_id TEXT;
            INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',101,'telegram','10','10',88,'present')");
        $ack=json_encode(ConversationRecordClock::stamp(['ghost_handoff_ack_for'=>100,'has_buttons'=>true], $at+2));
        $text=ManagerRequestService::onlineMessageText(true);
        $pdo->prepare("INSERT INTO messages VALUES(101,10,'outbound','ai',?,'telegram',?,NULL)")->execute([$text,$ack]);
        $subject=['project_key'=>'anytour','platform'=>'telegram','customer_key'=>'10','conversation_id'=>'10'];
        $copy=$subject+['source_kind'=>'message','source_id'=>'101','source_status'=>'present','payload_status'=>'copied',
            'source_created_at_unix'=>$at+2,'payload_sha256'=>hash('sha256',json_encode(['outbound','ai',$text,$ack],
                JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))];
        $pdo->prepare("INSERT INTO modeled_conversion_stream_versions VALUES(88,'anytour','message',101,1,?,?)")
            ->execute([$at+3,json_encode($copy)]);
        $p=json_decode($pdo->query("SELECT profile_json FROM modeled_conversion_profile_versions WHERE id=10")->fetchColumn(),true);
        $p['semantic_prediction']=(new ModeledConversionSemanticPrediction($subject,$freeze,$freeze,$freeze,
            '100','100',null,true))->finish([]);
        $p['deal_value_prediction']=ModeledConversionDealValue::freeze($p,['rows'=>[]]);
        $pdo->prepare("UPDATE modeled_conversion_profile_versions SET profile_json=? WHERE id=10")->execute([json_encode($p)]);
        $signals=Manager3IdeaSignals::read($pdo,7,$after);
        $signals[10]['evidence']=$tail;
        $clock=$day->modify('+1 day')->getTimestamp();
        $v=$forecast($after,$signals,$clock)[10];
        $timing=match($case) {
            'corrected duration','month window','selected city and day','family after selection'=>!isset($v['days']) && !isset($v['deadline_days']),
            'unmapped resort'=>($v['days']??null)===2 && !isset($v['deadline_days']),
            default=>($v['days']??null)===2 && ($v['deadline_days']??null)===2,
        };
        valueCheck(!empty($v['confirmed_request']) && $timing
            && $v['source']==='baseline' && $v['base_rub']===10000 && !isset($v['priced']) && !isset($v['fit']),
            'intake after midnight still has a departure without a quote · '.$case);
        $entry=Manager3IdeaFeed::rank($after[0]+['first_reply'=>true],$work,$signals[10],$clock,$v['value_rub'],true,true,$v['deadline_days']??null);
        valueCheck($entry['idea_next']==='reply' && $salesKey->invoke(null,10,$entry,null,$signals[10],$v,$v['value_rub'],null,$clock,null),
            'the same customer turn supplies a reply and a sale · '.$case);
        valueCheck(!isset($forecast($after,$signals,$day->modify('+4 days')->getTimestamp())[10]['confirmed_request']),
            'a prior fixed window cannot turn the return into a new departure');
        foreach (["UPDATE messages SET text='другой ответ' WHERE id=96",
            "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.access_status','denied')",
            "UPDATE modeled_conversion_stream_versions SET version_no=2 WHERE source_id=101",
            "UPDATE modeled_conversion_profile_sources SET source_status='removed' WHERE source_id=96"] as $change) {
            $pdo->exec("SAVEPOINT invalid_request; $change");
            valueCheck(!isset($forecast($after,$signals,$clock)[10]['confirmed_request']),'a broken source invalidates the intake · '.$case);
            $pdo->exec('ROLLBACK TO invalid_request; RELEASE invalid_request');
        }
        $pdo->exec('ROLLBACK TO requested; RELEASE requested');
    }
    $completed=static function(array $series,array $meta=[])use($at):array {
        $list=[];
        foreach ($series as $i=>$text) $list[]=['sender_type'=>$i%2?'customer':'ai','direction'=>$i%2?'inbound':'outbound',
            'body'=>$text,'meta'=>json_encode(ConversationRecordClock::stamp($meta[$i]??[],$at+$i))];
        return Manager3TripAnswers::nativeDates(array_reverse($list),$at+count($list)-1,ManagerRequestService::onlineMessageText(true));
    };
    $interest=['request_only'=>true];
    $choice=$forms['first destination'];
    $hotel=$forms['hotel intake'];
    $fixed=$day->modify('+3 days')->getTimestamp();
    $window=['from'=>$fixed,'until'=>$fixed];
    valueCheck($completed(array_replace($choice,[7=>'индия']))===$window && $completed($hotel)===$window,
        'only the verified date survives either completed form');
    foreach ([$choice,$hotel] as $sequence) {
        valueCheck(!$completed(array_replace($sequence,[1=>"с $left по $right"])),
            'an unconfirmed return cannot extend the departure window');
    }
    foreach ([[7=>'Испания'],[7=>'Вьетнам позже'],[7=>'Нет'],[5=>'Вьетнам, Вьетнам'],[5=>'Индия, Вьетнам, ОАЭ'],
        [5=>'Вьетнам отказ, Индия'],[6=>'Какое направление?'],[3=>'Не знаю']] as $bad) {
        valueCheck(!$completed(array_replace($choice,$bad)),'an invalid destination clarification must block the handoff');
    }
    foreach ([[0=>$q['date']],[0=>'Когда планируете отдых? Можно указать примерные даты.'],
        [1=>'пока не знаю'],[3=>'не важно'],[5=>'отказ'],[9=>'позже']] as $bad) {
        valueCheck(!$completed(array_replace($hotel,$bad)),'a generic prompt or incomplete hotel intake cannot supply a trip');
    }
    foreach ([$hotel,$choice] as $sequence) {
        foreach (array_keys($sequence) as $i) valueCheck(!$completed($sequence,[$i=>['edited_at'=>1]]),
            'do not skip an invalid answer or question in a completed intake');
        valueCheck(!$parseRange($sequence),'the exact completion is required for intake-only evidence');
    }
    $selected=$forms['selected city and day'];
    valueCheck($completed($selected)===$interest,'unambiguous city selection proves a request only');
    foreach ([[3=>'Египет отказ'],[3=>'Египет отложили'],[3=>'Египет забронировали'],
        [1=>'Омск'],[1=>'Казань или Уфа'],[0=>'Какой город?'],[11=>'31 февраля'],[11=>'нет'],[11=>'18 или позже'],
        [10=>'Вылет в феврале. Когда определитесь с днём, напишите число для поиска на сайте.',11=>'30']] as $bad) {
        valueCheck(!$completed(array_replace($selected,$bad)),'city or day cannot come from an ambiguous clarification');
    }
    $family=$forms['family after selection'];
    $withControl=array_merge(['С 02.06.2032 по 12.06.2032 — это даты поездки или можно вылететь в любой день этого периода?',
        'button'], $family);
    valueCheck($completed($withControl,[1=>['type'=>'callback']])===$interest,
        'a completed family intake needs no facts from a prior button');
    foreach ([$family,$selected] as $case) {
        valueCheck(!$parseRange($case),'an ordinary handoff is not an intake receipt');
        foreach (array_keys($case) as $i) valueCheck(!$completed($case,[$i=>['edited_at'=>1]]),'only intact pairs prove the request');
    }
    foreach ([[1=>'Пока не знаю'],[5=>'2'],[7=>'Не важно'],[9=>'После отпуска']] as $bad) {
        valueCheck(!$completed(array_replace($family,$bad)),'no partial family intake');
    }
    $compact=array_replace($forms['family without conjunction'],[1=>'16-19 февраля',
        2=>str_replace([$left,$right],['16.02.2032','19.02.2032'],$form[2]),3=>'Любой вылет',9=>'2 взрослых 2 ребёнка',11=>'4 и 8 лет']);
    $expected=['from'=>strtotime('2032-02-16 Europe/Moscow'),'until'=>strtotime('2032-02-19 Europe/Moscow')];
    valueCheck($parseRange($compact)===$expected,'compact dates must agree with the period prompt');
    foreach ([[1=>'16-20 февраля'],[1=>'16-19 февраля позже'],[9=>'2 взрослых 1 ребёнок'],[9=>'2 взрослых 2 ребёнка отказ'],
        [11=>'4 года'],[3=>'Даты поездки']] as $bad) {
        valueCheck(!$parseRange(array_replace($compact,$bad)),'conflicting dates or party cannot prove a trip');
    }
    foreach (['Вылет','вылететь','Туда','Летим'] as $verb) {
        $period=array_replace($forms['trip without nights'],[3=>"$verb $left и вернуться $right"]);
        valueCheck($completed($period)===['from'=>$day->modify('+3 days')->getTimestamp(),'until'=>$day->modify('+3 days')->getTimestamp()],
            'a repeated fixed trip uses both independently confirmed bounds');
    }
    foreach (["Не вылететь $left и вернуться $right","Отмена $left и вернуться $right","Вылет $right и вернуться $left"] as $reply) {
        valueCheck(!$completed(array_replace($period,[3=>$reply])),'conflict and cancellation cannot establish a date');
    }
    $resort=$forms['unmapped resort'];
    foreach (['Спам','Потом','Спасибо','Отказываемся','Не пишите','Казино Онлайн','Любой','Реклама','Пока не знаю','Казань','Выигрыш 5*'] as $bad) {
        valueCheck(!$completed(array_replace($resort,[7=>$bad])),'a non-answer cannot prove a destination');
    }
    valueCheck(!$completed($resort,[7=>['is_spam'=>true]]) && !$completed($resort,[7=>['is_forwarded'=>true]])
        && !$completed(array_replace($resort,[5=>'Не важно'])) && !$completed(array_replace($resort,[9=>'Не знаю'])),
        'an unfamiliar resort still requires an intact city, party and customer evidence');
    $notice='Ваше обращение уже у нас. Напишите здесь, что хотите уточнить у менеджера по этому предложению.';
    foreach ([[$notice,'Цена?',true],[ManagerRequestService::onlineMessageText(true),'Номер делюкс',true],
        [$notice,'Позвать менеджера',false],['Просто объявление','Цена?',false],[$notice,'Не нужна цена',false],
        [ManagerRequestService::onlineMessageText(),'Номер делюкс',false]] as [$previous,$reply,$expected]) {
        $pdo->exec('SAVEPOINT continued');
        $tail=$journalAnswers([99=>$previous,100=>$reply]);
        $pdo->exec('ALTER TABLE messages ADD COLUMN sender_id TEXT');
        $role=$previous===$notice?'system':'ai';
        $meta=$pdo->query("SELECT metadata_json FROM messages WHERE id=99")->fetchColumn();
        $hash=hash('sha256',json_encode(['outbound',$role,$previous,$meta],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        $pdo->exec("UPDATE messages SET sender_type='$role' WHERE id=99;
            UPDATE modeled_conversion_stream_versions SET snapshot_json=json_set(snapshot_json,'$.payload_sha256','$hash') WHERE source_id=99");
        $page=[array_replace($after[0],['latest_message_id'=>100])];
        $signals=Manager3IdeaSignals::read($pdo,7,$page);
        $signals[10]['evidence']=$tail;
        $v=$forecast($page,$signals,$now)[10];
        valueCheck(!empty($v['confirmed_request'])===$expected && (!$expected || (!isset($v['days']) && !isset($v['priced'])
            && $v['base_rub']===10000)), 'a fresh clarification can qualify without borrowing an earlier offer or date');
        $pdo->exec("UPDATE modeled_conversion_stream_versions SET version_no=2 WHERE source_id=99");
        valueCheck(!isset($forecast($page,$signals,$now)[10]['confirmed_request']),'a revised notification cannot grant demand');
        $pdo->exec('ROLLBACK TO continued; RELEASE continued');
    }
})();

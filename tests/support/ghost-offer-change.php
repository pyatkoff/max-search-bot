<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/services/Manager3ConversationSnapshot.php';

// The price is synthetic. Nothing from a previous card may become a fresh quote.
(static function():void {
    $price='Тур на 10 ночей с вылетом 20.02, стоимость 123 000 рублей.';
    $nights='А на 7 ночей сколько будет?';
    $date='С 02.01';
    $other='А в Египет на эти же даты?';
    $hotel='Можно рассчитать другой отель на те же даты?';
    $actual='Уточните, пожалуйста, какой тип номера вас интересует?';
    foreach([
        [$price,$nights,'check_offer','7 ночей'],
        [$price,$nights,'prepare_selection','7 ночей'],
        [$price,$nights,'timeout','7 ночей'],
        [$price,$nights,'late','7 ночей'],
        [$price,$date,'check_offer','со 2 января'],
        ['С какой даты возможен вылет?','С 16.09','prepare_selection','с 16 сентября'],
        [$price,'Вылет только 02.01','prepare_selection','только 2 января'],
        [$price,$other,'prepare_selection','Египет'],
        [$price,$hotel,'check_offer','отел'],
        [$price,$nights,'no_contact',null],
        [$price,$nights,'answer_question',null],
        [$price,$nights,'model',$actual],
        [$price,$nights,'legacy',null],
        [$price,'С 02.01?','check_offer',null],
        [$price.' Когда возвращаетесь?', $date,'check_offer',null],
        [$price.' Без перелёта.', $other,'prepare_selection',null],
        ['Тур на 10 ночей, цена за ночь 10 000 ₽.', $nights,'check_offer',null],
        ['Тур на 8–10 ночей за 100 000 ₽.', $nights,'check_offer',null],
        ['Тур на 10 ночей. Вылет после визы. Стоимость 100 000 ₽.', $date,'check_offer',null],
        ['Тур на 10 ночей с вылетом домой 21.01, стоимость 123 000 рублей.', $date,'check_offer',null],
        ['Тур на 10 ночей за 155 000 ₽. Вылет 01.02 или 15.03.', $date,'check_offer',null],
        [$price,'А на 7 дней сколько будет?','check_offer',null],
        [$price,'С 31.02','check_offer',null],
        [$price,'Не пишите мне. С 02.01','check_offer',null],
        ['Когда возвращаетесь?', $date,'check_offer',null],
        ['Когда можно оплатить?', $date,'prepare_selection',null],
        [$price,'Спасибо!','check_offer',null],
        [$price,'Всё устраивает, бронируем!','prepare_selection',null],
        [$price,'7 ночей, мы уже оплатили','check_offer',null],
        [$price,'7 ночей или 10 ночей','prepare_selection',null],
        [$price,'Напишите номер карты','check_offer',null],
    ] as $i=>[$prev,$text,$case,$expected]){
        $pdo=preparedReplyFixture($i%2?'telegram':'max');
        $now=ManagerGhostTriggerLatency::now();
        $stamp=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>$case==='legacy'?300:0],
            $now-1000,$now-($case==='late'?3700:1010));
        $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
            ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32);
            UPDATE messages SET text=".$pdo->quote($prev)." WHERE id=1;
            UPDATE messages SET text=".$pdo->quote($text).",metadata_json=".$pdo->quote(json_encode($stamp,JSON_THROW_ON_ERROR))." WHERE id=2");
        $before=preparedReplySourceState($pdo);
        $job=ManagerAutomaticDraftService::request(101,2);
        $result=match($case){
            'model'=>['next_action'=>'check_offer','draft'=>$actual],
            'late','legacy'=>['next_action'=>'check_offer','draft'=>null],
            'timeout'=>['_error'=>'provider_timeout'],
            default=>['next_action'=>$case,'draft'=>null],
        };
        $run=ManagerAutomaticDraftService::run($job,true,static fn()=>$result,static fn()=>null);
        $m2=ManagerAutomaticDraftService::suggestion(101,1,2);
        $m3=Manager3ConversationSnapshot::read(101,static fn():int=>1)['ghost_audit']??null;
        $draft=$m2['draft']??null;
        preparedReplyCheck('live correction, one decision and both cabinets #'.$i.' '.$case,
            $run['state']==='ready'&&$run['calls']===(int)($case!=='late')
            &&$run['fallback']===(int)($expected!==null&&!in_array($case,['model','late'],true))
            &&($expected===null?$m2===null&&$m3===null:
                str_contains($draft??'',$expected)&&$draft===($m3['draft']??null)&&$m2['ghost_id']===$m3['ghost_id'])
            &&!preg_match('/123|20\.02|бюджет|бронь|заброниру|обещаю|точно есть/iu',$draft??'')
            &&$before===preparedReplySourceState($pdo));
    }
})();

// An owner can see a verified next step, never a fabricated sendable reply.
(static function():void {
    require_once dirname(__DIR__,2).'/services/ManagerGhostWatch.php';
    $idle=['changed'=>false,'ready'=>false];
    foreach(['no_contact','check_offer','prepare_selection','clarify','answer_question'] as $action){
        $pdo=preparedReplyFixture();
        $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
            ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32);
            UPDATE messages SET text='Нужно сверить условия' WHERE id=2");
        ProjectAccessService::initializeReadOnly();
        $job=ManagerAutomaticDraftService::request(101,2);
        $run=ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>$action,'draft'=>null]);
        $watch=static fn(string $cabinet,Closure $auth,int $actor=1,bool $focus=true)=>
            ManagerGhostWatch::read(101,$actor,2,$cabinet,$focus,false,$auth,false,true);
        $yes=static fn()=>true;
        $expected=$idle+['decision'=>in_array($action,['clarify','answer_question'],true)?'review':$action];
        $before=preparedReplySourceState($pdo);
        preparedReplyCheck('verified non-sendable decision only in focused owner watch '.$action,
            $run['state']==='ready'&&$watch('manager2',$yes)===$expected&&$watch('manager3',$yes)===$expected
            &&ManagerGhostWatch::read(101,1,2,'manager2',true)===$idle
            &&$watch('manager2',$yes,1,false)===$idle&&$watch('manager3',$yes,2)===$idle
            &&$watch('manager2',static fn()=>false)===null&&$watch('manager3',static fn()=>false)===null
            &&ManagerAutomaticDraftService::suggestion(101,1,2)===null
            &&Manager3ConversationSnapshot::read(101,static fn():int=>1)['ghost_audit']===null
            &&(int)$pdo->query("SELECT COUNT(*) FROM manager_prepared_replies WHERE ghost_id IS NOT NULL")->fetchColumn()===0
            &&$before===preparedReplySourceState($pdo));
        $checks=0;
        preparedReplyCheck('final session check after full decision validation '.$action,
            $watch('manager3',static function()use(&$checks){return ++$checks===1;})===null&&$checks===2);
        $changed=$watch('manager3',static function()use($pdo){
            $pdo->mutate("UPDATE messages SET text='Изменена предыдущая реплика' WHERE id=1");
            return true;
        });
        preparedReplyCheck('owner watch withholds stale decisions even on earlier edits '.$action,
            $changed===$idle&&$watch('manager2',$yes)===$idle);
        $pdo->mutate("INSERT INTO messages VALUES(3,101,'inbound','customer','Другая поездка','2026-10-19 10:03:00','telegram',NULL,'synthetic','synthetic')");
        preparedReplyCheck('newer input cancels the previous decision '.$action,
            $watch('manager2',$yes)===['changed'=>true,'ready'=>false]&&$watch('manager3',$yes)===['changed'=>true,'ready'=>false]);
    }
})();

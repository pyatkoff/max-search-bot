<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli')exit(1);

(static function():void {
    $bare='Бюджет 185000';
    $recap='Спасибо! Ориентир до 185 000 ₽ на двоих, 8 ночей с вылетом из Омска.';
    $long='Спасибо! Ориентир по бюджету 185 000 ₽ на двоих на тур в Испанию на 8–9 ночей с вылетом из Омска 12 мая 2030 года.';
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
    ];
    foreach($cases as $label=>[$channel,$backup,$amount,$raw,$action,$expected]){
        $pdo=preparedReplyFixture($channel);
        $pdo->mutate("UPDATE conversations SET lead_stage_key='clarifying' WHERE id=101");
        $pdo->mutate('DELETE FROM messages');
        $now=ManagerGhostTriggerLatency::now();
        $stamp=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$now-1,$now-2);
        $turns=[['customer','Из Омска на двоих, 8 ночей.']];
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
                &&(bool)preg_match('/валют/iu',$draft)===($expected==='both')
                :$draft===$raw));
        $kind=$pdo->query('SELECT result_kind FROM manager_ghost_modes')->fetchColumn();
        preparedReplyCheck("Ghost budget $label preserves authorship and source state",
            $run===['state'=>'ready','calls'=>$backup?2:1,'fallback'=>(int)$local]
            &&$kind===($local?'fallback':($raw===null?'no_draft':'sol'))
            &&(int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_reply_input_links')->fetchColumn()===($local?0:1)
            &&$pdo->sourceWriteAttempts===0&&$before===preparedReplySourceState($pdo));
    }
})();

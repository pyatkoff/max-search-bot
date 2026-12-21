<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/services/Manager3ConversationSnapshot.php';

(static function():void {
    $read=static fn(PDO $db,bool $cached=true)=>ManagerGhostHistory::project($db,101,ManagerGhostHistory::window($db,101),$cached);
    $key=str_repeat('ca',16);
    foreach(['telegram'=>['hotel_intent_trip','Даты поездки'],'max'=>['g1_deadbeef_hotel_intent_window','Любой вылет']] as $channel=>[$action,$label]){
        $pdo=preparedReplyFixture($channel);
        $question='С 5 по 12 июня — это даты поездки или можно вылететь в любой день этого периода?';
        $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
            ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32);
            UPDATE messages SET sender_type='ai',text='$question' WHERE id=1;
            UPDATE messages SET text='$action:$key',metadata_json='{\"type\":\"callback\"}' WHERE id=2;
            INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel)
                SELECT 3,101,'inbound','customer','Двое взрослых',created_at,channel FROM messages WHERE id=2");
        $before=preparedReplySourceState($pdo);
        $cold=$read($pdo,false);
        $expected=[$question,'Нажата кнопка «'.$label.'»','Двое взрослых'];
        preparedReplyCheck($channel.' date choice stays a labelled click beside the original question',
            array_column($cold['context']['messages'],'text')===$expected&&$cold['context']['messages'][1]['event_type']==='callback');
        $warmed=ManagerGhostWarmup::refresh($pdo,101);
        $edited=ManagerGhostHistory::window($pdo,101);
        $edited['rows'][0]['metadata_json']=json_encode(['has_buttons'=>true,'period_button_hash'=>hash('sha256',str_repeat('ab',16))]);
        $old=ManagerGhostHistory::project($pdo,101,$edited,true)['context'];
        preparedReplyCheck($channel.' click from a different keyboard cannot apply to the newer period even on cache hit',
            $old['messages'][1]['text']==='Старая кнопка периода');
        $edited['rows'][0]['metadata_json']=json_encode(['has_buttons'=>true,'period_button_hash'=>hash('sha256',$key)]);
        $edited['rows'][2]['metadata_json']='{"type":"callback"}';
        $edited['rows'][2]['text']=($channel==='max'?'hotel_intent_trip':'hotel_intent_window').':'.$key;
        $current=ManagerGhostHistory::project($pdo,101,$edited,true)['context'];
        preparedReplyCheck($channel.' only the first matching click is evidence, without internal identifiers',
            $current['messages'][1]['text']===$expected[1]&&$current['messages'][2]['text']==='Старая кнопка периода'
            &&!str_contains(json_encode($current),hash('sha256',$key)));
        $pdo->mutate('UPDATE manager_ghost_history SET version=1');
        preparedReplyCheck($channel.' obsolete callback cache is ignored and rebuilt even without a new message',
            $warmed&&$read($pdo)['reused']===0&&ManagerGhostWarmup::sweep($pdo)===1&&$read($pdo)['reused']===3
            &&$read($pdo)['context']===$cold['context']);
        $job=ManagerAutomaticDraftService::request(101,3);
        $seen=[];
        $run=ManagerAutomaticDraftService::run($job,true,static function(string $instructions,array $context)use(&$seen):array{
            $seen=$context;
            return ['next_action'=>'clarify','draft'=>'Из какого города планируете вылет?'];
        },static fn():array=>[]);
        $row=$pdo->query('SELECT job_id AS preparation_job_id,project_key,conversation_id,latest_message_id,
            instruction_revision,proposal_json FROM manager_prepared_replies')->fetch();
        $receipt=ManagerPreparedInputService::read($pdo,$row);
        $pdo->executed=[];
        $m2=ManagerAutomaticDraftService::suggestion(101,1,3);
        $queries=implode(' ',$pdo->executed);
        preparedReplyCheck($channel.' ready Ghost reuses one projection while rereading the full window for validation',
            substr_count($queries,'FROM manager_ghost_history')===1
            &&substr_count($queries,'SELECT id,direction,sender_type,text,created_at,metadata_json FROM messages')>=3);
        $pdo->executed=[];
        $m3=Manager3ConversationSnapshot::read(101,static fn():int=>1)['ghost_audit']??null;
        $queries=implode(' ',$pdo->executed);
        preparedReplyCheck($channel.' Manager3 retains before and after checks around the same ready lookup',
            substr_count($queries,'FROM manager_ghost_history')<=3
            &&substr_count($queries,'SELECT id,direction,sender_type,text,created_at,metadata_json FROM messages')>=5);
        preparedReplyCheck($channel.' both cabinets use the same Ghost with a token-free choice in the provider input and receipt',
            $run['state']==='ready'&&$run['calls']===1&&array_column($seen['messages'],'text')===$expected
            &&!isset($seen['hotel_request_intent'])&&($receipt['prepared_packet']['context']??null)===$seen
            &&!preg_match('/'.$key.'|deadbeef/',json_encode($seen,JSON_THROW_ON_ERROR))
            &&isset($m2['ghost_id'])&&$m2['ghost_id']===($m3['ghost_id']??null)
            &&$before===preparedReplySourceState($pdo));
        $pdo->mutate("UPDATE messages SET text='Цена изменилась' WHERE id=1");
        preparedReplyCheck($channel.' an earlier edit with unchanged IDs invalidates the ready text in both cabinets',
            ManagerAutomaticDraftService::suggestion(101,1,3)===null
            &&Manager3ConversationSnapshot::read(101,static fn():int=>1)['ghost_audit']===null);
        $pdo->mutate("UPDATE messages SET text=".$pdo->quote($question)." WHERE id=1");
        $pdo->mutate("UPDATE manager_prepared_replies SET context_revision='".str_repeat('f',64)."'");
        preparedReplyCheck($channel.' a draft bound to an earlier projection is stale in both cabinets',
            ManagerAutomaticDraftService::suggestion(101,1,3)===null
            &&Manager3ConversationSnapshot::read(101,static fn():int=>1)['ghost_audit']===null);
    }

    $pdo=preparedReplyFixture();
    $pdo->mutate("UPDATE messages SET text='Цена &amp; ссылка https://qui-quo.ru/AAAA-0001' WHERE id=1");
    $pdo->mutate("UPDATE messages SET text='Оставлю почту test@example.org и телефон +7 900 222 33 44',
        metadata_json='{\"type\":\"message\",\"attachments\":[{\"type\":\"photo\",\"token\":\"PRIVATE_MEDIA\"}]}' WHERE id=2");
    $before=preparedReplySourceState($pdo);
    $original=preparedReplySnapshot();
    preparedReplyCheck('warm eligible history before a new input without source changes or a draft',
        $original['ok']&&ManagerGhostWarmup::refresh($pdo,101)&&$before===preparedReplySourceState($pdo)
        &&$pdo->sourceWriteAttempts===0&&(int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_replies')->fetchColumn()===0);
    $raw=$pdo->query('SELECT payload FROM manager_ghost_history WHERE conversation_id=101')->fetchColumn();
    preparedReplyCheck('cache contains no link capability, attachment metadata, phone, mail or author id',
        is_string($raw)&&!preg_match('/PRIVATE|AAAA-0001|https:|example\.org|900 222/',$raw));
    if(PreparedReplyPdo::$mysqlFixture){
        $pdo->mutate(file_get_contents(dirname(__DIR__,2).'/migrations/120_manager_ghost_history.sql'));
        preparedReplyCheck('repeat migration preserves the cache',$raw===$pdo->query('SELECT payload FROM manager_ghost_history')->fetchColumn());
    }
    $hot=preparedReplySnapshot();
    preparedReplyCheck('hot history retains full source revision, manager formatting and live selection access',
        $original['revision']===$hot['revision']&&$original['context']===$hot['context']
        &&$original['selection_sources']===$hot['selection_sources']&&$read($pdo)['reused']===2
        &&$hot['context']['media_unread']&&str_contains($hot['context']['messages'][0]['text'],'Цена & ссылка'));
    $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel)
        VALUES(3,101,'inbound','customer','Изменился состав, едем втроём',CURRENT_TIMESTAMP,'telegram')");
    $warm=$read($pdo);
    $cold=$read($pdo,false);
    preparedReplyCheck('only the newly appended input needs a projection and both routes give identical model evidence',
        $warm['reused']===2&&$cold['reused']===0&&array_diff_key($cold,['reused'=>true])===array_diff_key($warm,['reused'=>true])
        &&$warm['context']['as_of_message_id']===3&&count($warm['context']['messages'])===3);
    $beforeEdit=preparedReplySnapshot();
    $pdo->mutate("UPDATE messages SET text='Цена &amp; ссылка https://qui-quo.ru/BBBB-0001' WHERE id=1");
    $edit=preparedReplySnapshot();
    preparedReplyCheck('same displayed redaction never hides a changed source or reuses its old link',
        $read($pdo)['reused']===1&&$edit['revision']!==$beforeEdit['revision']&&$edit['context']===$beforeEdit['context']
        &&str_ends_with($edit['selection_sources'][0]['url'],'BBBB-0001'));
    $pdo->mutate("UPDATE messages SET metadata_json='{}' WHERE id=2");
    preparedReplyCheck('an attachment edit invalidates only its own projection',
        $read($pdo)['reused']===0&&!preparedReplySnapshot()['context']['media_unread']);
    $pdo->mutate("UPDATE messages SET metadata_json='broken' WHERE id=2");
    preparedReplyCheck('incomplete history drops the old cache and keeps its warning',
        !ManagerGhostWarmup::refresh($pdo,101)&&preparedReplySnapshot()['context']['history_incomplete']
        &&(int)$pdo->query('SELECT COUNT(*) FROM manager_ghost_history')->fetchColumn()===0);
    $pdo->mutate("UPDATE messages SET metadata_json='{}' WHERE id=2");
    ManagerGhostWarmup::refresh($pdo,101);
    $forged=$read($pdo)['records'];
    $forged[2][1]['text']='Неверная цена';
    ManagerGhostHistory::save($pdo,101,3,$forged);
    preparedReplyCheck('a damaged projection with valid envelope is rebuilt from its exact source',
        $read($pdo)['reused']===2&&$read($pdo)['context']===$read($pdo,false)['context']);
    ManagerGhostHistory::save($pdo,101,2,[1=>$forged[1]]);
    preparedReplyCheck('a delayed worker cannot roll back a newer window',
        (int)$pdo->query('SELECT latest_message_id FROM manager_ghost_history')->fetchColumn()===3);
    $pdo->mutate("UPDATE manager_ghost_history SET payload='invalid'");
    $miss=$read($pdo);
    preparedReplyCheck('corrupt cache is ignored and can be rebuilt',
        $miss['reused']===0&&$read($pdo,false)===$miss&&ManagerGhostWarmup::refresh($pdo,101)&&$read($pdo)['reused']===3);
    $pdo->mutate("UPDATE conversations SET manager_id=3 WHERE id=101");
    preparedReplyCheck('changed ownership denies warmup and the old viewer despite cache',
        !ManagerGhostWarmup::refresh($pdo,101)&&empty(preparedReplySnapshot()['ok']));

    foreach(['manager','waiting_manager','ai'] as $state){
        $pdo=preparedReplyFixture('max');
        if($state!=='manager')$pdo->mutate("UPDATE conversations SET manager_id=NULL,status='$state'");
        $before=preparedReplySourceState($pdo);
        preparedReplyCheck('bounded tick can prefill and skip unchanged '.$state.' history',
            ManagerGhostWarmup::sweep($pdo)===1&&$read($pdo)['reused']===2
            &&ManagerGhostWarmup::sweep($pdo)===0&&ManagerGhostWarmup::sweep($pdo)===0
            &&preparedReplySourceState($pdo)===$before&&$pdo->sourceWriteAttempts===0);
    }
    foreach(["is_test=1","project_key='other'","status='closed'"] as $change){
        $pdo=preparedReplyFixture();
        $pdo->mutate("UPDATE conversations SET $change");
        preparedReplyCheck('excluded conversation never warms '.$change,!ManagerGhostWarmup::refresh($pdo,101)&&ManagerGhostWarmup::sweep($pdo)===0);
    }
    foreach(['suspended','paused','closed'] as $case){
        $pdo=preparedReplyFixture('max');
        $warmed=ManagerGhostWarmup::refresh($pdo,101);
        if($case==='suspended'){
            $pdo->mutate("INSERT INTO conversation_events VALUES(1,101,'manager_message_failed','manager','{\"category\":\"suspended\"}','".gmdate('Y-m-d H:i:s')."')");
        }elseif($case==='paused'){
            $rule=ManagerPreparationPolicy::apply(null,['scope'=>'conversation','conversation_id'=>101,'enabled'=>false]);
            $json=$pdo->quote(json_encode(['ai_preparation'=>$rule]));
            $pdo->mutate("INSERT INTO manager_personal_workspace_states VALUES(1,1,$json,'2026-01-01 10:00:00')");
        }else $pdo->mutate("UPDATE conversations SET status='closed'");
        preparedReplyCheck('sweep removes and refuses stale history after '.$case,
            $warmed&&ManagerGhostWarmup::sweep($pdo)===0&&(int)$pdo->query('SELECT COUNT(*) FROM manager_ghost_history')->fetchColumn()===0
            &&!ManagerGhostWarmup::refresh($pdo,101));
    }
    $pdo=preparedReplyFixture();
    $pdo->mutate("UPDATE messages SET text='332211',metadata_json='{\"type\":\"contact\"}' WHERE id=2");
    preparedReplyCheck('short contact numbers stay out of the stored projection',
        ManagerGhostWarmup::refresh($pdo,101)&&$read($pdo)['reused']===1
        &&$read($pdo)['context']===$read($pdo,false)['context']
        &&!str_contains((string)$pdo->query('SELECT payload FROM manager_ghost_history')->fetchColumn(),'332211'));
    $pdo=preparedReplyFixture();
    for($i=102;$i<=142;++$i){
        $pdo->mutate("INSERT INTO conversations VALUES($i,10,'anytour',0,'telegram','','','','manager','new',1,'2026-10-19 10:00:00','2026-10-19 10:01:00',NULL,'synthetic',0)");
        $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel)
            VALUES($i,$i,'inbound','customer','Сколько ночей?',CURRENT_TIMESTAMP,'telegram')");
    }
    $first=ManagerGhostWarmup::sweep($pdo);
    for($i=0;$i<6&&(int)$pdo->query('SELECT COUNT(*) FROM manager_ghost_history')->fetchColumn()<42;++$i)ManagerGhostWarmup::sweep($pdo);
    preparedReplyCheck('the bounded cursor reaches chats beyond the first batch',
        $first>0&&$first<=40&&(int)$pdo->query('SELECT COUNT(*) FROM manager_ghost_history')->fetchColumn()===42);
    $pdo=preparedReplyFixture();
    ManagerGhostWarmup::refresh($pdo,101);
    ManagerGhostHistory::duringGeneration(static function()use($pdo,$read):array{
        $first=$read($pdo);
        $pdo->executed=[];
        $repeat=$read($pdo);
        $queries=implode(' ',array_filter($pdo->executed,'is_string'));
        preparedReplyCheck('a repeated validation rereads the source but skips reloading identical projections',
            $first===$repeat&&str_contains($queries,'FROM messages')&&!str_contains($queries,'FROM manager_ghost_history'));
        $pdo->mutate("UPDATE messages SET text='Цена изменилась' WHERE id=1");
        $changed=$read($pdo);
        preparedReplyCheck('a same-id edit during inference forces fresh material',
            $changed['reused']===1&&$changed['context']===$read($pdo,false)['context']&&$changed['source']!==$first['source']);
        return [];
    });
    preparedReplyCheck('no private projection leaks between generations',ManagerGhostWarmup::refresh($pdo,101)&&$read($pdo)['reused']===2);
    $pdo=preparedReplyFixture();
    $pdo->mutate('DROP TABLE manager_ghost_history');
    preparedReplyCheck('history storage unavailable still gives a complete, fresh answer context',
        !ManagerGhostWarmup::refresh($pdo,101)&&ManagerGhostWarmup::sweep($pdo)===0
        &&count(preparedReplySnapshot()['context']['messages'])===2);
})();

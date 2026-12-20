<?php
declare(strict_types=1);

(static function():void {
    $read=static fn(PDO $db,bool $cached=true)=>ManagerGhostHistory::project($db,101,ManagerGhostHistory::window($db,101),$cached);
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
        $pdo->mutate(file_get_contents(dirname(__DIR__,2).'/migrations/119_manager_ghost_history.sql'));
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
    preparedReplyCheck('incomplete history never warms over the last good cache',
        !ManagerGhostWarmup::refresh($pdo,101)&&preparedReplySnapshot()['context']['history_incomplete']);
    $pdo->mutate("UPDATE messages SET metadata_json='{}' WHERE id=2");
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
    $pdo=preparedReplyFixture();
    $pdo->mutate('DROP TABLE manager_ghost_history');
    preparedReplyCheck('history storage unavailable still gives a complete, fresh answer context',
        !ManagerGhostWarmup::refresh($pdo,101)&&ManagerGhostWarmup::sweep($pdo)===0
        &&count(preparedReplySnapshot()['context']['messages'])===2);
})();

<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/services/ManagerGhostReviewService.php';

if(!function_exists('ghostReviewTeam')){
    function ghostReviewTeam(string $mode='sol'): PDO
    {
        [$pdo]=ghostReviewSourceFixture($mode);
        $pdo->guard=false;
        $pdo->exec("ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40) DEFAULT NULL;
            INSERT INTO managers VALUES (4,'four','А','manager','',1,1),(5,'five','Б','manager','',1,0),
                (6,'six','В','manager','',1,1),(7,'seven','Г','manager','',0,1);
            INSERT INTO manager_projects VALUES(4,1),(5,1),(7,1);
            INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,actor_id,payload_json)
                VALUES(1,101,'manager_ghost_shown','manager','1','{}')");
        $sql=file_get_contents(dirname(__DIR__,2).'/migrations/123_manager_ghost_reviews.sql');
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
            $pdo->exec('ALTER TABLE managers MODIFY id BIGINT UNSIGNED NOT NULL');
        }else{
            $pdo->exec('PRAGMA foreign_keys=ON');
            $sql=str_replace([' CHARACTER SET ascii COLLATE ascii_bin',' UNSIGNED',') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;'],['','',');'],$sql);
            $sql=preg_replace('/^    KEY idx_.*$/m','',$sql);
        }
        $pdo->exec($sql);
        $pdo->exec($sql);
        return $pdo;
    }
}

(static function():void {
    $pdo=ghostReviewTeam();
    $call=static fn(int $id,string $action,array $fields=[])=>ManagerGhostReviewService::handle($id,['action'=>$action]+$fields);
    $job=$pdo->query('SELECT job_id FROM manager_prepared_replies')->fetchColumn();
    $assign=static fn()=>ManagerGhostReviewService::autoAssign($job);
    $count=static fn()=>(int)ConversationDb::connection()->query('SELECT COUNT(*) FROM manager_ghost_reviews')->fetchColumn();
    $initial=preparedReplySourceState($pdo);
    preparedReplyCheck('auto-assign once before owner sign-in, including original manager and off-shift reviewer',
        $assign()&&$assign()&&$count()===3&&array_map('intval',$pdo->query(
            'SELECT reviewer_id FROM manager_ghost_reviews ORDER BY reviewer_id')->fetchAll(PDO::FETCH_COLUMN))===[1,4,5]);
    $a=$call(4,'queue');
    preparedReplyCheck('all three get the same frozen conversation, with no future, identity or votes',
        count($a['items']??[])===1&&$a===$call(5,'queue')&&$a===$call(1,'queue')&&!str_contains(json_encode($a),'PRIVATE')
        &&array_keys($a['items'][0])===['id','revision','draft','messages','incomplete','post']);
    $case=array_intersect_key($a['items'][0],['id'=>true,'revision'=>true]);
    $major=$case+['verdict'=>'major','reason'=>'step','comment'=>'Нет ответа о страховке.','improvement'=>'Уточните даты поездки.'];
    $ok=$case+['verdict'=>'ok','reason'=>'none'];
    preparedReplyCheck('reviewers and foreign admins cannot see results, no manual assignment API',
        !$call(4,'overview')['ok']&&!$call(3,'overview')['ok']&&!$call(2,'queue')['ok']&&!$call(2,'vote',$ok)['ok']
        &&!$call(2,'assign',$case+['reviewer_ids'=>[1,4,5]])['ok']&&!$call(4,'assign',$case)['ok']);
    foreach([6,7] as $id){
        preparedReplyCheck('unassigned cannot vote even with a valid revision',!$call($id,'queue')['ok']&&!$call($id,'vote',$ok)['ok']);
    }
    foreach([['comment'=>' '],['reason'=>'none'],['verdict'=>'nice'],['comment'=>str_repeat('я',1001)],
        ['improvement'=>'example@example.org'],['revision'=>str_repeat('1',64)]] as $invalid){
        preparedReplyCheck('invalid verdict or revision blocked',!$call(4,'vote',$invalid+$major)['ok']);
    }
    preparedReplyCheck('valid review saved once with no peer disclosure, retry leaves vote intact',
        $call(4,'vote',$major)['ok']&&$assign()&&$count()===3&&!$call(4,'vote',$ok)['ok']&&$call(4,'queue')['completed']===1
        &&$call(4,'queue')['items']===[]&&$call(5,'queue')===$a&&$call(1,'queue')===$a);
    preparedReplyCheck('second review followed by disagreement',$call(5,'vote',$ok)['ok']);
    $report=$call(2,'overview');
    $r=$report['cases'][0];
    preparedReplyCheck('owner reads judgements, comments and correction while third vote stays blind',
        $report['team_size']===3&&!isset($report['candidates'])&&!isset($r['reviewers'])&&$r['disputed']&&$r['pending']===1
        &&array_column($r['votes'],'verdict')===['major','ok']&&$r['votes'][0]['comment']===$major['comment']
        &&$r['votes'][0]['improvement']===$major['improvement']&&$call(1,'queue')===$a);
    preparedReplyCheck('original manager can also review',$call(1,'vote',$ok)['ok']);
    $final=$call(2,'overview')['cases'][0];
    preparedReplyCheck('three votes with participation marked and no pending tasks',
        $final['disputed']&&!$final['pending']&&$final['waiting']===[]&&array_column($final['votes'],'participant')===[true,false,false]);
    preparedReplyCheck('no customer, assignment owner, read marker or event mutations',
        preparedReplySourceState($pdo)===$initial&&!$pdo->inTransaction());
    $pdo->exec("UPDATE manager_ghost_modes SET result_kind='fallback'");
    preparedReplyCheck('source no longer confirmed prevents replay of verdicts',!$assign()&&$call(2,'overview')['cases']===[]);

    $pdo=ghostReviewTeam();
    $job=$pdo->query('SELECT job_id FROM manager_prepared_replies')->fetchColumn();
    $pdo->exec("UPDATE managers SET is_active=0 WHERE id=5");
    preparedReplyCheck('incomplete team cannot cause a partial assignment',
        !ManagerGhostReviewService::autoAssign($job)&&!$count()&&$call(2,'overview')['team_size']===2);
    $pdo->exec("UPDATE managers SET is_active=1 WHERE id=5; INSERT INTO manager_projects VALUES(6,1)");
    preparedReplyCheck('extra account is never silently selected or dropped',
        !ManagerGhostReviewService::autoAssign($job)&&!$count()&&$call(2,'overview')['team_size']===4);
    $pdo->exec('DELETE FROM manager_projects WHERE manager_id=6');
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
        $pdo->exec("CREATE TRIGGER reject_second BEFORE INSERT ON manager_ghost_reviews WHEN NEW.reviewer_id=4
            BEGIN SELECT RAISE(FAIL,'simulate unavailable review store'); END");
        $failed=false;
        try {ManagerGhostReviewService::autoAssign($job);}catch(PDOException $e){$failed=true;}
        preparedReplyCheck('failed second assignment rolls back the first',$failed&&!$count()&&!$pdo->inTransaction());
        $pdo->exec('DROP TRIGGER reject_second');
    }
    $old=gmdate('Y-m-d H:i:s',time()-600);
    $pdo->exec("UPDATE manager_prepared_replies SET prepared_at='$old'");
    preparedReplyCheck('scheduled repair never imports old conversations',
        ManagerGhostReviewService::recoverRecent()['review_recovered']===0&&!$count());
    $now=gmdate('Y-m-d H:i:s');
    $pdo->exec("UPDATE manager_prepared_replies SET prepared_at='$now'");
    preparedReplyCheck('next tick retries a recent missing assignment once for the complete team',
        ManagerGhostReviewService::recoverRecent()===['review_recovered'=>1,'review_skipped'=>0,'review_errors'=>0]
        &&$count()===3&&ManagerGhostReviewService::recoverRecent()['review_recovered']===0);
    $case=array_intersect_key($call(4,'queue')['items'][0],$case);
    $pdo->exec("DELETE FROM manager_projects WHERE manager_id=4;
        UPDATE managers SET is_active=0 WHERE id=5");
    foreach([4,5] as $actor){
        preparedReplyCheck('account and project rechecked before displaying and voting',
            empty($call($actor,'queue')['items'])&&!$call($actor,'vote',$case+$ok)['ok']);
    }
    $pending=$call(2,'overview')['cases'][0];
    preparedReplyCheck('owner sees inaccessible assignments',$pending['unavailable']===2&&count($pending['waiting'])===1&&$pending['pending']===3);
    $pdo->exec("INSERT INTO manager_projects VALUES(4,1); UPDATE managers SET is_active=1 WHERE id=5;
        INSERT INTO conversation_sources(id,project_id,display_name,is_active,primary_group_id,fallback_mode)
            VALUES(40,1,'Закрытая группа',1,17,'none');
        UPDATE conversations SET source_id=40");
    preparedReplyCheck('changed source and restricted group refuse old review',
        empty($call(4,'queue')['items'])&&!$call(4,'vote',$case+$ok)['ok']&&$call(2,'overview')['cases']===[]);
    $pdo->exec("DELETE FROM manager_ghost_reviews");
    preparedReplyCheck('no assignment when routing denies a reviewer',!ManagerGhostReviewService::autoAssign($job)&&!$count());

    $pdo=ghostReviewTeam();
    $job=$pdo->query('SELECT job_id FROM manager_prepared_replies')->fetchColumn();
    ManagerGhostReviewService::autoAssign($job);
    $first=$call(1,'queue')['items'][0];
    $pdo->exec("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
        SELECT 3,101,'inbound','customer','А если нужна страховка для спорта?',created_at,channel,metadata_json FROM messages WHERE id=2");
    $newJob=ManagerAutomaticDraftService::request(101,3);
    $run=ManagerAutomaticDraftService::run($newJob,true,static fn()=>['next_action'=>'clarify','draft'=>'Какие занятия запланированы?']);
    preparedReplyCheck('worker automatically assigns a new Sol answer to all three before owner opens report',
        $run['state']==='ready'&&$count()===6&&$call(4,'queue')['items']===[$first]);
    $pdo->executed=[];
    $pdo->guard=true;
    $queue=$call(4,'queue');
    $pdo->guard=false;
    $packets=array_filter($pdo->executed,static fn(string $sql)=>str_contains($sql,'CAST(i.packet_json AS'));
    preparedReplyCheck('only the head packet is opened and revalidated, never the follow-up just to count it',
        $queue['remaining']===2&&$queue['items']===[$first]&&count($packets)===2);
    preparedReplyCheck('revalidation resolves the assigned job before locking a draft',
        (bool)array_filter($pdo->executed,static fn(string $sql)=>str_contains($sql,'p.job_id=? AND p.ghost_id=?')));
    $next=$call(2,'overview')['cases'][0];
    preparedReplyCheck('later generation cannot be voted ahead of its predecessor',
        $next['id']!==$first['id']&&!$call(1,'vote',array_intersect_key($next,$case)+$ok)['ok']);
    $pdo->exec("UPDATE manager_ghost_modes SET result_kind='fallback' WHERE job_id='$job'");
    preparedReplyCheck('a withdrawn earlier result does not permanently block later valid replies',
        $call(4,'queue')['items'][0]['id']===$next['id']);
    $pdo->exec("UPDATE manager_ghost_modes SET result_kind='sol' WHERE job_id='$job'");
    foreach([1,4,5] as $id){
        preparedReplyCheck('same follow-up unlocks independently after the earlier vote',
            $call($id,'vote',array_intersect_key($first,$case)+$ok)['ok']&&$call($id,'queue')['items'][0]['id']===$next['id']);
    }
    preparedReplyCheck('matching votes do not cause a dispute',!$call(2,'overview')['cases'][1]['disputed']);
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
        $pdo->exec("CREATE TRIGGER reject_review BEFORE INSERT ON manager_ghost_reviews
            BEGIN SELECT RAISE(FAIL,'simulate unavailable review store'); END;
            INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
            SELECT 4,101,'inbound','customer','Только плавание с инструктором.',created_at,channel,metadata_json FROM messages WHERE id=3");
        $latest=ManagerAutomaticDraftService::request(101,4);
        $run=ManagerAutomaticDraftService::run($latest,true,static fn()=>['next_action'=>'clarify','draft'=>'В какой стране планируете плавать?']);
        preparedReplyCheck('review outage cannot suppress a completed reply',
            $run['state']==='ready'&&$count()===6&&ManagerGhostReviewService::recoverRecent()['review_errors']===1);
        $pdo->exec('DROP TRIGGER reject_review');
        preparedReplyCheck('tick restores the group without a new model call',
            ManagerGhostReviewService::recoverRecent()['review_recovered']===1&&$count()===9);
    }

    // An empty Sol decision can now yield a local, visible check_offer answer.
    // The automatic worker and the repair tick must agree on who wrote it.
    $pdo=ghostReviewTeam('fallback');
    $pdo->exec("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
        SELECT 3,101,'inbound','customer','Как убедиться, что вы не мошенники?',created_at,channel,metadata_json FROM messages WHERE id=2");
    $check=ManagerAutomaticDraftService::request(101,3);
    $run=ManagerAutomaticDraftService::run($check,true,static fn()=>['next_action'=>'check_offer','draft'=>null],static fn()=>null);
    $shown=ManagerAutomaticDraftService::suggestion(101,1,3);
    preparedReplyCheck('local advice after empty Sol check remains visible but never enters human Sol review',
        $run['state']==='ready'&&$run['fallback']===1&&!empty($shown['draft'])&&!$count()
        &&ManagerGhostReviewService::recoverRecent()['review_recovered']===0&&!$count()&&$call(4,'queue')['items']===[]);
})();

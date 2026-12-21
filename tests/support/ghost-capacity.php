<?php
declare(strict_types=1);

(static function():void {
    // Reproduce slot starvation without actually running a worker or a network transport.
    $cap=ManagerPreparedReplyService::MAX_PENDING;
    $latest=$cap+2;
    $now=gmdate('Y-m-d H:i:s');
    $count=static fn(PreparedReplyPdo $pdo)=>(int)$pdo->query("SELECT COUNT(*) FROM manager_prepared_replies
        WHERE project_key='anytour' AND status='pending' AND expires_at>'".gmdate('Y-m-d H:i:s')."'")->fetchColumn();
    $id=static fn(int $message)=>ManagerPreparedReplyService::automaticJobId(101,$message);
    $full=static function(bool $explicitPolicy=false)use($cap,$latest,$count,$id):PreparedReplyPdo{
        $pdo=preparedReplyFixture();
        if($explicitPolicy){
            $policy=['ai_preparation'=>ManagerPreparationPolicy::apply(null,['scope'=>'all','enabled'=>true])];
            $pdo->mutate('INSERT INTO manager_personal_workspace_states(manager_id,revision,state_json,updated_at) VALUES(1,1,'
                .$pdo->quote(json_encode($policy,JSON_THROW_ON_ERROR)).",'2024-01-01 10:00:00')");
        }
        $first=ManagerAutomaticDraftService::request(101,2);
        $copy=$pdo->prepare("INSERT INTO manager_prepared_replies
            (job_id,conversation_id,manager_id,project_key,context_revision,instruction_revision,latest_message_id,
                status,created_at,expires_at,customer_input_revision,preparation_policy_revision)
            SELECT ?,conversation_id,manager_id,project_key,context_revision,instruction_revision,?,
                status,created_at,expires_at,?,preparation_policy_revision FROM manager_prepared_replies WHERE job_id=?");
        for($i=3;$i<=$latest;++$i){
            $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
                SELECT $i,101,'inbound','customer','Тур $i',created_at,channel,metadata_json FROM messages WHERE id=2");
            if($i<$latest)$copy->execute([$id($i),$i,hash('sha256','input'.$i),$first]);
        }
        if($explicitPolicy){
            // These rows share the owner and an older tip but do not count towards this cap.
            foreach(['status=\'ready\'','project_key=\'other\''] as $i=>$set){
                $job=$id($latest+1+$i);
                $copy->execute([$job,3,hash('sha256','protected'.$i),$first]);
                $pdo->mutate("UPDATE manager_prepared_replies SET $set WHERE job_id='$job'");
            }
        }
        preparedReplyCheck('a full queue can have zero eligible jobs after a burst',
            $count($pdo)===$cap&&ManagerPreparedReplyService::pending(automatic:true)['jobs']===[]);
        return $pdo;
    };
    $pdo=$full();
    $before=preparedReplySourceState($pdo);
    $actual=ManagerAutomaticDraftService::request(101,$latest);
    preparedReplyCheck('newest automatic input takes the place of superseded unclaimed work at capacity',
        $actual===$id($latest)&&$count($pdo)<=$cap&&array_column(ManagerPreparedReplyService::pending(automatic:true)['jobs'],'job_id')===[$actual]
        &&ManagerAutomaticDraftService::request(101,$latest)===$actual&&ManagerPreparedReplyService::automaticCurrent($actual)
        &&!ManagerPreparedReplyService::claimAutomatic($id(2))&&preparedReplySourceState($pdo)===$before
        &&$pdo->sourceWriteAttempts===0&&!$pdo->inTransaction());

    $pdo=$full(true);
    $pdo->mutate("INSERT INTO conversations(id,customer_id,project_key,channel,status,manager_id,is_test)
        VALUES(102,10,'anytour','telegram','manager',1,0)");
    $protected=[3=>'manager_id=2',4=>'preparation_policy_revision=NULL',5=>"worker_started_at='$now'",
        6=>"purpose='open_chat',requested_by_manager_id=1",7=>"job_id='".hash('sha256','manual')."'",
        8=>'conversation_id=102',9=>"instruction_revision='".str_repeat('f',64)."'",
        10=>"latest_message_id=$latest",11=>"latest_message_id=".($latest+1)];
    foreach($protected as $i=>$changes)$pdo->mutate("UPDATE manager_prepared_replies SET $changes WHERE job_id='".$id($i)."'");
    $read=static fn()=>$pdo->query("SELECT * FROM manager_prepared_replies WHERE latest_message_id BETWEEN 3 AND 11
        OR job_id IN ('".$id(10)."','".$id(11)."') ORDER BY job_id")->fetchAll();
    $saved=$read();
    preparedReplyCheck('an obsolete webhook cannot reclaim capacity',
        ManagerAutomaticDraftService::request(101,2)===null&&$count($pdo)===$cap);
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
        $pdo->mutate("CREATE TEMP TRIGGER reject_replacement BEFORE INSERT ON manager_prepared_replies
            BEGIN SELECT RAISE(ABORT,'synthetic insertion failure'); END");
        preparedReplyCheck('failed replacement rolls back the queue retirement',
            ManagerAutomaticDraftService::request(101,$latest)===null&&$count($pdo)===$cap&&!$pdo->inTransaction());
        $pdo->mutate('DROP TRIGGER reject_replacement');
    }
    preparedReplyCheck('capacity recovery preserves other chats, policies, workers, manual work and equal or newer tips',
        ManagerAutomaticDraftService::request(101,$latest)===$id($latest)&&$read()===$saved&&$count($pdo)<=$cap);

    $pdo=$full();
    $pdo->mutate("UPDATE manager_prepared_replies SET worker_started_at='$now'");
    $writes=$pdo->cacheWrites;
    preparedReplyCheck('the cap holds when all older workers have already started',
        ManagerAutomaticDraftService::request(101,$latest)===null&&$count($pdo)===$cap&&!$pdo->inTransaction()
        &&$pdo->sourceWriteAttempts===0&&$pdo->cacheWrites<=$writes+1);
})();

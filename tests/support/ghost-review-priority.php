<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/services/ManagerGhostReviewQueue.php';

(static function():void {
    $pool=[1=>'A',2=>'B',3=>'C',4=>'D'];
    $revision=str_repeat('a',64);
    $row=['ghost_id'=>str_repeat('0',64),'manager_id'=>1,'prepared_for'=>2];
    $plan=static fn(?string $astra,array $votes=[],?array $roster=null):array=>
        ManagerGhostReviewQueue::plan($row,$revision,$astra,$votes,$roster??$pool);
    $vote=static fn(int $id,string $grade):array=>['reviewer_id'=>$id,'case_revision'=>$revision,
        'reviewed_at'=>'2025-01-01 12:00:00','verdict'=>$grade];

    $risk=$plan('critical');
    $assigned=$risk['assigned'];
    sort($assigned);
    preparedReplyCheck('two independent reviewers preferred over owner and original recipient',
        $assigned===[3,4]&&$risk===$plan('critical',[],array_reverse($pool,true)));
    $first=$vote($risk['assigned'][0],'critical');
    $second=$plan('critical',[$first]);
    preparedReplyCheck('one matching vote leaves the other critical ballot intact',
        $second['assigned']===[$risk['assigned'][1]]&&$second['pending']===1);
    $limited=$plan('major',[],[1=>'A']);
    preparedReplyCheck('limited visibility uses the available owner once and reports a vacancy',
        $limited['assigned']===[1]&&$limited['unavailable']===1&&$limited['pending']===2);

    $turn=static fn(int $chat,int $mid,string $grade,array $votes=[]):array=>[
        'id'=>$chat,'latest_message_id'=>$mid,'job_id'=>(string)$mid,
        'prepared_at'=>sprintf('2025-01-01 12:%02d:00',$mid),'priority'=>$plan($grade,$votes)['priority']];
    $cases=[$turn(7,28,'ok'),$turn(6,29,'minor'),$turn(4,23,'major'),
        $turn(5,24,'major'),$turn(3,19,'ok',[$vote(3,'minor')]),$turn(1,1,'critical'),
        $turn(2,7,'minor'),$turn(2,12,'ok',[$vote(4,'critical')])];
    $ordered=static fn(array $rows):array=>array_column(ManagerGhostReviewQueue::ordered($rows),'latest_message_id');
    preparedReplyCheck('critical before disagreement, major, minor and control, oldest assigned turn first inside urgent chat',
        $ordered($cases)===[7,12,1,19,24,23,29,28]&&$ordered(array_reverse($cases))===$ordered($cases));

    $controls=0;
    $used=[];
    foreach(range(0,999) as $n){
        $sample=['ghost_id'=>sprintf('%06x',$n).str_repeat('b',58),'manager_id'=>null,'prepared_for'=>null];
        $selection=ManagerGhostReviewQueue::plan($sample,$revision,'ok',[],$pool);
        if($selection['pending']!==($n%10===0?1:0))throw new RuntimeException('FAIL control coverage');
        $controls+=count($selection['assigned']);
        foreach($selection['assigned'] as $id)$used[$id]=true;
    }
    preparedReplyCheck('stable controls spread across the pool without a ballot for every approved reply',
        $controls===100&&count($used)===count($pool));
})();

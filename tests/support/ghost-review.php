<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/services/ManagerGhostReviewService.php';
require_once dirname(__DIR__,2).'/services/ManagerGhostReviewTeam.php';
require_once dirname(__DIR__,2).'/services/ManagerGhostAstraService.php';
require_once dirname(__DIR__,2).'/services/ManagerGhostAnalysisService.php';

if(!function_exists('ghostReviewTeam')){
    function ghostReviewTeam(string $mode='sol'): PreparedReplyPdo
    {
        [$pdo]=ghostReviewSourceFixture($mode);
        $pdo->guard=false;
        $pdo->exec("ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40) DEFAULT NULL;
            INSERT INTO managers VALUES (4,'four','А','manager','',1,1),(5,'five','Б','manager','',1,0),
                (6,'six','В','manager','',1,1),(7,'seven','Г','manager','',0,1),
                (8,'eight','Д','manager','',1,1),(9,'nine','Е','manager','',1,1),
                (10,'ten','Ж','manager','',1,1),(11,'eleven','З','manager','',1,1),
                (12,'twelve','И','admin','',1,1),(13,'thirteen','К','admin','',1,1);
            INSERT INTO manager_projects VALUES(4,1),(5,1),(6,2),(7,1),(8,1),(9,1),(10,1),(11,1),(12,1),(13,1);
            INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,actor_id,payload_json)
                VALUES(1,101,'manager_ghost_shown','manager','1','{}')");
        $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
        if($sqlite)$pdo->exec('PRAGMA foreign_keys=ON');
        else $pdo->exec('ALTER TABLE managers MODIFY id BIGINT UNSIGNED NOT NULL');
        foreach(['123_manager_ghost_reviews','124_manager_ghost_review_team','125_manager_ghost_astra','126_manager_ghost_analyses'] as $migration){
            $sql=file_get_contents(dirname(__DIR__,2).'/migrations/'.$migration.'.sql');
            if($sqlite){
                $sql=str_replace([' CHARACTER SET ascii COLLATE ascii_bin',' UNSIGNED',') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;'],['','',');'],$sql);
                $sql=preg_replace('/^    KEY idx_.*$/m','',$sql);
            }
            $pdo->exec($sql);
            $pdo->exec($sql);
        }
        return $pdo;
    }
}

(static function():void {
    $call=static fn(int $id,string $action,array $fields=[])=>ManagerGhostReviewService::handle($id,['action'=>$action]+$fields);
    $team=[1,4,5,8];
    $save=static fn(array $ids,int $revision,int $actor=2)=>$call($actor,'save_team',['reviewer_ids'=>$ids,'team_revision'=>$revision]);
    $count=static fn()=>(int)ConversationDb::connection()->query('SELECT COUNT(*) FROM manager_ghost_reviews')->fetchColumn();
    $rosterIds=static function(array $report,bool $selectedOnly=false): array {
        $ids=array_column(array_filter($report['roster'],static fn(array $r)=>!$selectedOnly||$r['selected']),'id');
        sort($ids);
        return $ids;
    };
    $key=static fn(array $item)=>['id'=>$item['id'],'revision'=>$item['revision']];
    $accept=static fn(array $item)=>$key($item)+['verdict'=>'ok','reason'=>'none'];
    $transaction=static function(callable $run): mixed {
        $pdo=ConversationDb::connection();
        $pdo->beginTransaction();
        try {
            $result=$run($pdo);
            $pdo->commit();
            return $result;
        }finally{
            if($pdo->inTransaction())$pdo->rollBack();
        }
    };
    $astra=static fn(?array $ratings=null)=>$transaction(static fn(PDO $db)=>
        $ratings===null?ManagerGhostAstraService::counts($db):ManagerGhostAstraService::ingest($db,$ratings));
    $evidence=static fn(string $job)=>$transaction(static fn(PDO $db)=>ManagerGhostAstraService::evidence($db,$job));
    $grade=static function(string $job,string $verdict,string $reason)use($evidence): array {
        $projection=$evidence($job);
        if(!$projection)throw new RuntimeException('FAIL missing synthetic Astra evidence');
        return [...$projection,$verdict,$reason];
    };
    $filter=['filter'=>'astra_diff'];
    $jobAt=static fn(int $message=2)=>ConversationDb::connection()->query(
        'SELECT job_id FROM manager_prepared_replies WHERE latest_message_id='.$message)->fetchColumn();
    $assigned=static function(array $members)use($call): array {
        return array_values(array_filter($members,static fn(int $id)=>!empty($call($id,'queue')['items'])));
    };
    // Existing votes predate the targeted queue. Do not grant new assignments to recreate them.
    $historical=static function(array $card,int $id,array $vote,bool $participant=false): void {
        $q=ConversationDb::connection()->prepare("INSERT INTO manager_ghost_reviews
            (job_id,reviewer_id,case_revision,assigned_at,participant,verdict,reason,comment_text,improvement,reviewed_at)
            SELECT job_id,?,?,'2025-01-01 00:00:00',?,?,?,?,?,'2025-01-01 00:00:00'
            FROM manager_prepared_replies WHERE ghost_id=?");
        $q->execute([$id,$card['revision'],(int)$participant,$vote['verdict'],$vote['reason']??null,
            $vote['comment']??'',$vote['improvement']??'',$card['id']]);
        if($q->rowCount()!==1)throw new RuntimeException('FAIL historical review fixture');
    };
    // Exercise both sides of the sample boundary with intact, self-consistent synthetic replies.
    $sample=static function(string $job,bool $selected): void {
        $db=ConversationDb::connection();
        $q=$db->prepare('SELECT proposal_json FROM manager_prepared_replies WHERE job_id=?');
        $q->execute([$job]);
        $proposal=json_decode($q->fetchColumn(),true,16,JSON_THROW_ON_ERROR);
        $q->closeCursor();
        for($n=1;$n<=500;++$n){
            $proposal['draft']="Включить страховку на $n дней?";
            $json=ManagerAiDraftProposal::json($proposal);
            $hash=hash('sha256',$json);
            $ghost=ManagerPreparedReplyService::ghostId($job,$hash);
            if((hexdec(substr($ghost,0,6))%10===0)!==$selected)continue;
            $db->prepare('UPDATE manager_prepared_replies SET proposal_json=?,proposal_sha256=?,ghost_id=? WHERE job_id=?')
                ->execute([$json,$hash,$ghost,$job]);
            return;
        }
        throw new RuntimeException('FAIL synthetic sample boundary');
    };

    $bootstrap=static function(PreparedReplyPdo $pdo,array $names): bool {
        $pdo->beginTransaction();
        try {
            $initialized=ManagerGhostReviewTeam::initialize($pdo,$names);
            $pdo->commit();
            return $initialized;
        }finally{
            if($pdo->inTransaction())$pdo->rollBack();
        }
    };
    $pdo=ghostReviewTeam();
    $pdo->exec("UPDATE managers SET display_name=' FOUR ' WHERE id=12;
        UPDATE managers SET display_name=' Twelve ' WHERE id=9");
    $targets=[['role'=>'manager','name'=>'four'],['role'=>'admin','name'=>'TWELVE'],
        ['role'=>'admin','id'=>2],['role'=>'admin','name'=>' к ']];
    foreach([[0=>'four'],[1=>'twelve'],[0=>['role'=>'admin','name'=>'four']],
        [2=>['role'=>'manager','id'=>2]],[2=>['role'=>'admin','id'=>3]],[2=>['role'=>'admin','id'=>'2']]] as $invalid){
        preparedReplyCheck('cross-role login and display name collisions, duplicates and invalid typed IDs fail closed',
            !$bootstrap($pdo,array_replace($targets,$invalid))&&$call(2,'overview')['team_revision']===0);
    }
    preparedReplyCheck('explicit roles resolve a manager login and an admin login shadowed by display names',
        $bootstrap($pdo,$targets)&&$rosterIds($call(2,'overview'),true)===[2,4,12,13]&&!$count());

    $pdo=ghostReviewTeam();
    $names=[' OWNER ','Four',' б ','д'];
    foreach([['owner','four','five'],['owner','four','five','eight','nine'],['owner','four','five','б'],
        ['owner','four','five','siX'],['owner','four','five','seven'],['owner','four','five','eig']] as $invalid){
        preparedReplyCheck('initial matching needs exactly four unique active project accounts and full labels',
            !$bootstrap($pdo,$invalid)&&$call(2,'overview')['team_revision']===0&&!$call(4,'queue')['ok']);
    }
    $pdo->exec("UPDATE managers SET display_name=' Д ' WHERE id=9");
    preparedReplyCheck('ambiguous display name never selects a manager by order',
        !$bootstrap($pdo,$names)&&$call(2,'overview')['team_revision']===0&&!$call(8,'queue')['ok']);
    $pdo->exec("UPDATE managers SET display_name='Е' WHERE id=9");
    preparedReplyCheck('initial team selected by exact trimmed case-insensitive logins and display names',
        $bootstrap($pdo,$names)&&!$count());
    $auto=$call(2,'overview');
    preparedReplyCheck('ungraded suggestions remain in the archive and cannot be voted by the whole team',
        count($auto['cases'])===1&&$auto['cases'][0]['pending']===0
        &&array_sum(array_map(static fn(int $id)=>count($call($id,'queue')['items']),$team))===0
        &&!$call(5,'vote',$accept($auto['cases'][0]))['ok']&&!$count());
    preparedReplyCheck('automatic selection persisted once and grants access to retained cases',
        $auto['team_revision']===1&&$auto['team_state']==='auto'&&$rosterIds($auto,true)===$team
        &&$call(5,'queue')['ok']&&!$bootstrap($pdo,['four','five','eight','nine'])&&$call(2,'overview')===$auto);
    $manual=$save([4,5,8,9],1);
    preparedReplyCheck('admin selection supersedes initial matching permanently',
        $manual['team_state']==='manual'&&!$bootstrap($pdo,$names)&&$call(2,'overview')===$manual&&!$call(1,'queue')['ok']);
    // Legacy pending assignments are not grants. A matching one is reused only when voting.
    $prior=$manual['cases'][0];
    $legacy=$pdo->prepare("INSERT INTO manager_ghost_reviews(job_id,reviewer_id,case_revision,assigned_at)
        SELECT job_id,?,?,'2025-01-01 00:00:00' FROM manager_prepared_replies");
    foreach([1,4,5] as $actor)$legacy->execute([$actor,$actor===5?str_repeat('f',64):$prior['revision']]);
    $legacy->closeCursor();
    $pdo->exec('UPDATE managers SET is_active=0 WHERE id IN (8,9)');
    $astra([$grade($jobAt(),'major','step')]);
    preparedReplyCheck('old assignment grants no access outside the team and cannot transfer between revisions',
        !$call(1,'queue')['ok']&&!$call(1,'vote',$accept($prior))['ok']
        &&$call(5,'queue')['items']===[]&&!$call(5,'vote',$accept($prior))['ok']&&$count()===3);
    preparedReplyCheck('a matching legacy assignment can be graded once without inserting another row',
        $call(4,'queue')['items'][0]['id']===$prior['id']&&$call(4,'vote',$accept($prior))['ok']
        &&!$call(4,'vote',$accept($prior))['ok']&&$count()===3&&count($call(2,'overview')['cases'][0]['votes'])===1);

    $pdo=ghostReviewTeam();
    $initial=preparedReplySourceState($pdo);
    $report=$call(2,'overview');
    preparedReplyCheck('owner can inspect retained replies before selecting reviewers',
        $report['ok']&&$report['team_size']===0&&$report['team_revision']===0&&$report['team_state']==='pending'
        &&$report['total']===1&&count($report['cases'])===1&&$report['next_cursor']===null
        &&$report['reviewer']===false&&$report['cases'][0]['blind']===false&&$report['cases'][0]['votes']===[]&&!$count());
    $roles=array_column($report['roster'],'role','id');
    ksort($roles);
    preparedReplyCheck('roster contains seven active project managers including off-shift and three project admins',
        $rosterIds($report)===[1,2,4,5,8,9,10,11,12,13]&&$rosterIds($report,true)===[]
        &&array_keys($roles,'manager',true)===[1,4,5,8,9,10,11]&&array_keys($roles,'admin',true)===[2,12,13]
        &&array_column($report['roster'],'name','id')[5]==='Б'
        &&array_unique(array_column($report['roster'],'selected'))===[false]);
    $case=$key($report['cases'][0]);
    $major=$case+['verdict'=>'major','reason'=>'step','comment'=>'Нет ответа о страховке.','improvement'=>'Уточните даты поездки.'];
    $ok=$accept($case);
    preparedReplyCheck('without a selection even an active participant cannot read or vote',
        !$call(1,'queue')['ok']&&!$call(1,'vote',$ok)['ok']);
    preparedReplyCheck('only project admins can inspect or save the team and unselected admins cannot vote',
        !$call(4,'overview')['ok']&&!$call(3,'overview')['ok']&&!$save($team,0,4)['ok']&&!$save($team,0,3)['ok']
        &&!$call(2,'queue')['ok']&&!$call(2,'vote',$ok)['ok']&&!$call(2,'assign',$case+['reviewer_ids'=>$team])['ok']);
    foreach([[1,4,5],[1,4,5,8,9],[1,4,5,5],[1,4,5,6],[1,4,5,7],[1,4,5,3],[1,4,5,99],[1,4,5,'8']] as $invalid){
        preparedReplyCheck('selection requires exactly four distinct eligible account IDs',!$save($invalid,0)['ok']);
    }
    preparedReplyCheck('invalid saves leave the initial team unchanged',
        !$call(2,'save_team',['reviewer_ids'=>$team])['ok']&&$call(2,'overview')===$report&&!$count());
    $saved=$save($team,0);
    preparedReplyCheck('saving the team exposes the existing archive without inserting review rows',
        $saved['ok']&&$saved['team_size']===4&&$saved['team_revision']===1&&$saved['team_state']==='manual'
        &&$rosterIds($saved,true)===$team&&$saved['reviewer']===false&&$saved['cases'][0]['blind']===false
        &&$saved['cases'][0]['pending']===0&&$saved===$call(2,'overview')&&!$count());
    preparedReplyCheck('stale admin cannot overwrite a newer selection',
        !$save([1,4,5,9],0)['ok']&&$saved===$call(2,'overview'));

    $astra([$grade($jobAt(),'major','step')]);
    $roster=$assigned($team);
    $active=$call(2,'overview');
    $names=array_column($active['roster'],'name','id');
    $waiting=$active['cases'][0]['waiting'];
    sort($waiting);
    $expected=array_map(static fn(int $id)=>$names[$id],$roster);
    sort($expected);
    preparedReplyCheck('major replies require exactly two reviewers, consistent with the report, preferring non-participants',
        count($roster)===2&&!in_array(1,$roster,true)&&$waiting===$expected&&$active['cases'][0]['pending']===2);
    [$firstId,$secondId]=$roster;
    $outside=array_values(array_diff($team,$roster));
    foreach($outside as $id){
        preparedReplyCheck('an unassigned team member cannot vote with an otherwise valid revision',
            $call($id,'queue')['items']===[]&&!$call($id,'vote',$ok)['ok']&&!$count());
    }
    $pdo->beginTransaction();
    preparedReplyCheck('installed status discloses only aggregate readiness and confirms a shared revision',
        ManagerGhostReviewService::readiness($pdo)===['ready_reviewers'=>2,'distinct_next'=>1]);
    $pdo->rollBack();
    $a=$call($firstId,'queue');
    preparedReplyCheck('two assigned reviewers get the same frozen conversation, with no identity, votes or grades',
        count($a['items']??[])===1&&$a===$call($secondId,'queue')&&$a['remaining']===1
        &&!str_contains(json_encode($a),'PRIVATE')&&!array_intersect(['roster','votes','astra','selection','priority'],array_keys($a))
        &&$key($a['items'][0])===$case&&array_keys($a['items'][0])===['id','revision','draft','messages','incomplete','post']);
    foreach([2,3,6,7,9,10,11,12,13] as $id){
        preparedReplyCheck('non-member cannot read or vote even with a valid revision',!$call($id,'queue')['ok']&&!$call($id,'vote',$ok)['ok']);
    }
    foreach([['comment'=>' '],['reason'=>'none'],['reason'=>''],['reason'=>null],['reason'=>['step']],
        ['verdict'=>'nice'],['comment'=>str_repeat('я',1001)],
        ['improvement'=>'example@example.org'],['revision'=>str_repeat('1',64)]] as $invalid){
        preparedReplyCheck('invalid verdict or revision blocked',!$call($firstId,'vote',$invalid+$major)['ok']&&!$count());
    }
    preparedReplyCheck('one vote creates one row, retries leave it intact and the other reviewer stays blind',
        $call($firstId,'vote',$major)['ok']&&!$call($firstId,'vote',$ok)['ok']&&$count()===1
        &&$call($firstId,'queue')['completed']===1&&$call($firstId,'queue')['items']===[]
        &&$call($secondId,'queue')===$a&&$assigned($team)===[$secondId]);
    $changed=$save([1,9,10,11],1);
    $r=$changed['cases'][0];
    preparedReplyCheck('team change retains the prior vote and reassigns only the one outstanding place',
        $changed['team_revision']===2&&$r['pending']===1&&count($r['waiting'])===1
        &&array_column($r['votes'],'verdict')===['major']&&$count()===1&&count($assigned([1,9,10,11]))===1);
    preparedReplyCheck('replacement immediately revokes both completed and pending readers, including an open ballot',
        !$call($firstId,'queue')['ok']&&!$call($secondId,'queue')['ok']&&!$call($secondId,'vote',$ok)['ok']&&$count()===1);
    $restored=$save($team,2);
    preparedReplyCheck('returning reviewers keep their own progress and cannot vote twice',
        $restored['cases'][0]['pending']===1&&$call($firstId,'queue')['completed']===1&&$call($firstId,'queue')['items']===[]
        &&!$call($firstId,'vote',$ok)['ok']&&$call($secondId,'queue')===$a&&!$call(9,'vote',$ok)['ok']&&$count()===1);
    preparedReplyCheck('a second independent vote closes the task even when votes differ',
        $call($secondId,'vote',$ok)['ok']&&$count()===2&&$assigned($team)===[]
        &&!$call($outside[0],'vote',$ok)['ok']&&$call(2,'overview')['cases'][0]['pending']===0);
    $pdo->exec('DELETE FROM manager_ghost_astra_reviews');
    $r=$call(2,'overview')['cases'][0];
    preparedReplyCheck('without Astra a human dispute is never a model disagreement',
        array_key_exists('astra',$r)&&$r['astra']===null&&array_column($r['votes'],'agrees_astra')===[null,null]
        &&$call(2,'overview',$filter)['cases']===[]&&$astra()===['total'=>0,'shared'=>0,'differing'=>0]);
    preparedReplyCheck('owner sees comments, disagreement and correction without asking anyone else',
        $r['disputed']&&$r['pending']===0&&array_column($r['votes'],'verdict')===['major','ok']
        &&array_column($r['votes'],'reason')===['step','none']
        &&$r['votes'][0]['comment']===$major['comment']&&$r['votes'][0]['improvement']===$major['improvement']
        &&$assigned($team)===[]);
    foreach($outside as $id)$historical($case,$id,$ok,$id===1);
    $astra([$grade($jobAt(),'critical','facts')]);
    $final=$call(2,'overview')['cases'][0];
    preparedReplyCheck('four votes with participation marked and no pending tasks',
        $count()===4&&$assigned($team)===[]&&$final['disputed']&&!$final['pending']&&$final['waiting']===[]
        &&array_column($final['votes'],'participant')===[true,false,false,false]);
    preparedReplyCheck('no customer, assignment owner, read marker or event mutations',
        preparedReplySourceState($pdo)===$initial&&!$pdo->inTransaction());
    $pdo->exec("UPDATE manager_ghost_modes SET result_kind='fallback'");
    $withdrawn=$call(2,'overview');
    preparedReplyCheck('withdrawn Sol provenance removes the case and its verdicts from the report',
        $withdrawn['ok']&&$withdrawn['cases']===[]&&$withdrawn['total']===0&&$count()===4);

    $pdo=ghostReviewTeam();
    $old=$save($team,0)['cases'][0];
    $job=$pdo->query('SELECT job_id FROM manager_prepared_replies')->fetchColumn();
    preparedReplyCheck('an Astra grade alone does not count as a comparison',
        $astra([$grade($job,'minor','style')])['inserted']===1&&$astra()===['total'=>1,'shared'=>0,'differing'=>0]);
    $pdo->exec("DELETE FROM manager_projects WHERE manager_id=4; UPDATE managers SET is_active=0 WHERE id=5");
    foreach([4,5] as $actor){
        preparedReplyCheck('account and project rechecked before displaying and voting',
            !$call($actor,'queue')['ok']&&!$call($actor,'vote',$accept($old))['ok']);
    }
    $incomplete=$call(2,'overview');
    $minorPick=$assigned([1,8]);
    preparedReplyCheck('a minor reply has a single reviewer and another team member cannot self-assign',
        count($minorPick)===1&&!$call($minorPick[0]===1?8:1,'vote',$accept($old))['ok']);
    $voter=$minorPick[0];
    $alternate=$voter===1?8:1;
    preparedReplyCheck('incomplete team retains access for remaining reviewers without silently selecting replacements',
        $incomplete['team_state']==='incomplete'&&count($incomplete['cases'])===1&&!$call(9,'queue')['ok']
        &&$incomplete['cases'][0]['pending']===1&&$incomplete['cases'][0]['unavailable']===0
        &&$call($voter,'vote',$key($old)+['verdict'=>'minor','reason'=>'question','comment'=>'Уточнить вид страховки.'])['ok']
        &&$assigned([1,8])===[]);
    preparedReplyCheck('different reason codes do not turn identical verdicts into a disagreement',
        $call(2,'overview')['cases'][0]['votes'][0]['agrees_astra']===true&&$astra()===['total'=>1,'shared'=>1,'differing'=>0]);
    $pdo->exec("INSERT INTO manager_projects VALUES(4,1); UPDATE managers SET is_active=1 WHERE id=5;
        INSERT INTO conversation_sources(id,project_id,display_name,is_active,primary_group_id,fallback_mode)
            VALUES(40,1,'Закрытая группа',1,17,'none');
        INSERT INTO manager_group_members VALUES(1,17),(8,17);
        UPDATE conversations SET source_id=40");
    $updated=$call(2,'overview')['cases'][0];
    preparedReplyCheck('changed revision hides old human and Astra verdicts while the owner still sees the case',
        $updated['id']===$old['id']&&$updated['revision']!==$old['revision']&&$updated['votes']===[]&&$updated['astra']===null
        &&$count()===1&&$astra()===['total'=>0,'shared'=>0,'differing'=>0]);
    preparedReplyCheck('a stale Astra grade cannot release the changed version',$assigned($team)===[]);
    $astra([$grade($job,'major','facts')]);
    preparedReplyCheck('a changed revision does not let the same reviewer grade the job twice',
        $call($voter,'queue')['items']===[]&&!$call($voter,'vote',$accept($updated))['ok']&&$count()===1);
    preparedReplyCheck('restricted group blocks unauthorized readers and stale ballots even with project access',
        $call(4,'queue')['items']===[]&&!$call(4,'vote',$accept($updated))['ok']
        &&!$call($alternate,'vote',$accept($old))['ok']&&$call($alternate,'queue')['items'][0]['revision']===$updated['revision']
        &&$call(2,'overview')['cases'][0]['unavailable']===1);
    $pdo->exec('DELETE FROM manager_group_members WHERE manager_id='.$alternate);
    preparedReplyCheck('routing access is checked again on vote and owner access remains independent',
        !$call($alternate,'vote',$accept($updated))['ok']&&$call($alternate,'queue')['items']===[]&&count($call(2,'overview')['cases'])===1);

    $pdo=ghostReviewTeam();
    $pdo->exec("UPDATE manager_prepared_replies SET prepared_at='2024-01-01 10:00:00',expires_at='2024-01-02 10:00:00'");
    $pairOnly=static function()use($save): void {
        $save([4,5,8,9],0);
        ConversationDb::connection()->exec('UPDATE managers SET is_active=0 WHERE id IN (8,9)');
    };
    $pairOnly();
    $astra([$grade($jobAt(),'major','step')]);
    $first=$call(4,'queue')['items'][0];
    $generate=static function(int $id,int $conversation=101)use(&$pdo): array {
        // Each input has its own webhook clock. Only prepared_at is tied for pagination.
        $now=ManagerGhostTriggerLatency::now();
        $meta=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$now-1,$now-2);
        $pdo->prepare("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
            SELECT $id,$conversation,'inbound','customer','А если нужна страховка для спорта $id?',created_at,channel,? FROM messages WHERE id=2")
            ->execute([json_encode($meta,JSON_THROW_ON_ERROR)]);
        $job=ManagerAutomaticDraftService::request($conversation,$id);
        $run=ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>'clarify','draft'=>'Какие занятия запланированы?']);
        preparedReplyCheck("archive input $id completes its own primary generation",
            $run===['state'=>'ready','calls'=>1,'fallback'=>0]);
        return $run;
    };
    $run=$generate(3);
    $astra([$grade($jobAt(3),'critical','facts')]);
    preparedReplyCheck('both expired and new Sol replies appear without preallocating votes or opening the report',
        $run['state']==='ready'&&!$count()&&$call(4,'queue')['items']===[$first]&&$call(4,'queue')['remaining']===2);
    $pdo->executed=[];
    $writes=$pdo->cacheWrites;
    $pdo->guard=true;
    $queue=$call(4,'queue');
    $packets=array_filter($pdo->executed,static fn(string $sql)=>str_contains($sql,'CAST(i.packet_json AS'));
    $report=$call(2,'overview');
    $pdo->guard=false;
    preparedReplyCheck('queue and report reads leave source, team, cache and review storage untouched',
        $queue['ok']&&$report['ok']&&$report['total']===2&&$writes===$pdo->cacheWrites
        &&$pdo->sourceWriteAttempts===0&&!$count()&&!$pdo->inTransaction());
    preparedReplyCheck('only the head packet is opened and revalidated, never the follow-up just to count it',
        $queue['remaining']===2&&$queue['items']===[$first]&&count($packets)===2);
    $next=$report['cases'][0];
    preparedReplyCheck('later generation cannot be voted ahead of its predecessor',
        $next['id']!==$first['id']&&!$call(4,'vote',$accept($next))['ok']&&!$count());
    $pdo->exec("UPDATE manager_ghost_modes SET result_kind='fallback' WHERE job_id IN
        (SELECT job_id FROM manager_prepared_replies WHERE latest_message_id=2)");
    preparedReplyCheck('a withdrawn earlier result does not permanently block later valid replies',
        $call(4,'queue')['items'][0]['id']===$next['id']);
    $pdo->exec("UPDATE manager_ghost_modes SET result_kind='sol'");
    foreach([4,5] as $id){
        preparedReplyCheck('same follow-up unlocks independently after the earlier vote',
            $call($id,'vote',$accept($first))['ok']&&$call($id,'queue')['items'][0]['id']===$next['id']);
    }
    preparedReplyCheck('matching votes do not cause a dispute',!$call(2,'overview')['cases'][1]['disputed']&&$count()===2);
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
        $pdo->exec("CREATE TRIGGER reject_review AFTER INSERT ON manager_ghost_reviews
            BEGIN SELECT RAISE(FAIL,'simulate unavailable review store'); END");
        $run=$generate(4);
        preparedReplyCheck('vote outage cannot suppress a completed reply or mark an unsuccessful vote complete',
            $run['state']==='ready'&&$call(2,'overview')['total']===3&&!$call(4,'vote',$accept($next))['ok']
            &&!$pdo->inTransaction()&&$count()===2&&$call(4,'queue')['items'][0]['id']===$next['id']);
        $pdo->exec('DROP TRIGGER reject_review');
        preparedReplyCheck('retry after storage recovery advances the queue exactly once',
            $call(4,'vote',$accept($next))['ok']&&$count()===3&&$call(4,'queue')['remaining']===0);
    }

    $pdo=ghostReviewTeam();
    $pairOnly();
    $pdo->exec("INSERT INTO conversations SELECT 102,customer_id,project_key,source_id,channel,entry_channel,
        attribution_region,attribution_campaign,status,lead_stage_key,manager_id,started_at,last_message_at,
        closed_at,external_chat_id,is_test,customer_channel_id FROM conversations WHERE id=101");
    $generate(3,102);
    $generate(4);
    $astra([$grade($jobAt(),'major','step'),$grade($jobAt(3),'critical','facts'),$grade($jobAt(4),'major','step')]);
    $cards=$pdo->query('SELECT latest_message_id,ghost_id FROM manager_prepared_replies')->fetchAll(PDO::FETCH_KEY_PAIR);
    $urgent=$call(4,'queue');
    preparedReplyCheck('critical work in another conversation outranks both older and newer major replies',
        $urgent['remaining']===3&&$urgent['items'][0]['id']===$cards[3]&&$call(5,'queue')===$urgent
        &&$call(4,'vote',$accept($urgent['items'][0]))['ok']&&$call(4,'queue')['items'][0]['id']===$cards[2]
        &&$call(5,'queue')===$urgent);

    // Exercise pagination across tied timestamps using real synthetic worker receipts.
    $pdo=ghostReviewTeam();
    $save($team,0);
    $first=$call(2,'overview')['cases'][0];
    $historical($first,1,$accept($first),true);
    for($i=3;$i<=29;++$i)$generate($i);
    $pdo->exec("UPDATE manager_prepared_replies SET prepared_at='2025-01-01 00:00:00'");
    $all=$pdo->query('SELECT ghost_id FROM manager_prepared_replies ORDER BY latest_message_id DESC')->fetchAll(PDO::FETCH_COLUMN);
    $page=$call(2,'overview');
    preparedReplyCheck('archive report exposes the first 25 cases and a continuation cursor',
        $page['total']===count($all)&&count($page['cases'])===25&&is_string($page['next_cursor'])&&$page['next_cursor']!=='');
    $last=$call(2,'overview',['cursor'=>$page['next_cursor']]);
    preparedReplyCheck('paging by cursor preserves all tied cases in order, including the oldest',
        $last['total']===count($all)&&$last['next_cursor']===null
        &&array_column([...$page['cases'],...$last['cases']],'id')===$all);
    preparedReplyCheck('invalid report cursor rejected',!$call(2,'overview',['cursor'=>'invalid!'])['ok']);

    // Keep the latest agreement out of both filtered pages. Every older reply differs,
    // including the very first card, which is beyond the unfiltered first page.
    $jobs=$pdo->query('SELECT job_id FROM manager_prepared_replies ORDER BY latest_message_id DESC')->fetchAll(PDO::FETCH_COLUMN);
    // The private read-only quality lane must produce exactly the bytes verified by the importer.
    $pdo->exec('ALTER TABLE customer_channels ADD COLUMN external_chat_id VARCHAR(50) NULL');
    $quality=new MonthlyReplyQualityReadService($pdo,static fn()=>1735819200,static fn()=>str_repeat('k',32));
    $connection=str_repeat('b',32);
    $start=MonthlyReplyQualityReadService::descriptor()['lanes']['prepared']['ghost_pending']['start_cursor'];
    $readPage=static fn(string $cursor)=>$quality->inventory(2,$connection,['cursor'=>$cursor]);
    $pending=$readPage($start);
    $more=$readPage($pending['next_cursor']);
    $record=$pending['records'][0];
    $answer=$quality->context(2,$connection,['dialogue_ref'=>$record['record_ref']]);
    $packet=$quality->context(2,$connection,['dialogue_ref'=>$answer['input_ref']]);
    preparedReplyCheck('pending Ghost lane pages all candidates and the worker validates both exact private projections',
        !$more['has_more']&&$pending['returned']+$more['returned']===count($jobs)&&!isset($record['verdict'])
        &&$evidence($record['record_id'])===[$record['record_id'],$answer['content']['projection_sha256'],$packet['content']['projection_sha256']]);
    preparedReplyCheck('pending check uses the exact review projection without a vote or an import',
        ($answer['review_source_available']??false)===true
        &&$answer['generation_evidence']['result_kind']==='sol'
        &&!isset($packet['review_source_available'])&&$answer['database_writes']===0);
    $ratings=[$grade($jobs[0],'ok','none'),$grade($jobs[1],'critical','facts')];
    foreach(array_slice($jobs,2) as $job)$ratings[]=$grade($job,'major','step');
    preparedReplyCheck('Astra can grade an entire retained archive without changing human progress',
        $astra($ratings)['inserted']===count($jobs)&&$call(1,'queue')['completed']===1);
    preparedReplyCheck('completed candidates leave only the pending lane and retain their private history',
        $readPage($start)['returned']===0&&$readPage('qh.prepared.start')['returned']===25);
    foreach(array_reverse([...$page['cases'],...$last['cases']]) as $card){
        if($card['id']!==$first['id'])$historical($card,1,$accept($card),true);
    }
    $diff=$call(2,'overview',$filter);
    preparedReplyCheck('filtered archive reports the original archive size and offers another page',
        $diff['ok']&&$diff['total']===count($all)&&is_string($diff['next_cursor'])&&count($diff['cases'])===25
        &&$diff['cases'][0]['astra']['verdict']==='critical');
    $more=$call(2,'overview',$filter+['cursor'=>$diff['next_cursor']]);
    preparedReplyCheck('Astra filter includes every disagreement once across page boundaries and skips agreements',
        $more['ok']&&$more['total']===count($all)&&$more['next_cursor']===null
        &&array_column([...$diff['cases'],...$more['cases']],'id')===array_slice($all,1)
        &&$astra()===['total'=>count($all),'shared'=>count($all),'differing'=>count($all)-1]);
    preparedReplyCheck('unknown filters and foreign admins cannot query Astra disagreements',
        !$call(2,'overview',['filter'=>'unknown'])['ok']&&!$call(3,'overview',$filter)['ok']);

    $lane=MonthlyReplyQualityReadService::descriptor()['lanes']['prepared']['ghost_differences']??[];
    preparedReplyCheck('private Ghost differences are opt-in under the quality grant',
        is_string($lane['start_cursor']??null)&&$lane['required_scopes']===['quality:read']);
    $analysisLane=MonthlyReplyQualityReadService::descriptor()['lanes']['prepared']['ghost_analysis_pending']??[];
    preparedReplyCheck('pending Ghost analyses require the private quality grant',
        is_string($analysisLane['start_cursor']??null)&&$analysisLane['required_scopes']===['quality:read']);
    $analyze=static fn(array $rows)=>$transaction(static fn(PDO $db)=>ManagerGhostAnalysisService::ingest($db,$rows));
    $analysisRow=static fn(array $record,string $verdict)=>[...$evidence($record['record_id']),$record['analysis_version'],
        $verdict,'В запросе указаны даты без подтверждения обратного рейса.','Уточнить дату прилёта.'];
    $differences=static function(int $admin,?string $cursor=null)use(&$quality,$connection,$lane): array {
        return $quality->inventory($admin,$connection,['cursor'=>$cursor??$lane['start_cursor'],'limit'=>1]);
    };
    $chunk=$differences(2);
    try{
        $differences(12,$chunk['next_cursor']);
        throw new RuntimeException('FAIL shared Ghost difference cursor');
    }catch(DialogueReviewReadException $e){
        preparedReplyCheck('difference continuation belongs to the requesting administrator',$e->reason==='stale_cursor');
    }
    $collected=$batch=[];
    $picks=[$jobs[1]=>'critical',$jobs[2]=>'insufficient',$jobs[3]=>'minor'];
    while(true){
        $cursor=$chunk['next_cursor'];
        if($chunk['has_more']!==is_string($cursor)||count($chunk['records'])!==1||count($collected)>=count($jobs))
            throw new RuntimeException('FAIL inconsistent Ghost difference pagination');
        $r=$chunk['records'][0];
        $collected[]=$r['record_id'];
        if(isset($picks[$r['record_id']]))$batch[]=$analysisRow($r,$picks[$r['record_id']]);
        if($cursor===null)break;
        $chunk=$differences(2,$cursor);
    }
    $expected=array_slice($jobs,1);
    sort($expected);
    sort($collected);
    preparedReplyCheck('quality report includes every differing reply exactly once across tied pages, skipping agreement',
        $collected===$expected&&!$pdo->inTransaction());
    // Completing early records must not hide a later disagreement, even at a tied timestamp.
    $pendingStart=$analysisLane['start_cursor'];
    preparedReplyCheck('analysis sides distinguish Astra, unknown evidence and a third verdict',
        count($batch)===3&&$analyze($batch)['inserted']===3
        &&array_column(array_column(array_slice($call(2,'overview',$filter)['cases'],0,3),'analysis'),'side')
            ===['astra','insufficient','neither']);
    $missing=$remainingRows=[];
    $cursor=$pendingStart;
    for($i=0;$cursor!==null&&$i<count($jobs);$i++){
        $chunk=$differences(2,$cursor);
        $missing=[...$missing,...array_column($chunk['records'],'record_id')];
        foreach($chunk['records'] as $r)$remainingRows[]=$analysisRow($r,'major');
        $cursor=$chunk['next_cursor'];
    }
    sort($missing);
    preparedReplyCheck('pending analysis skips completed cases without dropping neighbours or returning agreements',
        $cursor===null&&$missing===array_values(array_diff($expected,array_keys($picks))));
    foreach(array_chunk($remainingRows,25) as $part){
        preparedReplyCheck('remaining analyses land exactly once',$analyze($part)['inserted']===count($part));
    }
    $done=$differences(2,$pendingStart);
    $tail=$differences(2,$done['next_cursor']);
    preparedReplyCheck('empty completed pages advance until the final page without leaking private feedback',
        $done['records']===[]&&$done['has_more']&&is_string($done['next_cursor'])
        &&$tail['records']===[]&&!$tail['has_more']&&$tail['next_cursor']===null);

    $pdo=ghostReviewTeam();
    $pairOnly();
    $astra([$grade($jobAt(),'major','step')]);
    $prior=$call(4,'queue')['items'][0];
    $generate(3);
    $astra([$grade($jobAt(3),'major','step')]);
    $pdo->exec("UPDATE manager_ghost_modes SET result_kind='fallback' WHERE job_id IN
        (SELECT job_id FROM manager_prepared_replies WHERE latest_message_id=2)");
    $later=$call(4,'queue')['items'][0];
    preparedReplyCheck('review a follow-up when its predecessor was withdrawn',$call(4,'vote',$accept($later))['ok']);
    $pdo->exec("UPDATE manager_ghost_modes SET result_kind='sol'");
    $restored=$call(2,'overview')['cases'][1];
    preparedReplyCheck('restored earlier card is unavailable for users who graded the follow-up',
        !$call(4,'vote',$accept($prior))['ok']&&$call(4,'queue')['items']===[]
        &&$restored['unavailable']===1&&count($restored['waiting'])===1);

    $pdo=ghostReviewTeam();
    $sample($jobAt(),false);
    $save($team,0);
    $astra([$grade($jobAt(),'ok','none')]);
    $miss=$call(2,'overview')['cases'][0];
    preparedReplyCheck('an ordinary ok outside the control sample is archived without any ballot',
        $miss['selection']==='skipped'&&$miss['pending']===0&&$miss['waiting']===[]
        &&$assigned($team)===[]&&!$call(4,'vote',$accept($miss))['ok']&&!$count());
    $historical($miss,1,$major,true);
    $retry=$assigned($team);
    $review=$call(2,'overview')['cases'][0];
    preparedReplyCheck('even outside the sample a single dissent opens one independent review',
        count($retry)===1&&$retry[0]!==1&&$review['selection']==='disagreement'
        &&$review['pending']===1&&count($review['waiting'])===1);
    $uncertain=['verdict'=>'insufficient'];
    preparedReplyCheck('optional feedback about missing data still protects private information',
        ($call($retry[0],'vote',$key($miss)+$uncertain+['comment'=>'example@example.org'])['error']??'')==='invalid_vote'
        &&$count()===1);
    preparedReplyCheck('missing data needs no explanation but consumes the second place',
        $call($retry[0],'vote',$key($miss)+$uncertain)['ok']&&$count()===2&&$assigned($team)===[]
        &&$call(2,'overview')['cases'][0]['astra']['insufficient']===1);

    $pdo=ghostReviewTeam();
    $save($team,0);
    $astra([$grade($jobAt(),'minor','style')]);
    $single=$assigned($team);
    $minor=$call(2,'overview')['cases'][0];
    $explanation='Недостаточно данных о запросе.';
    preparedReplyCheck('explaining missing evidence for a minor issue does not create a disagreement or more work',
        count($single)===1&&$minor['selection']==='minor'&&$minor['pending']===1
        &&$call($single[0],'vote',$key($minor)+$uncertain+['comment'=>$explanation])['ok']
        &&$call(2,'overview')['cases'][0]['votes'][0]['comment']===$explanation
        &&$assigned($team)===[]&&$call(2,'overview',$filter)['cases']===[]);

    // An invited administrator has a report independent of their own ballot.
    $pdo=ghostReviewTeam();
    $sample($jobAt(),true);
    $generate(3);
    $pdo->exec('ALTER TABLE customer_channels ADD COLUMN external_chat_id VARCHAR(50) NULL');
    $quality=new MonthlyReplyQualityReadService($pdo,null,static fn()=>str_repeat('k',32));
    $mixed=[1,2,12,13];
    $emptyReport=static fn(array $item)=>$item['blind']===false&&$item['votes']===[]&&$item['waiting']===[]&&$item['selection']==='awaiting_astra'
        &&$item['disputed']===false&&$item['unavailable']===0&&$item['pending']===0&&$item['astra']===null;
    $saved=$save($mixed,0);
    preparedReplyCheck('three administrators and one manager have team access before the first grade',
        $saved['ok']&&$saved['reviewer']===true&&$rosterIds($saved,true)===$mixed&&$saved['total']===2
        &&$emptyReport($saved['cases'][0])&&$emptyReport($saved['cases'][1])&&!$call(1,'overview')['ok']&&!$save($team,1,1)['ok']);
    $pdo->beginTransaction();
    preparedReplyCheck('no reviewer receives an ungraded case',
        ManagerGhostReviewService::readiness($pdo)===['ready_reviewers'=>0,'distinct_next'=>0]);
    $pdo->rollBack();
    $first=$saved['cases'][1];
    $jobs=$pdo->query('SELECT job_id FROM manager_prepared_replies ORDER BY latest_message_id')->fetchAll(PDO::FETCH_COLUMN);
    $match=$grade($jobs[0],'ok','none');
    $unknown=$grade($jobs[1],'insufficient','evidence');
    $invalid=[array_replace($match,[1=>str_repeat('f',64)]),array_replace($match,[2=>str_repeat('f',64)]),
        array_replace($match,[3=>'unexpected']),array_replace($match,[4=>'style']),array_replace($unknown,[4=>'context'])];
    preparedReplyCheck('Astra rejects both stale projections and invalid verdict or reason codes',
        $astra($invalid)===['inserted'=>0,'duplicates'=>0,'rejected'=>count($invalid),'conflicts'=>0]&&!$astra()['total']);
    $before=preparedReplySourceState($pdo);
    $start=gmdate('Y-m-d H:i:s');
    preparedReplyCheck('valid Astra imports are idempotent and a conflicting regrade cannot replace a result',
        $astra([$match,$unknown])===['inserted'=>2,'duplicates'=>0,'rejected'=>0,'conflicts'=>0]
        &&$astra([$match,$unknown])===['inserted'=>0,'duplicates'=>2,'rejected'=>0,'conflicts'=>0]
        &&$astra([array_replace($match,[3=>'critical',4=>'facts'])])===['inserted'=>0,'duplicates'=>0,'rejected'=>0,'conflicts'=>1]
        &&$astra()===['total'=>2,'shared'=>0,'differing'=>0]&&preparedReplySourceState($pdo)===$before&&!$count());
    $unvoted=$call(2,'overview');
    preparedReplyCheck('an invited administrator can see both Astra grades before anyone votes',
        $unvoted['reviewer']===true&&array_column($unvoted['cases'],'blind')===[false,false]
        &&array_column(array_column($unvoted['cases'],'astra'),'verdict')===['insufficient','ok']
        &&$call(2,'overview',$filter)['cases']===[]&&!$call(1,'overview',$filter)['ok']
        &&array_column($unvoted['cases'],'selection')===['skipped','sample']
        &&array_column($unvoted['cases'],'pending')===[0,1]&&!$count());
    $draw=$assigned($mixed);
    preparedReplyCheck('the control sample goes to one independent administrator before the case owner',
        count($draw)===1&&$draw[0]!==1&&$assigned($mixed)===$draw
        &&$differences(2,$pendingStart)['records']===[]);
    $queue=$call($draw[0],'queue');
    $pdo->exec('UPDATE managers SET is_active=0 WHERE id IN (2,12,13)');
    preparedReplyCheck('the owner can cover an unavailable team and sees the same blind ballot',
        $queue===$call(1,'queue')&&$key($queue['items'][0])===$key($first)&&!$count());
    foreach(['minor','major','critical'] as $verdict){
        foreach(['','  ','...','example@example.org'] as $comment){
            $bad=$key($first)+['verdict'=>$verdict,'comment'=>$comment];
            preparedReplyCheck('one choice still requires a private explanation for '.$verdict,
                ($call(1,'vote',$bad)['error']??'')==='invalid_vote'&&!$count());
        }
    }
    $correction=$key($first)+['verdict'=>'major','comment'=>$major['comment'],'improvement'=>$major['improvement']];
    preparedReplyCheck('the assigned manager can explain a correction',$call(1,'vote',$correction)['ok']&&$count()===1);
    $pdo->exec('UPDATE managers SET is_active=1 WHERE id IN (2,12,13)');
    $recheck=$assigned($mixed);
    preparedReplyCheck('one dissent on a control sample opens a single blind recheck and an immediate admin report',
        count($recheck)===1&&$recheck[0]!==1&&$call($recheck[0],'queue')===$queue
        &&$call(2,'overview',$filter)['cases'][0]['votes'][0]['comment']===$major['comment']
        &&$differences(2)['records'][0]['votes'][0]['agrees_astra']===false&&$count()===1);
    $secondId=$recheck[0];
    $others=array_values(array_diff([2,12,13],[$secondId]));
    $pending=$differences(2,$pendingStart)['records'][0];
    $beforeAnalysis=$call(2,'overview',$filter)['cases'][0];
    preparedReplyCheck('an unanswered dispute is pending for its exact feedback version',
        $pending['record_id']===$jobs[0]&&$pending['analysis_ready']===false
        &&preg_match('/\A[a-f0-9]{64}\z/D',$pending['analysis_version'])===1
        &&$pending['analysis_version']===$differences(12)['records'][0]['analysis_version']
        &&array_key_exists('analysis',$beforeAnalysis)&&$beforeAnalysis['analysis']===null);
    $row=$analysisRow($pending,'major');
    $invalid=[];
    for($i=0;$i<4;++$i)$invalid[]=array_replace($row,[$i=>str_repeat('f',64)]);
    $invalid[]=array_replace($row,[4=>'invalid']);
    foreach([5,6] as $i){
        foreach(['Телефон +7 (999) 111-22-33','Почта user@example.org','Ссылка https://example.org',' ','Тест'] as $unsafe){
            $invalid[]=array_replace($row,[$i=>$unsafe]);
        }
    }
    preparedReplyCheck('analysis rejects wrong evidence, invalid verdicts and unsafe or missing private text',
        $analyze($invalid)===['inserted'=>0,'duplicates'=>0,'rejected'=>count($invalid),'conflicts'=>0]
        &&$call(2,'overview',$filter)['cases'][0]===$beforeAnalysis);
    preparedReplyCheck('analysis imports are idempotent and reject a conflicting second judgement',
        $analyze([$row])===['inserted'=>1,'duplicates'=>0,'rejected'=>0,'conflicts'=>0]
        &&$analyze([$row])===['inserted'=>0,'duplicates'=>1,'rejected'=>0,'conflicts'=>0]
        &&$analyze([array_replace($row,[4=>'minor'])])===['inserted'=>0,'duplicates'=>0,'rejected'=>0,'conflicts'=>1]);
    $current=$call(2,'overview',$filter)['cases'][0];
    $analysis=$current['analysis'];
    $done=$differences(12)['records'][0];
    preparedReplyCheck('only administrators receive explanation and advice, the quality lane sees completion only',
        $analysis['side']==='team'&&$analysis['verdict']===$row[4]&&$analysis['explanation']===$row[5]
        &&$analysis['advice']===$row[6]&&$analysis['analyzed_at']>=$start&&$analysis['analyzed_at']<=gmdate('Y-m-d H:i:s')
        &&$done['analysis_version']===$row[3]&&$done['analysis_ready']===true&&$differences(2,$pendingStart)['records']===[]
        &&!str_contains(json_encode($done,JSON_UNESCAPED_UNICODE),$row[5])&&!isset($done['analysis'])
        &&array_replace($current,['analysis'=>null])===$beforeAnalysis&&!$call(1,'overview',$filter)['ok']
        &&$call($secondId,'queue')===$queue&&$count()===1&&preparedReplySourceState($pdo)===$before);
    preparedReplyCheck('reviewers can save a single verdict with a comment only when needed',
        $call($secondId,'vote',$key($first)+['verdict'=>'ok'])['ok']&&$count()===2);
    $after=$call(12,'overview');
    $visible=$after['cases'][1];
    $model=$visible['astra'];
    preparedReplyCheck('no invented category on a new vote and the suggested correction is retained',
        array_column($visible['votes'],'reason')===[null,'none']&&$visible['votes'][0]['improvement']===$major['improvement']);
    preparedReplyCheck('only matching human votes are compared to the exact imported model result',
        $model['model']==='gpt-6.3-astra'&&$model['verdict']==='ok'&&$model['reason']==='none'
        &&$model['graded_at']>=$start&&$model['graded_at']<=gmdate('Y-m-d H:i:s')
        &&$model['compared']===2&&$model['different']===1&&$model['insufficient']===0
        &&array_column($visible['votes'],'agrees_astra')===[false,true]);
    preparedReplyCheck('the same disagreement is visible with or without a personal vote',
        $call($others[0],'overview',$filter)['cases']===[$visible]&&$call($secondId,'overview',$filter)['cases']===[$visible]);
    $unvoted=$differences($others[0]);
    $shared=$differences($secondId);
    $card=$shared['records'][0];
    $votes=$card['votes'];
    // The second voter varies with the reply revision. Reader 12 keeps access through the stale-input test.
    $readerCard=$differences(12,$pendingStart)['records'][0];
    preparedReplyCheck('a later vote hides outdated advice and reopens only that version for analysis',
        $visible['analysis']===null&&$card['analysis_ready']===false&&$card['analysis_version']!==$row[3]
        &&$readerCard['record_id']===$card['record_id']&&$readerCard['analysis_version']===$card['analysis_version']
        &&$analyze([$row])['rejected']===1);
    preparedReplyCheck('the private admin report includes matching votes and comments without a personal vote',
        $unvoted['returned']===1&&!$unvoted['has_more']&&$unvoted['next_cursor']===null
        &&$unvoted['records'][0]['record_id']===$card['record_id']
        &&$unvoted['records'][0]['votes']===$votes&&$unvoted['records'][0]['astra']===$card['astra']);
    preparedReplyCheck('private quality returns dated, anonymous comments for the matching version only',
        $shared['returned']===1&&!$shared['has_more']&&$card['record_id']===$jobs[0]
        &&$card['astra']['verdict']==='ok'&&$card['astra']['reason']==='none'&&$card['astra']['graded_at']===$model['graded_at']
        &&array_column($votes,'verdict')===['major','ok']&&$votes[0]['comment']===$major['comment']
        &&$votes[0]['improvement']===$major['improvement']&&$votes[0]['participant']===true
        &&array_column($votes,'reason')===[null,'none']&&count(array_column($votes,'reviewed_at'))===2
        &&array_column($votes,'agrees_astra')===[false,true]
        &&!array_diff(array_keys($votes[0]+$votes[1]),['verdict','reason','comment','improvement','participant','reviewed_at','agrees_astra']));
    try{
        $quality->context(2,$connection,['dialogue_ref'=>$readerCard['record_ref']]);
        throw new RuntimeException('FAIL accepted a comparison reference issued to another administrator');
    }catch(DialogueReviewReadException $e){
        preparedReplyCheck('comparison references stay bound to the requesting administrator',$e->reason==='stale_cursor');
    }
    $answer=$quality->context(12,$connection,['dialogue_ref'=>$readerCard['record_ref']]);
    $packet=$quality->context(12,$connection,['dialogue_ref'=>$answer['input_ref']]);
    $ordinary=$quality->inventory(12,$connection,['cursor'=>'qh.prepared.start']);
    preparedReplyCheck('difference references open the same stored answer and input with no rating leakage to normal history',
        [$answer['record_id'],$answer['content']['projection_sha256'],$packet['content']['projection_sha256']]===array_slice($match,0,3)
        &&!array_intersect(['votes','astra','analysis','analysis_version','analysis_ready'],
            array_keys($answer+$packet+array_merge(...$ordinary['records'])))
        &&$count()===2&&!$pdo->inTransaction());
    preparedReplyCheck('the regular archive includes both voted and unvoted cases',
        $after['reviewer']===true&&$after['cases'][0]['blind']===false&&$visible['blind']===false&&$visible['disputed']
        &&$visible['pending']===0&&$visible['waiting']===[]&&array_column($visible['votes'],'verdict')===['major','ok']
        &&$visible['votes'][0]['comment']===$major['comment']);
    preparedReplyCheck('reading a full report cannot open a third ballot',
        $call(2,'overview')===$after&&$call(13,'overview')===$after
        &&$assigned($mixed)===[]&&!$call($others[0],'vote',$accept($first))['ok']&&$count()===2);
    preparedReplyCheck('a refreshed judgement can agree with Astra and part of the team',
        $analyze([$analysisRow($card,'ok')])['inserted']===1
        &&$call(12,'overview')['cases'][1]['analysis']['side']==='both'
        &&$differences(2,$pendingStart)['records']===[]&&$assigned($mixed)===[]);
    $historical($first,$others[0],$accept($first));
    $historical($first,$others[1],$uncertain);
    $reviewed=$call(2,'overview')['cases'][1];
    $agreements=array_column($reviewed['votes'],'agrees_astra');
    preparedReplyCheck('all prior votes remain visible and human insufficient counts separately',
        count($reviewed['votes'])===4&&$count()===4&&$assigned($mixed)===[]
        &&$reviewed['astra']['compared']===3&&$reviewed['astra']['different']===1&&$reviewed['astra']['insufficient']===1
        &&$agreements[0]===false&&count(array_keys($agreements,true,true))===2&&count(array_keys($agreements,null,true))===1);
    $second=$after['cases'][0];
    preparedReplyCheck('Astra insufficient does not permit a direct vote',
        !$call(1,'vote',$key($second)+$major)['ok']&&$count()===4);
    $historical($second,1,$major,true);
    preparedReplyCheck('prior feedback on a skipped case remains visible only in the report',
        $call(2,'overview')['cases'][0]['votes'][0]['comment']===$major['comment']&&$assigned($mixed)===[]);
    $changed=$save([1,4,12,13],1,12);
    preparedReplyCheck('saving the team returns the same full report to a selected administrator',
        $changed['reviewer']===true&&array_column($changed['cases'],'blind')===[false,false]
        &&$changed['cases'][0]['votes'][0]['comment']===$major['comment']
        &&$changed===$call(12,'overview')&&$call(12,'queue')['items']===[]);
    $former=$call(2,'overview');
    $inconclusive=$former['cases'][0];
    preparedReplyCheck('team changes preserve prior comparisons and Astra insufficient never counts as disagreement',
        $former['cases'][1]['astra']===$reviewed['astra']&&$inconclusive['astra']['verdict']==='insufficient'
        &&$inconclusive['astra']['compared']===0&&$inconclusive['astra']['different']===0
        &&array_column($inconclusive['votes'],'agrees_astra')===[null]&&$astra()===['total'=>2,'shared'=>1,'differing'=>1]
        &&$call(2,'overview',$filter)['cases']===[$former['cases'][1]]);
    $shared=$differences(2);
    preparedReplyCheck('insufficient ratings alone never create a second private disagreement',
        !$shared['has_more']&&array_column($shared['records'],'record_id')===[$jobs[0]]&&count($shared['records'][0]['votes'])===4);
    preparedReplyCheck('replaced administrator keeps only report access',
        $former['reviewer']===false&&$former['cases'][0]['blind']===false&&$former['cases'][0]['votes'][0]['comment']===$major['comment']
        &&!$call(2,'queue')['ok']&&!$call(2,'vote',$accept($second))['ok']&&$count()===5);
    $pdo->exec('UPDATE manager_projects SET project_id=2 WHERE manager_id=13');
    preparedReplyCheck('losing project access revokes both selected reviewer and administrator capabilities',
        !$call(13,'overview')['ok']&&!$save($team,2,13)['ok']&&!$call(13,'queue')['ok']
        &&!$call(13,'vote',$accept($second))['ok']&&$count()===5);
    $historical($second,12,$uncertain+['comment'=>$explanation]);
    $both=$call(12,'overview')['cases'][0];
    preparedReplyCheck('two insufficient verdicts yield no agreement, only the human one is counted',
        $both['votes'][1]['comment']===$explanation
        &&$both['astra']['insufficient']===1&&$both['astra']['compared']===0&&$both['astra']['different']===0
        &&array_column($both['votes'],'agrees_astra')===[null,null]);
    foreach([1,13] as $actor){
        foreach([null,$pendingStart] as $cursor){
            try{
                $differences($actor,$cursor);
                throw new RuntimeException('FAIL unauthorized Ghost differences');
            }catch(DialogueReviewReadException $e){
                preparedReplyCheck('a manager or revoked administrator cannot read comparisons or analysis tasks',$e->reason==='forbidden');
            }
        }
    }
    // Clear the dependent synthetic analysis before simulating a stale parent key.
    $pdo->exec('DELETE FROM manager_ghost_analyses');
    $pdo->exec("UPDATE manager_ghost_astra_reviews SET case_revision='".str_repeat('f',64)."'");
    preparedReplyCheck('a stale version cannot lend its verdict to another answer',$differences(2)['records']===[]);
    $pdo->prepare('UPDATE manager_prepared_reply_inputs SET packet_sha256=? WHERE job_id=?')
        ->execute([str_repeat('f',64),$card['record_id']]);
    try{
        $quality->context(12,$connection,['dialogue_ref'=>$answer['input_ref']]);
        throw new RuntimeException('FAIL accepted a changed Ghost input');
    }catch(DialogueReviewReadException $e){
        preparedReplyCheck('an existing comparison reference cannot follow a replaced input',$e->reason==='source_changed');
    }

    // A verified publication heading in the draft used to suppress the whole ballot.
    $pdo=ghostReviewTeam();
    $job=$jobAt();
    $packet=json_decode($pdo->query('SELECT packet_json FROM manager_prepared_reply_inputs')->fetchColumn(),true,64,JSON_THROW_ON_ERROR);
    $proposal=json_decode($pdo->query('SELECT proposal_json FROM manager_prepared_replies')->fetchColumn(),true,16,JSON_THROW_ON_ERROR);
    $setHotel=static function(string $text,array $post,string $message='',int $index=1,bool $truncated=false)use($pdo,$job,$packet,$proposal):void{
        $packet['packet']['context']['origin_posts']=['status'=>'available','current'=>$post];
        if($message!=='')$packet['packet']['context']['messages'][$index]['text']=$message;
        if($truncated)$packet['packet']['context']['messages'][$index]['text_truncated']=true;
        $input=json_encode($packet,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $pdo->prepare('UPDATE manager_prepared_reply_inputs SET packet_json=?,packet_sha256=? WHERE job_id=?')
            ->execute([$input,hash('sha256',$input),$job]);
        $proposal['draft']=$text;
        $json=ManagerAiDraftProposal::json($proposal);
        $hash=hash('sha256',$json);
        $pdo->prepare('UPDATE manager_prepared_replies SET proposal_json=?,proposal_sha256=?,ghost_id=? WHERE job_id=?')
            ->execute([$json,$hash,ManagerPreparedReplyService::ghostId($job,$hash),$job]);
    };
    $hotel='SAMPLE HOTEL';
    $post=['entry_id'=>81,'version_id'=>93,'text'=>"✈️ Туры в $hotel\nВылет из Москвы."];
    $draft="Проверю тур в $hotel. Телефон +7 999 555 44 33";
    foreach([[$draft,[]],[$draft,['version_id'=>null]+$post],[$draft,['entry_id'=>null]+$post],
        [$draft,['unavailable'=>true]+$post],["Другой отель OTHER BEACH RESORT.",$post],
        ["$draft, JOHN SMITH",$post],["Бронь на JOHN $hotel.",$post],["$hotel SMITH",$post],
        ["Тур в X$hotel.",$post],["$draft, номер 123456789",$post],["$draft, контакт @ab",$post],
        ["Проверю John $hotel.",$post],["Проверю $hotel Smith.",$post],["$draft, Иванов Иван Иванович 12.04.1988",$post],
        ["ФИО: $hotel 01.01.1900",$post],["ФИО: SAMPLE BEACH HOTEL 01.01.1900",['text'=>'SAMPLE BEACH HOTEL']+$post],
        ["Проверю $hotel.",['text'=>"X$hotel"]+$post],["Проверю $hotel.",['text'=>"$hotel-PRIVATE"]+$post],
        ["Бронь на JOHN SMITH.",['text'=>'JOHN SMITH']+$post]] as [$text,$origin]){
        $setHotel($text,$origin);
        preparedReplyCheck('unbound or unsafe draft text stays out of both Astra and the archive',
            $evidence($job)===null&&$call(2,'overview')['cases']===[]);
    }
    $setHotel($draft,$post);
    $digests=$transaction(static fn(PDO $db)=>MonthlyReplyQualityReadService::preparedDigests($db,$job));
    preparedReplyCheck('Astra accepts the exact frozen hotel draft without relaxing external redaction',
        ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($draft)===null
        &&$digests&&$astra([[$job,...$digests,'major','contact']])['inserted']===1);
    $card=$call(2,'overview')['cases'][0];
    preparedReplyCheck('the same hotel draft is redacted for review, bound to its grade and never rewritten',
        $card['draft']==='Проверю тур в [фрагмент скрыт]. Телефон [телефон скрыт]'&&$card['astra']['verdict']==='major'
        &&$card['incomplete']&&in_array('Часть ответа скрыта для защиты личных данных.',$card['gaps'],true)
        &&!preg_match('/SAMPLE|999 555/',json_encode($card))
        &&$evidence($job)===[$job,...$digests]);
    $hotel='SAMPLE BLUE BEACH RESORT';
    $draft="Проверю $hotel 5* на ваши даты.";
    $request="Хотим в $hotel.";
    foreach([[$draft,'',1],[$draft,$request,0],["Проверю $hotel 5 дней.",$request,1],
        ["Проверю $hotel на ваши даты.",$request,1],[$draft,'Хотим в OTHER BEACH RESORT.',1]] as [$text,$message,$index]){
        $setHotel($text,[],$message,$index);
        preparedReplyCheck('a star rating and the exact customer message are both required without a post',
            $evidence($job)===null);
    }
    $setHotel($draft,[],$request);
    $next=$grade($job,'major','facts');
    preparedReplyCheck('a matching starred hotel remains private and cannot inherit an older grade',
        $astra([[$job,...$digests,'major','contact'],$next])===['inserted'=>1,'duplicates'=>0,'rejected'=>1,'conflicts'=>0]
        &&($card=$call(2,'overview')['cases'][0])['draft']==='Проверю [фрагмент скрыт] 5* на ваши даты.'
        &&$card['incomplete']&&$card['astra']['reason']==='facts'&&!str_contains(json_encode($card),'SAMPLE'));

    // The full hotel phrase is available in the original customer request only.
    $compound='SAMPLE BAY RESORT & SPA';
    $draft="По $compound нужен новый расчёт на двоих с питанием AI.";
    $request="Рассчитайте отель $compound на май.";
    $setHotel($draft,[],$request);
    $pair=$transaction(static fn(PDO $db)=>MonthlyReplyQualityReadService::preparedDigests($db,$job));
    preparedReplyCheck('an explicitly requested compound hotel is reviewable with the original digests',
        $pair&&ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($draft)===null
        &&$evidence($job)===[$job,...$pair]
        &&$astra([[$job,...$pair,'ok','none']])===['inserted'=>1,'duplicates'=>0,'rejected'=>0,'conflicts'=>0]);
    $card=$call(2,'overview')['cases'][0];
    preparedReplyCheck('the full compound name is hidden and the original projection and grade stay bound',
        $card['draft']==='По [фрагмент скрыт] нужен новый расчёт на двоих с питанием AI.'
        &&$card['incomplete']&&$card['astra']['verdict']==='ok'
        &&!preg_match('/SAMPLE|RESORT|SPA/',json_encode($card))&&$evidence($job)===[$job,...$pair]);
    foreach([
        [$draft,"Хочу $compound.",1],
        [$draft,"Отель $compound.",0],
        [$draft,'Отель SAMPLE BAY RESORT & CLUB.',1],
        [$draft,"Отель $compound PLUS.",1],
        [$draft,"Отель $compound-PRIVATE.",1],
        ["По ALPHA & $compound на май.",$request,1],
        ["По $compound & ALPHA на май.",$request,1],
        ["По $compound PRIVATE на май.",$request,1],
        ["$draft JOHN SMITH",$request,1],
        ["$draft, номер 123456789",$request,1],
        ["$compound 01.01.1900",$request,1],
        ['По SAMPLE BAY & SPA на май.','Отель SAMPLE BAY & SPA.',1],
        ['По SAMPLE BAY RESORT на май.','Отель SAMPLE BAY RESORT.',1],
    ] as [$text,$message,$index]){
        $setHotel($text,[],$message,$index);
        preparedReplyCheck('unverified compound names and unsafe neighbouring details stay unavailable',
            $evidence($job)===null);
    }

    $setHotel($draft,[],$request,1,true);
    preparedReplyCheck('a truncated customer message cannot confirm a compound hotel name',$evidence($job)===null);
    $setHotel($draft,['text'=>"Туры в $compound"]+$post,$request);
    preparedReplyCheck('a previously accepted publication keeps its exact v1 masked projection',
        $call(2,'overview')['cases'][0]['draft']==='По [фрагмент скрыт] & SPA нужен новый расчёт на двоих с питанием AI.');
    $pdo=ghostReviewTeam('fallback');
    $save($team,0);
    preparedReplyCheck('fallback answers cannot produce a valid Astra import projection',
        $evidence($pdo->query('SELECT job_id FROM manager_prepared_replies')->fetchColumn())===null);
    $pdo->exec("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
        SELECT 3,101,'inbound','customer','Как убедиться, что вы не мошенники?',created_at,channel,metadata_json FROM messages WHERE id=2");
    $check=ManagerAutomaticDraftService::request(101,3);
    $run=ManagerAutomaticDraftService::run($check,true,static fn()=>['next_action'=>'check_offer','draft'=>null],static fn()=>null);
    $shown=ManagerAutomaticDraftService::suggestion(101,1,3);
    preparedReplyCheck('local advice after empty Sol check remains visible but never enters human Sol review',
        $run['state']==='ready'&&$run['fallback']===1&&!empty($shown['draft'])&&!$count()
        &&$call(2,'overview')['total']===0&&$call(4,'queue')['items']===[]);
})();

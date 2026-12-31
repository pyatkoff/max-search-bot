<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/services/ManagerGhostWatch.php';

(static function():void {
    // The automatic key belongs to the question. The job must have captured
    // the click in its original snapshot, never inherit a later click.
    $idle=['changed'=>false,'ready'=>false];
    $ready=['changed'=>false,'ready'=>true];
    $draft=static fn()=>['next_action'=>'clarify','draft'=>'Откуда вылет?'];
    foreach(['tour_like_PRIVATE','g1_1234abcd_manager_request',null] as $button){
        $pdo=preparedReplyFixture();
        $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
            ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32)");
        ProjectAccessService::initializeReadOnly();
        $click=static fn(string $text)=>$pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
            SELECT 3,101,'inbound','customer',".$pdo->quote($text).",created_at,channel,'{\"type\":\"callback\"}' FROM messages WHERE id=2");
        if($button!==null)$click($button);
        $job=ManagerAutomaticDraftService::request(101,2);
        $watch=static fn(string $cabinet,int $tip=3)=>ManagerGhostWatch::read(101,1,$tip,$cabinet);
        if($button===null){
            $run=ManagerAutomaticDraftService::run($job,true,$draft,$draft);
            $start=count($pdo->executed);
            preparedReplyCheck('an ordinary question needs no preceding-message read',
                $run['state']==='ready'&&$watch('manager2',2)===$ready&&!array_filter(array_slice($pdo->executed,$start),
                    static fn($sql)=>str_contains($sql,'JOIN messages p')));
            $click('manager_request');
            preparedReplyCheck('a later click cannot reuse a previously completed draft',
                $watch('manager2')===$idle&&$watch('manager3')===$idle&&ManagerAutomaticDraftService::suggestion(101,1,3)===null);
            continue;
        }
        preparedReplyCheck('pending click-bound Ghost does not announce a reply',
            $job!==null&&$watch('manager2')===$idle&&$watch('manager3')===$idle);
        $run=ManagerAutomaticDraftService::run($job,true,$draft,$draft);
        $reply=ManagerAutomaticDraftService::suggestion(101,1,3);
        preparedReplyCheck('canonical status binds a captured click to its distinct question',
            $run['state']==='ready'&&$reply['last_tourist_message_id']===2&&$reply['latest_message_id']===3);
        $writes=$pdo->cacheWrites;
        foreach(['manager2','manager3'] as $cabinet){
            $start=count($pdo->executed);
            preparedReplyCheck($cabinet.' wakes for a captured click without reading the full draft',
                $watch($cabinet)===$ready&&!array_filter(array_slice($pdo->executed,$start),
                    static fn($sql)=>str_contains($sql,'proposal_json')||str_contains($sql,'FROM manager_ghost_history')));
        }
        preparedReplyCheck('a click cannot authorize an outside viewer or change the job',
            ManagerGhostWatch::read(101,2,3,'manager2')===null&&ManagerGhostWatch::read(101,3,3,'manager3')===null
            &&$writes===$pdo->cacheWrites&&$pdo->sourceWriteAttempts===0);
        foreach(['restart'=>"text='g1_1234abcd_restart'",'start'=>"metadata_json='{\"type\":\"start\"}'",
            'bot'=>"metadata_json='{\"type\":\"callback\",\"is_bot\":true}'",'new request'=>"text='start_search'"] as $case=>$set){
            $pdo->mutate("UPDATE messages SET $set WHERE id=3");
            preparedReplyCheck($case.' cannot revive the previous question',
                $watch('manager2')===$idle&&$watch('manager3')===$idle&&ManagerAutomaticDraftService::suggestion(101,1,3)===null);
            $pdo->mutate("UPDATE messages SET text='$button', metadata_json='{\"type\":\"callback\"}' WHERE id=3");
        }
        $pdo->mutate("
            INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
            SELECT 4,101,'inbound','customer','',created_at,channel,'{\"type\":\"message\",\"attachments\":[{\"type\":\"video\"}]}' FROM messages WHERE id=2");
        preparedReplyCheck('a newer attachment supersedes the reply to the captured click',
            $watch('manager2')===['changed'=>true,'ready'=>false]&&$watch('manager3',4)===$idle
            &&ManagerAutomaticDraftService::suggestion(101,1,4)===null);
    }
})();

(static function():void {
    $dir=sys_get_temp_dir().'/ghost-signal-'.bin2hex(random_bytes(10));
    if(!mkdir($dir,0700))throw new RuntimeException('fixture_signal_dir');
    $previous=(new ReflectionProperty(DiagnosticLogger::class,'file'))->getValue();
    DiagnosticLogger::setFile($dir.'/structured.log');
    try{
        $pdo=preparedReplyFixture();
        $pdo->mutate('ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
            ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32)');
        ProjectAccessService::initializeReadOnly();
        $stamp=static function(int $offset=0,int $writeMs=1)use($pdo):void{
            $now=(int)floor(microtime(true)*1000)+$offset;
            $meta=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$now-1,$now-1-$writeMs);
            $pdo->mutate('UPDATE messages SET metadata_json='.$pdo->quote(json_encode($meta,JSON_THROW_ON_ERROR)).' WHERE id=2');
        };
        $stamp();
        $job=ManagerAutomaticDraftService::request(101,2);
        $originalStamp=$pdo->query('SELECT metadata_json FROM messages WHERE id=2')->fetchColumn();
        $expires=$pdo->query('SELECT expires_at FROM manager_prepared_replies')->fetchColumn();
        $idle=['changed'=>false,'ready'=>false];
        $before=preparedReplySourceState($pdo);
        $writes=$pdo->cacheWrites;
        $sql=count($pdo->executed);
        $start=hrtime(true);
        $result=ManagerGhostWatch::read(101,1,2,'manager2',true,true,static fn()=>true,true);
        $elapsed=(hrtime(true)-$start)/1000000;
        preparedReplyCheck('pending owner watch waits at most one bounded window before rechecking',
            $job!==null&&$result===$idle+['waited'=>true]&&$elapsed>=600&&$elapsed<1800);
        $queries=array_slice($pdo->executed,$sql);
        preparedReplyCheck('no database polling, transaction or business writes during the signal window',
            count(array_filter($queries,static fn($q)=>str_contains($q,'FROM manager_prepared_replies')))===2
            &&!$pdo->inTransaction()&&$pdo->cacheWrites===$writes&&$pdo->sourceWriteAttempts===0
            &&$before===preparedReplySourceState($pdo));
        $jobReads=static fn(int $start)=>count(array_filter(array_slice($pdo->executed,$start),
            static fn($sql)=>str_contains($sql,'FROM manager_prepared_replies')));
        $stamp(-4400);
        $sql=count($pdo->executed);
        $checks=0;
        $hint=ManagerGhostWatch::read(101,1,2,'manager3',true,true,static function()use(&$checks):bool{
            ++$checks;
            return true;
        },true);
        preparedReplyCheck('a late pending job gets only one checkpoint and no expired deadline hint',
            $hint===$idle+['waited'=>true]&&$checks===1&&$jobReads($sql)===3);
        // With a lost signal, a pending checkpoint must not consume
        // another full wait window before the final authorized read.
        foreach([-4600,-4760] as $offset){
            $stamp($offset);
            $sql=count($pdo->executed);
            $start=hrtime(true);
            $hint=ManagerGhostWatch::read(101,1,2,'manager2',true,true,static fn()=>true);
            preparedReplyCheck('final read before five seconds when notification is lost '.$offset,
                (hrtime(true)-$start)<500_000_000&&$jobReads($sql)<=3&&empty($hint['ready']));
        }
        $stamp(-800,400);
        $clock=ManagerAutomaticDraftDispatch::webhookMilliseconds($pdo->query('SELECT metadata_json FROM messages WHERE id=2')->fetchColumn());
        $rechecked=0;
        $sql=count($pdo->executed);
        $hint=ManagerGhostWatch::read(101,1,2,'manager3',true,true,static function()use(&$rechecked):bool{
            $rechecked=ManagerGhostTriggerLatency::now();
            return true;
        },true);
        $end=ManagerGhostTriggerLatency::now();
        $delay=$hint['probe_in_ms']??null;
        unset($hint['probe_in_ms']);
        preparedReplyCheck('the reauthorized Manager3 deadline includes the 400 ms from webhook receipt to recording',
            $hint===$idle+['waited'=>true]&&$jobReads($sql)===2&&$rechecked>0&&is_int($delay)
            &&$clock['recorded_ms']-$clock['received_ms']===400
            &&$delay>=max(0,$clock['received_ms']+4660-$end)&&$delay<=max(0,$clock['received_ms']+4660-$rechecked));
        $pdo->mutate('UPDATE messages SET metadata_json='.$pdo->quote($originalStamp).' WHERE id=2');
        preparedReplyCheck('legacy calls, passive watches, stale versions and non-owners never wait',
            ManagerGhostWatch::read(101,1,2,'manager2',true)===$idle
            &&ManagerGhostWatch::read(101,1,2,'manager3',false,true,static fn()=>true,true)===$idle
            &&ManagerGhostWatch::read(101,1,2,'manager3',true,false,static fn()=>true,true)===$idle
            &&ManagerGhostWatch::read(101,1,1,'manager2',true,true)===['changed'=>true,'ready'=>false]
            &&ManagerGhostWatch::read(101,2,2,'manager3',true,true,static fn()=>true,true)===$idle
            &&ManagerGhostWatch::read(101,3,2,'manager3',true,true)===null
            &&ManagerGhostWatch::read(101,2,2,'manager2',true,true)===null);
        $pdo->beginTransaction();
        try{preparedReplyCheck('no watch inside an open transaction',ManagerGhostWatch::read(101,1,2,'manager2',true,true)===null);}
        finally{$pdo->rollBack();}
        foreach([-9000,5000] as $shift){
            $stamp($shift);
            preparedReplyCheck('old and future server clocks cannot reserve a wait '.$shift,
                ManagerGhostWatch::read(101,1,2,'manager3',true,true)===$idle);
        }
        $pdo->mutate("UPDATE messages SET metadata_json='{}' WHERE id=2");
        preparedReplyCheck('no long watch on a bare DATETIME',ManagerGhostWatch::read(101,1,2,'manager2',true,true)===$idle);
        $pdo->mutate('UPDATE messages SET metadata_json='.$pdo->quote($originalStamp).' WHERE id=2');
        $slot=$dir.'/manager_ghost_signal_slot_0';
        $first=ManagerGhostSignal::listen(101,1);
        $second=ManagerGhostSignal::listen(102,2);
        $third=ManagerGhostSignal::listen(103,3);
        preparedReplyCheck('one outstanding wait per owner and three per host with fast fallback',
            $first&&$second&&$third&&ManagerGhostSignal::listen(104,4)===null
            &&ManagerGhostWatch::read(101,1,2,'manager2',true,true)===$idle);
        unset($second,$third);
        preparedReplyCheck('same owner cannot hold a second conversation',ManagerGhostSignal::listen(105,1)===null);
        $topic=file_get_contents($slot);
        ManagerGhostSignal::notify(102);
        preparedReplyCheck('private signal contains no transcript and ignores mismatched conversations',
            strlen($topic)===32&&(fileperms($slot)&0777)===0600&&file_get_contents($slot)===$topic);
        ManagerGhostSignal::notify(101);
        preparedReplyCheck('a signal between subscription and first check is not lost',!$first->wait());
        unset($first);
        preparedReplyCheck('subscription releases and clears the slot',file_get_contents($slot)==='');
        $owner=$dir.'/manager_ghost_signal_owner_1';
        unlink($owner);
        symlink($slot,$owner);
        try{
            preparedReplyCheck('symlink leases cannot hold or interrupt the read',
                ManagerGhostWatch::read(101,1,2,'manager3',true,true)===$idle&&file_get_contents($slot)==='');
        }finally{unlink($owner);}
        $pdo->mutate("UPDATE manager_prepared_replies SET expires_at='2000-01-01 00:00:00'");
        preparedReplyCheck('retired preparation never holds a worker',ManagerGhostWatch::read(101,1,2,'manager2',true,true)===$idle);
        $pdo->mutate('UPDATE manager_prepared_replies SET expires_at='.$pdo->quote($expires));
        $policy=['ai_preparation'=>ManagerPreparationPolicy::apply(null,['scope'=>'stop_all'])];
        $pdo->mutate('INSERT INTO manager_personal_workspace_states(manager_id,revision,state_json,updated_at) VALUES(1,1,'
            .$pdo->quote(json_encode($policy,JSON_THROW_ON_ERROR)).",'2024-01-01 10:00:00')");
        preparedReplyCheck('a manager opt-out suppresses the signal wait',ManagerGhostWatch::read(101,1,2,'manager2',true,true)===$idle);
        $pdo->mutate('DELETE FROM manager_personal_workspace_states WHERE manager_id=1');
        // The preceding waits consume most of a webhook's worker budget.
        // Bind a fresh pending job before adding its handoff acknowledgement.
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite') {
            $pdo->mutate('DELETE FROM manager_prepared_replies');
            $stamp();
            preparedReplyCheck('fresh pending input for cross-process wakeups',
                ManagerAutomaticDraftService::request(101,2)!==null);
        }
        $ack=ConversationRecordClock::stamp(['has_buttons'=>true,'ghost_handoff_ack_for'=>2]);
        $pdo->mutate("INSERT INTO messages (id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json)
            SELECT 3,101,'outbound','ai','Менеджер подключится.',created_at,channel,'{}' FROM messages WHERE id=2");
        preparedReplyCheck('ordinary bot reply is not a handoff',ManagerGhostWatch::read(101,1,3,'manager3',true,true)===$idle);
        $pdo->mutate('UPDATE messages SET metadata_json='.$pdo->quote(json_encode($ack,JSON_THROW_ON_ERROR)).' WHERE id=3');
        // Share only the disposable SQLite copy with another real PHP process.
        // Never pass MySQL credentials or allow a child to touch DB fixtures in CI.
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite')return;
        $publisher=<<<'PHP'
            define('MANAGER_PREPARED_FIXTURE_ONLY',true);
            require $argv[1].'/tests/run_manager_prepared_reply_regression.php';
            require_once $argv[1].'/services/ManagerGhostSignal.php';
            DiagnosticLogger::setFile($argv[2].'/structured.log');
            $db=new PDO('sqlite:'.$argv[2].'/shared.sqlite');
            $silent=in_array($argv[3],['missed','revoked'],true);
            echo "armed\n";fflush(STDOUT);
            $slot=$argv[2].'/manager_ghost_signal_slot_0';
            $pending=$argv[2].'/pending-'.$argv[3];
            $until=hrtime(true)+1500000000;
            do{
                clearstatcache(true,$slot);
                if(@filesize($slot)===32&&is_file($pending))break;
                if(hrtime(true)>$until)exit(4);
                usleep(1000);
            }while(true);
            usleep(80000);
            if($argv[3]==='ready'){
                (new ReflectionProperty(ConversationDb::class,'pdo'))->setValue(null,$db);
                ProjectConfig::resetForTests(['id'=>'anytour','brand'=>['name'=>'Synthetic project']]);
                ProjectAccessService::initializeReadOnly();
                $job=$db->query('SELECT job_id FROM manager_prepared_replies')->fetchColumn();
                $model=static fn()=>['next_action'=>'clarify','draft'=>'Откуда вылет?'];
                echo hrtime(true);
                $result=ManagerAutomaticDraftService::run($job,true,$model,$model);
                exit(($result['state']??null)==='ready'?0:5);
            }
            $db->exec(match($argv[3]){
                'logout','missed','revoked'=>"UPDATE manager_prepared_replies SET status='ready',ghost_id='".str_repeat('a',64)."'",
                'message'=>"INSERT INTO messages SELECT 4,101,'inbound','customer','Ещё вопрос',created_at,channel,metadata_json,NULL,NULL FROM messages WHERE id=2",
                'owner'=>"UPDATE conversations SET manager_id=2 WHERE id=101",
                'spurious','coarse','replaced','new_clock'=>"SELECT 1",
            });
            echo hrtime(true);
            if(!$silent)ManagerGhostSignal::notify(101);
            PHP;
        $connection=new ReflectionProperty(ConversationDb::class,'pdo');
        foreach(['ready'=>'manager2','message'=>'manager3','owner'=>'manager2','logout'=>'manager3','spurious'=>'manager3',
            'missed'=>'manager3','revoked'=>'manager2','coarse'=>'manager3','replaced'=>'manager3','new_clock'=>'manager3'] as $case=>$cabinet){
            $file=$dir.'/shared.sqlite';
            $pdo->mutate('VACUUM INTO '.$pdo->quote($file));
            $shared=new PDO('sqlite:'.$file);
            // Subscription precedes the first SQL read. A paused reader must
            // observe pending before the child can publish the simulated change.
            $pending=$dir.'/pending-'.$case;
            $observed=static function()use($pending):void{
                if(!is_file($pending)&&!touch($pending))throw new RuntimeException('fixture_pending_marker');
            };
            $shared->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PreparedReplyStatement::class,[WeakReference::create($pdo),$observed]]);
            $connection->setValue(null,$shared);
            try{
                $proc=proc_open([PHP_BINARY,'-r',$publisher,dirname(__DIR__,2),$dir,$case],
                    [1=>['pipe','w']],$pipes,null,[]);
                if(!is_resource($proc))throw new RuntimeException('fixture_signal_publisher');
                $checks=0;
                try{
                    // Never charge PHP/bootstrap latency against the real 700 ms hold.
                    if(fgets($pipes[1])!=="armed\n")throw new RuntimeException('fixture_signal_handshake');
                    if(in_array($case,['missed','revoked','coarse','replaced','new_clock'],true)){
                        $now=ManagerGhostTriggerLatency::now();
                        $meta=match($case){
                            'missed','revoked'=>ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message'],$now-3900,$now-4300),
                            'coarse'=>ConversationRecordClock::stamp(['type'=>'message']),
                            default=>ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message'],$now,$now),
                        };
                        $shared->exec('UPDATE messages SET metadata_json='.$shared->quote(json_encode($meta,JSON_THROW_ON_ERROR)).' WHERE id=2');
                    }
                    $sql=count($pdo->executed);
                    $hint=ManagerGhostWatch::read(101,1,3,$cabinet,true,true,static function()use(&$checks,$case,$shared):bool{
                        ++$checks;
                        if($case==='revoked')$shared->exec('UPDATE conversations SET manager_id=2 WHERE id=101');
                        if($case==='replaced')$shared->exec("UPDATE manager_prepared_replies SET context_revision='".str_repeat('f',64)."'");
                        if($case==='new_clock'){
                            $prior=ManagerAutomaticDraftDispatch::webhookMilliseconds($shared->query('SELECT metadata_json FROM messages WHERE id=2')->fetchColumn());
                            $meta=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message'],$prior['recorded_ms'],$prior['received_ms']-400);
                            $shared->exec('UPDATE messages SET metadata_json='.$shared->quote(json_encode($meta,JSON_THROW_ON_ERROR)).' WHERE id=2');
                        }
                        return $case!=='logout'&&!ConversationDb::connection()->inTransaction();
                    },$case!=='spurious');
                    $finished=hrtime(true);
                    $sent=(int)stream_get_contents($pipes[1]);
                }finally{fclose($pipes[1]);$code=proc_close($proc);}
                $expected=match($case){
                    'ready','missed'=>['changed'=>false,'ready'=>true,'waited'=>true],
                    'message'=>['changed'=>true,'ready'=>false,'waited'=>true],
                    'spurious','coarse','replaced','new_clock'=>$idle+['waited'=>true],
                    default=>null,
                };
                $lag=($finished-$sent)/1000000;
                // Assert the additional status read and authorization order, not
                // scheduler timing, when the other process intentionally stays silent.
                $verified=match($case){
                    'missed'=>$jobReads($sql)===3,
                    'revoked','coarse','replaced','new_clock'=>$jobReads($sql)===2,
                    default=>$lag<400,
                };
                $ok=$code===0&&$checks===1&&$hint===$expected&&$lag>=0&&$verified;
                if(!$ok)fwrite(STDERR,sprintf("wake case=%s child=%d checks=%d reads=%d lag_ms=%.1f expected_hint=%d\n",
                    $case,$code,$checks,$jobReads($sql),$lag,(int)($hint===$expected)));
                preparedReplyCheck('cross-process wakeup with fresh authorization '.$case.' '.$cabinet,$ok);
                if($case==='ready')preparedReplyCheck('already ready never sleeps or returns draft data',
                    ManagerGhostWatch::read(101,1,3,$cabinet,true,true)===['changed'=>false,'ready'=>true]);
            }finally{$connection->setValue(null,$pdo);unset($shared);unlink($file);}
        }
    }finally{
        DiagnosticLogger::setFile((string)$previous);
        foreach(glob($dir.'/*') as $path)unlink($path);
        rmdir($dir);
    }
})();

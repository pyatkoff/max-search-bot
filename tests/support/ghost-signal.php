<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/services/ManagerGhostWatch.php';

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
        $stamp=static function(int $offset=0)use($pdo):void{
            $now=(int)floor(microtime(true)*1000)+$offset;
            $meta=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$now-1,$now-2);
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
        $result=ManagerGhostWatch::read(101,1,2,'manager2',true,true);
        $elapsed=(hrtime(true)-$start)/1000000;
        preparedReplyCheck('pending owner watch waits at most one bounded window before rechecking',
            $job!==null&&$result===$idle+['waited'=>true]&&$elapsed>=600&&$elapsed<1800);
        $queries=array_slice($pdo->executed,$sql);
        preparedReplyCheck('no database polling, transaction or business writes during the signal window',
            count(array_filter($queries,static fn($q)=>str_contains($q,'FROM manager_prepared_replies')))===2
            &&!$pdo->inTransaction()&&$pdo->cacheWrites===$writes&&$pdo->sourceWriteAttempts===0
            &&$before===preparedReplySourceState($pdo));
        preparedReplyCheck('legacy calls, passive watches, stale versions and non-owners never wait',
            ManagerGhostWatch::read(101,1,2,'manager2',true)===$idle
            &&ManagerGhostWatch::read(101,1,2,'manager3',false,true)===$idle
            &&ManagerGhostWatch::read(101,1,1,'manager2',true,true)===['changed'=>true,'ready'=>false]
            &&ManagerGhostWatch::read(101,2,2,'manager3',true,true)===$idle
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
            $slot=$argv[2].'/manager_ghost_signal_slot_0';
            $until=hrtime(true)+1500000000;
            do{
                clearstatcache(true,$slot);
                if(@filesize($slot)===32)break;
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
                'logout'=>"UPDATE manager_prepared_replies SET status='ready',ghost_id='".str_repeat('a',64)."'",
                'message'=>"INSERT INTO messages SELECT 4,101,'inbound','customer','Ещё вопрос',created_at,channel,metadata_json,NULL,NULL FROM messages WHERE id=2",
                'owner'=>"UPDATE conversations SET manager_id=2 WHERE id=101",
                'spurious'=>"SELECT 1",
            });
            echo hrtime(true);
            ManagerGhostSignal::notify(101);
            PHP;
        $connection=new ReflectionProperty(ConversationDb::class,'pdo');
        foreach(['ready'=>'manager2','message'=>'manager3','owner'=>'manager2','logout'=>'manager3','spurious'=>'manager3'] as $case=>$cabinet){
            $file=$dir.'/shared.sqlite';
            $pdo->mutate('VACUUM INTO '.$pdo->quote($file));
            $connection->setValue(null,new PDO('sqlite:'.$file));
            try{
                $proc=proc_open([PHP_BINARY,'-r',$publisher,dirname(__DIR__,2),$dir,$case],
                    [1=>['pipe','w']],$pipes,null,[]);
                if(!is_resource($proc))throw new RuntimeException('fixture_signal_publisher');
                $checks=0;
                try{
                    $hint=ManagerGhostWatch::read(101,1,3,$cabinet,true,true,static function()use(&$checks,$case):bool{
                        ++$checks;
                        return $case!=='logout'&&!ConversationDb::connection()->inTransaction();
                    });
                    $finished=hrtime(true);
                    $sent=(int)stream_get_contents($pipes[1]);
                }finally{fclose($pipes[1]);$code=proc_close($proc);}
                $expected=match($case){
                    'ready'=>['changed'=>false,'ready'=>true,'waited'=>true],
                    'message'=>['changed'=>true,'ready'=>false,'waited'=>true],
                    'spurious'=>$idle+['waited'=>true],
                    default=>null,
                };
                $lag=($finished-$sent)/1000000;
                preparedReplyCheck('cross-process wakeup with fresh authorization '.$case.' '.$cabinet,
                    $code===0&&$checks===1&&$hint===$expected&&$lag>=0&&$lag<400);
                if($case==='ready')preparedReplyCheck('already ready never sleeps or returns draft data',
                    ManagerGhostWatch::read(101,1,3,$cabinet,true,true)===['changed'=>false,'ready'=>true]);
            }finally{$connection->setValue(null,$pdo);unlink($file);}
        }
    }finally{
        DiagnosticLogger::setFile((string)$previous);
        foreach(glob($dir.'/*') as $path)unlink($path);
        rmdir($dir);
    }
})();

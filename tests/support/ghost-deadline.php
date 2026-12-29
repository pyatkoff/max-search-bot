<?php
declare(strict_types=1);

// Use the original webhook clock, even when persistence or worker startup was slow.
(static function():void {
    $unknown='Какие исключения есть в моём договоре страхования?';
    $optional='Подберите тур в Турцию из Москвы в июне на двоих на 7 ночей';
    $fixture=static function(string $text,int $age,string $prompt='Здравствуйте!'):array {
        $pdo=preparedReplyFixture();
        $now=ManagerGhostTriggerLatency::now();
        $meta=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$now-1,$now-$age);
        $pdo->mutate("UPDATE messages SET sender_type='ai',text=".$pdo->quote($prompt)." WHERE id=1;
            UPDATE messages SET metadata_json=".$pdo->quote(json_encode($meta,JSON_THROW_ON_ERROR)).",text=".$pdo->quote($text)." WHERE id=2");
        return [$pdo,ManagerAutomaticDraftService::request(101,2),$now-$age+3500];
    };
    foreach([true,false] as $fast){
        [$pdo,$job]=$fixture($unknown,3600);
        $calls=0;
        $unexpected=static function()use(&$calls):?array{++$calls;return null;};
        $run=ManagerAutomaticDraftService::run($job,$fast,$unexpected,$unexpected);
        $mode=$pdo->query('SELECT * FROM manager_ghost_modes')->fetch();
        preparedReplyCheck('expired webhook never starts or counts a model request '.($fast?'compact':'full'),
            $run===['state'=>'failed','calls'=>0,'fallback'=>0]&&$calls===0
            &&$mode['requested_tier']==='none'&&$mode['result_kind']==='failed'
            &&ManagerAutomaticDraftService::suggestion(101,1,2)===null);
    }

    foreach(['sol','qwen'] as $phase){
        [$pdo,$job,$deadline]=$fixture($unknown,3100);
        $cancelled=false;
        $stall=static function(...$args)use(&$cancelled,$deadline):array{
            $cancel=end($args);
            while(ManagerGhostTriggerLatency::now()<=$deadline)usleep(1_000);
            $cancelled=is_callable($cancel)&&$cancel();
            return ['_error'=>'provider_timeout'];
        };
        $run=ManagerAutomaticDraftService::run($job,true,$phase==='sol'?$stall:static fn()=>null,$stall);
        preparedReplyCheck($phase.' shares the same webhook deadline and no later model starts',
            $cancelled&&$run===['state'=>'failed','calls'=>$phase==='sol'?1:2,'fallback'=>(int)($phase==='qwen')]);
    }

    // End obsolete work during transfer, before it burns the rest of the slot or starts a backup.
    foreach(['manager_reply','closed','bot_reply','unrelated'] as $case){
        [$pdo,$job]=$fixture($unknown,10);
        $stopped=null;
        $sol=static function(...$args)use($pdo,$case,&$stopped):array{
            if($case==='closed')$pdo->mutate("UPDATE conversations SET status='closed',closed_at=CURRENT_TIMESTAMP WHERE id=101");
            else{
                $role=$case==='bot_reply'?'ai':'manager';
                $cid=$case==='unrelated'?102:101;
                $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,created_at,channel)
                    SELECT 3,$cid,'outbound','$role','Ответ',created_at,channel FROM messages WHERE id=2");
            }
            $stopped=end($args)();
            return ['_error'=>'provider_timeout'];
        };
        $run=ManagerAutomaticDraftService::run($job,true,$sol,static fn()=>null,['event',ManagerGhostTriggerLatency::now()]);
        $obsolete=in_array($case,['manager_reply','closed'],true);
        preparedReplyCheck('only a closed or human-answered chat cancels the occupied slot '.$case,
            $stopped===$obsolete&&(!$obsolete||($run===['state'=>'stale','calls'=>1,'fallback'=>0]
            &&ManagerPreparedReplyService::automaticQuietRemaining($job)===null))
            &&ManagerPreparedReplyService::tryGeneration(101));
        ManagerPreparedReplyService::releaseGeneration(101);
    }

    // If the providers cannot help, only the precise adult-count turn can use the local follow-up.
    foreach(['expired','timeout','unavailable','refused','answered','no_contact','ambiguous'] as $case){
        [$pdo,$job]=$fixture($case==='ambiguous'?'2 взрослых без детей':'2 взрослых',$case==='expired'?3600:5,
            'Сколько будет взрослых туристов?');
        $before=preparedReplySourceState($pdo);
        $sol=static fn()=>match($case){
            'no_contact'=>['next_action'=>'no_contact','draft'=>null],
            'answered'=>['next_action'=>'clarify','draft'=>'Откуда планируете вылететь?'],
            'refused'=>['_error'=>'provider_refused'],
            'unavailable'=>['_error'=>'provider_unavailable'],
            default=>['_error'=>'provider_timeout'],
        };
        $run=ManagerAutomaticDraftService::run($job,true,$sol,static fn()=>null,['event',ManagerGhostTriggerLatency::now()]);
        $draft=ManagerAutomaticDraftService::suggestion(101,1,2)['draft']??null;
        $kind=$pdo->query('SELECT result_kind FROM manager_ghost_modes')->fetchColumn();
        preparedReplyCheck('bounded local advice after a technical failure '.$case,
            $before===preparedReplySourceState($pdo)&&!$pdo->sourceWriteAttempts
            &&ManagerAutomaticDraftService::run($job,true,$sol,static fn()=>null)['calls']===0
            &&match($case){
                'answered'=>$kind==='sol'&&$draft==='Откуда планируете вылететь?',
                'no_contact'=>$kind==='no_draft'&&$draft===null,
                'refused','ambiguous'=>$kind==='failed'&&$draft===null,
                default=>$kind===($case==='expired'?'local':'fallback')&&str_contains($draft??'','дети')
                    &&$run['calls']===($case==='expired'?0:1)
                    &&ManagerPreparedInputService::linked($pdo,$job)===null,
            });
    }

    // Let an admitted Standard request finish, but never start a second request on borrowed time.
    $directory=sys_get_temp_dir().'/ghost-deadline-'.bin2hex(random_bytes(10));
    if(!mkdir($directory,0700))throw new RuntimeException('fixture directory');
    DiagnosticLogger::setFile($directory.'/structured.log');
    try{
        foreach(['background','failed_background','manager2','manager3'] as $case){
            [$pdo,$job,$deadline]=$fixture($unknown,2900);
            $focused=str_starts_with($case,'manager');
            if($focused)ManagerGhostFocus::observe(101,1,$case);
            $cancelled=null;
            $sol=static function(...$args)use(&$cancelled,$deadline,$case):array{
                $cancel=end($args);
                while(ManagerGhostTriggerLatency::now()<=$deadline)usleep(1_000);
                $cancelled=$cancel();
                return $cancelled||$case==='failed_background'?['_error'=>'provider_timeout']
                    :['next_action'=>'clarify','draft'=>'Уточните, какой полис вы выбрали?'];
            };
            $run=ManagerAutomaticDraftService::run($job,true,$sol,static fn()=>null,['event',ManagerGhostTriggerLatency::now()]);
            preparedReplyCheck('only the in-flight default request can finish after the foreground budget '.$case,
                $cancelled===$focused&&$run===['state'=>$case==='background'?'ready':'failed','calls'=>1,'fallback'=>0]);
        }
    }finally{
        DiagnosticLogger::setFile('');
        foreach(glob($directory.'/*') as $path)unlink($path);
        rmdir($directory);
    }

    foreach(['expired','timeout','invalid','check_offer','prepare_selection','no_contact','reply'] as $case){
        [$pdo,$job]=$fixture($optional,$case==='expired'?3600:5);
        $sol=static fn()=>$case==='timeout'?['_error'=>'provider_timeout']:null;
        $qwen=static fn()=>match($case){
            'reply'=>['next_action'=>'clarify','draft'=>'Уточните пожелания к отелю.','rationale'=>'Пожелания неизвестны.'],
            'invalid'=>['invalid'=>true],
            default=>['next_action'=>$case,'draft'=>null,'rationale'=>'Нужна проверка.'],
        };
        $before=preparedReplySourceState($pdo);
        $held=[];
        try{
            if($case==='expired'){
                while(($slot=ManagerPreparedReplyService::tryAutomaticSlot(true,static fn()=>true))!==null)$held[]=$slot;
                preparedReplyCheck('all automatic model slots are held',count($held)===4);
            }
            $run=ManagerAutomaticDraftService::run($job,true,$sol,$qwen);
        }finally{
            foreach($held as $slot)ManagerPreparedReplyService::releaseAutomaticSlot($slot);
        }
        $draft=ManagerAutomaticDraftService::suggestion(101,1,2)['draft']??null;
        $mode=$pdo->query('SELECT * FROM manager_ghost_modes')->fetch();
        preparedReplyCheck('verified optional text respects the final provider decision '.$case,
            $run['state']==='ready'&&$run['calls']===match($case){'expired'=>0,'timeout'=>1,default=>2}
            &&$run['fallback']===(int)($case!=='expired')&&$before===preparedReplySourceState($pdo)
            &&ManagerPreparedInputService::linked($pdo,$job)===null
            &&$mode['result_kind']===match($case){'expired'=>'local','no_contact'=>'no_draft',default=>'fallback'}
            &&match($case){
                'reply'=>$draft==='Уточните пожелания к отелю.',
                'no_contact'=>$draft===null,
                default=>str_contains($draft??'','вылет')&&str_contains($draft,'отеле')&&!str_contains($draft,'бюджет'),
            });
    }

    // A silent loopback peer tests the actual wait, independent of the cancel callback.
    if(function_exists('curl_multi_init')){
        $listener=stream_socket_server('tcp://127.0.0.1:0');
        $handle=curl_init('http://'.stream_socket_get_name($listener,false).'/synthetic');
        try{
            curl_setopt_array($handle,[CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,
                CURLOPT_POSTFIELDS=>'test',CURLOPT_TIMEOUT_MS=>1200]);
            $start=ManagerGhostTriggerLatency::now();
            $error=(new ReflectionMethod(ManagerDraftClient::class,'automaticTransfer'))->invoke(
                null,$handle,static fn()=>false,[],4,$start+120);
            preparedReplyCheck('Sol multi transfer stops at the remaining budget',
                $error===CURLE_OPERATION_TIMEDOUT&&ManagerGhostTriggerLatency::now()-$start<900);
        }finally{
            curl_close($handle);
            fclose($listener);
        }
    }

    // Test the SSH exchange deadline using only a local synthetic PHP process.
    $exchange=new ReflectionMethod(ManagerQwenSshTransport::class,'exchange');
    $child=[PHP_BINARY,'-n','-r','stream_get_contents(STDIN); usleep(650000); echo "late";'];
    $start=ManagerGhostTriggerLatency::now();
    $late=$exchange->invoke(null,$child,"test\n",25000,null,$start+120);
    preparedReplyCheck('Qwen exchange gets only the residual webhook budget',
        $late===null&&ManagerGhostTriggerLatency::now()-$start<600);
})();

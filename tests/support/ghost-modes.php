<?php
declare(strict_types=1);

// A change of focus is never another generation trigger.
(static function():void {
    $directory=sys_get_temp_dir().'/ghost-modes-'.bin2hex(random_bytes(10));
    if(!mkdir($directory,0700))throw new RuntimeException('fixture directory');
    DiagnosticLogger::setFile($directory.'/structured.log');
    try{
        foreach(['background','manager2','manager3','other_owner','other_chat','expired','waiting','local','fallback','no_contact'] as $case){
            $pdo=preparedReplyFixture($case==='manager3'?'max':'telegram');
            $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
                ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32)");
            $stamp=ManagerGhostTriggerLatency::now();
            $meta=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$stamp-1,$stamp-2);
            $text=match($case){
                'local'=>'Что значит HB?',
                'no_contact'=>'Больше не пишите мне.',
                default=>'Какая страховка нужна для поездки с ребёнком 8 лет?'
            };
            $pdo->mutate('UPDATE messages SET text='.$pdo->quote($text).',metadata_json='.$pdo->quote(json_encode($meta,JSON_THROW_ON_ERROR)).' WHERE id=2');
            if($case==='waiting')$pdo->mutate("UPDATE conversations SET manager_id=NULL,status='waiting_manager'");
            $job=ManagerAutomaticDraftService::request(101,2);
            $cabinet=$case==='manager3'?'manager3':'manager2';
            $focused=in_array($case,['manager2','manager3','fallback','local','no_contact'],true);
            if($case!=='background')ManagerGhostFocus::observe($case==='other_chat'?102:101,$case==='other_owner'?2:1,$cabinet,
                ManagerGhostTriggerLatency::now()-($case==='expired'?5000:0));
            $calls=0;
            $sol=static function(string $instructions,array $context,array $images,bool $fast,?callable $cancel)use(&$calls,$case){
                ++$calls;
                if(!$fast||!$cancel||!isset($context['ghost_trip_state']))return null;
                if($case==='fallback')return ['_error'=>'provider_timeout'];
                return ['draft'=>'Какой вид страховки вас интересует?','next_action'=>'clarify'];
            };
            $backup=static fn()=>['draft'=>'Что нужно включить в страховку?','next_action'=>'clarify','rationale'=>'Неизвестны условия.'];
            $run=ManagerAutomaticDraftService::run($job,true,$sol,$backup);
            $mode=$pdo->query('SELECT * FROM manager_ghost_modes')->fetch();
            $without=in_array($case,['local','no_contact'],true);
            $kind=match($case){'local','fallback','no_contact'=>$case==='no_contact'?'no_draft':$case,default=>'sol'};
            preparedReplyCheck('Ghost mode and single decision '.$case,
                $run['state']==='ready'&&$calls===($without?0:1)&&$mode&&$mode['job_id']===$job
                &&$mode['requested_tier']===($without?'none':($focused?'fast':'default'))
                &&$mode['focus_cabinet']===($focused?$cabinet:null)&&$mode['served_tier']===null
                &&$mode['output_tokens']===null&&$mode['result_kind']===$kind&&(int)$mode['decided_ms']>=$stamp);
            ManagerGhostFocus::observe(101,1,'manager3');
            $second=ManagerAutomaticDraftService::run($job,true,$sol,$backup);
            preparedReplyCheck('focus change cannot repeat a call or reattribute a job '.$case,
                $second['state']==='skipped'&&$calls===($without?0:1)
                &&$pdo->query('SELECT * FROM manager_ghost_modes')->fetchAll()===[$mode]);
            foreach(glob($directory.'/*') as $path)unlink($path);
        }
    }finally{
        DiagnosticLogger::setFile('');
        foreach(glob($directory.'/*') as $path)unlink($path);
        rmdir($directory);
    }
})();

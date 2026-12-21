<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/services/Manager3ConversationSnapshot.php';

// A change of focus is never another generation trigger.
(static function():void {
    $directory=sys_get_temp_dir().'/ghost-modes-'.bin2hex(random_bytes(10));
    if(!mkdir($directory,0700))throw new RuntimeException('fixture directory');
    DiagnosticLogger::setFile($directory.'/structured.log');
    try{
        foreach(['background','manager2','manager3','other_owner','other_chat','expired','waiting','local','fallback','no_contact',
            'late_local','late_without_local'] as $case){
            $pdo=preparedReplyFixture($case==='manager3'?'max':'telegram');
            $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
                ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32)");
            $stamp=ManagerGhostTriggerLatency::now();
            // A late worker can encounter a newly recorded input with an older webhook receipt.
            $received=$stamp-(str_starts_with($case,'late_')?3600:2);
            $meta=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$stamp-1,$received);
            $text=match($case){
                'local'=>'Что значит HB?',
                'late_local'=>'Подберите тур в Турцию на двоих, бюджет 200000 рублей.',
                'no_contact'=>'Больше не пишите мне.',
                'late_without_local'=>'Какие исключения есть в моём договоре страхования?',
                default=>'Какая страховка нужна для поездки с ребёнком 8 лет?'
            };
            $pdo->mutate('UPDATE messages SET text='.$pdo->quote($text).',metadata_json='.$pdo->quote(json_encode($meta,JSON_THROW_ON_ERROR)).' WHERE id=2');
            if($case==='waiting')$pdo->mutate("UPDATE conversations SET manager_id=NULL,status='waiting_manager'");
            $job=ManagerAutomaticDraftService::request(101,2);
            $cabinet=$case==='manager3'?'manager3':'manager2';
            $focused=in_array($case,['manager2','manager3','fallback','local','no_contact','late_local','late_without_local'],true);
            if($case!=='background')ManagerGhostFocus::observe($case==='other_chat'?102:101,$case==='other_owner'?2:1,$cabinet,
                ManagerGhostTriggerLatency::now()-($case==='expired'?5000:0));
            $calls=0;
            $sol=static function(string $instructions,array $context,array $images,bool $fast,?callable $cancel)use(&$calls,$case){
                ++$calls;
                if(!$fast||!$cancel||!isset($context['ghost_trip_state']))return null;
                if($case==='fallback'||$case==='late_local')return ['_error'=>'provider_timeout'];
                return ['draft'=>'Какой вид страховки вас интересует?','next_action'=>'clarify'];
            };
            $backup=static fn()=>['draft'=>'Что нужно включить в страховку?','next_action'=>'clarify','rationale'=>'Неизвестны условия.'];
            $trigger=null;
            if(str_starts_with($case,'late_')){
                $pdo->mutate('CREATE TABLE manager_ghost_sol_metrics (
                    job_id CHAR(64) PRIMARY KEY,request_started_ms BIGINT,recorded_ms BIGINT,webhook_ms BIGINT,
                    ready_observed_ms BIGINT,ttfb_ms INTEGER,total_ms INTEGER,input_tokens INTEGER,cached_tokens INTEGER,
                    fallback_attempted INTEGER NOT NULL)');
                $pdo->mutate('CREATE TABLE manager_ghost_trigger_latency (
                    incoming_message_id BIGINT,trigger_source VARCHAR(5),trigger_attempt_ms BIGINT,worker_enter_ms BIGINT,
                    saved_ms BIGINT,series_end_ms BIGINT,queue_lane VARCHAR(7),claimed_ms BIGINT,sol_request_ms BIGINT,
                    ready_ms BIGINT,has_draft INTEGER,job_id CHAR(64) UNIQUE,stop_stage VARCHAR(24),
                    job_lookup_started_ms BIGINT,job_lookup_finished_ms BIGINT,
                    PRIMARY KEY(incoming_message_id,trigger_source,trigger_attempt_ms))');
                ManagerGhostTriggerLatency::attempt(2,'event',$stamp,saved:$stamp-1,lane:'mine');
                $trigger=['event',$stamp];
            }
            $run=ManagerAutomaticDraftService::run($job,true,$sol,$backup,$trigger);
            $mode=$pdo->query('SELECT * FROM manager_ghost_modes')->fetch();
            $without=in_array($case,['local','late_local','late_without_local','no_contact'],true);
            $kind=match($case){'local','late_local'=>'local','late_without_local'=>'failed','fallback'=>'fallback','no_contact'=>'no_draft',default=>'sol'};
            preparedReplyCheck('Ghost mode and single decision '.$case,
                $run['state']===($case==='late_without_local'?'failed':'ready')&&$calls===($without?0:1)&&$mode&&$mode['job_id']===$job
                &&$mode['requested_tier']===($without?'none':($focused?'fast':'default'))
                &&$mode['focus_cabinet']===($focused?$cabinet:null)&&$mode['served_tier']===null
                &&$mode['output_tokens']===null&&$mode['result_kind']===$kind&&(int)$mode['decided_ms']>=$stamp);
            if($case==='late_local'){
                $trace=$pdo->query('SELECT * FROM manager_ghost_trigger_latency')->fetch();
                $m2=ManagerAutomaticDraftService::suggestion(101,1,2);
                $m3=Manager3ConversationSnapshot::read(101,static fn():int=>1)['ghost_audit']??null;
                preparedReplyCheck('expired webhook budget uses one verified text without a model receipt or fallback',
                    $run['calls']===0&&$run['fallback']===0&&($m2['draft']??null)==='Из какого города планируете вылет?'
                    &&$m2['draft']===($m3['draft']??null)&&$m2['ghost_id']===$m3['ghost_id']
                    &&$trace&&$trace['job_id']===$job&&$trace['sol_request_ms']===null&&(int)$trace['has_draft']===1
                    &&(int)$trace['claimed_ms']>=$stamp&&(int)$trace['ready_ms']>=(int)$trace['claimed_ms']
                    &&(int)$pdo->query('SELECT COUNT(*) FROM manager_ghost_sol_metrics')->fetchColumn()===0
                    &&(int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_reply_input_links')->fetchColumn()===0);
            }elseif($case==='late_without_local'){
                $trace=$pdo->query('SELECT * FROM manager_ghost_trigger_latency')->fetch();
                preparedReplyCheck('expired worker records the reason without inventing a model decision',
                    $trace&&$trace['job_id']===$job&&$trace['stop_stage']==='model_deadline_exceeded'
                    &&$trace['sol_request_ms']===null&&$trace['has_draft']===null&&$trace['ready_ms']===null
                    &&(int)$pdo->query('SELECT COUNT(*) FROM manager_ghost_sol_metrics')->fetchColumn()===0);
            }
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

<?php

declare(strict_types=1);

require_once __DIR__.'/ManagerPreparedReplyService.php';
require_once __DIR__.'/ManagerAutomaticDraftDispatch.php';
require_once __DIR__.'/ManagerGhostTripState.php';
require_once __DIR__.'/ManagerGhostQuickReply.php';
require_once __DIR__.'/ManagerGhostFocus.php';
require_once __DIR__.'/ManagerQwenShadowService.php';
require_once __DIR__.'/ManagerQwenSshTransport.php';

/** AnyTour draft worker. No customer delivery, request text in process arguments, or logging. */
final class ManagerAutomaticDraftService
{
    // Both deployed readers require a UTC DATETIME. Its upper bound means no time-based expiry.
    public const UNTIL_NEXT_INPUT = '9999-12-31 23:59:59';
    // Admission and foreground work leave time for persistence and the authorized read.
    private const MODEL_BUDGET_MS = 3500;
    // Keep checking through the last 600 ms. Sleeping straight to expiry forfeits
    // an available slot even though a live Standard request could still finish.
    private const SLOT_RETRY_MS = [150,150,150,250,300,400,500,300,300,300,300,300,300];

    /** Use the owner and canonical preparation snapshot, never a webhook or browser supplied role. */
    public static function request(int $conversationId, int $expectedTouristId = 0): ?string
    {
        $pdo=ConversationDb::connection();
        if($pdo->inTransaction()||ProjectConfig::projectId()!=='anytour'||$conversationId<1)return null;
        $q=$pdo->prepare("SELECT COALESCE(manager_id,0) FROM conversations WHERE id=? AND project_key='anytour' AND is_test=0
            AND ((status='manager' AND manager_id>0) OR (status IN ('waiting_manager','ai') AND manager_id IS NULL))");
        $q->execute([$conversationId]);
        $owner=$q->fetchColumn();
        if($owner===false)return null;
        $owner=(int)$owner;
        $enqueue=static fn(int $owner)=>ManagerPreparedReplyService::enqueue([[
            'conversation_id'=>$conversationId,'manager_id'=>$owner,'project_key'=>'anytour',
            'tourist_message_id'=>$expectedTouristId>0?$expectedTouristId:null,
        ]],automatic:true,captureCurrent:true);
        $queued=$enqueue($owner);
        if($owner===0&&$expectedTouristId>0&&!empty($queued['ok'])&&!empty($queued['skipped'])){
            // A manager can take the unassigned chat between the owner read
            // and admission. Revalidate this exact input once for the new owner.
            $q->execute([$conversationId]);
            $taken=(int)$q->fetchColumn();
            if($taken>0)$queued=$enqueue($taken);
        }
        return $queued['job_ids'][0]??null;
    }

    public static function requestFromOpen(int $cid, int $owner, array $snapshot): array
    {
        $ready=ManagerPreparedReplyService::prepared($cid,$owner,$snapshot,true);
        if(!empty($ready['prepared'])||self::suggestion($cid,$owner,(int)($snapshot['latest_message_id']??0))!==null)
            return ['ok'=>true,'preparation_state'=>'ready'];
        $job=self::request($cid);
        if($job===null)return ['ok'=>true,'preparation_state'=>'unavailable'];

        $q=ConversationDb::connection()->prepare("SELECT 1 FROM manager_prepared_replies WHERE job_id=?
            AND status='pending' AND worker_started_at IS NULL AND expires_at>?");
        $q->execute([$job,gmdate('Y-m-d H:i:s')]);
        if($q->fetchColumn())ManagerAutomaticDraftDispatch::dispatch($cid);
        return ['ok'=>true,'preparation_state'=>ManagerPreparedReplyService::automaticCurrent($job)?'pending':'unavailable'];
    }

    public static function run(string $jobId, bool $fast, ?callable $sol=null, ?callable $qwen=null, ?array $trigger=null,
        ?callable $dispatch=null): array
    {
        return ManagerGhostHistory::duringGeneration(static fn():array=>
            self::generate($jobId,$fast,$sol,$qwen,$trigger,$dispatch));
    }

    private static function generate(string $jobId,bool $fast,?callable $sol,?callable $qwen,?array $trigger,?callable $dispatch): array
    {
        $runnerEntered=ManagerGhostTriggerLatency::now();
        $started=hrtime(true);
        // A backwards wall-clock adjustment cannot grant a second inference budget.
        $now=static fn():int=>max(ManagerGhostTriggerLatency::now(),$runnerEntered+intdiv(hrtime(true)-$started,1_000_000));
        $calls=0;
        $fallback=0;
        $state='skipped';
        $lease=self::acquireAutomaticLease($jobId,$trigger,$runnerEntered,$now);
        if($lease===null){
            return compact('state','calls','fallback');
        }
        [$gate,$slot,$deadline]=$lease;
        $lastDeadline=$deadline;
        $expired=static fn():bool=>$slot===null||($deadline!==null&&$now()>=$deadline);
        [$source,$attempt]=$trigger??[null,null];
        $cid=$gate['conversation'];
        $requestAt=$readyAt=$completedAt=null;
        $decidedAt=$focus=null;
        $timing=[];
        $claimed=false;
        $stop=null;
        try {
            $claimed=ManagerPreparedReplyService::claimAutomatic($jobId);
            if(!$claimed){$stop='claim_not_acquired';return compact('state','calls','fallback');}
            if($trigger!==null)ManagerGhostTriggerLatency::claimed($jobId,$gate,$source,$attempt,ManagerGhostTriggerLatency::now());
            $packet=ManagerPreparedReplyService::context($jobId,automatic:true,fast:$fast,deadlineMs:$deadline);
            if(empty($packet['ok'])){
                $state=$packet['error']==='stale_context'?'stale':'failed';
                if($state==='failed')$stop='context_failed';
                return compact('state','calls','fallback');
            }

            // One routing decision for this input. A later tab change cannot restart inference.
            $focus=$fast?ManagerGhostFocus::cabinet($cid,$gate['owner']):null;
            $decidedAt=ManagerGhostTriggerLatency::now();
            $proposal=$packet['preflight'];
            $evidence=null;
            if($proposal===null){
                $context=$packet['context'];
                $images=$packet['image_inputs'];
                $candidate=$result=null;
                $superseded=false;
                $cancel=$fast?self::watchInput($cid,$gate['message'],$superseded):null;
                if($deadline!==null){
                    $watch=$cancel;
                    $cancel=static fn():bool=>$expired()||($watch!==null&&$watch());
                }
                if(self::explicitStop($context)){
                    $result=['next_action'=>'no_contact','draft'=>null];
                    $proposal=self::projectCompact($result,$context,false);
                }else{
                    // This instruction follows the new input stamp only. Do not replay older decisions.
                    if($gate['immediate']){
                        $enriched=ManagerGhostTripState::enrich(ConversationDb::connection(),$packet,$gate['message']);
                        if($fast){
                            $packet=$enriched;
                            $context=$packet['context'];
                        }
                        try{
                            $candidate=ManagerGhostQuickReply::candidate($enriched['context'],$gate['message'],imageCount:count($images));
                            if($fast&&!empty($candidate['immediate']))$proposal=$candidate['proposal'];
                        }catch(Throwable $ignored){/* Optional local answer must never block generation. */}
                    }
                    if($proposal===null&&!$expired()){
                        // Only an admitted, live Standard call may finish on the longer clock.
                        // Do not reopen admission or grant extra time to a second provider.
                        $solCancel=$cancel;
                        if($fast&&$focus===null&&$source==='event'&&$deadline!==null
                            &&$gate['clock']!==null&&$gate['clock']['recorded_ms']<=$attempt&&$attempt<=$runnerEntered){
                            $lastDeadline=$gate['clock']['received_ms']+ManagerDraftClient::AUTOMATIC_TIMEOUT_SECONDS*1000;
                            $solCancel=static fn():bool=>$now()>=$lastDeadline||($watch!==null&&$watch());
                        }
                        $sol ??= static function(string $instructions,array $context,array $images,bool $fast,?callable $cancel)use(&$timing,$lastDeadline,$focus): array {
                            return ManagerDraftClient::requestAutomatic($instructions,$context,$images,$fast,
                                static function(array $metadata) use (&$timing):void{$timing+=$metadata;},$lastDeadline,$cancel,foreground:$focus!==null);
                        };
                        ++$calls;
                        $requestAt=(int)(microtime(true)*1000);
                        $result=self::invoke($sol,[$packet['instructions'],$context,$images,$fast,$solCancel]);
                        if($superseded){
                            $state='stale';
                            return compact('state','calls','fallback');
                        }
                        $proposal=$fast?self::projectCompact($result,$context,false):$result;
                    }
                }
                $valid=self::valid($proposal,$context);
                $quick=$candidate['proposal']??$candidate['after_empty']??null;
                $holding=$valid&&$gate['immediate']&&self::holdingReply($proposal,$candidate);
                if($holding)$valid=false;
                $transportError=in_array($result['_error']??null,['provider_timeout','provider_unavailable'],true);
                if($quick===null&&$gate['immediate']&&!$valid&&!$images&&empty($context['history_incomplete'])){
                    // A verified adult count can support one clarification on technical failure.
                    // Never infer an offer decision from a timeout, refusal or malformed response.
                    $technicalFailure=$fast&&($transportError||($calls===0&&$expired()));
                    try{
                        $quick=ManagerGhostQuickReply::afterEmptyCheck($context,$gate['message'],
                            safetyOnly:true,allowChildQuestion:$technicalFailure);
                    }catch(Throwable $ignored){/* Optional advice cannot prevent the backup. */}
                }
                if(!$valid&&!$expired()&&!($quick!==null&&($transportError||$holding))){
                    // A more recent input needs its own job, never another inference for stale work.
                    if(!ManagerPreparedReplyService::automaticCurrent($jobId)){
                        $state='stale';
                        return compact('state','calls','fallback');
                    }
                    if(!$expired()){
                        $qwen??=static fn($context,$images,$cancel)=>self::qwen($context,$images,$cancel,$deadline);
                        $lastDeadline=$deadline;
                        ++$calls;
                        ++$fallback;
                        $result=self::invoke($qwen,[$context,$images,$cancel]);
                        if($superseded){
                            $state='stale';
                            return compact('state','calls','fallback');
                        }
                        $proposal=self::projectCompact($result,$context,true);
                        $valid=self::valid($proposal,$context)&&(!$gate['immediate']||!self::holdingReply($proposal,$candidate));
                    }
                }
                // A verified local answer survives the deadline and a failed backup.
                // An explicit no_contact or usable reply from either provider always wins.
                $emptyAnswer=$valid&&!$proposal['should_draft']&&in_array($proposal['next_action'],['prepare_selection','check_offer'],true);
                if($emptyAnswer&&$fast&&$gate['immediate']&&$proposal['next_action']==='prepare_selection'){
                    $quick=$candidate['after_selection']??$quick;
                }
                if($emptyAnswer&&$fast&&$gate['immediate']&&!isset($candidate['proposal'])&&$proposal['next_action']==='check_offer'){
                    $quick=ManagerGhostQuickReply::afterEmptyCheck($context,$gate['message'],imageCount:count($images))??$quick;
                }
                if($quick!==null&&($emptyAnswer||!$valid)){
                    if($emptyAnswer)$quick['next_action']=$proposal['next_action'];
                    $proposal=$quick;
                    if($calls>0)$fallback=1;
                }elseif($valid&&$fast&&$gate['immediate']&&$calls>0
                    &&($adjusted=self::adjustedReply($context,$gate['message'],$proposal,count($images)))!==null){
                    $proposal=$adjusted;
                    $fallback=1;
                }elseif($valid&&$calls===1){
                    unset($packet['image_inputs'],$packet['preflight']);
                    if($fast)$packet['instructions'].=ManagerDraftClient::AUTOMATIC_FAST_SUFFIX;
                    $evidence=ManagerPreparedInputEvidence::capture($packet,$images);
                }
                if(!self::valid($proposal,$context)||($gate['immediate']&&self::holdingReply($proposal))){
                    $state='failed';
                    $stop=match(true){
                        $slot===null||($lastDeadline!==null&&$now()>=$lastDeadline)=>'model_deadline_exceeded',
                        in_array($result['_error']??null,ManagerGhostTriggerLatency::PROVIDER_ERRORS,true)=>$result['_error'],
                        default=>'proposal_invalid',
                    };
                    return compact('state','calls','fallback');
                }
            }

            $result=ManagerPreparedReplyService::complete(
                $jobId,$packet['revision'],$proposal,automatic:true,automaticEvidence:$evidence
            );
            $state=!empty($result['ok'])?'ready':(($result['error']??null)==='stale_context'?'stale':'failed');
            if($state==='failed')$stop='completion_failed';
            if($state==='ready'){
                $completedAt=ManagerGhostTriggerLatency::now();
                if(!empty($proposal['should_draft']))$readyAt=$completedAt;
            }
            return compact('state','calls','fallback');
        } finally {
            try {
                if($claimed&&$state!=='ready')ManagerPreparedReplyService::retireAutomatic($jobId);
            } finally {
                try {if($slot!==null)ManagerPreparedReplyService::releaseAutomaticSlot($slot);}
                finally {ManagerPreparedReplyService::releaseGeneration($cid);}
            }
            if($stop!==null&&$trigger!==null)ManagerGhostTriggerLatency::decision($gate['message'],$source,$attempt,$stop);
            if($claimed&&$trigger!==null)ManagerGhostTriggerLatency::outcome($jobId,$requestAt,$completedAt,$readyAt!==null);
            if($requestAt!==null)self::recordMetrics($jobId,$requestAt,$readyAt,$gate['clock'],$timing,$fallback);
            if($claimed){
                $kind=match(true){
                    $state!=='ready'=>$state==='stale'?'stale':'failed',
                    $readyAt===null=>'no_draft',
                    $fallback>0=>'fallback',
                    $requestAt===null=>'local',
                    default=>'sol',
                };
                self::recordMode($jobId,$decidedAt??ManagerGhostTriggerLatency::now(),$focus,$requestAt!==null,$kind,$timing);
            }
            if($claimed&&in_array($state,['stale','failed'],true)){
                try {self::resumeNewerInput($cid,$gate['message'],$dispatch??ManagerAutomaticDraftDispatch::dispatch(...));}
                catch(Throwable $ignored){/* The minute tick is the fallback. */}
            }
        }
    }

    /** A newer webhook may have exhausted its retries while we held the conversation lock. */
    private static function resumeNewerInput(int $cid,int $finishedInput,callable $dispatch): void
    {
        $next=ManagerPreparationEligibility::source(ConversationDb::connection(),$cid);
        if($next===null||$next['id']<=$finishedInput)return;
        // Keep the latest eligible job queued even if the detached launch fails.
        $job=self::request($cid,$next['id']);
        if($job!==null&&ManagerPreparedReplyService::automaticQuietRemaining($job)!==null)
            $dispatch($cid,$next['id']);
    }

    private static function acquireAutomaticLease(string $jobId, ?array $trigger, int $runnerEntered, Closure $now): ?array
    {
        [$source,$attempt]=$trigger??[null,null];
        $retryDelays=$source==='event'?[100_000,250_000,500_000]:[];
        $waitStarted=hrtime(true);
        $liveClock=$deadline=null;
        for($retry=0;;++$retry){
            $gate=ManagerPreparedReplyService::automaticQuietRemaining($jobId);
            if($gate===null)return null;
            if($retry===0&&$gate['immediate']){
                // Old records missing the native clock get one budget from worker entry.
                $clock=$gate['clock'];
                $deadline=min($clock['received_ms']??$runnerEntered,$runnerEntered)+self::MODEL_BUDGET_MS;
                if($source!=='cron')$retryDelays=array_fill(0,14,150_000);
                if($source==='event'&&$clock!==null&&$clock['recorded_ms']<=$attempt&&$attempt<=$runnerEntered)$liveClock=$clock;
            }
            $live=$liveClock!==null&&$gate['immediate']&&$gate['clock']===$liveClock;
            if($retry===0&&$source!==null){
                if($source==='cron')ManagerGhostTriggerLatency::attempt($gate['message'],$source,$attempt,$runnerEntered);
                ManagerGhostTriggerLatency::input($gate,$source,$attempt);
            }
            if($gate['remaining_ms']!==0){
                $stop='quiet_window_open';
            }elseif(!ManagerPreparedReplyService::tryGeneration($gate['conversation'])){
                $stop='generation_lock_busy';
            }else{
                // Only model work needs a slot. Keep the conversation lock and the
                // ordinary claim/snapshot checks for local answers even at capacity.
                if($deadline!==null&&$now()>=$deadline)return [$gate,null,$deadline];
                $slot=null;
                try{
                    $slot=ManagerPreparedReplyService::tryAutomaticSlot($live,
                        static fn():bool=>ManagerGhostFocus::cabinet($gate['conversation'],$gate['owner'])!==null);
                    if($slot!==null)return [$gate,$slot,$deadline];
                }finally{
                    if($slot===null)ManagerPreparedReplyService::releaseGeneration($gate['conversation']);
                }
                $stop='model_slot_busy';
            }
            $delay=$retryDelays[$retry]??0;
            $remaining=$deadline===null?null:max(0,$deadline-$now());
            if($stop==='model_slot_busy'&&$remaining!==null&&$source!=='cron'){
                if($remaining===0)continue;
                $delay=(self::SLOT_RETRY_MS[$retry]??0)*1000;
            }elseif(hrtime(true)-$waitStarted>=2_000_000_000)$delay=0;
            if($remaining!==null)$delay=min($delay,$remaining*1000);
            if($stop==='quiet_window_open'||$delay<=0){
                if($source!==null)ManagerGhostTriggerLatency::decision($gate['message'],$source,$attempt,$stop);
                return null;
            }
            // Retry before any claim or inference, with neither lock held.
            usleep($delay);
        }
    }

    /** The returned tier is optional. Never infer it from the request or the fallback text. */
    private static function recordMode(string $job,int $at,?string $focus,bool $requested,string $kind,array $timing): void
    {
        try {
            $q=ConversationDb::connection()->prepare("INSERT INTO manager_ghost_modes
                (job_id,decided_ms,focus_cabinet,requested_tier,served_tier,result_kind,output_tokens)
                VALUES (?,?,?,?,?,?,?)");
            $q->execute([$job,$at,$focus,$requested?($focus===null?'default':'fast'):'none',
                $timing['service_tier']??null,$kind,$timing['usage']['output_tokens']??null]);
        }catch(Throwable $ignored){/* A missing diagnostic must never invalidate a reply. */}
    }

    private static function recordMetrics(string $job,int $start,?int $ready,?array $clock,array $timing,int $fallback): void
    {
        try {
            $input=$timing['usage']['input_tokens']??null;
            $cached=$timing['usage']['input_tokens_details']['cached_tokens']??null;
            if($input===null||$cached>$input)$cached=null;
            $q=ConversationDb::connection()->prepare("INSERT INTO manager_ghost_sol_metrics
                (job_id,request_started_ms,recorded_ms,webhook_ms,ready_observed_ms,ttfb_ms,total_ms,input_tokens,cached_tokens,fallback_attempted)
                VALUES (?,?,?,?,?,?,?,?,?,?)");
            $q->execute([$job,$start,$clock['recorded_ms']??null,$clock['received_ms']??null,$ready,
                $timing['ttfb_ms']??null,$timing['total_ms']??null,$input,$cached,$fallback]);
        }catch(Throwable $ignored){/* A metric cannot invalidate a saved suggestion. */}
    }

    // Only a complete, unambiguous stop can bypass contextual interpretation.
    // A phone restriction alone cannot cancel a preceding request in chat.
    private static function explicitStop(array $context): bool
    {
        $messages=$context['messages'];
        $latest=array_pop($messages);
        if(($latest['sender_type']??null)!=='customer'||($latest['event_type']??'message')!=='message'
            ||!empty($latest['text_truncated']))return false;
        if(preg_match('~\A\s*(?:спасибо[\s,.!]+)?(?:пожалуйста[\s,]+)?(?:
            (?:прошу\s+)?(?:(?:больше|мне)\s+){0,2}не\s+(?:пишите|звоните|писать|звонить)
                (?:\s+(?:мне|больше)){0,2}(?:[\s,]+пожалуйста)?
            |(?:мы|я)\s+уже\s+купил[аи]?\s+тур
        )[.!\s]*\z~iux',$latest['text'])!==1)return false;
        // A linked reply may be unread while the author's own opt-out is complete.
        if(preg_match('/пишите|писать/iu',$latest['text'])===1)return true;
        if(!empty($latest['media_unread']))return false;
        if(preg_match('/звоните|звонить/iu',$latest['text'])!==1)return true;
        // Even a human greeting can intervene before the customer rules out calls.
        foreach($messages as $row){
            if($row['sender_type']==='customer'&&($row['event_type']??'message')==='message')return false;
        }
        return empty($context['history_incomplete']);
    }

    private static function invoke(callable $provider, array $arguments): ?array
    {
        try {
            $result=$provider(...$arguments);
            return is_array($result)?$result:null;
        }catch(Throwable $ignored){return null;}
    }

    /** Only full holding phrases. A reply containing facts or a useful
     * follow-up is never suppressed just because it starts the same way. */
    private static function holdingReply(array $proposal,?array $candidate=null): bool
    {
        if(!$proposal['should_draft'])return false;
        if(!empty($candidate['ambiguous_period'])&&ManagerGhostQuickReply::priceRecap($proposal))return true;
        $text=trim($proposal['draft']);
        return preg_match('~\A(?:(?:понял[аи]?|хорошо|конечно|спасибо)[\s,!.]+)?(?:'
            .'(?:(?:сейчас|уже)\s+)?(?:проверю|уточню|посмотрю|проверяю|уточняю|смотрю)'
            .'(?:\s+(?:информацию|наличие|стоимость|цену|варианты|детали))?'
            .'(?:\s+и\s+(?:отвечу|напишу|сообщу|вернусь(?: к вам)?))?'
            .'|(?:одну )?минут(?:у|ку)|секунду|(?:подождите|ожидайте)(?: немного)?)'
            .'(?:,?\s+пожалуйста)?[.!…\s]*\z~iuD',$text)===1;
    }

    private static function adjustedReply(array $context,int $input,array $proposal,int $imageCount): ?array
    {
        if(!$proposal['should_draft'])return null;
        try{
            if($proposal['next_action']==='clarify' && !empty($context['hotel_request_intent'])){
                require_once __DIR__.'/ManagerGhostIntakeAdvice.php';
                $hotel=ManagerGhostIntakeAdvice::selectedHotel($context,$input,$proposal);
                if($hotel!==null&&self::valid($hotel,$context))return $hotel;
            }
            if(in_array($proposal['next_action'],['clarify','prepare_selection'],true)
                &&($imageCount===0?empty($context['photo_evidence']):ManagerGhostQuickReply::onlyCurrentPostPhoto($context,$imageCount))){
                require_once __DIR__.'/ManagerGhostBudgetClarification.php';
                $budget=ManagerGhostBudgetClarification::correct($context,$input,$proposal);
                if($budget!==null&&self::valid($budget,$context))return $budget;
                if($proposal['next_action']==='clarify'){
                    require_once __DIR__.'/ManagerGhostIntakeAdvice.php';
                    $period=ManagerGhostIntakeAdvice::openingPeriod($context,$input,$proposal);
                    if($period!==null&&self::valid($period,$context))return $period;
                }
            }
            if($proposal['next_action']==='clarify'&&$imageCount===0){
                require_once __DIR__.'/ManagerGhostIntakeAdvice.php';
                $window=ManagerGhostIntakeAdvice::departureWindow($context,$input,$proposal);
                if($window!==null&&self::valid($window,$context))return $window;
                require_once __DIR__.'/ManagerGhostPartyClarification.php';
                $adjusted=ManagerGhostPartyClarification::correct($context,$input,$proposal);
            }elseif($proposal['next_action']==='check_offer'){
                $adjusted=ManagerGhostQuickReply::hotelFollowup($context,$input,$proposal,$imageCount);
            }else return null;
            return self::valid($adjusted,$context)?$adjusted:null;
        }catch(Throwable $ignored){return null;}
    }

    private static function valid(?array $proposal, array $context): bool
    {
        return ManagerAiDraftProposal::valid($proposal,array_fill_keys(array_column($context['messages'],'id'),true))
            && $proposal['history_incomplete']===$context['history_incomplete']
            && ManagerPromiseCandidates::valid($proposal['manager_promises']??[],$context);
    }

    private static function projectCompact(?array $result, array $context, bool $withRationale): ?array
    {
        if($result===null||count($result)!==($withRationale?3:2)||!is_string($result['next_action']??null)
            ||!array_key_exists('draft',$result)||($result['draft']!==null&&!is_string($result['draft'])))return null;
        $action=$result['next_action'];
        if($action==='no_contact'&&$result['draft']!==null)return null;
        $last=null;
        foreach(array_reverse($context['messages']) as $row){
            if($row['sender_type']==='customer'&&!in_array($row['event_type']??'message',['callback','start','bot_started'],true)){
                $last=$row['id'];break;
            }
        }
        if($last===null)return null;
        return ['ok'=>true,'should_draft'=>$result['draft']!==null,'draft'=>$result['draft'],
            'next_action'=>$action,'reason'=>$withRationale?($result['rationale']??null):'Быстрая подсказка',
            'checks'=>[],'evidence_message_ids'=>[$last],'history_incomplete'=>$context['history_incomplete'],
            'manager_promises'=>[]];
    }

    /** Free the slot once the chat closes, a human replies or newer input owns the draft.
     * The indexed probe is optional. The final snapshot check remains authoritative. */
    private static function watchInput(int $cid,int $input,bool &$superseded): Closure
    {
        return static function()use($cid,$input,&$superseded):bool{
            static $next=0,$query=null;
            if($superseded)return true;
            $now=hrtime(true);
            if($now<$next)return false;
            $next=$now+250_000_000;
            try{
                if($query===null){
                    $pdo=ConversationDb::connection();
                    $customer=ManagerPreparationEligibility::customerSql('m',$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
                    $query=$pdo->prepare("SELECT 1 FROM conversations c
                        WHERE c.id=? AND c.project_key='anytour' AND c.is_test=0 AND c.closed_at IS NULL
                            AND c.status IN ('manager','waiting_manager','ai')
                            AND NOT EXISTS (SELECT 1 FROM messages m WHERE m.conversation_id=c.id AND m.id>?
                                AND (($customer) OR (m.direction='outbound' AND m.sender_type='manager')))");
                }
                $query->execute([$cid,$input]);
                $superseded=$query->fetchColumn()===false;
                $query->closeCursor();
            }catch(Throwable $ignored){
                $next=PHP_INT_MAX;
            }
            return $superseded;
        };
    }

    private static function qwen(array $context, array $images, ?callable $cancel, ?int $deadline): ?array
    {
        // The approved EPYC transport is text only and has its own strict payload bound.
        $payload=ManagerQwenShadowService::automaticFallbackPayload($context,$images!==[]);
        if($payload===null)return null;
        $path=dirname(__DIR__,3).'/private/manager-qwen-shadow';
        $transport=ManagerQwenSshTransport::fromFiles($path.'/bridge_ed25519',$path.'/bridge_known_hosts');
        if($transport===null)return null;
        $raw=$transport('/v1/chat/completions',$payload,25000,$cancel,$deadline);
        return is_string($raw)?ManagerQwenShadowService::proposal($raw,'qwen4-anytour'):null;
    }

    public static function suggestion(int $conversationId, int $viewer, int $displayedLatest): ?array
    {
        return self::suggestionStatus($conversationId,$viewer,$displayedLatest,false)['draft_suggestion'];
    }

    /** The HTTP caller checks the auditor both before and after this passive lookup. */
    public static function auditSuggestion(int $conversationId, array $snapshot): ?array
    {
        if(empty($snapshot['ok'])||empty($snapshot['owner_read'])||($snapshot['project_key']??null)!=='anytour')return null;
        $source=ManagerPreparationEligibility::ghostSource(ConversationDb::connection(),$conversationId);
        if($source===null)return null;
        // An unassigned waiting job has owner zero. Keep the authorized viewer
        // snapshot so prepared() can recheck that binding without a take.
        return self::readySuggestion($conversationId,$snapshot['owner_id'],$snapshot['latest_message_id'],
            $snapshot,$source,ManagerPreparedReplyService::automaticJobId($conversationId,$source['id']));
    }

    /** The caller authorizes the owned conversation before using the pending hint. */
    public static function suggestionStatus(int $conversationId, int $viewer, int $displayedLatest, bool $checkPending = true, bool $includeDecision = false): array
    {
        $pdo=ConversationDb::connection();
        $status=['draft_suggestion'=>null,'ghost_pending'=>false];
        $source=ManagerPreparationEligibility::ghostSource($pdo,$conversationId);
        if($source===null)return $status;
        $id=ManagerPreparedReplyService::automaticJobId($conversationId,$source['id']);
        $q=$pdo->prepare("SELECT status,expires_at,latest_message_id FROM manager_prepared_replies WHERE job_id=? AND manager_id IN (0,?)");
        $q->execute([$id,$viewer]);
        $job=$q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if($job&&(int)$job['latest_message_id']!==$displayedLatest
            &&((int)$job['latest_message_id']!==$source['id']
                ||ManagerGhostHandoff::input($pdo,$conversationId,$displayedLatest)!==$source['id']))return $status;
        // A retired automatic job keeps its key and cannot be re-enqueued.
        if(($job['status']??null)!=='ready'){
            if($job!==false&&$job['expires_at']<=gmdate('Y-m-d H:i:s'))return $status;
            // Only a recent server-stamped input may start a bounded browser probe.
            if(!$checkPending||$source['recorded_at']===null)return $status;
            if($source['id']!==$displayedLatest&&ManagerGhostHandoff::input($pdo,$conversationId,$displayedLatest)!==$source['id'])return $status;
            if($job!==false&&$job['status']!=='pending')return $status;
            $age=time()-$source['recorded_at'];
            if($age<0||$age>=12)return $status;
            $latest=$pdo->prepare('SELECT MAX(id) FROM messages WHERE conversation_id=?');
            $latest->execute([$conversationId]);
            $status['ghost_pending']=(int)$latest->fetchColumn()===$displayedLatest
                &&ManagerPreparationPolicy::effective($pdo,$viewer,$conversationId,'anytour')['allowed'];
            return $status;
        }
        // Each snapshot still reads the source and checks access. Reuse only an identical history projection.
        return ManagerGhostHistory::duringGeneration(static function()use($conversationId,$viewer,$displayedLatest,$source,$id,$status,$includeDecision):array{
            $snapshot=ManagerAiDraftContextService::snapshot($conversationId,$viewer);
            $decision=null;
            $status['draft_suggestion']=self::readySuggestion($conversationId,$viewer,$displayedLatest,$snapshot,$source,$id,$decision);
            if($includeDecision&&$decision!==null)$status['decision']=$decision;
            return $status;
        });
    }

    private static function readySuggestion(int $conversationId,int $viewer,int $displayedLatest,array $snapshot,array $source,string $id,?string &$decision=null): ?array
    {
        $ready=ManagerPreparedReplyService::prepared($conversationId,$viewer,$snapshot,true,$id);
        $proposal=$ready['proposal']??null;
        if(($ready['job_id']??null)!==$id||($ready['latest_message_id']??null)!==$displayedLatest
            ||!is_array($proposal)||ManagerPreparationEligibility::ghostSource(ConversationDb::connection(),$conversationId)!==$source)return null;
        if(empty($proposal['should_draft'])||$proposal['next_action']==='no_contact'){
            $decision=match($proposal['next_action']){
                'no_contact','check_offer','prepare_selection'=>$proposal['next_action'],
                default=>'review',
            };
            return null;
        }
        return ['state'=>'ready','ghost_id'=>$ready['ghost_id'],'last_tourist_message_id'=>$source['id'],'latest_message_id'=>$displayedLatest,'draft'=>$proposal['draft'],
            'next_action'=>$proposal['next_action'],'prepared_at'=>$ready['prepared_at'],'expires_at'=>self::UNTIL_NEXT_INPUT];
    }
}

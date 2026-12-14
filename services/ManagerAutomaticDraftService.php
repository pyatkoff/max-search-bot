<?php

declare(strict_types=1);

require_once __DIR__.'/ManagerPreparedReplyService.php';
require_once __DIR__.'/ManagerAutomaticDraftDispatch.php';
require_once __DIR__.'/ManagerQwenShadowService.php';
require_once __DIR__.'/ManagerQwenSshTransport.php';

/** AnyTour draft worker. No customer delivery, request text in process arguments, or logging. */
final class ManagerAutomaticDraftService
{
    /** Use the owner and canonical preparation snapshot, never a webhook or browser supplied role. */
    public static function request(int $conversationId, int $expectedTouristId = 0, bool $reconcile = false): ?string
    {
        $pdo=ConversationDb::connection();
        if($pdo->inTransaction()||ProjectConfig::projectId()!=='anytour'||$conversationId<1)return null;
        $q=$pdo->prepare("SELECT COALESCE(manager_id,0) FROM conversations WHERE id=? AND project_key='anytour' AND is_test=0
            AND ((status='manager' AND manager_id>0) OR (status='waiting_manager' AND manager_id IS NULL))");
        $q->execute([$conversationId]);
        $owner=$q->fetchColumn();
        if($owner===false)return null;
        $owner=(int)$owner;
        $queued=ManagerPreparedReplyService::enqueue([[
            'conversation_id'=>$conversationId,'manager_id'=>$owner,'project_key'=>'anytour',
            'tourist_message_id'=>$expectedTouristId>0?$expectedTouristId:null,
        ]],renewExpired:$reconcile,automatic:true,captureCurrent:true);
        return $queued['job_ids'][0]??null;
    }

    public static function requestFromOpen(int $cid, int $owner, array $snapshot): array
    {
        $ready=ManagerPreparedReplyService::prepared($cid,$owner,$snapshot,true);
        if(!empty($ready['prepared'])||self::suggestion($cid,$owner,(int)($snapshot['latest_message_id']??0))!==null)
            return ['ok'=>true,'preparation_state'=>'ready'];
        $job=self::request($cid,reconcile:$owner>0);
        if($job===null)return ['ok'=>true,'preparation_state'=>'unavailable'];

        $q=ConversationDb::connection()->prepare("SELECT 1 FROM manager_prepared_replies WHERE job_id=?
            AND status='pending' AND worker_started_at IS NULL AND expires_at>?");
        $q->execute([$job,gmdate('Y-m-d H:i:s')]);
        if($q->fetchColumn())ManagerAutomaticDraftDispatch::dispatch($cid);
        return ['ok'=>true,'preparation_state'=>ManagerPreparedReplyService::automaticCurrent($job)?'pending':'unavailable'];
    }

    public static function run(string $jobId, bool $fast, ?callable $sol=null, ?callable $qwen=null, ?array $trigger=null, ?callable $dispatch=null, int $continuationMessageId=0): array
    {
        $runnerEntered=$trigger===null?null:ManagerGhostTriggerLatency::now();
        $calls=0;
        $fallback=0;
        $state='skipped';
        $lease=self::acquireAutomaticLease($jobId,$trigger,$runnerEntered,$continuationMessageId);
        if($lease===null){
            return compact('state','calls','fallback');
        }
        [$gate,$slot]=$lease;
        [$source,$attempt]=$trigger??[null,null];
        $cid=$gate['conversation'];
        // A dispatched retry carries the exact inbound ID without a webhook
        // clock. An editor opening carries zero and cannot start another attempt.
        $recover=$trigger!==null||($continuationMessageId>0&&$continuationMessageId===$gate['message']);
        $requestAt=$readyAt=$completedAt=null;
        $timing=[];
        $claimed=false;
        $stop=null;
        try {
            $claimed=ManagerPreparedReplyService::claimAutomatic($jobId);
            if(!$claimed){$stop='claim_not_acquired';return compact('state','calls','fallback');}
            if($trigger!==null)ManagerGhostTriggerLatency::claimed($jobId,$gate,$source,$attempt,ManagerGhostTriggerLatency::now());
            $packet=ManagerPreparedReplyService::context($jobId,automatic:true,fast:$fast,finishAutomatic:$finish);
            if(empty($packet['ok'])){
                $state=$packet['error']==='stale_context'?'stale':'failed';
                return compact('state','calls','fallback');
            }

            $proposal=$packet['preflight'];
            $evidence=null;
            if($proposal===null){
                $context=$packet['context'];
                $images=$packet['image_inputs'];
                $sol ??= static function(string $instructions,array $context,array $images,bool $fast)use(&$timing): array {
                    return ManagerDraftClient::requestAutomatic($instructions,$context,$images,$fast,
                        static function(array $metadata) use (&$timing):void{$timing+=$metadata;});
                };
                $qwen ??= [self::class,'qwen'];
                if(self::explicitStop($context)){
                    $result=['next_action'=>'no_contact','draft'=>null];
                    $proposal=self::projectCompact($result,$context,false);
                }else{
                    ++$calls;
                    $requestAt=(int)(microtime(true)*1000);
                    $result=self::invoke($sol,[$packet['instructions'],$context,$images,$fast]);
                    $proposal=$fast?self::projectCompact($result,$context,false):$result;
                }
                if(self::valid($proposal,$context)){
                    if($calls>0){
                        unset($packet['image_inputs'],$packet['preflight']);
                        if($fast)$packet['instructions'].=ManagerDraftClient::AUTOMATIC_FAST_SUFFIX;
                        $evidence=ManagerPreparedInputEvidence::capture($packet,$images);
                    }
                }else{
                    // A more recent input needs its own job, never another inference for stale work.
                    if(!ManagerPreparedReplyService::automaticCurrent($jobId)){
                        $state='stale';
                        return compact('state','calls','fallback');
                    }
                    ++$calls;
                    ++$fallback;
                    $proposal=self::projectCompact(self::invoke($qwen,[$context,$images]),$context,true);
                    if(!self::valid($proposal,$context)){
                        $state='failed';
                        return compact('state','calls','fallback');
                    }
                }
            }

            // A correct wire response can still assert an unverified offer.
            // Complete once as a manager check, without retaining unsafe text
            // or spending another inference on the same evidence.
            if(ManagerGhostOfferCheck::required($proposal['draft'])){
                $proposal['should_draft']=false;
                $proposal['draft']=null;
                $proposal['next_action']='check_offer';
                $proposal['reason']='Условия предложения требуют проверки.';
                $proposal['checks']=['Уточнить актуальные цену, наличие и состав тура.'];
                $proposal['manager_promises']=[];
            }
            $result=$finish($proposal,$evidence);
            $state=!empty($result['ok'])?'ready':(($result['error']??null)==='stale_context'?'stale':'failed');
            if($state==='ready'){
                $completedAt=ManagerGhostTriggerLatency::now();
                if(!empty($proposal['should_draft']))$readyAt=$completedAt;
            }
            return compact('state','calls','fallback');
        } finally {
            try {
                if($claimed&&$state!=='ready')ManagerPreparedReplyService::retireAutomatic($jobId);
            } finally {
                try {ManagerPreparedReplyService::releaseAutomaticSlot($slot);}
                finally {ManagerPreparedReplyService::releaseGeneration($cid);}
            }
            if($stop!==null&&$trigger!==null)ManagerGhostTriggerLatency::decision($gate['message'],$source,$attempt,$stop);
            if($claimed&&$trigger!==null)ManagerGhostTriggerLatency::outcome($jobId,$requestAt,$completedAt,$readyAt!==null);
            if($requestAt!==null)self::recordMetrics($jobId,$requestAt,$readyAt,$gate['clock'],$timing,$fallback);
            if($state==='stale'||($claimed&&$recover&&$state==='failed')){
                try {
                    $next=ManagerPreparationEligibility::source(ConversationDb::connection(),$cid);
                    if($next!==null){
                        $head=ManagerPreparedReplyService::automaticJobId($cid,$next['id']);
                        if($head===$jobId&&$recover){
                            // Both leases are released. Enqueue at most one retry
                            // for this revision, even if no editor has been opened.
                            $head=self::request($cid,$next['id'],reconcile:true);
                        }
                        if($head!==null&&$head!==$jobId){
                            $dispatch??=[ManagerAutomaticDraftDispatch::class,'dispatch'];
                            $dispatch($cid,$next['id']);
                        }
                    }
                }catch(Throwable $ignored){/* The minute tick is the fallback. */}
            }
        }
    }

    private static function acquireAutomaticLease(string $jobId, ?array $trigger, ?int $runnerEntered, int $continuationMessageId): ?array
    {
        [$source,$attempt]=$trigger??[null,null];
        $retryDelays=[100_000,250_000,500_000];
        for($retry=0;;++$retry){
            $gate=ManagerPreparedReplyService::automaticQuietRemaining($jobId);
            if($gate===null)return null;
            if($retry===0&&$source!==null){
                if($source==='cron')ManagerGhostTriggerLatency::attempt($gate['message'],$source,$attempt,$runnerEntered);
                ManagerGhostTriggerLatency::input($gate,$source,$attempt);
            }
            if($gate['remaining_ms']!==0){
                $stop='quiet_window_open';
            }elseif(!ManagerPreparedReplyService::tryGeneration($gate['conversation'])){
                $stop='generation_lock_busy';
            }else{
                $slot=null;
                try{
                    $slot=ManagerPreparedReplyService::tryAutomaticSlot();
                    if($slot!==null)return [$gate,$slot];
                }finally{
                    if($slot===null)ManagerPreparedReplyService::releaseGeneration($gate['conversation']);
                }
                $stop='model_slot_busy';
            }
            // A handoff for the current message can outlive a busy webhook.
            // Each retry rechecks the head and the quiet period before claiming.
            $continuation=$source===null&&$continuationMessageId>0&&$continuationMessageId===$gate['message'];
            if($stop==='quiet_window_open'||($source!=='event'&&!$continuation)||!isset($retryDelays[$retry])){
                if($source!==null)ManagerGhostTriggerLatency::decision($gate['message'],$source,$attempt,$stop);
                return null;
            }
            // Retry before any claim or inference, with neither lock held.
            usleep($retryDelays[$retry]);
        }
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

    private static function qwen(array $context, array $images): ?array
    {
        // The approved EPYC transport is text only and has its own strict payload bound.
        $payload=ManagerQwenShadowService::automaticFallbackPayload($context,$images!==[]);
        if($payload===null)return null;
        $path=dirname(__DIR__,3).'/private/manager-qwen-shadow';
        $transport=ManagerQwenSshTransport::fromFiles($path.'/bridge_ed25519',$path.'/bridge_known_hosts');
        if($transport===null)return null;
        $raw=$transport('/v1/chat/completions',$payload,25000);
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
        $source=ManagerPreparationEligibility::source(ConversationDb::connection(),$conversationId);
        if($source===null)return null;
        // An unassigned waiting job has owner zero. Keep the authorized viewer
        // snapshot so prepared() can recheck that binding without a take.
        return self::readySuggestion($conversationId,$snapshot['owner_id'],$snapshot['latest_message_id'],
            $snapshot,$source,ManagerPreparedReplyService::automaticJobId($conversationId,$source['id']));
    }

    /** The caller authorizes the owned conversation before using the pending hint. */
    public static function suggestionStatus(int $conversationId, int $viewer, int $displayedLatest,
        bool $checkPending = true, bool $withReadReceipt = false, ?array $displayedMessages = null,
        ?string $expectedBinding = null): array
    {
        $pdo=ConversationDb::connection();
        $status=['draft_suggestion'=>null,'ghost_pending'=>false];
        $source=ManagerPreparationEligibility::source($pdo,$conversationId,displayedMessages:$displayedMessages);
        if($source===null)return $status;
        [$id,$status['ghost_pending']]=ManagerPreparedReplyService::automaticScreenState(
            $conversationId,$viewer,$displayedLatest,$source,$checkPending);
        if($id===null && !$status['ghost_pending'])return $status;
        $issueBinding=$displayedMessages!==null && $status['ghost_pending'];
        if($issueBinding || $expectedBinding!==null){
            // A screen opened before enqueue knows only the source revision.
            // Once a job is visible, bind that screen to the exact attempt too.
            $screen=static fn(?string $job):string=>hash('sha256',serialize([
                'ghost-screen-v1',$conversationId,$viewer,$displayedLatest,$source['revision'],$job]));
            $binding=$screen($id);
            if($expectedBinding!==null && !hash_equals($binding,$expectedBinding)
                && ($id===null || !hash_equals($screen(null),$expectedBinding))){
                return ['draft_suggestion'=>null,'ghost_pending'=>false,'ghost_context_changed'=>true];
            }
            if($issueBinding)$status['ghost_binding']=$binding;
        }
        if($id===null)return $status;
        if($status['ghost_pending']){
            if($withReadReceipt)$status['ghost_pending_read']=[
                'message_id'=>$source['id'],'pending_version'=>self::pendingReadVersion($id)];
            return $status;
        }
        $status['draft_suggestion']=self::readySuggestion($conversationId,$viewer,$displayedLatest,null,$source,$id);
        return $status;
    }

    /** A pending read must never authorize a ready receipt or an impression. */
    public static function pendingReadVersion(string $job): string
    {
        return hash('sha256','ghost-pending-read-v1:'.$job);
    }

    /** A browser receipt identifies one immutable attempt without exposing the queue ID. */
    public static function ghostVersion(string $job): string
    {
        return hash('sha256','ghost-ui-v1:'.$job);
    }

    private static function readySuggestion(int $conversationId,int $viewer,int $displayedLatest,?array $snapshot,array $source,string $id): ?array
    {
        $ready=$snapshot===null
            ? ManagerPreparedReplyService::ownedAutomatic($conversationId,$viewer,$displayedLatest,$id)
            : ManagerPreparedReplyService::prepared($conversationId,$viewer,$snapshot,true,$id);
        $proposal=$ready['proposal']??null;
        if(($ready['job_id']??null)!==$id||($ready['latest_message_id']??null)!==$displayedLatest
            ||($proposal['next_action']??null)==='no_contact'||empty($proposal['should_draft']))return null;
        if(ManagerPreparationEligibility::source(ConversationDb::connection(),$conversationId)!==$source)return null;
        return self::projectSuggestion($source['id'],$ready,$proposal);
    }

    /** Keep the full preview and inline Ghost on a single verified attempt. */
    public static function preview(int $cid,int $viewer,array $prepared,array $proposal,array $before): array
    {
        $checked=ManagerPreparedReplyService::currentPreview($cid,$viewer,$prepared,$proposal,$before);
        if(empty($checked['ok']))return $checked;
        return ['ok'=>true,'draft_suggestion'=>!empty($proposal['should_draft'])&&$proposal['next_action']!=='no_contact'
            ? self::projectSuggestion($checked['message_id'],$prepared,$proposal) : null,'admission'=>$checked['admission']];
    }

    private static function projectSuggestion(int $message,array $ready,array $proposal): array
    {
        return ['state'=>'ready','ghost_version'=>self::ghostVersion($ready['job_id']),
            'last_tourist_message_id'=>$message,'latest_message_id'=>$ready['latest_message_id'],'draft'=>$proposal['draft'],
            'next_action'=>$proposal['next_action'],'prepared_at'=>$ready['prepared_at'],'expires_at'=>$ready['expires_at']];
    }
}

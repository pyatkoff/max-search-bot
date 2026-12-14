<?php

declare(strict_types=1);

require_once __DIR__.'/ManagerAiDraftContextService.php';
require_once __DIR__.'/ManagerAiDraftService.php';
require_once __DIR__.'/InternalOwnerDialogueScope.php';
require_once __DIR__.'/ManagerDraftPilotCollector.php';
require_once __DIR__.'/ManagerPreparationEligibility.php';
require_once __DIR__.'/ManagerAutomaticDraftDispatch.php';
require_once __DIR__.'/ManagerDraftMaterialBudget.php';
require_once __DIR__.'/ManagerPreparedInputService.php';
require_once __DIR__.'/ManagerAiReplyAdmission.php';
require_once __DIR__.'/ManagerAiDraftProposal.php';
require_once __DIR__.'/ManagerAiDraftFeedbackService.php';
require_once __DIR__.'/ManagerQwenShadowService.php';
require_once __DIR__.'/ManagerGhostOfferCheck.php';

/** Private work metadata and reviewed proposals; never a transcript or delivery queue. */
final class ManagerPreparedReplyService
{
    public const MAX_BATCH = 20;
    public const MAX_PENDING = 200;
    public const TTL_SECONDS = 3600;
    public const MAX_PROPOSAL_BYTES = 32768;

    // Reserved hex domain in the existing queue ID. MCP inventory and job access exclude it.
    public const AUTOMATIC_JOB_PREFIX = 'a620d2af8afe';

    // Existing receipts keep their original ID. Successors share an indexed hex
    // range for this input and contract. Two writers observing the same head
    // choose the same primary key, even within the same SQL timestamp.
    private static function successorPrefix(string $base): string
    {
        return self::AUTOMATIC_JOB_PREFIX.substr(hash('sha256','ghost-revision-v1:'.$base),0,44);
    }

    private static function automaticHeadQuery(int $cid,int $message): array
    {
        $base=self::automaticBaseId($cid,$message);
        $prefix=self::successorPrefix($base);
        $headSql="SELECT job_id FROM manager_prepared_replies
            WHERE job_id BETWEEN ? AND ? AND conversation_id=? ORDER BY job_id DESC LIMIT 1";
        $args=[$prefix.'00000001',$prefix.'ffffffff',$cid];
        return [$headSql,$args,$base,$prefix];
    }

    private static function automaticHead(int $cid,int $message,bool $includeJob=false,bool $withPolicy=false): array
    {
        [$headSql,$args,$base,$prefix]=self::automaticHeadQuery($cid,$message);
        if($includeJob){
            // Read the head and its immutable row in one statement. ID-only
            // checks (including a manual take) never load proposal text here.
            $select=$withPolicy?'SELECT j.*,'.self::POLICY_FROM:'SELECT j.* FROM manager_prepared_replies j';
            $headSql=$select." WHERE j.job_id=COALESCE(($headSql),?) AND j.conversation_id=?";
            array_push($args,$base,$cid);
        }
        $q=ConversationDb::connection()->prepare($headSql);
        $q->execute($args);
        $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        $head=$row['job_id']??$base;
        $n=$head===$base?0:hexdec(substr($head,-8));
        if($n>=0xffffffff)throw new RuntimeException('ghost_revision_overflow');
        return [$head,$prefix.sprintf('%08x',$n+1),$n,$includeJob?self::checkedJob($row):null];
    }

    public static function automaticJobId(int $conversationId,int $touristMessageId): string
    {
        return self::automaticHead($conversationId,$touristMessageId)[0];
    }

    /** [matching job or null, pending hint]. An unqueued hint has no job.
     * Only a non-pending ID may proceed to ownedAutomatic(). */
    public static function automaticScreenState(int $cid,int $viewer,int $latest,array $source,bool $checkPending): array
    {
        $pdo=ConversationDb::connection();
        [$headSql,$args,$base]=self::automaticHeadQuery($cid,$source['id']);
        $q=$pdo->prepare("SELECT job_id,conversation_id,project_key,manager_id,status,customer_input_revision,
            created_at,worker_started_at,expires_at,instruction_revision,preparation_policy_revision
            FROM manager_prepared_replies WHERE job_id=COALESCE(($headSql),?) AND conversation_id=?
            AND manager_id IN (0,?) AND latest_message_id=? AND purpose='background' AND project_key='anytour'");
        $q->execute([...$args,$base,$cid,$viewer,$latest]);
        $job=$q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        $same=$job && ($job['customer_input_revision']===null || $job['customer_input_revision']===$source['revision']);
        if($same && $job['status']==='ready')return [$job['job_id'],false];
        if(!$checkPending)return [null,false];

        // The worker may start long after receipt, e.g. after a late take or
        // a same-ID edit. Only the matching job may supply a new server clock.
        if($same){
            if($job['status']!=='pending' || !self::currentRow($job)
                || $job['customer_input_revision']!==$source['revision'])return [null,false];
            $since=self::timestamp($job['worker_started_at']??$job['created_at']);
            if($since===null || $since<self::timestamp($job['created_at']))return [null,false];
        }else{
            // Before enqueue, only the actual recent customer input can poll.
            if($source['id']!==$latest || $source['recorded_at']===null)return [null,false];
            $since=$source['recorded_at'];
        }
        $age=time()-$since;
        if($age<0 || $age>=12)return [null,false];
        // While an assigned job is running, check the visible tail and the
        // owner's current rule together. No policy is cached across probes.
        if($same && (int)$job['manager_id']>0){
            $q=$pdo->prepare("SELECT (SELECT MAX(m.id) FROM messages m WHERE m.conversation_id=c.id) AS tail_id,
                    c.manager_id AS policy_current_owner,c.status AS policy_current_status,
                    c.project_key AS policy_current_project,s.state_json AS policy_personal_json
                FROM conversations c LEFT JOIN manager_personal_workspace_states s ON s.manager_id=c.manager_id
                WHERE c.id=? AND c.manager_id=? AND c.status='manager' AND c.project_key='anytour' AND c.is_test=0");
            $q->execute([$cid,$viewer]);
            $scope=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            $pending=$scope!==false && (int)$scope['tail_id']===$latest
                && ManagerPreparationPolicy::matchesInventory($job+$scope);
            return [$pending?$job['job_id']:null,$pending];
        }
        $last=$pdo->prepare("SELECT MAX(m.id) FROM messages m JOIN conversations c ON c.id=m.conversation_id
            WHERE c.id=? AND c.manager_id=? AND c.status='manager' AND c.project_key='anytour' AND c.is_test=0");
        $last->execute([$cid,$viewer]);
        if((int)$last->fetchColumn()!==$latest)return [null,false];
        if(!$same)return [null,ManagerPreparationPolicy::effective($pdo,$viewer,$cid,'anytour')['allowed']];
        $pending=self::waitingTakeOwner($pdo,$job)===$viewer;
        return [$pending?$job['job_id']:null,$pending];
    }

    public static function automaticBaseId(int $conversationId, int $touristMessageId): string
    {
        static $contract = null;
        $contract ??= hash('sha256',serialize([
            'manager2_automatic_v1','gpt-6.2-sol','low','qwen4-anytour',
            ManagerAiDraftService::instructions(),ManagerDraftClient::AUTOMATIC_FAST_SUFFIX,
            ManagerDraftClient::responseSchema(),ManagerDraftClient::AUTOMATIC_FAST_OUTPUT_TOKENS,ManagerQwenShadowService::systemInstruction(),
        ]));
        return self::AUTOMATIC_JOB_PREFIX.substr(hash('sha256',serialize([$conversationId,$touristMessageId,$contract])),
            strlen(self::AUTOMATIC_JOB_PREFIX));
    }

    public static function isAutomaticJob(string $jobId): bool
    {
        return str_starts_with($jobId,self::AUTOMATIC_JOB_PREFIX);
    }

    // The production PDO is non-persistent. A disconnected request releases its
    // lease without holding a transaction or delaying ordinary dialogue writes.
    private static array $sqliteGenerationLocks=[];

    private static function generationKey(int $cid): string
    {
        return 'mgr-draft:'.substr(hash('sha256',ProjectConfig::projectId().':'.$cid),0,48);
    }

    public static function tryGeneration(int $cid): bool
    {
        return self::tryGenerationLock(self::generationKey($cid));
    }

    public static function releaseGeneration(int $cid): void
    {
        self::releaseGenerationLock(self::generationKey($cid));
    }

    /** Bound concurrent automatic model work across webhook, cron and chat-open CLI. */
    public static function tryAutomaticSlot(): ?string
    {
        for ($slot = 1; $slot <= 2; ++$slot) {
            $key = 'mgr-draft:anytour:auto:'.$slot;
            if (self::tryGenerationLock($key)) return $key;
        }
        return null;
    }

    public static function releaseAutomaticSlot(string $key): void
    {
        self::releaseGenerationLock($key);
    }

    private static function tryGenerationLock(string $key): bool
    {
        $pdo=ConversationDb::connection();
        if($pdo->inTransaction())throw new RuntimeException('generation_transaction');
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            if(isset(self::$sqliteGenerationLocks[$key]))return false;
            self::$sqliteGenerationLocks[$key]=true;
            return true;
        }
        $q=$pdo->prepare('SELECT IF(IS_USED_LOCK(?) = CONNECTION_ID(),0,GET_LOCK(?,0))');$q->execute([$key,$key]);
        $value=$q->fetchColumn();$q->closeCursor();
        if($value===null||$value===false)throw new RuntimeException('generation_lock_unavailable');
        return (int)$value===1;
    }

    private static function releaseGenerationLock(string $key): void
    {
        $pdo=ConversationDb::connection();
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){unset(self::$sqliteGenerationLocks[$key]);return;}
        $q=$pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$key]);$q->closeCursor();
    }

    /** A foreground draft makes its still-unclaimed exact owner jobs obsolete. */
    public static function retireQueuedForManual(int $cid,int $owner,array $snapshot): void
    {
        $pdo=ConversationDb::connection();
        $q=$pdo->prepare("UPDATE manager_prepared_replies SET expires_at=? WHERE conversation_id=? AND manager_id=? AND project_key=? AND context_revision=? AND instruction_revision=? AND latest_message_id=? AND status='pending' AND worker_started_at IS NULL AND expires_at>? AND (purpose='background' OR requested_by_manager_id=?)");
        $now=self::utc(time());
        $q->execute([$now,$cid,$owner,$snapshot['project_key'],$snapshot['revision'],self::instructionRevision(),$snapshot['latest_message_id'],$now,$owner]);
    }

    /** Opening one authorized chat requests work; it never calls a model or sends. */
    public static function requestOnOpen(int $cid, int $viewer, array $before): array
    {
        try {
            $pdo=ConversationDb::connection();
            if($pdo->inTransaction()||$cid<=0||$viewer<=0)return self::failure('queue_unavailable');
            $fresh=ManagerAiDraftContextService::viewerSnapshot($cid,$viewer);
            if(!self::openViewer($fresh,$viewer))return self::failure($fresh['error']??'reply_not_allowed');
            if(!self::sameViewerSnapshot($fresh,$before))return self::failure('context_stale');
            $owner=(int)$fresh['owner_id'];$project=$fresh['project_key']??null;
            if(!self::project($project)||$project!==ProjectConfig::projectId())return self::failure('reply_not_allowed');
            $policy=ManagerPreparationPolicy::effective($pdo,$owner,$cid,$project);
            if(!$policy['allowed'])return ['ok'=>true,'requested'=>false,'preparation_state'=>'paused'];
            $available=self::prepared($cid,$owner,$fresh,true);
            if(!empty($available['prepared']))return ['ok'=>true,'requested'=>true,'preparation_state'=>'ready'];
            $instruction=self::instructionRevision();
            $previous=null;$pending=false;
            foreach(self::matchingOpenRows($pdo,$cid,$viewer,$fresh,$instruction) as $row){
                if(!self::validRow($row)||!self::openBindingMatches($row,$fresh)||!ManagerPreparationPolicy::matchesJob($pdo,$row))continue;
                if(self::currentRow($row)&&$row['status']==='pending')$pending=true;
                if($previous===null)$previous=$row;
            }
            // Cleanup has its own bounded lane; unrelated recent contexts must
            // never hide the current binding's deduplication/renewal identity.
            $q=$pdo->prepare("SELECT * FROM manager_prepared_replies WHERE conversation_id=? AND requested_by_manager_id=? AND purpose='open_chat' AND project_key=? AND status='pending' AND expires_at>? ORDER BY created_at DESC,job_id DESC LIMIT 8");
            $q->execute([$cid,$viewer,$project,self::utc(time())]);$obsolete=[];
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)if(self::validRow($row)
                &&(!self::openBindingMatches($row,$fresh)||!hash_equals($instruction,$row['instruction_revision'])||!ManagerPreparationPolicy::matchesJob($pdo,$row)))$obsolete[]=$row;
            // Rows observed after the first capture may already belong to a
            // newer context. Recheck before even retiring those exact identities.
            $after=ManagerAiDraftContextService::viewerSnapshot($cid,$viewer);
            if(!self::openViewer($after,$viewer)||!self::sameViewerSnapshot($fresh,$after))return self::failure('context_stale');
            // A worker may have completed between the first cache miss and the
            // metadata selection. Reuse that immutable result, including advice
            // to send nothing, rather than renewing completed current work.
            $available=self::prepared($cid,$owner,$after,true);
            if(!empty($available['prepared']))return ['ok'=>true,'requested'=>true,'preparation_state'=>'ready'];
            $background=self::latestBinding($pdo,$cid,$owner,$project,$fresh['revision'],$instruction);
            if($background!==null&&$background['status']==='pending'&&self::currentRow($background)
                &&self::snapshotFor($pdo,$background)!==null)return ['ok'=>true,'requested'=>true,'preparation_state'=>'pending'];
            if($pending)return ['ok'=>true,'requested'=>true,'preparation_state'=>'pending'];
            $binding=['manager_open_prepared_reply_v1',$cid,$owner,$viewer,$project,$fresh['revision'],$instruction,$fresh['viewer_access_revision']??null];
            if($policy['binding']!==null)$binding[]=$policy['binding'];
            if($previous!==null)$binding[]=$previous['job_id'];
            $job=hash('sha256',json_encode($binding,JSON_THROW_ON_ERROR));$now=time();
            // Retire only observed obsolete identities with an exact CAS. A slow
            // older opener must never cancel a newer request inserted meanwhile.
            foreach($obsolete as $old){
                $q=$pdo->prepare("UPDATE manager_prepared_replies SET expires_at=? WHERE job_id=? AND purpose='open_chat' AND requested_by_manager_id=? AND status='pending' AND context_revision=? AND instruction_revision=? AND expires_at=?");
                $q->execute([self::utc($now),$old['job_id'],$viewer,$old['context_revision'],$old['instruction_revision'],$old['expires_at']]);
            }
            $q=$pdo->prepare("SELECT COUNT(*) FROM manager_prepared_replies WHERE project_key=? AND status='pending' AND expires_at>?");$q->execute([$project,self::utc($now)]);
            if((int)$q->fetchColumn()>=self::MAX_PENDING)return self::failure('preparation_queue_full');
            $after=ManagerAiDraftContextService::viewerSnapshot($cid,$viewer);
            if(!self::openViewer($after,$viewer)||!self::sameViewerSnapshot($fresh,$after))return self::failure('context_stale');
            if(ManagerPreparationPolicy::effective($pdo,$owner,$cid,$project)!==$policy)return self::failure('context_stale');
            try{
                $q=$pdo->prepare("INSERT INTO manager_prepared_replies (job_id,conversation_id,manager_id,project_key,context_revision,instruction_revision,latest_message_id,status,created_at,expires_at,purpose,requested_by_manager_id,viewer_access_revision,preparation_policy_revision) VALUES (?,?,?,?,?,?,?,'pending',?,?,'open_chat',?,?,?)");
                $q->execute([$job,$cid,$owner,$project,$fresh['revision'],$instruction,$fresh['latest_message_id'],self::utc($now),self::utc($now+self::TTL_SECONDS),$viewer,$fresh['viewer_access_revision']??null,$policy['binding']]);
            }catch(Throwable $ignored){
                $row=self::load($pdo,$job);
                if($row===null||!self::currentRow($row)||!self::openBindingMatches($row,$after))return self::failure('queue_unavailable');
            }
            return ['ok'=>true,'requested'=>true,'preparation_state'=>'pending'];
        }catch(Throwable $ignored){return self::failure('queue_unavailable');}
    }

    /** Rows come from the canonical bounded collector, but all bindings are rechecked here. */
    public static function enqueue(array $candidateRows, bool $renewExpired = false, bool $automatic = false, bool $captureCurrent = false): array
    {
        if (!array_is_list($candidateRows) || count($candidateRows) > self::MAX_BATCH
            || ($captureCurrent && (!$automatic || count($candidateRows)!==1))) return self::failure('invalid_batch');
        $out = ['ok'=>true,'inserted'=>0,'existing'=>0,'skipped'=>0,'job_ids'=>[]];
        try {
            $pdo = ConversationDb::connection();
            if ($pdo->inTransaction()) return self::failure('queue_unavailable');
            foreach ($candidateRows as $candidate) {
                $cid = is_array($candidate) ? ($candidate['conversation_id'] ?? null) : null;
                $actor = is_array($candidate) ? ($candidate['assigned_manager_id'] ?? $candidate['manager_id'] ?? null) : null;
                $revision = is_array($candidate) ? ($candidate['revision'] ?? $candidate['context_revision'] ?? null) : null;
                $latest = is_array($candidate) ? ($candidate['latest_message_id'] ?? null) : null;
                $project = is_array($candidate) ? ($candidate['project_key'] ?? null) : null;
                if (!is_int($cid) || $cid <= 0 || !is_int($actor) || $actor < 0
                    || (!$captureCurrent && (!self::revision($revision) || !is_int($latest) || $latest <= 0)) || !self::project($project)
                    || $project !== ProjectConfig::projectId()) { ++$out['skipped']; continue; }
                if(self::projectFor($pdo,$cid,$actor)!==$project){++$out['skipped'];continue;}
                $policy=ManagerPreparationPolicy::effective($pdo,$actor,$cid,$project);
                if(!$policy['allowed']){++$out['skipped'];continue;}
                $source=ManagerPreparationEligibility::source($pdo,$cid);
                if($source===null || ($automatic && ($project!=='anytour'
                    || (isset($candidate['tourist_message_id']) && $candidate['tourist_message_id']!==$source['id'])))){
                    ++$out['skipped'];continue;
                }
                $input=$source['revision'];
                $handled=$automatic?null:ManagerPreparationEligibility::handled($pdo,$cid,$actor,$project,$input);
                if($handled!==null){++$out['existing'];$out['job_ids'][]=$handled;continue;}
                $automaticId=null;$prior=null;
                if($automatic){
                    [$automaticId,$successor,$generation,$prior]=self::automaticHead($cid,$source['id'],includeJob:true);
                    // An opening with the same final input can only read existing
                    // work. Changes to the history or trip belong to the collector.
                    // Explicit inbound workers still own their bounded retries.
                    $opening=$captureCurrent&&!isset($candidate['tourist_message_id']);
                    if($captureCurrent&&$prior!==null&&$prior['customer_input_revision']===$input
                        &&(!$renewExpired||$opening)){
                        if(ManagerPreparationEligibility::source($pdo,$cid)!==$source
                            ||self::projectFor($pdo,$cid,$actor)!==$project
                            ||ManagerPreparationPolicy::effective($pdo,$actor,$cid,$project)!==$policy){
                            ++$out['skipped'];continue;
                        }
                        ++$out['existing'];$out['job_ids'][]=$automaticId;continue;
                    }
                }
                $snapshot = ManagerAiDraftContextService::preparationSnapshot($cid, $actor);
                if($captureCurrent){
                    if(ManagerPreparationEligibility::source($pdo,$cid)!==$source){++$out['skipped'];continue;}
                    $revision=$snapshot['revision']??null;
                    $latest=$snapshot['latest_message_id']??null;
                }
                if (!self::matches($snapshot, $revision, $latest) || self::projectFor($pdo, $cid, $actor) !== $project) {
                    ++$out['skipped']; continue;
                }
                $instruction = self::instructionRevision();
                $id = $automaticId ?? hash('sha256', json_encode(['manager_prepared_reply_v1',$cid,$actor,$project,$revision,$instruction], JSON_THROW_ON_ERROR));
                if($automatic){
                    if($prior!==null){
                        $sameInput=$prior['customer_input_revision']===$input;
                        $assigned=(int)$prior['manager_id']===$actor;
                        $same=$sameInput&&(int)$prior['latest_message_id']===$latest
                            &&$prior['instruction_revision']===$instruction
                            &&($assigned
                                ? $prior['context_revision']===$revision&&ManagerPreparationPolicy::matchesJob($pdo,$prior)
                                : $prior['context_revision']===($snapshot['preparation_revision']??null)
                                    &&self::waitingTakeOwner($pdo,$prior)===$actor);
                        // The event worker and minute tick repair failed work without a
                        // browser. Clock expiry alone must not trigger hourly inference.
                        $reuse=$sameInput&&!$renewExpired;
                        if($same){
                            $reuse=$reuse||self::currentRow($prior)||self::noContact($prior,$snapshot)
                                ||self::renewableUntil($prior)!==null;
                            if(!$reuse&&$generation>0){
                                $last=self::previousAutomatic($pdo,$cid,$source['id'],$id,$generation);
                                // One retry per failed revision. Never buy another
                                // completion every hour for an unchanged dialogue.
                                if($last!==null&&$last['customer_input_revision']===$input
                                    &&$last['context_revision']===$prior['context_revision']){
                                    $reuse=$prior['status']==='pending'
                                        ? $last['status']==='pending' : !$captureCurrent;
                                }elseif(!$captureCurrent && $last!==null){
                                    $reuse=self::refreshedAfterTake($pdo,$actor,$last,$prior,$snapshot);
                                }
                            }
                        }
                        if($reuse){++$out['existing'];$out['job_ids'][]=$id;continue;}
                        // Returning to a prior owner must not restart the same
                        // two attempts just because another job came between.
                        if($generation>=2 && self::attemptsExhausted($pdo,$cid,$source['id'],$id,
                            $actor,$revision,$input,$instruction,$policy['binding'])){
                            ++$out['skipped'];continue;
                        }
                        $id=$successor;
                    }
                }elseif($policy['binding']!==null)$id=hash('sha256',json_encode(['manager_prepared_policy_v1',$id,$policy['binding']],JSON_THROW_ON_ERROR));
                // A renewal is a new immutable work item, never an overwrite of
                // the old result/provenance. Only the scheduled collector opts in.
                $previous = $automatic ? null : self::latestBinding($pdo, $cid, $actor, $project, $revision, $instruction);
                if ($previous !== null) {
                    self::rememberLegacyInput($pdo, $previous, $snapshot, $input);
                    if (!$renewExpired || (self::timestamp($previous['expires_at']) ?? PHP_INT_MAX) > time()
                        || $previous['status']==='ready') {
                        ++$out['existing']; $out['job_ids'][] = $previous['job_id']; continue;
                    }
                    if(ManagerAiDraftFeedbackService::currentManual($cid,$actor,$snapshot,self::TTL_SECONDS)!==null){
                        ++$out['existing'];$out['job_ids'][]=$previous['job_id'];continue;
                    }
                    $id = hash('sha256', json_encode(['manager_prepared_renewal_v1',$id,$previous['job_id']], JSON_THROW_ON_ERROR));
                }
                $now = time();
                try {
                    if(ManagerPreparationEligibility::input($pdo,$cid)!==$input){++$out['skipped'];continue;}
                    if(ManagerPreparationPolicy::effective($pdo,$actor,$cid,$project)!==$policy){++$out['skipped'];continue;}
                    // An edited/new message must not wait behind its obsolete pending revision.
                    if(!$automatic){
                        $q = $pdo->prepare("UPDATE manager_prepared_replies SET expires_at=? WHERE conversation_id=? AND project_key=? AND purpose='background' AND status='pending' AND job_id<>? AND expires_at>? AND job_id NOT LIKE ?");
                        $q->execute([self::utc($now),$cid,$project,$id,self::utc($now),self::AUTOMATIC_JOB_PREFIX.'%']);
                    }
                    $q = $pdo->prepare("SELECT COUNT(*) FROM manager_prepared_replies WHERE project_key=? AND status='pending' AND expires_at>?");
                    $q->execute([$project,self::utc($now)]);
                    if ((int)$q->fetchColumn() >= self::MAX_PENDING) { ++$out['skipped']; continue; }
                    $q = $pdo->prepare("INSERT INTO manager_prepared_replies (job_id,conversation_id,manager_id,project_key,context_revision,instruction_revision,latest_message_id,status,created_at,expires_at,customer_input_revision,preparation_policy_revision) VALUES (?,?,?,?,?,?,?,'pending',?,?,?,?)");
                    $q->execute([$id,$cid,$actor,$project,$revision,$instruction,$latest,self::utc($now),self::utc($now+self::TTL_SECONDS),$input,$policy['binding']]);
                    ++$out['inserted']; $out['job_ids'][] = $id;
                } catch (Throwable $ignored) {
                    // A concurrent enqueue of the deterministic job is the same work item.
                    if (self::load($pdo, $id) !== null) { ++$out['existing']; $out['job_ids'][] = $id; }
                    else return self::failure('queue_unavailable');
                }
            }
            return $out;
        } catch (Throwable $ignored) { return self::failure('queue_unavailable'); }
    }

    /** A ready input can still have earlier edits. Compare against the collector's
     * authorized snapshot before exporting it. Pending work keeps its cheap skip. */
    public static function needsBackgroundRefresh(PDO $pdo,int $cid,int $actor,array $source,?string $handled,int $latest,?Closure &$check): bool
    {
        $check=null;
        if($handled!==null&&!self::isAutomaticJob($handled))return false;
        // A historical receipt can match the text again after A -> B -> A.
        // Only the current head determines whether the editor can see a draft.
        [$id,,$generation,$row]=self::automaticHead($cid,$source['id'],includeJob:true,withPolicy:true);
        if(!$row||$row['customer_input_revision']!==$source['revision']
            ||(int)$row['latest_message_id']!==$latest||$row['instruction_revision']!==self::instructionRevision())return true;
        $bound=self::matchesLoadedPolicy($pdo,$row);
        // A different owner may now hold the head. Check interleaved claims
        // against the authorized snapshot before exporting a candidate.
        // Enqueue independently checks the budget before inserting a successor.
        if($generation>=2){
            $binding=$row['preparation_policy_revision']??null;
            $check=static function(array $snapshot)use($pdo,$cid,$actor,$id,$source,$bound,$binding):bool{
                $revision=$snapshot['revision']??null;
                if(!self::revision($revision))return false;
                if(!$bound)$binding=ManagerPreparationPolicy::effective($pdo,$actor,$cid,'anytour')['binding'];
                return self::attemptsExhausted($pdo,$cid,$source['id'],$id,$actor,$revision,
                    $source['revision'],self::instructionRevision(),$binding);
            };
        }
        if(!$bound&&self::waitingTakeOwner($pdo,$row)!==$actor)return true;
        $current=self::currentRow($row);
        if($row['status']==='pending'&&$current)return false;
        $exhausted=false;$previous=null;
        if(!$current&&$generation>0){
            $previous=self::previousAutomatic($pdo,$cid,$source['id'],$id,$generation);
            $exhausted=$previous!==null&&$previous['customer_input_revision']===$source['revision']
                &&$previous['context_revision']===$row['context_revision']
                &&($row['status']==='ready'||$previous['status']==='pending');
        }
        // A failed retry only exhausts its own context. A different earlier
        // message, attachment or trip can leave the final input unchanged.
        if($row['status']==='pending'&&!$exhausted)return true;
        if(!$current&&!$exhausted&&self::renewableUntil($row)===null){
            $proposal=json_decode($row['proposal_json']??'',true,16);
            if(!empty($proposal['should_draft'])&&($proposal['next_action']??'no_contact')!=='no_contact'){
                if($previous!==null && (int)$previous['manager_id']===0 && $actor>0){
                    $otherAttempts=$check;
                    $check=static fn(array $snapshot):bool=>
                        self::refreshedAfterTake($pdo,$actor,$previous,$row,$snapshot)
                        || ($otherAttempts!==null && $otherAttempts($snapshot));
                }
                return true;
            }
        }
        // Only a lawful take may compare the owner-independent waiting revision.
        $field=$bound?'revision':'preparation_revision';
        $expected=$row['context_revision'];
        $check=static fn(array $snapshot):bool=>$expected===($snapshot[$field]??null);
        return true;
    }

    // A waiting job and its assigned replacement hash the same evidence
    // differently. Count the refresh only when both match one fresh snapshot
    // and the original take still binds the waiting job to this manager.
    private static function refreshedAfterTake(PDO $pdo,int $actor,array $waiting,array $owned,array $snapshot): bool
    {
        return $actor>0 && (int)$owned['manager_id']===$actor && (int)$waiting['manager_id']===0
            && $owned['status']==='ready' && $waiting['status']==='ready'
            && (int)$waiting['conversation_id']===(int)$owned['conversation_id']
            && (int)$waiting['latest_message_id']===(int)$owned['latest_message_id']
            && $waiting['instruction_revision']===$owned['instruction_revision']
            && $waiting['customer_input_revision']===$owned['customer_input_revision']
            && $owned['context_revision']===($snapshot['revision']??null)
            && $waiting['context_revision']===($snapshot['preparation_revision']??null)
            && self::waitingTakeOwner($pdo,$waiting)===$actor;
    }

    private static function attemptsExhausted(PDO $pdo,int $cid,int $message,string $head,
        int $owner,string $revision,string $input,string $instruction,?string $binding): bool
    {
        // Only inspect claims for this exact contract and policy, never a
        // proposal or an unclaimed task. A ready result breaks the failure run.
        $base=self::automaticBaseId($cid,$message);
        $q=$pdo->prepare("SELECT status,expires_at FROM manager_prepared_replies
            WHERE (job_id=? OR job_id BETWEEN ? AND ?) AND conversation_id=? AND manager_id=?
            AND context_revision=? AND customer_input_revision=? AND instruction_revision=?
            AND ".($binding===null?'preparation_policy_revision IS NULL':'preparation_policy_revision=?')."
            AND worker_started_at IS NOT NULL ORDER BY CASE WHEN job_id=? THEN 1 ELSE 0 END,job_id DESC LIMIT 2");
        $args=[$base,substr($head,0,-8).'00000001',$head,$cid,$owner,$revision,$input,$instruction];
        if($binding!==null)$args[]=$binding;
        $args[]=$base;
        $q->execute($args);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $now=self::utc(time());
        return count($rows)===2 && $rows[0]['status']==='pending' && $rows[1]['status']==='pending'
            && $rows[0]['expires_at']<=$now && $rows[1]['expires_at']<=$now;
    }

    private static function previousAutomatic(PDO $pdo,int $cid,int $message,string $id,int $generation): ?array
    {
        return self::load($pdo,$generation===1?self::automaticBaseId($cid,$message)
            :substr($id,0,-8).sprintf('%08x',$generation-1));
    }

    /** Existing cron's bounded preparation pass; no model, send or task mutation. */
    public static function collectAndEnqueue(array $managerIds, ?string $capturedAtUtc = null, bool $automatic = false): array
    {
        try {
            $pdo = ConversationDb::connection();
            if ($pdo->inTransaction()) return self::failure('queue_unavailable');
            $project = ProjectConfig::projectId();
            if (!self::project($project)) return self::failure('queue_unavailable');
            $q = $pdo->prepare("SELECT lane,after_id,version FROM manager_preparation_cursors WHERE project_key=? AND lane='waiting'");
            $q->execute([$project]);
            $states = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!in_array($row['lane'], ['waiting','due','active'], true)
                    || filter_var($row['after_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]) === false
                    || filter_var($row['version'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) === false) return self::failure('queue_unavailable');
                $states[$row['lane']] = ['after_id'=>(int)$row['after_id'],'version'=>(int)$row['version']];
            }
            $reconciliation = self::reconcilePending($pdo, $project, $automatic);
            $candidates = 0; $rows = []; $pages = [];
            $capture = static function(string $lane, int $limit, bool $wrap) use ($pdo,$managerIds,$capturedAtUtc,$automatic,&$pages,&$states,&$candidates,&$rows): void {
                $cursor = $pages[$lane]['next_cursor'] ?? $states[$lane]['after_id'] ?? 0;
                $page = ManagerDraftPilotCollector::collect($pdo,$managerIds,$limit,null,null,$capturedAtUtc,true,['lane'=>'fresh','automatic'=>$automatic,'after_id'=>$cursor]);
                if (empty($page['ok'])) throw new RuntimeException('collection_failed');
                if ($wrap && $cursor > 0 && $page['candidate_count'] === 0) {
                    $page = ManagerDraftPilotCollector::collect($pdo,$managerIds,$limit,null,null,$capturedAtUtc,true,['lane'=>'fresh','automatic'=>$automatic,'after_id'=>0]);
                    if (empty($page['ok'])) throw new RuntimeException('collection_failed');
                }
                $candidates += $page['candidate_count'];
                array_push($rows, ...$page['conversations']);
                $pages[$lane] = $page;
            };
            // Only recent unanswered input enters automatic work. Existing due
            // tasks and answered active chats are not a recurring archive sweep.
            $capture('waiting',self::MAX_BATCH,true);
            // A race can move a client between lanes; enqueue each binding once.
            $unique = [];
            foreach ($rows as $row) $unique[$row['conversation_id']] = $row;
            $queued = self::enqueue(array_values($unique), true, $automatic);
            if (empty($queued['ok'])) return $queued + ['stage'=>'enqueue'];
            foreach ($pages as $lane=>$page) {
                $old = $states[$lane] ?? null;
                if ($old === null) {
                    $ignore = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
                    $q = $pdo->prepare($ignore.' INTO manager_preparation_cursors (project_key,lane,after_id,version) VALUES (?,?,?,1)');
                    $q->execute([$project,$lane,$page['next_cursor']]);
                } else {
                    // Compare-and-set keeps a slower overlapping scan from
                    // moving a newer cursor backwards, including after wrap.
                    $q = $pdo->prepare('UPDATE manager_preparation_cursors SET after_id=?,version=version+1 WHERE project_key=? AND lane=? AND version=?');
                    $q->execute([$page['next_cursor'],$project,$lane,$old['version']]);
                }
            }
            return ['ok'=>true,'candidate_count'=>$candidates,'exported_count'=>count($unique),'queue'=>$queued,'reconciliation'=>$reconciliation];
        } catch (Throwable $ignored) { return self::failure('queue_unavailable'); }
    }

    /** Scheduled queue maintenance only; full snapshots never run in Inbox/pending reads. */
    private static function reconcilePending(PDO $pdo, string $project, bool $automatic): array
    {
        $q=$pdo->prepare("SELECT after_id,version FROM manager_preparation_cursors WHERE project_key=? AND lane='verify'");
        $q->execute([$project]);$cursor=$q->fetch(PDO::FETCH_ASSOC);
        if ($cursor && (filter_var($cursor['after_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>0]])===false
            || filter_var($cursor['version'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])===false)) throw new RuntimeException('invalid_cursor');
        $after=(int)($cursor['after_id']??0);$now=self::utc(time());
        $read=static function(int $after) use($pdo,$project,$now): array {
            $q=$pdo->prepare("SELECT * FROM manager_prepared_replies WHERE project_key=? AND status='pending' AND created_at<=? AND expires_at>? AND conversation_id>? ORDER BY conversation_id,job_id LIMIT ".self::MAX_BATCH);
            $q->execute([$project,$now,$now,$after]);return $q->fetchAll(PDO::FETCH_ASSOC);
        };
        $rows=$read($after);if (!$rows && $after>0) $rows=$read(0);
        $stats=['checked'=>0,'retired'=>0,'renewed'=>0,'deferred'=>0];$next=0;
        foreach($rows as $row){
            ++$stats['checked'];$next=(int)$row['conversation_id'];
            if (!self::validRow($row)){++$stats['deferred'];continue;}
            if($automatic&&$row['worker_started_at']!==null&&self::isAutomaticJob($row['job_id'])){
                // A live worker owns the conversation lock throughout inference.
                // A process exit drops that lock but not worker_started_at. Only
                // retire the abandoned attempt, never reopen the same receipt.
                $started=self::timestamp($row['worker_started_at']);
                if($started===null||$started>time()-60||!self::tryGeneration($next))continue;
                try{
                    $orphan=$pdo->prepare("UPDATE manager_prepared_replies SET expires_at=?
                        WHERE job_id=? AND status='pending' AND expires_at=? AND worker_started_at=?");
                    $orphan->execute([$now,$row['job_id'],$row['expires_at'],$row['worker_started_at']]);
                    $stats['retired']+=$orphan->rowCount();
                }finally{self::releaseGeneration($next);}
                continue;
            }
            if($automatic&&self::waitingTakeOwner($pdo,$row)!==null&&self::snapshotFor($pdo,$row)!==null)continue;
            $opened=self::openRequest($row);
            if($opened){
                $snapshot=ManagerAiDraftContextService::viewerSnapshot((int)$row['conversation_id'],(int)$row['requested_by_manager_id']);
            }else{
                try{$input=ManagerPreparationEligibility::input($pdo,(int)$row['conversation_id']);}
                catch(Throwable $ignored){++$stats['deferred'];continue;}
                $snapshot=$input===null?['ok'=>false,'error'=>'reply_not_allowed']:ManagerAiDraftContextService::preparationSnapshot((int)$row['conversation_id'],(int)$row['manager_id']);
            }
            try{if(!ManagerPreparationPolicy::matchesJob($pdo,$row))$snapshot=['ok'=>false,'error'=>'reply_not_allowed'];}
            catch(Throwable $ignored){++$stats['deferred'];continue;}
            $available=($snapshot['ok']??false)===true;
            if (!$available && !in_array($snapshot['error']??'', ['unauthorized','not_found','reply_not_allowed','suspended','invalid_conversation_id'],true)){
                // Storage/transport uncertainty is not proof of stale work.
                ++$stats['deferred'];continue;
            }
            $sameProject=$available && ($opened ? ($snapshot['project_key']??null)===$project
                &&self::openViewer($snapshot,(int)$row['requested_by_manager_id'])&&self::openBindingMatches($row,$snapshot)
                : self::projectFor($pdo,(int)$row['conversation_id'],(int)$row['manager_id'])===$project);
            if ($sameProject && self::matches($snapshot,$row['context_revision'],(int)$row['latest_message_id'])
                && hash_equals(self::instructionRevision(),$row['instruction_revision'])) continue;
            // Never touch a ready result, newer binding or concurrent completion.
            $q=$pdo->prepare("UPDATE manager_prepared_replies SET expires_at=? WHERE job_id=? AND status='pending' AND context_revision=? AND instruction_revision=? AND expires_at=?");
            $q->execute([$now,$row['job_id'],$row['context_revision'],$row['instruction_revision'],$row['expires_at']]);
            if ($q->rowCount()!==1) continue;
            ++$stats['retired'];
            // An opening request can be retired, never automatically recreated
            // from the background collector's different eligibility policy.
            if($opened)continue;
            if (self::isAutomaticJob($row['job_id']) && !$automatic) continue;
            if (!$sameProject) continue;
            $renewed=self::enqueue([['conversation_id'=>(int)$row['conversation_id'],'manager_id'=>(int)$row['manager_id'],
                'project_key'=>$project,'context_revision'=>$snapshot['revision'],'latest_message_id'=>$snapshot['latest_message_id']]],true,$automatic);
            if (empty($renewed['ok'])) throw new RuntimeException('reconciliation_failed');
            $stats['renewed']+=(int)$renewed['inserted'];
        }
        if (!$cursor){
            $ignore=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'INSERT IGNORE':'INSERT OR IGNORE';
            $q=$pdo->prepare($ignore." INTO manager_preparation_cursors (project_key,lane,after_id,version) VALUES (?,'verify',?,1)");$q->execute([$project,$next]);
        }else{
            $q=$pdo->prepare("UPDATE manager_preparation_cursors SET after_id=?,version=version+1 WHERE project_key=? AND lane='verify' AND version=?");
            $q->execute([$next,$project,(int)$cursor['version']]);
        }
        return $stats;
    }

    private const POLICY_FROM = "pc.manager_id AS policy_current_owner,pc.status AS policy_current_status,pc.project_key AS policy_current_project,ps.state_json AS policy_personal_json,pq.rule_json AS policy_queue_json
        FROM manager_prepared_replies j
        LEFT JOIN conversations pc ON pc.id=j.conversation_id
        LEFT JOIN manager_personal_workspace_states ps ON ps.manager_id=j.manager_id
        LEFT JOIN manager_preparation_queue_policies pq ON pq.project_key=j.project_key";

    /** Worker inventory: one bounded metadata read, never archive/full context. */
    public static function pending(int $limit = self::MAX_BATCH, bool $automatic = false): array
    {
        if ($limit < 1 || $limit > self::MAX_BATCH) return self::failure('invalid_limit');
        try {
            $pdo=ConversationDb::connection();
            if($pdo->inTransaction())return self::failure('queue_unavailable');
            $now=self::utc(time());
            $base="SELECT j.job_id,j.conversation_id,j.manager_id,j.project_key,j.context_revision,j.instruction_revision,j.latest_message_id,j.created_at,j.expires_at,j.purpose,j.requested_by_manager_id,j.viewer_access_revision,j.preparation_policy_revision,".self::POLICY_FROM." WHERE j.project_key=? AND j.status='pending' AND j.created_at<=? AND j.expires_at>? AND j.instruction_revision=?"
                .' AND j.latest_message_id=(SELECT MAX(pm.id) FROM messages pm WHERE pm.conversation_id=j.conversation_id)'
                .' AND '.($automatic?'':'NOT ')."(j.job_id LIKE '".self::AUTOMATIC_JOB_PREFIX."%')"
                .($automatic?' AND j.worker_started_at IS NULL':'');
            $taken=$automatic?" OR (j.manager_id=0 AND c.status='manager' AND m.is_active=1)":"";
            $background=$base." AND j.purpose='background' AND EXISTS (SELECT 1 FROM conversations c LEFT JOIN managers m ON m.id=c.manager_id WHERE c.id=j.conversation_id AND c.project_key=j.project_key AND c.is_test=0 AND NOT ".InternalOwnerDialogueScope::conversationSql('c')." AND ((c.manager_id=j.manager_id AND c.status='manager' AND m.is_active=1) OR (j.manager_id=0 AND c.manager_id IS NULL AND c.status='waiting_manager' AND EXISTS (SELECT 1 FROM managers a JOIN manager_projects ap ON ap.manager_id=a.id JOIN projects p ON p.id=ap.project_id WHERE a.is_active=1 AND a.role='admin' AND p.is_active=1 AND p.project_key=j.project_key))".$taken."))"
                .' AND '.ManagerPreparationEligibility::sql('j.conversation_id',(string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            // Metadata-only current requester/project/source scope. Histories,
            // precise context and access revisions are rechecked in context/save.
            $opened=$base." AND j.purpose='open_chat' AND EXISTS (SELECT 1 FROM conversations c JOIN managers r ON r.id=j.requested_by_manager_id JOIN manager_projects rp ON rp.manager_id=r.id JOIN projects p ON p.id=rp.project_id WHERE c.id=j.conversation_id AND c.project_key=j.project_key AND p.project_key=c.project_key AND p.is_active=1 AND r.is_active=1 AND COALESCE(c.manager_id,0)=j.manager_id AND ((c.status='manager' AND c.manager_id=r.id) OR r.role='admin'))";
            $order=' ORDER BY j.created_at,j.job_id LIMIT '.self::MAX_PENDING;
            // Each lane is bounded before union. Interleaving prevents a full
            // archive backlog hiding an opened chat, or opening chats starving
            // ordinary preparation. One empty lane fills from the other.
            // Access changes may invalidate the oldest coarse candidates. Read
            // at most the global pending cap, then stop canonical metadata checks
            // as soon as this lane has enough accepted current rows.
            $openOrder=' ORDER BY j.created_at,j.job_id LIMIT '.self::MAX_PENDING;
            $q=$pdo->prepare('SELECT * FROM ('.$opened.$openOrder.') AS opened_jobs UNION ALL SELECT * FROM ('.$background.$order.') AS background_jobs');
            $args=[ProjectConfig::projectId(),$now,$now,self::instructionRevision()];
            $q->execute(array_merge($args,$args,ManagerPreparationEligibility::window($now)));
            $lanes=['open_chat'=>[],'background'=>[]];
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
                if(!self::validRow($row))continue;
                if(!ManagerPreparationPolicy::matchesInventory($row)
                    &&(!$automatic||self::waitingTakeOwner($pdo,$row)===null))continue;
                foreach(['policy_current_owner','policy_current_status','policy_current_project','policy_personal_json','policy_queue_json'] as $field)unset($row[$field]);
                if(self::openRequest($row)&&count($lanes['open_chat'])>=$limit)continue;
                if(self::openRequest($row)&&!self::openMetadataAllowed($row))continue;
                foreach(['conversation_id','manager_id','latest_message_id'] as $field)$row[$field]=(int)$row[$field];
                $lanes[$row['purpose']][]=$row;
            }
            $jobs=[];
            for($i=0;$i<$limit&&count($jobs)<$limit;$i++)foreach(['open_chat','background'] as $lane){
                if(isset($lanes[$lane][$i])&&count($jobs)<$limit)$jobs[]=$lanes[$lane][$i];
            }
            return ['ok'=>true,'jobs'=>$jobs];
        }catch(Throwable $ignored){return self::failure('queue_unavailable');}
    }

    /** Canonical authorization is repeated before exposing each private context. */
    public static function context(string $jobId, ?callable $selectionTransport = null, bool $automatic = false,
        bool $fast = false, ?Closure &$finishAutomatic = null): array
    {
        $finishAutomatic = null;
        try {
            $pdo = ConversationDb::connection();
            if ($pdo->inTransaction() || !self::revision($jobId) || self::isAutomaticJob($jobId)!==$automatic) return self::failure('job_unavailable');
            $row = self::load($pdo, $jobId, $automatic);
            if ($row === null || $row['status'] !== 'pending' || !self::currentRow($row)) return self::failure('job_unavailable');
            $snapshot = self::snapshotFor($pdo, $row);
            if ($snapshot === null) return self::failure('stale_context');
            $knowledge = $snapshot['company_knowledge'];
            // Only this explicit context read may fetch supported public cards.
            // snapshotFor has already committed its short read-only transaction.
            $budget = $automatic && $fast ? new ManagerDraftMaterialBudget() : null;
            $input = ManagerAiDraftService::prepareInput($snapshot['context'], $knowledge,
                static fn(): ManagerSelectionSnapshot => ManagerSelectionSnapshot::read($snapshot, $selectionTransport, $budget),
                $snapshot['reference_context'] ?? null,
                isset($snapshot['photo_context'])?static fn(array $context):?array=>$snapshot['photo_context']->read($context, budget:$budget):null);
            if (isset($input['error'])) return self::failure('context_unavailable');
            // Project once for the provider and the matching private input receipt.
            if ($automatic && $fast) $input['context']=ManagerAiDraftService::fastContext($input['context']);
            // Network I/O must not expose a now-revoked/edited/expired job.
            $fresh = self::load($pdo, $jobId, $automatic);
            if ($fresh === null || $fresh['status'] !== 'pending' || !self::currentRow($fresh)) return self::failure('job_unavailable');
            $checked = self::snapshotFor($pdo, $fresh);
            if ($checked === null || $fresh['context_revision'] !== $row['context_revision']) return self::failure('stale_context');
            $packet = ['ok'=>true,'job_id'=>$jobId,'revision'=>$row['context_revision'],
                'preparation_scope'=>self::openRequest($row) ? 'opened_chat' : ((int)$row['manager_id'] === 0 ? 'unassigned_waiting' : 'assigned_manager'),
                'latest_message_id'=>(int)$row['latest_message_id'],
                'context'=>$input['context'],'image_inputs'=>$input['images']??[],
                'company_knowledge'=>['facts'=>$knowledge->facts(),'revision'=>$knowledge->revision()],
                'instructions'=>ManagerAiDraftService::instructions($input['context']),'instruction_revision'=>$row['instruction_revision']]
                + ($automatic ? ['preflight'=>$input['preflight']] : []);
            if ($automatic) {
                // Keep the unprojected validation inputs local to this worker. They
                // never enter the model packet, a receipt or a process-wide cache.
                $validation = array_intersect_key($checked, array_flip(['context','company_knowledge','reference_context']));
                $revision = $row['context_revision'];
                $finishAutomatic = static fn(array $proposal, ?ManagerPreparedInputEvidence $evidence): array =>
                    self::saveProposal($jobId,$revision,$proposal,automatic:true,automaticEvidence:$evidence,validation:$validation);
            }
            return $packet;
        } catch (Throwable $ignored) { return self::failure('job_unavailable'); }
    }

    /** Called only after MCP packaging and the final surface authorization. No source writes. */
    public static function issueInput(array $packet,array $images,int $admin,?string $connection,callable $authorize): array
    {
        $started=false;$pdo=null;
        try{
            $authorize();
            $pdo=ConversationDb::connection();
            if($pdo->inTransaction())return self::failure('job_unavailable');
            $e=ManagerPreparedInputEvidence::capture($packet,$images);
            if(!$e||!ManagerPreparedInputService::identity($admin,$connection))return ['ok'=>true,'capture'=>['captured'=>false,'reason'=>'capture_unavailable']];
            if(self::isAutomaticJob($packet['job_id']))return self::failure('job_unavailable');
            $row=self::load($pdo,$packet['job_id']);
            if(!$row||$row['status']!=='pending'||!self::currentRow($row)||!ManagerPreparedInputService::matches($e,$row))return self::failure('job_unavailable');
            $snapshot=self::snapshotFor($pdo,$row);
            if(!$snapshot||$snapshot['company_knowledge']->revision()!==$packet['company_knowledge']['revision'])return self::failure('stale_context');
            // No network read after this final authorization. The job lock also
            // serializes the issuance cap against completions and other readers.
            $authorize();$pdo->beginTransaction();$started=true;
            if(!ManagerPreparationPolicy::lockJobPolicy($pdo,$row))return self::failure('stale_context');
            $fresh=self::lockedJob($pdo,$row['job_id']);
            if(!$fresh||$fresh['status']!=='pending'||!self::currentRow($fresh)||!ManagerPreparedInputService::matches($e,$fresh))return self::failure('job_unavailable');
            if(!ManagerPreparationPolicy::matchesJob($pdo,$fresh))return self::failure('stale_context');
            $capture=ManagerPreparedInputService::record($pdo,$fresh,$e,$admin,$connection);
            $pdo->commit();$started=false;return ['ok'=>true,'capture'=>$capture];
        }catch(DomainException $error){throw $error;}
        catch(Throwable $ignored){return ['ok'=>true,'capture'=>['captured'=>false,'reason'=>'capture_unavailable']];}
        finally{if($started&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();}
    }

    /** Reserve work only at final worker delivery; assembling context stays read-only. */
    public static function claimWorkerContext(array $packet): array
    {
        try{
            $jobId=$packet['job_id']??null;
            if(is_string($jobId)&&self::isAutomaticJob($jobId))return self::failure('job_unavailable');
            if(!self::revision($jobId))return self::failure('job_unavailable');
            $pdo=ConversationDb::connection();
            $row=self::load($pdo,$jobId);
            if($row===null)return self::failure('job_unavailable');
            $cid=(int)$row['conversation_id'];
            if(!self::tryGeneration($cid))return self::failure('job_unavailable');
            try{
                $fresh=self::load($pdo,$jobId);
                if($fresh===null||$fresh['status']!=='pending'||!self::currentRow($fresh)
                    ||$fresh['context_revision']!==($packet['revision']??null)
                    ||(int)$fresh['latest_message_id']!==($packet['latest_message_id']??null))return self::failure('job_unavailable');
                $current=self::snapshotFor($pdo,$fresh);
                if($current===null)return self::failure('stale_context');
                $owner=(int)$fresh['manager_id'];
                if((!self::openRequest($fresh)||(int)$fresh['requested_by_manager_id']===$owner)
                    &&ManagerAiDraftFeedbackService::currentManual($cid,$owner,$current,self::TTL_SECONDS)!==null)
                    return self::failure('job_unavailable');
                if(($fresh['worker_started_at']??null)===null){
                    $q=$pdo->prepare("UPDATE manager_prepared_replies SET worker_started_at=? WHERE job_id=? AND status='pending' AND worker_started_at IS NULL AND expires_at>?");
                    $now=self::utc(time());$q->execute([$now,$jobId,$now]);
                    if($q->rowCount()!==1)return self::failure('job_unavailable');
                }
                return ['ok'=>true];
            }finally{self::releaseGeneration($cid);}
        }catch(Throwable $ignored){return self::failure('job_unavailable');}
    }

    /** One quiet-period gate for the webhook, opened chat and cron. */
    public static function automaticQuietRemaining(string $jobId): ?array
    {
        if(!self::isAutomaticJob($jobId))return null;
        $pdo=ConversationDb::connection();
        $row=self::load($pdo,$jobId);
        if($row===null||$row['status']!=='pending'||!self::currentRow($row)||$row['worker_started_at']!==null)return null;
        $gate=self::inboundQuietGate((int)$row['conversation_id']);
        return $gate!==null&&self::automaticJobId($gate['conversation'],$gate['message'])===$jobId?$gate:null;
    }

    /** Debounce before assembling the full conversation context in a webhook worker. */
    public static function inboundQuietGate(int $cid,int $expected=0): ?array
    {
        $pdo=ConversationDb::connection();
        $driver=(string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $q=$pdo->prepare("SELECT m.id,m.metadata_json,c.status FROM conversations c JOIN messages m
            ON m.id=".ManagerPreparationEligibility::latestSql('c.id',$driver)."
            WHERE c.id=? AND c.project_key='anytour' AND c.is_test=0 AND c.status IN ('waiting_manager','manager')");
        $q->execute([$cid]);$input=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if(!$input||($expected>0&&(int)$input['id']!==$expected))return null;
        $metadata=json_decode($input['metadata_json']??'',true,32);
        $quiet=$metadata['_ghost_quiet_ms']??null;
        if(!in_array($quiet,[ManagerAutomaticDraftDispatch::INBOUND_QUIET_MS,1000,2500],true)){
            // Existing rows without a recognized stamp keep their historical fallback.
            $quiet=$input['status']==='waiting_manager'?2500:1000;
        }
        $clock=ManagerAutomaticDraftDispatch::webhookMilliseconds($input['metadata_json']);
        $seconds=ConversationRecordClock::read($input['metadata_json']);
        // For old second-only records use the latest possible instant in the second.
        $recorded=$clock['recorded_ms']??($seconds===null?null:($seconds+1)*1000);
        $remaining=$recorded===null?0:max(0,$recorded+$quiet-(int)(microtime(true)*1000));
        return ['conversation'=>$cid,'message'=>(int)$input['id'],'remaining_ms'=>$remaining,'clock'=>$clock,
            'series_end_ms'=>$clock===null?null:$clock['recorded_ms']+$quiet,
            'queue_lane'=>$input['status']==='waiting_manager'?'waiting':'mine'];
    }

    /** Claim once even if two APP processes observe the same pending row. */
    public static function claimAutomatic(string $jobId): bool
    {
        if(!self::isAutomaticJob($jobId))return false;
        $now=self::utc(time());
        $q=ConversationDb::connection()->prepare("UPDATE manager_prepared_replies SET worker_started_at=? WHERE job_id=?
            AND project_key='anytour' AND status='pending' AND worker_started_at IS NULL AND expires_at>?");
        $q->execute([$now,$jobId,$now]);
        return $q->rowCount()===1;
    }

    public static function automaticCurrent(string $jobId): bool
    {
        if(!self::isAutomaticJob($jobId))return false;
        $pdo=ConversationDb::connection();
        $row=self::load($pdo,$jobId);
        return $row!==null&&$row['status']==='pending'&&self::currentRow($row)&&self::snapshotFor($pdo,$row)!==null;
    }

    /** Keep the key for deduplication but stop advertising failed/stale work. */
    public static function retireAutomatic(string $jobId): void
    {
        if(!self::isAutomaticJob($jobId))return;
        $now=self::utc(time());
        $q=ConversationDb::connection()->prepare("UPDATE manager_prepared_replies SET expires_at=? WHERE job_id=?
            AND status='pending' AND expires_at>?");
        $q->execute([$now,$jobId,$now]);
    }

    private static function lockedJob(PDO $pdo,string $job): ?array
    {
        $q=$pdo->prepare('SELECT * FROM manager_prepared_replies WHERE job_id=?'.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
        $q->execute([$job]);$r=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $r&&self::validRow($r)?$r:null;
    }

    /** Imported analysis is validated locally. This path never selects a provider transport. */
    public static function complete(string $jobId, string $expectedRevision, array $proposal, ?string $inputReceipt=null, int $admin=0, ?string $connection=null, ?callable $authorize=null, bool $automatic=false, ?ManagerPreparedInputEvidence $automaticEvidence=null): array
    {
        return self::saveProposal($jobId,$expectedRevision,$proposal,$inputReceipt,$admin,$connection,$authorize,$automatic,$automaticEvidence);
    }

    private static function saveProposal(string $jobId, string $expectedRevision, array $proposal, ?string $inputReceipt=null,
        int $admin=0, ?string $connection=null, ?callable $authorize=null, bool $automatic=false,
        ?ManagerPreparedInputEvidence $automaticEvidence=null, ?array $validation=null): array
    {
        $pdo=null;$started=false;
        try {
            $pdo = ConversationDb::connection();
            if ($pdo->inTransaction() || !self::revision($jobId) || !self::revision($expectedRevision) || self::isAutomaticJob($jobId)!==$automatic) return self::failure('invalid_job');
            $row = self::load($pdo, $jobId);
            if ($row === null || !self::currentRow($row) || !hash_equals($row['context_revision'], $expectedRevision)) return self::failure('job_unavailable');
            $snapshot = $validation ?? self::snapshotFor($pdo, $row);
            if ($snapshot === null) return self::failure('stale_context');
            if($automatic && is_string($proposal['draft']??null) && ManagerGhostOfferCheck::required($proposal['draft']))
                return self::failure('invalid_proposal');
            $json = self::validatedJson($proposal, $snapshot);
            if ($json === null && $validation === null) return self::failure('invalid_proposal');
            if (!in_array($row['status'],['pending','ready'],true)) return self::failure('job_unavailable');
            // The prior snapshot only validates the proposal. Recheck current
            // access, policy, full evidence revision and head after inference.
            $snapshot=self::snapshotFor($pdo,$row);
            if($snapshot===null)return self::failure('stale_context');
            if ($json === null) return self::failure('invalid_proposal');
            $hash = hash('sha256', $json);
            if($authorize!==null)$authorize();
            $pdo->beginTransaction();$started=true;
            if(!ManagerPreparationPolicy::lockJobPolicy($pdo,$row,$automatic
                ? static fn(): bool => self::waitingTakeOwner($pdo,$row,true)!==null : null))return self::failure('stale_context');
            $row=self::lockedJob($pdo,$jobId);
            if(!$row||!self::currentRow($row)||!hash_equals($row['context_revision'],$expectedRevision))return self::failure('job_unavailable');
            if($automatic){
                // Use a current locking read, not the transaction's earlier policy snapshot.
                $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
                $latest=$pdo->prepare('SELECT id FROM messages WHERE conversation_id=? ORDER BY id DESC LIMIT 1'.$suffix);
                $latest->execute([(int)$row['conversation_id']]);
                $stillCurrent=(int)$latest->fetchColumn()===(int)$row['latest_message_id'];
                $latest->closeCursor();
                if(!$stillCurrent)return self::failure('stale_context');
            }
            if($inputReceipt!==null){
                $e=ManagerPreparedInputService::receipt($pdo,$inputReceipt,$row,$admin,$connection);
                if(!$e)return self::failure('invalid_input_receipt');
                if($e->packet()['company_knowledge']['revision']!==$snapshot['company_knowledge']->revision())return self::failure('stale_context');
                // Recapturing references without the original selection/photo
                // payload can admit evidence omitted from the worker's input.
                // New promises require the exact canonical issuance receipt.
                if(!ManagerPromiseCandidates::valid($proposal['manager_promises']??[],$e->packet()['context']))return self::failure('invalid_proposal');
            }elseif($automaticEvidence!==null){
                if(!$automatic||!ManagerPreparedInputService::matches($automaticEvidence,$row)
                    ||!ManagerPromiseCandidates::valid($proposal['manager_promises']??[],$automaticEvidence->packet()['context']))
                    return self::failure('invalid_input_receipt');
            }elseif(!empty($proposal['manager_promises']))return self::failure('invalid_input_receipt');
            $linked=null;$captureUnknown=false;
            if($inputReceipt!==null)$linked=ManagerPreparedInputService::linked($pdo,$jobId);
            elseif($row['status']==='ready'){
                try{$linked=ManagerPreparedInputService::linked($pdo,$jobId);}
                catch(Throwable $ignored){$captureUnknown=true;}
            }
            if($row['status']==='ready'){
                if($inputReceipt!==null&&$linked!==$inputReceipt)return self::failure('completion_conflict');
                $result=self::completed($row,$hash);
                $pdo->commit();$started=false;return $result+['input_provenance'=>$captureUnknown?'unknown':($linked===null?'not_captured':'server_issued_context')];
            }
            if($row['status']!=='pending'||$linked!==null)return self::failure('completion_conflict');
            if(!ManagerPreparationPolicy::matchesJob($pdo,$row)
                &&(!$automatic||self::waitingTakeOwner($pdo,$row,true)===null))return self::failure('stale_context');
            $now=time();
            $q=$pdo->prepare("UPDATE manager_prepared_replies SET status='ready',proposal_json=?,proposal_sha256=?,prepared_at=?,expires_at=? WHERE job_id=? AND status='pending' AND context_revision=? AND instruction_revision=? AND expires_at>?");
            $q->execute([$json,$hash,self::utc($now),self::utc($now+self::TTL_SECONDS),$jobId,$expectedRevision,self::instructionRevision(),self::utc($now)]);
            if($q->rowCount()!==1)return self::failure('completion_conflict');
            if($automaticEvidence!==null){
                $receipt=ManagerPreparedInputService::recordAutomatic($pdo,$row,$automaticEvidence);
                if(!empty($receipt['captured']))$inputReceipt=$receipt['receipt_id'];
            }
            if($inputReceipt!==null)ManagerPreparedInputService::link($pdo,$jobId,$inputReceipt);
            $fresh=self::load($pdo,$jobId);$result=$fresh?self::completed($fresh,$hash):self::failure('queue_unavailable');
            if(empty($result['ok']))return $result;
            $pdo->commit();$started=false;$result['idempotent']=false;
            return $result+['input_provenance'=>$inputReceipt===null?'not_captured':'server_issued_context'];
        }catch(DomainException $error){throw $error;}
        catch(Throwable $ignored){return self::failure('queue_unavailable');}
        finally{if($started&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();}
    }

    /** Read-only cache lookup: even an old caller snapshot cannot reveal a stale proposal. */
    public static function prepared(int $cid, int $actor, array $snapshot,bool $passive=false,
        ?string $automaticJob=null,bool $reportUnavailable=false,?array $pollPolicy=null): array
    {
        return self::lookupPrepared($cid,$actor,$snapshot,$passive,$automaticJob,
            reportUnavailable:$reportUnavailable,pollPolicy:$pollPolicy);
    }

    /** The owner poll has only a displayed message ID. Auditors still supply their bound viewer snapshot. */
    public static function ownedAutomatic(int $cid,int $actor,int $displayedLatest,string $job): array
    {
        if($actor<=0||$displayedLatest<=0||!self::isAutomaticJob($job))return ['ok'=>true,'prepared'=>false];
        return self::lookupPrepared($cid,$actor,null,true,$job,$displayedLatest);
    }

    private static function lookupPrepared(int $cid,int $actor,?array $snapshot,bool $passive,?string $automaticJob,
        ?int $displayedLatest=null,bool $reportUnavailable=false,?array $pollPolicy=null): array
    {
        $empty = ['ok'=>true,'prepared'=>false];
        try {
            $pdo = ConversationDb::connection();
            if ($pdo->inTransaction() || $cid <= 0 || $actor < 0) return $empty;
            // Assigned passive reads already have a viewer snapshot. Use it
            // only as a lookup key. No proposal can leave without a fresh
            // capture below, after selection. Never defer a take or audit.
            $ownerPoll=$passive && $automaticJob===null && $actor>0 && ($snapshot['owner_id']??null)===$actor
                && empty($snapshot['supervisor_read']) && empty($snapshot['owner_read']) && !isset($snapshot['viewer_id'])
                && ($snapshot['project_key']??null)==='anytour' && ProjectConfig::projectId()==='anytour';
            // Use the endpoint's server-side policy projection only to select
            // candidates. Every hit still rechecks the live rule and binding.
            if(!$ownerPoll)$pollPolicy=null;
            if($pollPolicy!==null&&!$pollPolicy['allowed'])return $empty;
            $requested=$automaticJob===null?self::requestedPrepared($pdo,$cid,$actor,$snapshot,$passive,$reportUnavailable,$pollPolicy):null;
            if($requested!==null)return $requested;
            $filter=$ownerPoll?$snapshot:($actor>0 ? ManagerAiDraftContextService::snapshot($cid, $actor)
                : ManagerAiDraftContextService::viewerSnapshot($cid,(int)($snapshot['viewer_id']??0)));
            if($reportUnavailable&&($filter['error']??null)==='context_unavailable')return self::failure('prepared_unavailable');
            if($actor===0&&((int)($filter['owner_id']??-1)!==0||empty($filter['owner_read'])))return $empty;
            // Owned polls authorize and bind here, then snapshotFor revalidates the
            // exact job and its evidence after the read, including waiting takes.
            $readProject=null;
            if ($snapshot===null) {
                if (empty($filter['ok']) || ($filter['latest_message_id']??null)!==$displayedLatest) return $empty;
                // Owned reads use the configured project, as in snapshotFor.
                // Only supplied viewer snapshots can need an admin override.
            } elseif (!self::matches($filter, $snapshot['revision'] ?? null, $snapshot['latest_message_id'] ?? null)) return $empty;
            elseif(!$ownerPoll&&($actor===0||ManagerAuthService::isAdmin(ManagerAuthService::byId($actor))))$readProject=$filter['project_key']??null;
            elseif(!empty($snapshot['owner_read'])&&(int)($snapshot['viewer_id']??0)>0){
                $viewer=ManagerAiDraftContextService::viewerSnapshot($cid,(int)$snapshot['viewer_id']);
                if(empty($viewer['ok'])||empty($viewer['owner_read'])||(int)$viewer['owner_id']!==$actor
                    ||!self::matches($viewer,$snapshot['revision']??null,$snapshot['latest_message_id']??null)
                    ||($viewer['viewer_access_revision']??null)!==($snapshot['viewer_access_revision']??null))return $empty;
                $readProject=$filter['project_key']??null;
            }
            $project = self::projectFor($pdo, $cid, $actor,$readProject);
            if ($project === null) return $empty;
            $args=[$cid,$project,self::instructionRevision(),$filter['latest_message_id'],$actor,$filter['revision'],$filter['preparation_revision'] ?? ''];$policyFilter='';
            if($passive){
                $policy=$pollPolicy??ManagerPreparationPolicy::effective($pdo,$actor,$cid,$project);
                if(!$policy['allowed'])return $empty;
                $ownerBinding='(manager_id=? AND (preparation_policy_revision=? OR (preparation_policy_revision IS NULL AND ? IS NULL)))';
                $policyFilter=$automaticJob===null?' AND '.$ownerBinding:' AND ('.$ownerBinding.' OR manager_id=0)';
                array_push($args,$actor,$policy['binding'],$policy['binding']);
            }
            if($automaticJob!==null){
                $policyFilter.=' AND job_id=?';
                $args[]=$automaticJob;
            }
            $q = $pdo->prepare("SELECT * FROM manager_prepared_replies WHERE conversation_id=? AND project_key=? AND purpose='background' AND instruction_revision=? AND latest_message_id=? AND status='ready' AND ((manager_id=? AND context_revision=?) OR (manager_id=0 AND context_revision=?))".$policyFilter.' ORDER BY prepared_at DESC,created_at DESC,job_id DESC LIMIT 2');
            $q->execute($args);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if(!$row||!self::validRow($row))return $empty;
            // Successors sort by generation, but the original ID can sort
            // above all of them when a context is restored in one second.
            // Resolve only that tie. snapshotFor still requires the exact head.
            if($automaticJob===null && self::isAutomaticJob($row['job_id'])){
                $second=$q->fetch(PDO::FETCH_ASSOC);
                if($second && $second['prepared_at']===$row['prepared_at'] && $second['created_at']===$row['created_at']
                    && self::validRow($second) && str_starts_with($second['job_id'],self::successorPrefix($row['job_id'])))$row=$second;
            }
            $q->closeCursor();
            $until=null;
            if(!self::currentRow($row)||!self::readyTimes($row)){
                if($automaticJob===null||($until=self::renewableUntil($row))===null)return $empty;
            }
            // snapshotFor checks the current policy and both sides of a waiting
            // take. Bind that check to this reader instead of repeating it here.
            $fresh=$filter;
            if(self::isAutomaticJob($row['job_id'])){
                $verified=self::snapshotFor($pdo,$row,$passive?$actor:null,$reportUnavailable);
                if($verified===null)return $empty;
                if($ownerPoll)$fresh=$verified;
            }else{
                if($ownerPoll){
                    $fresh=ManagerAiDraftContextService::snapshot($cid,$actor);
                    if($reportUnavailable&&($fresh['error']??null)==='context_unavailable')return self::failure('prepared_unavailable');
                }
                if($passive&&!ManagerPreparationPolicy::matchesJob($pdo,$row))return $empty;
            }
            if($ownerPoll && (!self::matches($fresh,$filter['revision'],$filter['latest_message_id'])
                || ($fresh['project_key']??null)!==$project))return $empty;
            $json = $row['proposal_json'] ?? null;
            if (!is_string($json) || strlen($json) > self::MAX_PROPOSAL_BYTES
                || !self::revision($row['proposal_sha256'] ?? null) || !hash_equals($row['proposal_sha256'], hash('sha256', $json))) return $empty;
            $proposal = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($proposal) || self::validatedJson($proposal, $fresh) !== $json) return $empty;
            // Apply the same rule to old automatic rows without rewriting them.
            if(self::isAutomaticJob($row['job_id']) && ManagerGhostOfferCheck::required($proposal['draft']))return $empty;
            // The deferred evidence read can cross the stored validity boundary.
            if($ownerPoll && !self::readyTimes($row))return $empty;
            return ['ok'=>true,'prepared'=>true,'proposal'=>$proposal,'job_id'=>$row['job_id'],
                'revision'=>$fresh['revision'],'latest_message_id'=>(int)$row['latest_message_id'],
                'prepared_at'=>$row['prepared_at'],'expires_at'=>$until??$row['expires_at'],'preparation_source'=>self::isAutomaticJob($row['job_id'])?'manager2_automatic':'chatgpt_assistant'];
        } catch (Throwable $ignored) {
            // The editor must distinguish a transient read failure from a
            // confirmed miss. Other callers still treat the cache as optional.
            return $reportUnavailable ? self::failure('prepared_unavailable') : $empty;
        }
    }

    /** Only for an assigned automatic preview, after session and viewer revalidation. */
    public static function currentPreview(int $cid,int $actor,array $prepared,array $proposal,array $before): array
    {
        $stale=self::failure('context_stale');
        $pdo=ConversationDb::connection();
        $job=$prepared['job_id']??null;
        if($cid<1 || $actor<1 || $pdo->inTransaction() || ProjectConfig::projectId()!=='anytour'
            || empty($prepared['prepared']) || ($prepared['preparation_source']??null)!=='manager2_automatic'
            || !self::revision($job) || !self::isAutomaticJob($job)
            || ($before['owner_id']??null)!==$actor || !empty($before['supervisor_read']) || isset($before['viewer_access_revision'])
            || ($before['context']['conversation_id']??null)!==$cid || ($before['project_key']??null)!=='anytour'
            || !self::matches($before,$prepared['revision']??null,$prepared['latest_message_id']??null))return $stale;
        $json=ManagerAiDraftProposal::json($proposal);
        if($json===null || strlen($json)>self::MAX_PROPOSAL_BYTES)return $stale;

        // Read the optional evidence first. It independently verifies the job
        // and proposal. No pre-archive snapshot can authorize the response.
        $archive=ManagerPreparedInputService::read($pdo,[
            'preparation_job_id'=>$job,'conversation_id'=>$cid,'project_key'=>$before['project_key'],
            'latest_message_id'=>$before['latest_message_id'],'instruction_revision'=>self::instructionRevision(),'proposal_json'=>$json,
        ]);
        $source=ManagerPreparationEligibility::source($pdo,$cid);
        if($source===null)return $stale;
        [$id,,,$row]=self::automaticHead($cid,$source['id'],includeJob:true,withPolicy:true);
        if(!$row || $id!==$job || (int)$row['manager_id']!==$actor
            || $row['purpose']!=='background' || $row['status']!=='ready'
            || $row['context_revision']!==$prepared['revision']
            || (int)$row['latest_message_id']!==$prepared['latest_message_id']
            || $row['prepared_at']!==($prepared['prepared_at']??null)
            || $row['expires_at']!==($prepared['expires_at']??null)
            || !self::currentRow($row) || !self::readyTimes($row)
            || $row['proposal_json']!==$json || !hash_equals((string)$row['proposal_sha256'],hash('sha256',$json)))return $stale;

        // The full head above already binds this positive owner to the
        // source. Repeat both reads only after the fresh owner capture.
        $fresh=self::matchesLoadedPolicy($pdo,$row) && self::matchesSource($row,$source)
            ? self::captureBackground($pdo,$row,takenOwner:null,expectedOwner:$actor,reportUnavailable:true)
            : null;
        if($fresh===null){
            // Preserve the canonical viewer refusal. A later successful read
            // cannot restore a failed binding.
            $viewer=ManagerAiDraftContextService::viewerSnapshot($cid,$actor);
            return empty($viewer['ok']) ? self::failure($viewer['error']??'context_unavailable') : $stale;
        }
        $after=$fresh+['owner_id'=>$actor,'supervisor_read'=>false];
        try{
            $admission=ManagerAiReplyAdmission::prepared($actor,$before,$after,$proposal,$row,$archive,self::instructionRevision(),self::TTL_SECONDS,time());
        }catch(Throwable $ignored){$admission=ManagerAiReplyAdmission::unavailable();}
        // The owner can pause preparation or hand off the chat during
        // capture. Check the live rule with the final head, including the
        // base attempt whose ID alone survives deletion of its row.
        if(ManagerPreparationEligibility::source($pdo,$cid)!==$source)return $stale;
        [$head,,,$last]=self::automaticHead($cid,$source['id'],includeJob:true,withPolicy:true);
        if(!$last || $head!==$id || !self::matchesLoadedPolicy($pdo,$last) || !self::readyTimes($last))return $stale;
        foreach(['manager_id','purpose','status','context_revision','latest_message_id','instruction_revision',
            'customer_input_revision','preparation_policy_revision','proposal_json','proposal_sha256','prepared_at','expires_at'] as $field){
            if(($last[$field]??null)!==($row[$field]??null))return $stale;
        }
        return ['ok'=>true,'message_id'=>$source['id'],'admission'=>$admission];
    }

    /** Additive, read-only metadata for a selected prepared response. Never changes the job. */
    public static function admission(int $cid,int $viewer,array $before,array $prepared,array $proposal): array
    {
        try{
            $job=$prepared['job_id']??null;
            if(($prepared['prepared']??false)!==true||!self::revision($job))return ['ok'=>true,'admission'=>ManagerAiReplyAdmission::unavailable()];
            $pdo=ConversationDb::connection();if($pdo->inTransaction())return ['ok'=>true,'admission'=>ManagerAiReplyAdmission::unavailable()];
            $q=$pdo->prepare('SELECT job_id,conversation_id,manager_id,project_key,context_revision,instruction_revision,latest_message_id,status,proposal_sha256,prepared_at,expires_at,SUBSTR(proposal_json,1,32769) AS proposal_json FROM manager_prepared_replies WHERE job_id=? AND conversation_id=?');
            $q->execute([$job,$cid]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            if(!$row||$row['status']!=='ready'||!is_string($row['proposal_json'])||strlen($row['proposal_json'])>self::MAX_PROPOSAL_BYTES
                ||!self::revision($row['proposal_sha256'])||!hash_equals($row['proposal_sha256'],hash('sha256',$row['proposal_json'])))$row=null;
            $archive=$row===null?['available'=>false]:ManagerPreparedInputService::read($pdo,[
                'preparation_job_id'=>$job,'conversation_id'=>$cid,'project_key'=>$row['project_key'],
                'latest_message_id'=>$row['latest_message_id'],'instruction_revision'=>$row['instruction_revision'],'proposal_json'=>$row['proposal_json'],
            ]);
            $after=ManagerAiDraftContextService::viewerSnapshot($cid,$viewer);
            $admission=ManagerAiReplyAdmission::prepared($viewer,$before,$after,$proposal,$row,$archive,self::instructionRevision(),self::TTL_SECONDS,time());
            if(empty($after['ok']))return ['ok'=>false,'error'=>$after['error']??'context_unavailable','admission'=>$admission];
            if(!self::matches($after,$before['revision']??null,$before['latest_message_id']??null)
                ||($before['viewer_access_revision']??null)!==($after['viewer_access_revision']??null))return ['ok'=>false,'error'=>'context_stale','admission'=>$admission];
            return ['ok'=>true,'admission'=>$admission];
        }catch(Throwable $ignored){return ['ok'=>true,'admission'=>ManagerAiReplyAdmission::unavailable()];}
    }

    private static function completed(array $row, string $hash): array
    {
        if (($row['status'] ?? null) !== 'ready' || !self::revision($row['proposal_sha256'] ?? null)
            || !is_string($row['proposal_json'] ?? null) || strlen($row['proposal_json']) > self::MAX_PROPOSAL_BYTES
            || !hash_equals($row['proposal_sha256'], hash('sha256', $row['proposal_json']))
            || !hash_equals($row['proposal_sha256'], $hash) || !self::readyTimes($row)) return self::failure('completion_conflict');
        return ['ok'=>true,'job_id'=>$row['job_id'],'idempotent'=>true,'prepared_at'=>$row['prepared_at'],'expires_at'=>$row['expires_at']];
    }

    private static function validatedJson(array $proposal, array $snapshot): ?string
    {
        $fields = ManagerAiDraftProposal::fields($proposal);
        if ($fields === null) return null;
        $result = ManagerAiDraftService::generate($snapshot['context'], static fn(string $instructions, array $context): array => $proposal,
            $snapshot['company_knowledge'], null, $snapshot['reference_context'] ?? null);
        if (($result['ok'] ?? null) !== true) return null;
        foreach ($fields as $field) {
            if (!array_key_exists($field, $result) || $result[$field] !== $proposal[$field]) return null;
        }
        $json = ManagerAiDraftProposal::json($proposal);
        return $json !== null && strlen($json) <= self::MAX_PROPOSAL_BYTES ? $json : null;
    }

    /** Bind the exact waiting input to the manual take within its transaction. */
    public static function recordWaitingTake(PDO $pdo,int $cid,int $manager): void
    {
        if(ProjectConfig::projectId()!=='anytour'||!$pdo->inTransaction())return;
        $input=ManagerPreparationEligibility::source($pdo,$cid);
        if($input===null||!ManagerPreparationPolicy::waitingQueueDecision($pdo,$cid,'anytour')['allowed'])return;

        // Bind before the optional text-only metric. A voice/photo input is eligible too.
        $id=self::automaticJobId($cid,$input['id']);
        ConversationControlService::event($cid,'manager_waiting_ghost_bound','manager',$manager,['job_id'=>$id]);

        $latest=$pdo->prepare("SELECT (SELECT MAX(id) FROM messages WHERE conversation_id=?)
            FROM messages WHERE id=? AND conversation_id=? AND TRIM(text)<>''");
        $latest->execute([$cid,$input['id'],$cid]);$last=$latest->fetchColumn();$latest->closeCursor();
        if($last===false)return;
        $row=self::lockedJob($pdo,$id);
        $ready=false;
        if($row&&($row['purpose']??'background')==='background'
            &&(int)$row['manager_id']===0&&(int)$row['latest_message_id']===(int)$last
            &&$row['status']==='ready'&&((self::currentRow($row)&&self::readyTimes($row))||self::renewableUntil($row)!==null)
            &&($row['customer_input_revision']??null)===$input['revision']
            &&ManagerPreparationPolicy::matchesWaitingBinding($pdo,$row)
            &&ManagerPreparationPolicy::effective($pdo,$manager,$cid,'anytour')['allowed']){
            $json=$row['proposal_json']??null;
            $proposal=is_string($json)&&strlen($json)<=self::MAX_PROPOSAL_BYTES
                &&hash_equals((string)$row['proposal_sha256'],hash('sha256',$json))
                ?json_decode($json,true,16):null;
            // A candidate at take is not a display. The reader still checks the full current context.
            $ready=ManagerAiDraftProposal::valid($proposal)&&$proposal['should_draft']
                &&ManagerAiDraftProposal::json($proposal)===$json&&!ManagerGhostOfferCheck::required($proposal['draft']);
        }
        ConversationControlService::event($cid,'manager_waiting_ghost_at_take','manager',$manager,[
            'job_id'=>$id,'ready'=>$ready,
        ]);
    }

    /** The last lifecycle transition must still be the exact manual take of this input. */
    private static function waitingTakeOwner(PDO $pdo,array $row,bool $lock=false): ?int
    {
        if((int)$row['manager_id']!==0||$row['project_key']!=='anytour'||!self::isAutomaticJob($row['job_id']))return null;
        $cid=(int)$row['conversation_id'];
        $suffix=$lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$pdo->prepare("SELECT manager_id FROM conversations WHERE id=? AND project_key='anytour'
            AND status='manager' AND manager_id>0 AND is_test=0".$suffix);
        $q->execute([$cid]);$owner=(int)$q->fetchColumn();$q->closeCursor();
        if($owner<=0)return null;

        $q=$pdo->prepare("SELECT event_type,actor_type,actor_id,payload_json FROM conversation_events WHERE conversation_id=?
            AND event_type IN ('manager_waiting_ghost_bound','manager_waiting_ghost_at_take','manager_taken','manager_reassigned','manager_released',
                'manager_selection_referral','waiting_manager','ai_resumed','conversation_closed','conversation_reopened')
            ORDER BY id DESC LIMIT 2".$suffix);
        $q->execute([$cid]);$take=$q->fetch(PDO::FETCH_ASSOC);
        if(($take['event_type']??null)==='manager_waiting_ghost_at_take'){
            // Pre-migration takes only have the metric immediately after manager_taken.
            $previous=$q->fetch(PDO::FETCH_ASSOC);
            if(($previous['event_type']??null)==='manager_waiting_ghost_bound')$take=$previous;
            elseif(($previous['event_type']??null)!=='manager_taken'||(int)$previous['actor_id']!==$owner
                ||$previous['actor_type']!=='manager')$take=false;
        }
        $q->closeCursor();
        if(!$take||!in_array($take['event_type'],['manager_waiting_ghost_bound','manager_waiting_ghost_at_take'],true)
            ||$take['actor_type']!=='manager'||(int)$take['actor_id']!==$owner
            ||ConversationRecordClock::read($take['payload_json'])===null)return null;
        $payload=json_decode($take['payload_json'],true,16);
        if(($payload['job_id']??null)!==$row['job_id']||!ManagerPreparationPolicy::matchesWaitingBinding($pdo,$row)
            ||!ManagerPreparationPolicy::effective($pdo,$owner,$cid,'anytour')['allowed'])return null;
        return $owner;
    }

    /** Reuse policy columns loaded with this job. Explicit queue rules still
     * require the full queue record validation. */
    private static function matchesLoadedPolicy(PDO $pdo,array $row): bool
    {
        $joined=array_key_exists('policy_current_project',$row)
            &&((int)$row['manager_id']>0||$row['policy_queue_json']===null);
        return $joined?ManagerPreparationPolicy::matchesInventory($row):ManagerPreparationPolicy::matchesJob($pdo,$row);
    }

    private static function matchesSource(array $row,array $source): bool
    {
        return !isset($row['customer_input_revision']) || hash_equals($row['customer_input_revision'],$source['revision']);
    }

    private static function snapshotFor(PDO $pdo, array $row, ?int $expectedOwner=null,bool $reportUnavailable=false): ?array
    {
        $takenOwner=null;
        if(!self::matchesLoadedPolicy($pdo,$row)){
            $takenOwner=self::waitingTakeOwner($pdo,$row);
            if($takenOwner===null)return null;
        }
        if(self::openRequest($row)){
            $viewer=(int)$row['requested_by_manager_id'];
            $snapshot=ManagerAiDraftContextService::viewerSnapshot((int)$row['conversation_id'],$viewer);
            return self::openViewer($snapshot,$viewer)&&self::openBindingMatches($row,$snapshot) ? $snapshot : null;
        }
        $source=ManagerPreparationEligibility::source($pdo,(int)$row['conversation_id']);
        if($source===null || !self::matchesSource($row,$source))return null;
        if(self::isAutomaticJob($row['job_id'])
            && !hash_equals($row['job_id'],self::automaticJobId((int)$row['conversation_id'],$source['id'])))return null;
        return self::captureBackground($pdo,$row,$takenOwner,$expectedOwner,$reportUnavailable);
    }

    /** Both callers have checked policy, source revision and (for automatic jobs) the current head. */
    private static function captureBackground(PDO $pdo,array $row,?int $takenOwner,?int $expectedOwner,bool $reportUnavailable): ?array
    {
        $owner=$takenOwner??(int)$row['manager_id'];
        $snapshot=ManagerAiDraftContextService::preparationSnapshot((int)$row['conversation_id'],$owner);
        if($reportUnavailable&&($snapshot['error']??null)==='context_unavailable')throw new RuntimeException('prepared_unavailable');
        if($owner===0&&empty($snapshot['ok'])){
            // A take can commit between the policy read and the first snapshot.
            $takenOwner=self::waitingTakeOwner($pdo,$row);
            if($takenOwner!==null){
                $owner=$takenOwner;
                $snapshot=ManagerAiDraftContextService::preparationSnapshot((int)$row['conversation_id'],$owner);
            }
        }
        if($expectedOwner!==null&&$owner!==$expectedOwner)return null;
        if($takenOwner!==null){
            $snapshot['revision']=$snapshot['preparation_revision']??null;
            if(self::waitingTakeOwner($pdo,$row)!==$takenOwner)return null;
        }
        return self::matches($snapshot,$row['context_revision'],(int)$row['latest_message_id'])
            && self::projectFor($pdo,(int)$row['conversation_id'],$owner)===$row['project_key'] ? $snapshot : null;
    }

    /** Read current work for an explicit AI request without claiming or extending it. */
    public static function hasPendingForViewer(int $cid,int $viewer,array $snapshot,bool $startedOnly=false): bool
    {
        try {
            $pdo=ConversationDb::connection();
            if($pdo->inTransaction()||$cid<=0||$viewer<=0||!self::openViewer($snapshot,$viewer))return false;
            $owner=(int)$snapshot['owner_id'];$project=$snapshot['project_key']??null;
            if(!self::project($project)||$project!==ProjectConfig::projectId())return false;
            $instruction=self::instructionRevision();
            if($startedOnly){
                // Include same-version work already handed to a supervisor.
                $q=$pdo->prepare("SELECT 1 FROM manager_prepared_replies WHERE conversation_id=? AND manager_id=? AND project_key=? AND context_revision=? AND instruction_revision=? AND latest_message_id=? AND status='pending' AND worker_started_at IS NOT NULL AND expires_at>? LIMIT 1");
                $q->execute([$cid,$owner,$project,$snapshot['revision'],$instruction,$snapshot['latest_message_id'],self::utc(time())]);
                $marked=$q->fetchColumn()!==false;$q->closeCursor();
                return $marked;
            }
            if(!ManagerPreparationPolicy::effective($pdo,$owner,$cid,$project)['allowed'])return false;
            foreach(self::matchingOpenRows($pdo,$cid,$viewer,$snapshot,$instruction) as $row){
                if($row['status']==='pending'&&self::validRow($row)&&self::currentRow($row)
                    &&self::openBindingMatches($row,$snapshot)&&ManagerPreparationPolicy::matchesJob($pdo,$row))return true;
            }
            $background=self::latestBinding($pdo,$cid,$owner,$project,$snapshot['revision'],$instruction);
            return $background!==null&&$background['status']==='pending'&&self::currentRow($background)
                &&(int)$background['latest_message_id']===$snapshot['latest_message_id']
                &&self::snapshotFor($pdo,$background)!==null;
        }catch(Throwable $error){
            if($startedOnly)throw $error;
            return false;
        }
    }

    private static function matchingOpenRows(PDO $pdo,int $cid,int $viewer,array $snapshot,string $instruction): array
    {
        $q=$pdo->prepare("SELECT * FROM manager_prepared_replies WHERE conversation_id=? AND requested_by_manager_id=? AND purpose='open_chat' AND project_key=? AND manager_id=? AND context_revision=? AND instruction_revision=? AND (viewer_access_revision=? OR (viewer_access_revision IS NULL AND ? IS NULL)) ORDER BY created_at DESC,job_id DESC LIMIT 8");
        $access=$snapshot['viewer_access_revision']??null;
        $q->execute([$cid,$viewer,$snapshot['project_key'],(int)$snapshot['owner_id'],$snapshot['revision'],$instruction,$access,$access]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Requested work is private to its current viewer, including internal demos. */
    private static function requestedPrepared(PDO $pdo,int $cid,int $owner,array $before,
        bool $passive,bool $reportUnavailable,?array $pollPolicy): ?array
    {
        $viewer=(int)($before['viewer_id']??$owner);
        if($viewer<=0)return null;
        if(!self::matches($before,$before['revision']??null,$before['latest_message_id']??null)
            ||!self::project($before['project_key']??null))return null;
        $args=[$cid,$viewer,$before['project_key'],$before['revision'],self::instructionRevision(),$before['latest_message_id']];$policyFilter='';
        if($passive){
            $policy=$pollPolicy??ManagerPreparationPolicy::effective($pdo,$owner,$cid,$before['project_key']);
            if(!$policy['allowed'])return null;
            $policyFilter=' AND (preparation_policy_revision=? OR (preparation_policy_revision IS NULL AND ? IS NULL))';array_push($args,$policy['binding'],$policy['binding']);
        }
        $q=$pdo->prepare("SELECT * FROM manager_prepared_replies WHERE conversation_id=? AND requested_by_manager_id=? AND purpose='open_chat' AND project_key=? AND context_revision=? AND instruction_revision=? AND latest_message_id=? AND status='ready'".$policyFilter.' ORDER BY prepared_at DESC,job_id DESC LIMIT 8');
        $q->execute($args);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);if(!$rows)return null;
        $fresh=ManagerAiDraftContextService::viewerSnapshot($cid,$viewer);
        if($reportUnavailable&&($fresh['error']??null)==='context_unavailable')return self::failure('prepared_unavailable');
        if(!self::openViewer($fresh,$viewer)||(int)$fresh['owner_id']!==$owner
            ||!self::sameViewerSnapshot($fresh,$before+['owner_id'=>$owner]))return null;
        foreach($rows as $row){
            if(!self::validRow($row)||!self::currentRow($row)||!self::readyTimes($row)||!self::openBindingMatches($row,$fresh))continue;
            if($passive&&!ManagerPreparationPolicy::matchesJob($pdo,$row))continue;
            $json=$row['proposal_json']??null;
            if(!is_string($json)||strlen($json)>self::MAX_PROPOSAL_BYTES||!self::revision($row['proposal_sha256']??null)
                ||!hash_equals($row['proposal_sha256'],hash('sha256',$json)))continue;
            $proposal=json_decode($json,true,16);
            if(!is_array($proposal)||self::validatedJson($proposal,$fresh)!==$json)continue;
            return ['ok'=>true,'prepared'=>true,'proposal'=>$proposal,'job_id'=>$row['job_id'],
                'revision'=>$fresh['revision'],'latest_message_id'=>(int)$row['latest_message_id'],
                'prepared_at'=>$row['prepared_at'],'expires_at'=>$row['expires_at'],'preparation_source'=>'chatgpt_assistant'];
        }
        return null;
    }

    private static function openRequest(array $row): bool { return ($row['purpose']??'background')==='open_chat'; }

    /** Reuse canonical source/fallback visibility without hydrating any history. */
    private static function openMetadataAllowed(array $row): bool
    {
        $viewer=(int)$row['requested_by_manager_id'];
        $ownerRead=($row['viewer_access_revision']??null)!==null;
        $conversation=ManagerConversationService::visibleConversation((int)$row['conversation_id'],$viewer,$ownerRead);
        if($conversation===null||$conversation['project_key']!==$row['project_key']
            ||(int)($conversation['manager_id']??0)!==(int)$row['manager_id'])return false;
        if(!$ownerRead)return (int)$row['manager_id']===$viewer&&$conversation['status']==='manager';
        if(!ManagerAuthService::isAdmin(ManagerAuthService::byId($viewer)))return false;
        $scopes=ManagerSupervisorAccessService::scopes($viewer);
        return ManagerSupervisorAccessService::permits($scopes,$conversation)
            &&hash_equals($row['viewer_access_revision'],hash('sha256',json_encode($scopes,JSON_THROW_ON_ERROR)));
    }

    private static function openViewer(array $snapshot,int $viewer): bool
    {
        return !empty($snapshot['ok'])&&isset($snapshot['owner_id'])
            && ((empty($snapshot['supervisor_read'])&&(int)$snapshot['owner_id']===$viewer)
                || !empty($snapshot['owner_read']))
            && self::matches($snapshot,$snapshot['revision']??null,$snapshot['latest_message_id']??null);
    }

    private static function sameViewerSnapshot(array $first,array $second): bool
    {
        return self::matches($first,$second['revision']??null,$second['latest_message_id']??null)
            && ($first['owner_id']??null)===($second['owner_id']??null)
            && ($first['viewer_access_revision']??null)===($second['viewer_access_revision']??null);
    }

    private static function openBindingMatches(array $row,array $snapshot): bool
    {
        return self::openRequest($row)&&self::matches($snapshot,$row['context_revision'],(int)$row['latest_message_id'])
            && (int)$row['manager_id']===(int)($snapshot['owner_id']??-1)
            && (int)$row['requested_by_manager_id']===(int)($snapshot['viewer_id']??$snapshot['owner_id']??0)
            && $row['project_key']===($snapshot['project_key']??null)
            && ($row['viewer_access_revision']??null)===($snapshot['viewer_access_revision']??null);
    }

    private static function projectFor(PDO $pdo, int $cid, int $actor,?string $readProject=null): ?string
    {
        $q = $pdo->prepare('SELECT c.project_key FROM conversations c WHERE c.id=? AND c.is_test=0 AND NOT '.InternalOwnerDialogueScope::conversationSql('c').' AND '.($actor === 0 ? "c.manager_id IS NULL AND c.status='waiting_manager'" : "c.manager_id=? AND c.status='manager'"));
        $q->execute($actor === 0 ? [$cid] : [$cid,$actor]);
        $project = $q->fetchColumn();
        return self::project($project) && $project === ($readProject??ProjectConfig::projectId()) ? $project : null;
    }

    private static function latestBinding(PDO $pdo, int $cid, int $actor, string $project, string $revision, string $instruction): ?array
    {
        $policy=ManagerPreparationPolicy::effective($pdo,$actor,$cid,$project);
        if(!$policy['allowed'])return null;
        $q = $pdo->prepare("SELECT * FROM manager_prepared_replies WHERE conversation_id=? AND manager_id=? AND project_key=? AND context_revision=? AND instruction_revision=? AND purpose='background' AND (preparation_policy_revision=? OR (preparation_policy_revision IS NULL AND ? IS NULL)) ORDER BY created_at DESC,job_id DESC LIMIT 1");
        $q->execute([$cid,$actor,$project,$revision,$instruction,$policy['binding'],$policy['binding']]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row && self::validRow($row) ? $row : null;
    }

    /** Learn only an exactly verified legacy cache binding, never guess from IDs/age. */
    private static function rememberLegacyInput(PDO $pdo, array $row, array $snapshot, string $input): void
    {
        if (($row['customer_input_revision'] ?? null) !== null || $row['status'] !== 'ready'
            || !self::matches($snapshot, $row['context_revision'], (int)$row['latest_message_id'])
            || !hash_equals(self::instructionRevision(), $row['instruction_revision'])) return;
        $created = self::timestamp($row['created_at'] ?? null);
        $prepared = self::timestamp($row['prepared_at'] ?? null);
        $expires = self::timestamp($row['expires_at'] ?? null);
        // Expired genuine completions remain handled, malformed lifetimes do not.
        if ($created === null || $prepared === null || $expires === null
            || $prepared < $created || $prepared > time() || $expires !== $prepared + self::TTL_SECONDS) return;
        $json = $row['proposal_json'] ?? null;
        if (!is_string($json) || strlen($json) > self::MAX_PROPOSAL_BYTES
            || !self::revision($row['proposal_sha256'] ?? null)
            || !hash_equals($row['proposal_sha256'], hash('sha256', $json))) return;
        $proposal = json_decode($json, true);
        if (!is_array($proposal) || self::validatedJson($proposal, $snapshot) !== $json
            || ManagerPreparationEligibility::input($pdo, (int)$row['conversation_id']) !== $input
            || self::projectFor($pdo, (int)$row['conversation_id'], (int)$row['manager_id']) !== $row['project_key']) return;
        // This nullable lookup hint is not proposal/provenance/preview freshness.
        // A concurrent completion/edit must not replace or extend any result.
        $q = $pdo->prepare("UPDATE manager_prepared_replies SET customer_input_revision=? WHERE job_id=? AND customer_input_revision IS NULL AND status='ready' AND context_revision=? AND instruction_revision=? AND latest_message_id=? AND proposal_sha256=? AND proposal_json=? AND expires_at=? AND created_at=? AND prepared_at=? AND conversation_id=? AND manager_id=? AND project_key=?");
        $q->execute([$input, $row['job_id'], $row['context_revision'], $row['instruction_revision'],
            $row['latest_message_id'], $row['proposal_sha256'], $json, $row['expires_at'], $row['created_at'], $row['prepared_at'],
            $row['conversation_id'], $row['manager_id'], $row['project_key']]);
    }

    private static function noContact(array $row, array $snapshot): bool
    {
        $json = $row['proposal_json'] ?? null;
        if ($row['status'] !== 'ready' || !is_string($json) || strlen($json)>self::MAX_PROPOSAL_BYTES
            || !self::revision($row['proposal_sha256'] ?? null) || !hash_equals($row['proposal_sha256'],hash('sha256',$json))) return false;
        $proposal = json_decode($json,true);
        return is_array($proposal) && ($proposal['next_action'] ?? null) === 'no_contact'
            && self::validatedJson($proposal,$snapshot) === $json;
    }

    private static function load(PDO $pdo, string $id, bool $withPolicy=false): ?array
    {
        $q = $pdo->prepare($withPolicy?'SELECT j.*,'.self::POLICY_FROM.' WHERE j.job_id=?'
            :'SELECT * FROM manager_prepared_replies WHERE job_id=?');
        $q->execute([$id]);
        return self::checkedJob($q->fetch(PDO::FETCH_ASSOC));
    }

    private static function checkedJob(array|false $row): ?array
    {
        return $row && self::validRow($row) && $row['project_key'] === ProjectConfig::projectId() ? $row : null;
    }

    private static function validRow(array $row): bool
    {
        if(($row['preparation_policy_revision']??null)!==null&&!self::revision($row['preparation_policy_revision']))return false;
        if (!self::revision($row['job_id'] ?? null) || !self::revision($row['context_revision'] ?? null)
            || !self::revision($row['instruction_revision'] ?? null) || !self::project($row['project_key'] ?? null)) return false;
        if (filter_var($row['manager_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]) === false) return false;
        foreach (['conversation_id','latest_message_id'] as $key) {
            if (filter_var($row[$key] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) === false) return false;
        }
        $purpose=$row['purpose']??'background';
        if(!in_array($purpose,['background','open_chat'],true))return false;
        if($purpose==='open_chat'){
            if(filter_var($row['requested_by_manager_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])===false
                ||($row['viewer_access_revision']??null)!==null&&!self::revision($row['viewer_access_revision']))return false;
        }elseif(($row['requested_by_manager_id']??null)!==null||($row['viewer_access_revision']??null)!==null)return false;
        return self::timestamp($row['created_at'] ?? null) !== null && self::timestamp($row['expires_at'] ?? null) !== null;
    }

    private static function currentRow(array $row): bool
    {
        $created = self::timestamp($row['created_at'] ?? null);
        $expires = self::timestamp($row['expires_at'] ?? null);
        return $created !== null && $expires !== null && $created <= time() && $expires > time()
            && (($row['status'] ?? null) !== 'pending' || $expires === $created + self::TTL_SECONDS)
            && hash_equals(self::instructionRevision(), $row['instruction_revision']);
    }

    // Only re-present a neutral question from a verified automatic row.
    // No quoted amounts, relative dates, promises, availability or assertions.
    // Keep the original receipt unchanged. All normal ownership, source,
    // revision, policy and JSON checks still run before returning the text.
    private static function renewableUntil(array $row): ?string
    {
        if(!self::isAutomaticJob($row['job_id'])||$row['status']!=='ready')return null;
        $prepared=self::timestamp($row['prepared_at']??null);
        $expires=self::timestamp($row['expires_at']??null);
        $created=self::timestamp($row['created_at']??null);
        if($created===null||$prepared===null||$created>$prepared
            ||$row['instruction_revision']!==self::instructionRevision()
            ||$expires!==$prepared+self::TTL_SECONDS||$expires>time()
            ||$prepared+ManagerPreparationEligibility::WINDOW_SECONDS<=time())return null;
        $json=$row['proposal_json']??null;
        if(!is_string($json)||strlen($json)>self::MAX_PROPOSAL_BYTES
            ||!hash_equals((string)$row['proposal_sha256'],hash('sha256',$json)))return null;
        $proposal=json_decode($json,true,16);
        if(!ManagerAiDraftProposal::valid($proposal)||!$proposal['should_draft']
            ||!empty($proposal['manager_promises']))return null;
        // A closed vocabulary is conservative. Unknown wording follows the
        // normal freshness rule, even if the model labelled it a clarification.
        // Match the entire draft. A safe first question cannot vouch for a
        // price, commitment or relative date in a second sentence.
        $text=mb_strtolower(trim($proposal['draft']));
        if(!preg_match('/\A(?:здравствуйте[!,]\s+)?([а-яё ,]+)\?(?:\s+([а-яё ,]+)\?)?(?:\s+([а-яё ,]+)\?)?\z/u',$text,$parts))return null;
        $neutral=explode(' ','подскажите пожалуйста откуда из какого города какой город куда когда на какие даты сколько ночей '
            .'каков есть ли возраст возраста вылет вылета летите планируете планируется вылетать вылететь отдых поездку поездки отдыха '
            .'тур вы вам бы хотели хотите рассматриваете взрослых и детей дети детям ребёнку ребенку лет человек туристов '
            .'бюджет ориентировочный для всех удобнее удобен удобны интересуют подходят момент');
        // next_action describes the remaining work. A manager may still need
        // to check an offer after asking a preference. Outside clarify, only
        // accept complete requests, never the legacy loose vocabulary.
        $questions=array_slice($parts,1);
        $original=$proposal['next_action']==='clarify'&&count($questions)<=2;
        $specific=true;
        foreach($questions as $question){
            $words=preg_split('/[ ,]+/u',$question,-1,PREG_SPLIT_NO_EMPTY);
            if(count($words)<2)return null;
            $request=implode(' ',$words);
            if(preg_match('/\A(?:подскажите (?:пожалуйста )?)?(?:'
                .'(?:есть ли|какие)(?: у вас)? пожелания по (?:отелю|питанию|размещению|курорту)'
                .'|(?:какой (?:тип питания|курорт|отель)|какое направление) (?:вы )?(?:предпочитаете|рассматриваете)'
                .')\z/u',$request))continue;
            $original=$original&&!array_diff($words,$neutral);
            $specific=$specific&&preg_match('/\A(?:(?:подскажите|уточните) (?:пожалуйста )?)?(?:'
                .'откуда вылет|из какого города (?:вы )?планируете вылет(?: и на (?:сколько ночей|какие даты))?'
                .'|какие даты(?: вылета)? (?:вам )?(?:подходят|удобны)'
                .'|в какие даты (?:вы )?готовы (?:отправиться в поездку|вылететь)'
                .'|на какие даты (?:вы )?планируете (?:отдых|поездку)'
                .'|из какого города (?:вам )?удобн(?:о|ее) вылет(?:ать|еть)'
                .'|на сколько ночей (?:вы )?планируете (?:отдых|поездку)'
                .'|сколько (?:человек|взрослых(?: и детей)?)(?: поедет| поедут)?'
                .'|(?:будут|поедут) ли с вами дети|сколько лет детям(?: на момент поездки)?'
                .'|(?:если (?:да|с детьми) )?сколько (?:им|детям|реб[её]нку) (?:будет )?лет(?: на момент поездки)?'
                .'|(?:есть ли|какие)(?: у вас)? пожелания по отелю и питанию'
                .')\z/u',$request);
            if(!$original&&!$specific)return null;
        }
        // A short display lease, refreshed only on an authorized live read.
        return self::utc(min(time()+300,$prepared+ManagerPreparationEligibility::WINDOW_SECONDS));
    }

    private static function readyTimes(array $row): bool
    {
        $created = self::timestamp($row['created_at'] ?? null);
        $prepared = self::timestamp($row['prepared_at'] ?? null);
        $expires = self::timestamp($row['expires_at'] ?? null);
        return $created !== null && $prepared !== null && $expires !== null
            && $prepared >= $created && $prepared <= time() && $expires === $prepared + self::TTL_SECONDS && $expires > time();
    }

    private static function matches(array $snapshot, $revision, $latest): bool
    {
        return ($snapshot['ok'] ?? null) === true && self::revision($revision)
            && is_int($latest) && $latest > 0 && ($snapshot['latest_message_id'] ?? null) === $latest
            && self::revision($snapshot['revision'] ?? null) && hash_equals($revision, $snapshot['revision']);
    }

    private static function instructionRevision(): string
    {
        // Only the context-free policy is constant for this PHP process.
        // Evidence, profile and per-trip instructions are still built afresh.
        static $revision=null;
        return $revision??=hash('sha256',ManagerAiDraftService::instructions());
    }
    private static function revision($value): bool { return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1; }
    private static function project($value): bool { return is_string($value) && preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}\z/D', $value) === 1; }
    private static function failure(string $error): array { return ['ok'=>false,'error'=>$error]; }
    private static function utc(int $timestamp): string { return gmdate('Y-m-d H:i:s', $timestamp); }
    private static function timestamp($value): ?int
    {
        if (!is_string($value)) return null;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d H:i:s') === $value ? $date->getTimestamp() : null;
    }
}



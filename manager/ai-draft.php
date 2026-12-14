<?php

declare(strict_types=1);

require_once dirname(__DIR__).'/config.php';
require_once __DIR__.'/lib/ManagerHttp.php';
require_once dirname(__DIR__).'/services/ManagerAiDraftContextService.php';
require_once dirname(__DIR__).'/services/ManagerAiDraftService.php';
require_once dirname(__DIR__).'/services/ManagerAiDraftFeedbackService.php';
require_once dirname(__DIR__).'/services/ManagerPreparedReplyService.php';
require_once dirname(__DIR__).'/services/ManagerAiReplyAdmission.php';

ManagerHttp::startJson();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    ManagerHttp::respond(['ok'=>false,'error'=>'method_not_allowed'],405);
}

/** Only fixed error codes cross the HTTP boundary; never provider details. */
function aiDraftRespond(array $result): never
{
    $status = !empty($result['ok']) ? 200 : match ((string)($result['error'] ?? '')) {
        'unauthorized'=>401,
        'forbidden','reply_not_allowed'=>403,
        'not_found'=>404,
        'context_stale','suspended'=>409,
        'invalid_conversation_id','invalid_request','unknown_action'=>400,
        default=>503,
    };
    ManagerHttp::respond($result,$status);
}

function aiDraftPreparationEvents(): ManagerPreparationMcpService
{
    require_once dirname(__DIR__).'/services/ManagerPreparationMcpService.php';
    // Match the existing dispatcher across both authorized Replies profiles.
    return new ManagerPreparationMcpService(connectionActive:
        static fn(string $connection,int $admin):bool=>(new ManagerPreparationOAuth())
            ->eventConnectionAuthorizedAcrossProfiles('replies',$connection,$admin));
}

function aiDraftHasActivePreparation(int $cid,int $actor,array $before,bool $startedOnly=false): bool
{
    if (!ManagerPreparedReplyService::hasPendingForViewer($cid,$actor,$before,$startedOnly)) return false;
    if ($startedOnly) return true;
    try {
        return aiDraftPreparationEvents()->hasActiveSubscriptions();
    } catch (Throwable $ignored) {
        return false;
    }
}

function aiDraftRespondPreparation(string $state,int $cid,int $actor,string $csrf,array $before,array $projection): never
{
    ManagerHttp::revalidateSession($actor,$csrf);
    $after=ManagerAiDraftContextService::viewerSnapshot($cid,$actor);
    if(empty($after['ok']))aiDraftRespond($after);
    if(!hash_equals($before['revision'],$after['revision'])
        ||($after['viewer_access_revision']??null)!==($before['viewer_access_revision']??null)
        ||$after['owner_id']!==$before['owner_id'])aiDraftRespond(['ok'=>false,'error'=>'context_stale']);
    aiDraftRespond(['ok'=>true,'prepared'=>false,'preparation_state'=>$state,
        'revision'=>$after['revision'],'latest_message_id'=>$after['latest_message_id']]+$projection);
}

function aiDraftRespondManual(array $result,int $cid,int $actor,string $csrf,array $before,bool $prepared=false): never
{
    ManagerHttp::revalidateSession($actor,$csrf);
    $after=ManagerAiDraftContextService::viewerSnapshot($cid,$actor);
    if(empty($after['ok']))aiDraftRespond($after);
    if(!hash_equals($before['revision'],$after['revision'])||(int)$after['owner_id']!==$actor
        ||!empty($after['supervisor_read'])||($before['viewer_access_revision']??null)!==($after['viewer_access_revision']??null))
        aiDraftRespond(['ok'=>false,'error'=>'context_stale']);
    aiDraftRespond($result+['prepared'=>$prepared,'preparation_source'=>'manual_api',
        'admission'=>ManagerAiReplyAdmission::unavailable(),'promise_candidates'=>ManagerPromiseCandidates::project($result,$after)]);
}

function aiDraftCanAuditGhost(?array $manager,array $snapshot): bool
{
    // Both reads use the current account and server-side project grants.
    // The prepared-reply reader verifies the open assignment or waiting queue.
    $viewer=(int)($manager['id']??0);
    return $viewer>0&&($snapshot['viewer_id']??null)===$viewer&&($snapshot['owner_id']??-1)>=0
        &&$snapshot['owner_id']!==$viewer&&(int)($manager['is_active']??0)===1
        &&ManagerAuthService::isAdmin($manager)&&!empty($snapshot['owner_read'])&&!empty($snapshot['supervisor_read'])
        &&($snapshot['project_key']??null)==='anytour'&&is_array($manager['projects']??null)
        &&in_array('anytour',array_column($manager['projects'],'project_key'),true);
}

/** The ordinary AI panel may still show non-Ghost recommendations and manual work. */
function aiDraftForeignGhost(bool $supervisor,array $prepared): bool
{
    return $supervisor&&($prepared['preparation_source']??null)==='manager2_automatic'
        &&!empty($prepared['proposal']['should_draft']);
}

$generationLocked=false;
try {
    // The normal auth chain has a legacy project UPSERT. This readiness check
    // must precede it, so drafting cannot repair or modify project metadata.
    ProjectAccessService::initializeReadOnly();
    $manager = ManagerHttp::requireManager();
    $data = ManagerHttp::body();
    ManagerHttp::requireCsrf($data);
    $action = $data['action'] ?? '';
    if (!in_array($action,['generate','validate','prepared','prepared_status','prepared_preview','ensure_prepared'],true)) {
        aiDraftRespond(['ok'=>false,'error'=>'unknown_action']);
    }
    $audit=array_key_exists('ghost_audit',$data);
    if($audit&&($action!=='prepared_status'||$data['ghost_audit']!==true))aiDraftRespond(['ok'=>false,'error'=>'invalid_request']);
    $cid = $data['conversation_id'] ?? null;
    $expectedLatest = $data['latest_message_id'] ?? null;
    if (!is_int($cid) || $cid <= 0 || !is_int($expectedLatest) || $expectedLatest < 0) {
        aiDraftRespond(['ok'=>false,'error'=>'invalid_request']);
    }
    $actor = (int)$manager['id'];
    $before = ManagerAiDraftContextService::viewerSnapshot($cid,$actor);
    if (empty($before['ok'])) aiDraftRespond($before);
    $owner=(int)$before['owner_id'];
    $supervisor=!empty($before['supervisor_read']);
    $projection=$supervisor?['owner_id'=>$owner,'supervisor_read'=>true]:[];
    if($supervisor&&$action==='validate')aiDraftRespond(['ok'=>false,'error'=>'forbidden']);
    if ($expectedLatest !== $before['latest_message_id']) {
        aiDraftRespond(['ok'=>false,'error'=>'context_stale']);
    }
    if($audit){
        if(!aiDraftCanAuditGhost($manager,$before))aiDraftRespond(['ok'=>false,'error'=>'forbidden']);
        session_write_close();
        require_once dirname(__DIR__).'/services/ManagerAutomaticDraftService.php';
        $ghost=ManagerAutomaticDraftService::auditSuggestion($cid,$before);
        ManagerHttp::revalidateSession($actor,(string)$data['csrf']);
        $after=ManagerAiDraftContextService::viewerSnapshot($cid,$actor);
        if(empty($after['ok']))aiDraftRespond($after);
        if(!aiDraftCanAuditGhost(ManagerAuthService::byId($actor),$after))aiDraftRespond(['ok'=>false,'error'=>'forbidden']);
        if($owner!==$after['owner_id']||$expectedLatest!==$after['latest_message_id']
            ||!hash_equals($before['revision'],$after['revision'])
            ||$before['viewer_access_revision']!==$after['viewer_access_revision'])aiDraftRespond(['ok'=>false,'error'=>'context_stale']);
        // No job ID, feedback identity or pending hint leaves the read-only path.
        $text=$ghost!==null&&$ghost['expires_at']>gmdate('Y-m-d H:i:s')
            ?array_intersect_key($ghost,array_flip(['state','draft','latest_message_id','last_tourist_message_id','expires_at'])):null;
        aiDraftRespond(['ok'=>true,'prepared'=>false,'automatic_preparation'=>false,'ghost_audit'=>$text]);
    }
    $automaticPreparation = !$supervisor || !empty($before['owner_read']);
    $automaticRead=in_array($action,['ensure_prepared','prepared_status','prepared_preview'],true);
    $policy=$automaticRead&&$automaticPreparation?ManagerPreparationPolicy::effective(ConversationDb::connection(),$owner,$cid,(string)$before['project_key']):null;
    if($policy!==null)$automaticPreparation=$automaticPreparation&&$policy['allowed'];
    $policyProjection=$policy!==null?['preparation_policy'=>$policy]:[];
    if ($action === 'ensure_prepared') {
        if($policy!==null&&!$policy['allowed'])aiDraftRespond(['ok'=>true,'requested'=>false,'queued'=>false,'preparation_state'=>'paused']+$policyProjection);
        if (!$automaticPreparation) aiDraftRespond(['ok'=>false,'error'=>'forbidden']);
        // The authorized opening only schedules work. Inference runs on APP separately.
        session_write_close();
        if(!$supervisor&&ManagerAiDraftFeedbackService::currentManual($cid,$actor,$before,ManagerPreparedReplyService::TTL_SECONDS)!==null){
            ManagerHttp::revalidateSession($actor,(string)$data['csrf']);
            $after=ManagerAiDraftContextService::viewerSnapshot($cid,$actor);
            if(empty($after['ok']))aiDraftRespond($after);
            if(!hash_equals($before['revision'],$after['revision'])||(int)$after['owner_id']!==$actor)
                aiDraftRespond(['ok'=>false,'error'=>'context_stale']);
            aiDraftRespond(['ok'=>true,'requested'=>true,'queued'=>false,'preparation_state'=>'ready']+$projection+$policyProjection);
        }
        if(($before['project_key']??null)==='anytour'){
            require_once dirname(__DIR__).'/services/ManagerAutomaticDraftService.php';
            $requested=ManagerAutomaticDraftService::requestFromOpen($cid,$owner,$before);
        }else{
            $events = aiDraftPreparationEvents();
            if (!$events->hasActiveSubscriptions()) aiDraftRespond(['ok'=>false,'error'=>'preparation_unavailable']);
            $requested = ManagerPreparedReplyService::requestOnOpen($cid,$actor,$before);
            if (!empty($requested['ok']) && ($requested['preparation_state'] ?? '') === 'pending') {
                try { $events->deliverPending(); } catch (Throwable $ignored) {}
            }
        }
        ManagerHttp::revalidateSession($actor,(string)$data['csrf']);
        $after = ManagerAiDraftContextService::viewerSnapshot($cid,$actor);
        if (empty($after['ok'])) aiDraftRespond($after);
        if (!empty($after['supervisor_read']) && empty($after['owner_read'])) aiDraftRespond(['ok'=>false,'error'=>'forbidden']);
        if (!hash_equals($before['revision'],$after['revision'])
            || ($after['viewer_access_revision']??null)!==($before['viewer_access_revision']??null)
            || (int)$after['owner_id']!==$owner) aiDraftRespond(['ok'=>false,'error'=>'context_stale']);
        if (empty($requested['ok'])) aiDraftRespond($requested);
        aiDraftRespond(['ok'=>true,'requested'=>true,
            'queued'=>($requested['preparation_state']??'')==='pending',
            'preparation_state'=>$requested['preparation_state']]+$projection+$policyProjection);
    }
    $passivePreview=$action==='prepared_preview';
    if ($action === 'prepared' || $action === 'prepared_status' || $passivePreview) {
        // This only retrieves a separately prepared, current-context proposal.
        // It never invokes the model or changes the manager's composer/read state.
        session_write_close();
        $prepared=ManagerPreparedReplyService::prepared($cid,$owner,$before,$action!=='prepared',
            reportUnavailable:!$supervisor,pollPolicy:!$supervisor && $before['project_key']==='anytour' ? $policy : null);
        if($supervisor||$passivePreview){
            ManagerHttp::revalidateSession($actor,(string)$data['csrf']);
            $access=ManagerAiDraftContextService::viewerSnapshot($cid,$actor);
            if(empty($access['ok']))aiDraftRespond($access);
            if(!hash_equals($before['revision'],$access['revision'])||($access['viewer_access_revision']??null)!==($before['viewer_access_revision']??null))aiDraftRespond(['ok'=>false,'error'=>'context_stale']);
        }
        if(empty($prepared['ok']))aiDraftRespond(['ok'=>false,'error'=>'prepared_unavailable']);
        if(aiDraftForeignGhost($supervisor,$prepared)){
            aiDraftRespond(['ok'=>true,'prepared'=>false,'automatic_preparation'=>false]);
        }
        // A restored context can produce another ready job in the same second.
        // Compare attempts without giving a metadata reader a Ghost receipt.
        $assignedAutomatic=!$supervisor&&$before['project_key']==='anytour'
            &&!empty($prepared['prepared'])&&($prepared['preparation_source']??null)==='manager2_automatic';
        if($assignedAutomatic){
            if($actor!==$owner||empty($prepared['job_id']))aiDraftRespond(['ok'=>false,'error'=>'context_stale']);
            $projection['prepared_version']=hash('sha256','prepared-ui-v1:'.$prepared['job_id']);
        }
        if ($action === 'prepared_status') {
            // Same canonical freshness/ownership/expiry checks, without returning
            // the private proposal or a job identity to the readiness observer.
            if (empty($prepared['prepared'])) aiDraftRespond(['ok'=>true,'prepared'=>false,'automatic_preparation'=>$automaticPreparation]+$policyProjection);
            aiDraftRespond(['ok'=>true,'prepared'=>true,
                'should_draft'=>$prepared['proposal']['should_draft'],
                'revision'=>$prepared['revision'],'latest_message_id'=>$prepared['latest_message_id'],
                'prepared_at'=>$prepared['prepared_at'],'expires_at'=>$prepared['expires_at'],
                'preparation_source'=>$prepared['preparation_source'],'automatic_preparation'=>$automaticPreparation]+$projection+$policyProjection);
        }
        if (!empty($prepared['prepared'])&&is_array($prepared['proposal']??null)) {
            $proposal=$prepared['proposal'];unset($prepared['proposal']);
            // Passive full-text reads stay read-only, including for the reply owner.
            // Explicit acceptance loads `prepared` before its existing validation.
            if(!$supervisor&&!$passivePreview)ManagerHttp::revalidateSession($actor,(string)$data['csrf']);
            $after=$passivePreview?$access:ManagerAiDraftContextService::viewerSnapshot($cid,$actor);
            if (empty($after['ok'])) aiDraftRespond($after);
            if (!hash_equals($before['revision'],$after['revision'])||($after['viewer_access_revision']??null)!==($before['viewer_access_revision']??null)) aiDraftRespond(['ok'=>false,'error'=>'context_stale']);
            $jobId=$prepared['job_id']??null;
            $prepared['draft_id']=!$supervisor&&!$passivePreview&&is_string($jobId)
                ? ManagerAiDraftFeedbackService::record($cid,$actor,$after,$proposal,$jobId) : null;
            $observed=ManagerPreparedReplyService::admission($cid,$actor,$after,$prepared,$proposal);
            // A newly observed access/context loss keeps the canonical refusal.
            // Semantic unknown alone never blocks the existing manual flow.
            if(empty($observed['ok']))aiDraftRespond(['ok'=>false,'error'=>$observed['error']??'context_unavailable']);
            $prepared['admission']=$observed['admission'];
            // UI hints are derived only after the exact saved proposal passed its
            // canonical checks. They are never part of its wire JSON or hash.
            $prepared['promise_candidates']=ManagerPromiseCandidates::project($proposal,$before);
            if($passivePreview){
                if($assignedAutomatic){
                    require_once dirname(__DIR__).'/services/ManagerAutomaticDraftService.php';
                    $preview=ManagerAutomaticDraftService::preview($cid,$actor,$prepared,$proposal);
                    if(empty($preview['ok']))aiDraftRespond($preview);
                    $prepared['draft_suggestion']=$preview['draft_suggestion'];
                }
                unset($prepared['job_id']);
            }
            aiDraftRespond($proposal+$prepared+$projection+$policyProjection);
        }
        if (($data['check_preparation']??false)===true&&!empty($prepared['ok'])&&empty($prepared['prepared'])) {
            if(!$supervisor&&($manual=ManagerAiDraftFeedbackService::currentManual($cid,$actor,$before,ManagerPreparedReplyService::TTL_SECONDS))!==null)
                aiDraftRespondManual($manual,$cid,$actor,(string)$data['csrf'],$before,true);
            if(aiDraftHasActivePreparation($cid,$actor,$before))
                aiDraftRespondPreparation('pending',$cid,$actor,(string)$data['csrf'],$before,$projection);
            if(!ManagerPreparedReplyService::tryGeneration($cid))
                aiDraftRespondPreparation('pending',$cid,$actor,(string)$data['csrf'],$before,$projection);
            ManagerPreparedReplyService::releaseGeneration($cid);
        }
        aiDraftRespond($prepared+$projection+$policyProjection);
    }
    if ($action === 'validate') {
        $revision = $data['revision'] ?? null;
        if (!is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D',$revision)) {
            aiDraftRespond(['ok'=>false,'error'=>'invalid_request']);
        }
        if (!hash_equals($before['revision'],$revision)) {
            aiDraftRespond(['ok'=>false,'error'=>'context_stale']);
        }
        $draftId = $data['draft_id'] ?? null;
        if ($draftId !== null && (!is_string($draftId) || !preg_match('/^[a-f0-9]{32}$/D',$draftId))) {
            aiDraftRespond(['ok'=>false,'error'=>'invalid_request']);
        }
        // This observes an explicit, authorized insertion request. It does not
        // establish that the browser inserted text or the manager sent it.
        $trackedId = $draftId === null ? null : ManagerAiDraftFeedbackService::markInsertRequested(
            $cid,$actor,$draftId,$revision,$before['latest_message_id']);
        aiDraftRespond(['ok'=>true,'revision'=>$before['revision'],'latest_message_id'=>$before['latest_message_id'],
            'draft_id'=>$trackedId]);
    }

    // Do not hold the manager's session or a database snapshot while waiting
    // for the model: Inbox, logout and reassignment must remain independent.
    session_write_close();
    $generationLocked=ManagerPreparedReplyService::tryGeneration($cid);
    if(!$generationLocked)
        aiDraftRespondPreparation('pending',$cid,$actor,(string)$data['csrf'],$before,$projection);
    // A worker can complete after the preview miss and before this request.
    // Only the click's fallback prefers that result; Another variant is explicit.
    $preferredRead=$data['prefer_prepared']??null;
    if (in_array($preferredRead,['preview','explicit'],true)) {
        $prepared=ManagerPreparedReplyService::prepared($cid,$owner,$before,$preferredRead==='preview',reportUnavailable:!$supervisor);
        $existing=$prepared['proposal']??[];
        if (!aiDraftForeignGhost($supervisor,$prepared)&&!empty($prepared['prepared'])&&(!empty($existing['should_draft'])||($existing['next_action']??null)==='no_contact')) {
            aiDraftRespondPreparation('ready',$cid,$actor,(string)$data['csrf'],$before,$projection);
        }
    }
    if(!$supervisor&&in_array($preferredRead,['preview','explicit'],true)
        &&($manual=ManagerAiDraftFeedbackService::currentManual($cid,$actor,$before,ManagerPreparedReplyService::TTL_SECONDS))!==null)
        aiDraftRespondManual($manual,$cid,$actor,(string)$data['csrf'],$before);
    // An uncertain recheck cannot establish that a new model call is needed.
    // Explicit generation of another variant does not use this fallback.
    if(isset($prepared) && empty($prepared['ok'])){
        ManagerPreparedReplyService::releaseGeneration($cid);
        $generationLocked=false;
        aiDraftRespond(['ok'=>false,'error'=>'prepared_unavailable']);
    }
    if(aiDraftHasActivePreparation($cid,$actor,$before,!$supervisor))
        aiDraftRespondPreparation('pending',$cid,$actor,(string)$data['csrf'],$before,$projection);
    $inputEvidence = null;
    $generationInstructionRevision=hash('sha256',ManagerAiDraftService::instructions());
    $proposal = ManagerAiDraftService::generate($before['context'], null, $before['company_knowledge'] ?? null,
        static fn(): ManagerSelectionSnapshot => ManagerSelectionSnapshot::read($before), $before['reference_context'] ?? null,
        isset($before['photo_context'])?static fn(array $context):?array=>$before['photo_context']->read($context):null,
        static function (ManagerAiDraftInputEvidence $evidence) use (&$inputEvidence): void { $inputEvidence = $evidence; });

    // Reload the same session without writing it. A logout/account/CSRF change
    // while the model was running invalidates the entire response.
    ManagerHttp::revalidateSession($actor,(string)$data['csrf']);
    $after = ManagerAiDraftContextService::viewerSnapshot($cid,$actor);
    if (empty($after['ok'])) aiDraftRespond($after);
    if (!hash_equals($before['revision'],$after['revision'])||($after['viewer_access_revision']??null)!==($before['viewer_access_revision']??null)) {
        aiDraftRespond(['ok'=>false,'error'=>'context_stale']);
    }
    if (empty($proposal['ok'])) aiDraftRespond($proposal);
    // Persist the bounded proposal and its captured input after fresh authorization.
    // A feedback outage must not discard an otherwise usable suggestion.
    $draftId = $supervisor?null:ManagerAiDraftFeedbackService::record($cid,$actor,$after,$proposal,null,$inputEvidence);
    if($draftId!==null){
        try{ManagerPreparedReplyService::retireQueuedForManual($cid,$actor,$after);}
        catch(Throwable $ignored){/* The stored manual draft still prevents a duplicate worker handoff. */}
    }
    try{$admission=ManagerAiReplyAdmission::manual($actor,$before,$after,$proposal,$inputEvidence,$generationInstructionRevision,hash('sha256',ManagerAiDraftService::instructions()),$draftId,time());}
    catch(Throwable $ignored){$admission=ManagerAiReplyAdmission::unavailable();}
    try{ManagerPreparedReplyService::releaseGeneration($cid);}catch(Throwable $ignored){}
    $generationLocked=false;
    aiDraftRespond($proposal + [
        'admission'=>$admission,
        'promise_candidates'=>ManagerPromiseCandidates::project($proposal,$before),
        'revision'=>$after['revision'],
        'latest_message_id'=>$after['latest_message_id'],
        'draft_id'=>$draftId,
    ]+$projection);
} catch (Throwable $error) {
    if($generationLocked){
        try{ManagerPreparedReplyService::releaseGeneration($cid);}catch(Throwable $ignored){}
    }
    // No transcript, prompt, generated text, URL, credential or exception text.
    error_log('MANAGER_AI_DRAFT_FAILURE '.get_class($error));
    aiDraftRespond(['ok'=>false,'error'=>'context_unavailable']);
}

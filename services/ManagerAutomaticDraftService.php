<?php

declare(strict_types=1);

require_once __DIR__.'/ManagerPreparedReplyService.php';
require_once __DIR__.'/ManagerQwenShadowService.php';
require_once __DIR__.'/ManagerQwenSshTransport.php';

/** AnyTour draft worker. No customer delivery, request text in process arguments, or logging. */
final class ManagerAutomaticDraftService
{
    // Reserved hex domain in the existing queue ID. MCP inventory and job access exclude it.
    public const JOB_PREFIX = 'a620d2af8afe';

    public static function jobId(int $conversationId, int $touristMessageId): string
    {
        static $contract = null;
        $contract ??= hash('sha256',serialize([
            'manager2_automatic_v1','gpt-6.2-sol','low','qwen4-anytour',
            ManagerAiDraftService::instructions(),ManagerDraftClient::AUTOMATIC_FAST_SUFFIX,
            ManagerDraftClient::responseSchema(),ManagerQwenShadowService::systemInstruction(),
        ]));
        return self::JOB_PREFIX.substr(hash('sha256',serialize([$conversationId,$touristMessageId,$contract])),
            strlen(self::JOB_PREFIX));
    }

    public static function owns(string $jobId): bool
    {
        return str_starts_with($jobId,self::JOB_PREFIX);
    }

    public static function dispatch(int $conversationId, int $touristMessageId = 0): void
    {
        if(!is_executable('/usr/bin/php')||!function_exists('exec'))return;
        $script=escapeshellarg(dirname(__DIR__).'/tools/manager_prepared_replies.php');
        // The minute tick is the recovery route when spawning is disabled by the host.
        @exec('/usr/bin/php '.$script.' open '.max(0,$conversationId).' '.max(0,$touristMessageId).' </dev/null >/dev/null 2>&1 &');
    }

    /** Use the owner and canonical preparation snapshot, never a webhook or browser supplied role. */
    public static function request(int $conversationId, int $expectedTouristId = 0): ?string
    {
        $pdo=ConversationDb::connection();
        if($pdo->inTransaction()||ProjectConfig::projectId()!=='anytour'||$conversationId<1)return null;
        $q=$pdo->prepare("SELECT COALESCE(manager_id,0) FROM conversations WHERE id=? AND project_key='anytour' AND is_test=0
            AND ((status='manager' AND manager_id>0) OR (?=0 AND status='waiting_manager' AND manager_id IS NULL))");
        $q->execute([$conversationId,$expectedTouristId]);
        $owner=$q->fetchColumn();
        if($owner===false)return null;
        $owner=(int)$owner;
        $source=ManagerPreparationEligibility::source($pdo,$conversationId);
        if($source===null||($expectedTouristId>0&&$source['id']!==$expectedTouristId))return null;
        $snapshot=ManagerAiDraftContextService::preparationSnapshot($conversationId,$owner);
        if(empty($snapshot['ok']))return null;
        $queued=ManagerPreparedReplyService::enqueue([[
            'conversation_id'=>$conversationId,'manager_id'=>$owner,'project_key'=>'anytour',
            'revision'=>$snapshot['revision'],'latest_message_id'=>$snapshot['latest_message_id'],
            'tourist_message_id'=>$source['id'],
        ]],automatic:true);
        return $queued['job_ids'][0]??null;
    }

    public static function requestFromOpen(int $cid, int $owner, array $snapshot): array
    {
        $ready=ManagerPreparedReplyService::prepared($cid,$owner,$snapshot,true);
        if(!empty($ready['prepared']))return ['ok'=>true,'preparation_state'=>'ready'];
        $job=self::request($cid);
        if($job===null)return ['ok'=>true,'preparation_state'=>'unavailable'];

        $q=ConversationDb::connection()->prepare("SELECT 1 FROM manager_prepared_replies WHERE job_id=?
            AND status='pending' AND worker_started_at IS NULL AND expires_at>?");
        $q->execute([$job,gmdate('Y-m-d H:i:s')]);
        if($q->fetchColumn())self::dispatch($cid);
        return ['ok'=>true,'preparation_state'=>ManagerPreparedReplyService::automaticCurrent($job)?'pending':'unavailable'];
    }

    public static function run(string $jobId, bool $fast, ?callable $sol=null, ?callable $qwen=null): array
    {
        $calls=0;
        $fallback=0;
        $state='skipped';
        if(!ManagerPreparedReplyService::claimAutomatic($jobId))return compact('state','calls','fallback');
        try {
            $packet=ManagerPreparedReplyService::context($jobId,automatic:true);
            if(empty($packet['ok'])){
                $state=$packet['error']==='stale_context'?'stale':'failed';
                return compact('state','calls','fallback');
            }

            $proposal=$packet['preflight'];
            $evidence=null;
            if($proposal===null){
                $context=$packet['context'];
                $images=$packet['image_inputs'];
                $sol ??= [ManagerDraftClient::class,'requestAutomatic'];
                $qwen ??= [self::class,'qwen'];
                ++$calls;
                $result=self::invoke($sol,[$packet['instructions'],$context,$images,$fast]);
                $proposal=$fast?self::projectCompact($result,$context,false):$result;
                if(self::valid($proposal,$context)){
                    unset($packet['image_inputs'],$packet['preflight']);
                    if($fast)$packet['instructions'].=ManagerDraftClient::AUTOMATIC_FAST_SUFFIX;
                    $evidence=ManagerPreparedInputEvidence::capture($packet,$images);
                }else{
                    // A more recent input needs its own job, never another inference for stale work.
                    if(!ManagerPreparedReplyService::automaticCurrent($jobId)){
                        $state='stale';
                        return compact('state','calls','fallback');
                    }
                    ++$calls;
                    ++$fallback;
                    $proposal=self::projectCompact(self::invoke($qwen,[$context,$images]),$context,true);
                }
                if(!self::valid($proposal,$context)){
                    $state='failed';
                    return compact('state','calls','fallback');
                }
            }

            $result=ManagerPreparedReplyService::complete(
                $jobId,$packet['revision'],$proposal,automatic:true,automaticEvidence:$evidence
            );
            $state=!empty($result['ok'])?'ready':(($result['error']??null)==='stale_context'?'stale':'failed');
            return compact('state','calls','fallback');
        } finally {
            if($state!=='ready')ManagerPreparedReplyService::retireAutomatic($jobId);
        }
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
        $pdo=ConversationDb::connection();
        $source=ManagerPreparationEligibility::source($pdo,$conversationId);
        if($source===null)return null;
        $id=self::jobId($conversationId,$source['id']);
        $q=$pdo->prepare("SELECT 1 FROM manager_prepared_replies WHERE job_id=? AND manager_id=?
            AND latest_message_id=? AND status='ready' AND expires_at>?");
        $q->execute([$id,$viewer,$displayedLatest,gmdate('Y-m-d H:i:s')]);
        if(!$q->fetchColumn())return null;
        $snapshot=ManagerAiDraftContextService::snapshot($conversationId,$viewer);
        $ready=ManagerPreparedReplyService::prepared($conversationId,$viewer,$snapshot,true,$id);
        $proposal=$ready['proposal']??null;
        if(($ready['job_id']??null)!==$id||($ready['latest_message_id']??null)!==$displayedLatest
            ||($proposal['next_action']??null)==='no_contact'||empty($proposal['should_draft']))return null;
        if(ManagerPreparationEligibility::source($pdo,$conversationId)!==$source)return null;
        return ['state'=>'ready','last_tourist_message_id'=>$source['id'],'draft'=>$proposal['draft'],
            'next_action'=>$proposal['next_action'],'prepared_at'=>$ready['prepared_at'],'expires_at'=>$ready['expires_at']];
    }
}

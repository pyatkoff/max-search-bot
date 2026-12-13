<?php

declare(strict_types=1);

require_once __DIR__.'/ManagerPreparedReplyService.php';
require_once __DIR__.'/ManagerExternalBenchmarkTextRedactor.php';

/** Captures a private judge pair for the first manual text reply to an impression. */
final class ManagerGhostAuditService
{
    // This server-owned fence is carried through native send recovery and is
    // removed by ConversationRecorder before persisting the transcript.
    public const SEND_FENCE = '_manager_ghost_send_fence';

    public static function fence(PDO $pdo,int $cid,int $manager): int
    {
        $q=$pdo->prepare("SELECT id FROM conversation_events WHERE conversation_id=? AND actor_type='manager'
            AND actor_id=? AND event_type IN ('manager_ghost_shown','manager_ghost_accepted','manager_ghost_edited')
            ORDER BY id DESC LIMIT 1");
        $q->execute([$cid,(string)$manager]);$id=(int)$q->fetchColumn();$q->closeCursor();
        return $id;
    }

    /** The canonical transcript message has been recorded by the human send path. */
    public static function record(PDO $pdo,int $outbound,int $cid,int $manager,int $tourist,int $fence,string $final): bool
    {
        if(ProjectConfig::projectId()!=='anytour'||$tourist<1||$fence<1||$manager<1||$outbound<=$tourist)return false;
        $job=ManagerPreparedReplyService::automaticJobId($cid,$tourist);
        $q=$pdo->prepare("SELECT e.event_type,e.payload_json FROM conversation_events e
            WHERE e.conversation_id=? AND e.actor_type='manager' AND e.actor_id=? AND e.id<=?
            AND e.event_type IN ('manager_ghost_shown','manager_ghost_accepted','manager_ghost_edited')
            ORDER BY e.id DESC LIMIT 96");
        $q->execute([$cid,(string)$manager,$fence]);$events=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $meta=json_decode($row['payload_json'],true,16);
            if(($meta['job_id']??null)===$job&&ConversationRecordClock::read($row['payload_json'])!==null)
                $events[$row['event_type']]=true;
        }
        $q->closeCursor();
        if(!isset($events['manager_ghost_shown']))return false;

        $q=$pdo->prepare("SELECT p.job_id,p.conversation_id,p.manager_id,p.project_key,p.context_revision,
            p.instruction_revision,p.latest_message_id,p.purpose,p.proposal_json,p.proposal_sha256
            FROM manager_prepared_replies p JOIN conversations c ON c.id=p.conversation_id
            JOIN messages m ON m.id=? AND m.conversation_id=c.id AND m.direction='outbound'
                AND m.sender_type='manager' AND m.sender_id=?
            WHERE p.job_id=? AND p.conversation_id=? AND p.project_key='anytour' AND p.status='ready'
                AND c.project_key='anytour' AND c.is_test=0 AND p.manager_id IN (0,?)
                AND NOT EXISTS (SELECT 1 FROM messages prior WHERE prior.conversation_id=c.id
                    AND prior.id>? AND prior.id<m.id AND prior.direction='outbound' AND prior.sender_type='manager')");
        $q->execute([$outbound,(string)$manager,$job,$cid,$manager,$tourist]);$prepared=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if(!$prepared||!is_string($prepared['proposal_json'])||!is_string($prepared['proposal_sha256'])
            ||!hash_equals($prepared['proposal_sha256'],hash('sha256',$prepared['proposal_json'])))return false;
        $proposal=json_decode($prepared['proposal_json'],true,16,JSON_THROW_ON_ERROR);
        $draft=$proposal['draft']??null;
        if(!is_string($draft)||trim($draft)===''||($proposal['next_action']??'no_contact')==='no_contact')return false;

        // Only the reserved, checksummed APP input receipt represents Sol. Qwen and
        // deterministic preflight intentionally do not issue this receipt.
        $q=$pdo->prepare("SELECT i.packet_json,i.packet_sha256 FROM manager_prepared_reply_input_links l
            JOIN manager_prepared_reply_inputs i ON i.receipt_id=l.receipt_id AND i.job_id=l.job_id
            WHERE l.job_id=? AND i.admin_id=0 AND i.connection_id=?");
        $q->execute([$job,str_repeat('0',32)]);$receipt=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if(!$receipt||!hash_equals($receipt['packet_sha256'],hash('sha256',$receipt['packet_json'])))return false;
        $evidence=ManagerPreparedInputEvidence::fromJson($receipt['packet_json']);
        if($evidence===null||!ManagerPreparedInputService::matches($evidence,$prepared))return false;

        $cleanDraft=self::redact($draft);
        $cleanFinal=self::redact($final);
        if($cleanDraft===null||$cleanFinal===null)return false;
        $context=self::context($evidence->packet()['context']);
        $status=!isset($events['manager_ghost_accepted'])?'rejected_rewritten':
            (trim($draft)===trim($final)?'accepted_exact':'accepted_edited');
        $sql='INSERT INTO manager_ghost_audit_pairs(message_id,job_id,disposition,context_json,sol_draft,manager_reply,saved_at) VALUES(?,?,?,?,?,?,?)';
        $sql.=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
            ?' ON DUPLICATE KEY UPDATE message_id=message_id':' ON CONFLICT DO NOTHING';
        $q=$pdo->prepare($sql);
        $q->execute([$outbound,$job,$status,json_encode($context,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
            $cleanDraft,$cleanFinal,gmdate('Y-m-d H:i:s')]);
        return $q->rowCount()===1;
    }

    private static function redact(string $text): ?string
    {
        return ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($text);
    }

    private static function context(array $input): array
    {
        $context=['messages'=>[],'history_incomplete'=>($input['history_incomplete']??false)===true,
            'media_unread'=>($input['media_unread']??false)===true,'origin_post'=>null];
        foreach($input['messages'] as $row){
            if(($row['event_type']??null)!=='message'||!in_array($row['sender_type']??null,['customer','manager','ai'],true))continue;
            $context['messages'][]=['role'=>$row['sender_type'],'text'=>self::redact($row['text'])??'[фрагмент скрыт]'];
        }
        $post=$input['origin_posts']['current']??null;
        if(is_array($post)&&empty($post['unavailable'])){
            $context['origin_post']=[
                'title'=>self::redact((string)($post['title']??''))??'[фрагмент скрыт]',
                'text'=>self::redact((string)($post['text']??''))??'[фрагмент скрыт]',
            ];
        }
        return $context;
    }

    /** Latest N saved pairs only. No message bodies or identifiers leave the database. */
    public static function summary(PDO $pdo,int $limit): array
    {
        if(ProjectConfig::projectId()!=='anytour'||$limit<1||$limit>100)throw new InvalidArgumentException('ghost_audit_sample_limit');
        $rows=$pdo->query("SELECT disposition FROM manager_ghost_audit_pairs
            ORDER BY saved_at DESC,message_id DESC LIMIT ".$limit)->fetchAll(PDO::FETCH_COLUMN);
        $counts=['accepted_exact'=>0,'accepted_edited'=>0,'rejected_rewritten'=>0,'unknown'=>0];
        foreach($rows as $state)++$counts[isset($counts[$state])?$state:'unknown'];
        return ['scope'=>'latest_saved_pairs','limit'=>$limit,'sample_count'=>count($rows),'counts'=>$counts];
    }

    /** Offline judge input. Omits live message, job, manager and conversation identifiers. */
    public static function sample(PDO $pdo,int $limit): array
    {
        if(ProjectConfig::projectId()!=='anytour'||$limit<1||$limit>100)throw new InvalidArgumentException('ghost_audit_sample_limit');
        $rows=$pdo->query("SELECT disposition,context_json,sol_draft,manager_reply
            FROM manager_ghost_audit_pairs ORDER BY saved_at DESC,message_id DESC LIMIT ".$limit)->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static function(array $row): array {
            $row['context']=json_decode($row['context_json'],true,32,JSON_THROW_ON_ERROR);
            unset($row['context_json']);
            return $row;
        },$rows);
    }
}

<?php

declare(strict_types=1);

require_once __DIR__.'/ManagerPreparedReplyService.php';
require_once __DIR__.'/ManagerExternalBenchmarkTextRedactor.php';
require_once __DIR__.'/ConversationControlService.php';

/** Tracks the first confirmed reply to a Ghost impression and private Sol pairs. */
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
        $q->execute([$cid,(string)$manager,$fence]);$legacy=[];$versioned=[];
        foreach(array_reverse($q->fetchAll(PDO::FETCH_ASSOC)) as $row){
            $meta=json_decode($row['payload_json'],true,16);
            if(($meta['job_id']??null)!==$job||ConversationRecordClock::read($row['payload_json'])===null)continue;
            // Legacy receipts remain eligible for the original Sol audit only.
            if(!array_key_exists('ghost_id',$meta)&&!array_key_exists('cabinet',$meta)){
                $legacy[$row['event_type']]=true;
                continue;
            }
            $cabinet=$meta['cabinet']??null;
            $version=$meta['ghost_id']??null;
            if(!is_string($version)||!preg_match('/\A[a-f0-9]{64}\z/D',$version)
                ||!in_array($cabinet,['manager2','manager3'],true))continue;
            if($row['event_type']==='manager_ghost_shown'){
                $versioned[$version]['shown'][$cabinet]=true;
                $versioned[$version]['last']=$cabinet;
            }elseif($row['event_type']==='manager_ghost_accepted'&&isset($versioned[$version]['shown'][$cabinet])){
                $versioned[$version]['inserted']=$cabinet;
            }
        }
        $q->closeCursor();
        if(!$versioned&&!isset($legacy['manager_ghost_shown']))return false;

        $q=$pdo->prepare("SELECT p.job_id,p.conversation_id,p.manager_id,p.project_key,p.context_revision,
            p.instruction_revision,p.latest_message_id,p.purpose,p.proposal_json,p.proposal_sha256,m.text AS sent_text
            FROM manager_prepared_replies p JOIN conversations c ON c.id=p.conversation_id
            JOIN messages m ON m.id=? AND m.conversation_id=c.id AND m.direction='outbound'
                AND m.sender_type='manager' AND m.sender_id=? AND m.channel=c.channel
            WHERE p.job_id=? AND p.conversation_id=? AND p.project_key='anytour' AND p.status='ready'
                AND c.project_key='anytour' AND c.is_test=0 AND p.manager_id IN (0,?)
                AND NOT EXISTS (SELECT 1 FROM messages prior WHERE prior.conversation_id=c.id
                    AND prior.id>? AND prior.id<m.id AND prior.direction='outbound' AND prior.sender_type='manager')");
        $q->execute([$outbound,(string)$manager,$job,$cid,$manager,$tourist]);$prepared=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if(!$prepared||trim($final)===''||!is_string($prepared['sent_text'])
            ||html_entity_decode($prepared['sent_text'],ENT_QUOTES|ENT_HTML5,'UTF-8')!==$final
            ||!is_string($prepared['proposal_json'])||!is_string($prepared['proposal_sha256'])
            ||!hash_equals($prepared['proposal_sha256'],hash('sha256',$prepared['proposal_json'])))return false;
        $proposal=json_decode($prepared['proposal_json'],true,16,JSON_THROW_ON_ERROR);
        $draft=$proposal['draft']??null;
        if(!is_string($draft)||trim($draft)===''||($proposal['next_action']??'no_contact')==='no_contact')return false;

        // The text-free result also covers fallback drafts. A missing Sol receipt
        // must never turn a confirmed send into a negative assessment.
        $ghost=ManagerPreparedReplyService::ghostId($job,$prepared['proposal_sha256']);
        $impression=$versioned[$ghost]??null;
        if($impression===null&&!isset($legacy['manager_ghost_shown']))return false;
        if($impression!==null && $prepared['purpose']==='background' && ($proposal['should_draft']??false)===true){
            try{
                self::sentDiff($pdo,$cid,$manager,$prepared['proposal_sha256'],[
                    'job_id'=>$job,'ghost_id'=>$ghost,'cabinet'=>$impression['inserted']??$impression['last'],
                    'message_id'=>$outbound,'result'=>self::difference($draft,$final),'accepted'=>isset($impression['inserted']),
                ]);
            }catch(Throwable $ignored){/* Optional telemetry cannot block the original audit or delivery. */}
        }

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
        $accepted=$impression===null?isset($legacy['manager_ghost_accepted']):isset($impression['inserted']);
        $status=!$accepted?'rejected_rewritten':
            (trim($draft)===trim($final)?'accepted_exact':'accepted_edited');
        $sql='INSERT INTO manager_ghost_audit_pairs(message_id,job_id,disposition,context_json,sol_draft,manager_reply,saved_at) VALUES(?,?,?,?,?,?,?)';
        $sql.=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
            ?' ON DUPLICATE KEY UPDATE message_id=message_id':' ON CONFLICT DO NOTHING';
        $q=$pdo->prepare($sql);
        $q->execute([$outbound,$job,$status,json_encode($context,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
            $cleanDraft,$cleanFinal,gmdate('Y-m-d H:i:s')]);
        return $q->rowCount()===1;
    }

    private static function sentDiff(PDO $pdo,int $cid,int $manager,string $hash,array $payload): void
    {
        if(ConversationDb::connection()!==$pdo)return;
        $own=!$pdo->inTransaction();
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $lock=$mysql?' FOR UPDATE':'';
        if($own)$pdo->beginTransaction();
        try{
            // Serialize on this immutable job, including concurrent native-send
            // recovery. A caller-owned mirror keeps both the event and its lock.
            $q=$pdo->prepare("SELECT job_id FROM manager_prepared_replies WHERE job_id=?
                AND conversation_id=? AND status='ready' AND proposal_sha256=?".$lock);
            $q->execute([$payload['job_id'],$cid,$hash]);$found=$q->fetchColumn();$q->closeCursor();
            if($found!==$payload['job_id'])return;
            $version="JSON_EXTRACT(CASE WHEN JSON_VALID(payload_json) THEN payload_json ELSE '{}' END,'$.ghost_id')";
            if($mysql)$version="JSON_UNQUOTE($version)";
            // A new transaction takes its first snapshot after the job lock.
            // On a reused connection request a current read as well.
            $q=$pdo->prepare("SELECT id FROM conversation_events WHERE conversation_id=?
                AND event_type='manager_ghost_sent_diff' AND $version=? LIMIT 1".($own?'':$lock));
            $q->execute([$cid,$payload['ghost_id']]);$exists=$q->fetchColumn()!==false;$q->closeCursor();
            if(!$exists)ConversationControlService::event($cid,'manager_ghost_sent_diff','manager',$manager,$payload);
            if($own)$pdo->commit();
        }finally{
            if($own&&$pdo->inTransaction())$pdo->rollBack();
        }
    }

    /** Lexical retention, not a judgment about factual or semantic correctness. */
    private static function difference(string $draft,string $sent): string
    {
        if(trim($draft)===trim($sent))return 'exact';
        $words=static function(string $text): array {
            // Ignore greetings, numbers, Latin brands and multi-word proper names.
            $text=preg_replace('~«[^»]+»|\b(?:\p{Lu}\p{L}{2,}\h+)+\p{Lu}\p{L}{2,}\b~u',' ',$text);
            preg_match_all('~\b[а-яё]{3,}\b~u',mb_strtolower($text,'UTF-8'),$matches);
            return array_values(array_diff($matches[0],explode(' ','здравствуйте привет добрый доброе доброго день дня вечер утро времени суток спасибо благодарю пожалуйста подскажите ваше ваш обращение запрос отель отеля отеле')));
        };
        $before=$words($draft);$after=$words($sent);
        $unique=array_unique($before);
        // At least half the distinct draft words, including three in order
        // (both for a two-word question). A lone shared topic is insufficient.
        if(count($unique)<2||2*count(array_intersect($unique,$after))<count($unique))return 'replaced';
        $size=min(3,count($before));
        $answer=' '.implode(' ',$after).' ';
        for($i=0;$i<=count($before)-$size;$i++){
            if(str_contains($answer,' '.implode(' ',array_slice($before,$i,$size)).' '))return 'edited';
        }
        return 'replaced';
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

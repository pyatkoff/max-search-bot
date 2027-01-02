<?php
declare(strict_types=1);

require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/InternalOwnerDialogueScope.php';
require_once __DIR__.'/Manager3SentTerms.php';

/**
 * Private delivery evidence. No network, scheduling, current price, or right to
 * contact the customer. The prefix ends at the receipt taken BEFORE transport.
 * The original messages stay in their own store. Only typed fields, local keys
 * and digests belong here. Never rebuild a missing pair from a later profile.
 */
final class Manager3SentRequest
{
    private const FLAGS=JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES;
    private const UNKNOWN=['state'=>'unknown','terms'=>[]];
    private const NO_OPTIONS=['state'=>'unknown','options'=>[]];

    /** Called once with the recorder's own INSERT id. Do not start/commit a transaction. */
    public static function record(PDO $pdo,int $id,int $conversation,string $text,string $json): void
    {
        $meta=json_decode($json,true,64,JSON_THROW_ON_ERROR);
        $card=isset($meta['tour_selection']) || isset($meta['tour_offer_id']);
        $link=stripos($text,'qui-quo.ru/')!==false;
        if (!$card && !$link && !isset($meta['_manager_calculation']) && !Manager3OfferComparison::candidate($text) && !Manager3SentTerms::hasHeading($text)
            && !preg_match('~(?:вылет|\bтур\b|ноч(?:ей|и|ь)|[1-5]\s*[*★]).{0,400}(?:₽|\bруб|\bRUB\b|тыс\b)~isu',$text)) return;
        $row=self::receipt($pdo,$conversation,$id);
        if (!$row || $text!==$row['text'] || $json!==$row['metadata_json']) return;
        $sent=self::sentAt($pdo,$row,$meta,true);
        if (!$sent) return;
        [$anchor,$turns,$sources,$reason]=self::prefix($pdo,$row,$meta,$sent);
        $request=self::UNKNOWN;
        $offer=self::NO_OPTIONS;
        $kind=$card ? 'card' : ($link ? 'link' : 'text');
        if ($turns) {
            try {
                $request=Manager3OfferComparison::requestTerms($turns,$sent);
                $reason=$request['state']==='unknown' ? 'unresolved' : 'bound';
            } catch (Throwable $unavailable) { $reason='parse'; }
        }
        try {
            if ($card) {
                require_once __DIR__.'/Manager3SentCard.php';
                $offer=Manager3SentCard::atSend($pdo,$row,$meta);
            } else {
                $offer=Manager3SentTerms::fromText($text,$sent);
            }
        } catch (Throwable $unavailable) { $offer=self::NO_OPTIONS; }
        $source=self::source($row,$sources);
        $snapshot=json_encode(['version'=>1,'customer_message_id'=>$anchor,'sent_at_unix'=>$sent,
            'kind'=>$kind,'receipt'=>trim((string)$row['external_message_id'])==='' ? 'mirror_only' : 'recorded',
            'reason'=>$reason,'request'=>$request,'offer'=>$offer,
            'source_ids'=>array_keys($sources)],self::FLAGS);
        if (strlen($snapshot)>524288) throw new LengthException('sent_request_size');
        $q=$pdo->prepare('INSERT INTO manager3_sent_requests
            (message_id,customer_message_id,sent_at_unix,kind,request_state,option_state,source_sha256,snapshot_json,snapshot_sha256)
            VALUES(?,?,?,?,?,?,?,?,?)');
        $q->execute([$id,$anchor,$sent,$kind,$request['state'],$offer['state'],$source,$snapshot,
            hash('sha256',$source.'|'.$snapshot)]);
    }

    /** Caller must have read access to this conversation. The link worker stores
     * the page separately, under this SAME message id, after the web response. */
    public static function forMessage(PDO $pdo,int $conversation,int $id,int $cutoff): ?array
    {
        if ($conversation<=0 || $id<=0 || $cutoff<=0 || $pdo->inTransaction()) return null;
        try {
            $q=$pdo->prepare('SELECT * FROM manager3_sent_requests WHERE message_id=? AND sent_at_unix<=?');
            $q->execute([$id,$cutoff]);
            $saved=$q->fetch(PDO::FETCH_ASSOC);
            $q->closeCursor();
            if (!$saved || strlen($saved['snapshot_json'])>524288) return null;
            $row=self::receipt($pdo,$conversation,$id);
            if (!$row) return null;
            $meta=json_decode($row['metadata_json'],true,64,JSON_THROW_ON_ERROR);
            $sent=self::sentAt($pdo,$row,$meta,false);
            if (!$sent || $sent!==(int)$saved['sent_at_unix'] || ConversationRecordClock::read($row['metadata_json'])>$cutoff) return null;
            [$anchor,,$sources]=self::prefix($pdo,$row,$meta,$sent);
            $source=self::source($row,$sources);
            if (!hash_equals($source,$saved['source_sha256'])
                || !hash_equals(hash('sha256',$source.'|'.$saved['snapshot_json']),$saved['snapshot_sha256'])) return null;
            $pair=json_decode($saved['snapshot_json'],true,16,JSON_THROW_ON_ERROR);
            if (($pair['version'] ?? null)!==1 || $pair['kind']!==$saved['kind']
                || $pair['request']['state']!==$saved['request_state'] || $pair['offer']['state']!==$saved['option_state']
                || $pair['sent_at_unix']!==$sent || $pair['source_ids']!==array_keys($sources)
                || $pair['customer_message_id']!==$anchor || (string)$anchor!==(string)$saved['customer_message_id']) return null;
            if ($pair['kind']==='link') {
                $page=ManagerSentSelectionSnapshot::forMessage($pdo,$conversation,$id,$row['text'],ConversationRecordClock::read($row['metadata_json']),$cutoff);
                if ($page) $pair['page']=$page;
            }
            return $pair;
        } catch (Throwable $unavailable) { return null; }
    }

    /** Operational counts of recorded pairs, NOT all manager messages, current
     * sales or verified fits. Silence before migration is not zero coverage. */
    public static function counts(PDO $pdo,int $now): array
    {
        if (PHP_SAPI!=='cli') throw new LogicException('invalid_audit_context');
        $q=$pdo->prepare("SELECT COUNT(*) AS archive_sends,
            COUNT(a.customer_message_id) AS archive_bound,
            COUNT(CASE WHEN a.request_state='parsed' THEN 1 END) AS archive_requests,
            COUNT(CASE WHEN a.request_state='incomplete' THEN 1 END) AS archive_partial,
            COUNT(CASE WHEN a.option_state='parsed' THEN 1 END) AS archive_options,
            COUNT(CASE WHEN a.kind='card' THEN 1 END) AS archive_cards,
            COUNT(CASE WHEN a.kind='link' THEN 1 END) AS archive_links,
            COUNT(CASE WHEN a.kind='link' AND p.message_id IS NOT NULL THEN 1 END) AS archive_pages
            FROM manager3_sent_requests a LEFT JOIN manager_sent_selection_snapshots p ON p.message_id=a.message_id
            WHERE a.sent_at_unix BETWEEN ? AND ?");
        $q->execute([$now-14*86400,$now]);
        return array_map('intval',$q->fetch(PDO::FETCH_ASSOC));
    }

    private static function receipt(PDO $pdo,int $conversation,int $id): ?array
    {
        $q=$pdo->prepare("SELECT m.id,m.conversation_id,m.channel,m.sender_id,m.direction,m.sender_type,m.external_message_id,
            m.text,m.metadata_json,c.customer_id,c.customer_channel_id,c.external_chat_id,cc.external_user_id
            FROM messages m JOIN conversations c ON c.id=m.conversation_id
            JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel
                AND HEX(cc.external_chat_id)=HEX(c.external_chat_id)
                AND TRIM(c.external_chat_id)<>'' AND TRIM(cc.external_user_id)<>''
                AND (c.channel<>'telegram' OR HEX(cc.external_user_id)=HEX(c.external_chat_id))
            WHERE m.id=? AND c.id=? AND c.project_key='anytour' AND c.is_test=0
                AND c.channel IN ('max','telegram') AND m.channel=c.channel
                AND m.direction='outbound' AND m.sender_type='manager' AND TRIM(m.sender_id)<>''
                AND (COALESCE(TRIM(m.external_message_id),'')='' OR NOT EXISTS (
                    SELECT 1 FROM messages prior_send WHERE prior_send.conversation_id=m.conversation_id
                    AND prior_send.id<m.id AND prior_send.channel=m.channel AND prior_send.direction='outbound'
                    AND HEX(prior_send.external_message_id)=HEX(m.external_message_id)))
                AND NOT ".InternalOwnerDialogueScope::conversationSql('c'));
        $q->execute([$id,$conversation]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if (!$row || !in_array($row['channel'],['max','telegram'],true)) return null;
        $meta=json_decode($row['metadata_json'],true,64,JSON_THROW_ON_ERROR);
        if (($meta['project_key'] ?? null)!=='anytour' || !self::original($meta)) return null;
        return $row;
    }

    /** Recovery can mirror an already accepted calculation after a calendar change. */
    private static function sentAt(PDO $pdo,array &$row,array $meta,bool $writing): ?int
    {
        $at=ConversationRecordClock::read($row['metadata_json']);
        if (!$at || $at>time()) return null;
        if (!array_key_exists('_manager_calculation',$meta)) return $at;
        $operation=$meta['_manager_calculation']['operation_id'] ?? null;
        if (!is_string($operation) || $operation==='') return null;
        $q=$pdo->prepare('SELECT accepted_at,native_json,native_sha256,message_id FROM manager_promise_calculation_deliveries
            WHERE manager_id=? AND conversation_id=? AND operation_id=? AND LENGTH(native_json)<=2097152');
        $q->execute([$row['sender_id'],$row['conversation_id'],$operation]);
        $delivery=$q->fetch(PDO::FETCH_ASSOC);
        if (!$delivery || !is_string($delivery['accepted_at']) || !is_string($delivery['native_sha256'])
            || ($writing ? ($delivery['message_id']!==null || !$pdo->inTransaction()) : (int)$delivery['message_id']!==(int)$row['id'])
            || !hash_equals($delivery['native_sha256'],hash('sha256',$delivery['native_json']))) return null;
        $proof=json_decode($delivery['native_json'],true,32,JSON_THROW_ON_ERROR);
        $accepted=strtotime($delivery['accepted_at'].' UTC');
        if (!$accepted || $accepted>$at || gmdate('Y-m-d H:i:s',$accepted)!==$delivery['accepted_at']
            || ($proof['channel'] ?? null)!==$row['channel'] || ($proof['text'] ?? null)!==$row['text']
            || ($proof['native_mid'] ?? null)!==$row['external_message_id']
            || ($proof['metadata']['_manager_reply_boundary'] ?? null)!==($meta['_manager_reply_boundary'] ?? null)) return null;
        $row['calculation']=$delivery['native_sha256'];
        return $accepted;
    }

    private static function original(array $meta): bool
    {
        foreach (['is_deleted','is_hidden','is_spam','is_bot','forwarded','is_forwarded','forward_origin','linked_message'] as $key) {
            if (!empty($meta[$key])) return false;
        }
        return !isset($meta['edited_at']);
    }

    private static function source(array $row,array $sources): string
    {
        return hash('sha256',json_encode([array_map('strval',$row),$sources],self::FLAGS));
    }

    /** The actual channel peer and the pre-transport customer id must agree.
     * An intervening reply, a draft, or today's CRM state cannot fill a hole.
     * A command, attachment or unsupported source is a hard context break. */
    private static function prefix(PDO $pdo,array &$row,array $meta,int $sent): array
    {
        $edge=$meta['_manager_reply_boundary'] ?? null;
        $anchor=$edge['customer_message_id'] ?? null;
        $event=$edge['request_event_id'] ?? null;
        if (($edge['version'] ?? null)!==1 || !is_int($anchor) || $anchor<=0 || $anchor>=(int)$row['id']
            || !is_int($event) || $event<0) return [null,[],[],'boundary'];
        $floor=0;
        if ($event) {
            // Only events at or before the captured handoff. A newer handoff or
            // an inbound arriving while transport runs belongs to a later send.
            $q=$pdo->prepare("SELECT w.payload_json,e.id AS reset_id,e.payload_json AS reset_meta
                FROM conversation_events w LEFT JOIN conversation_events e ON e.id=(
                    SELECT MAX(r.id) FROM conversation_events r WHERE r.conversation_id=w.conversation_id
                    AND r.id<w.id AND r.event_type IN ('ai_resumed','bot_started','manager_reassigned',
                        'manager_released','conversation_closed','conversation_reopened'))
                WHERE w.id=? AND w.conversation_id=? AND w.event_type='waiting_manager'");
            $q->execute([$event,$row['conversation_id']]);
            $handoff=$q->fetch(PDO::FETCH_ASSOC);
            if (!$handoff) return [null,[],[],'handoff'];
            $row['handoff']=hash('sha256',json_encode(array_map('strval',$handoff),self::FLAGS));
            $payload=json_decode((string)$handoff['payload_json'],true,32);
            $after=$payload['trip_after_message_id'] ?? 0;
            $when=ConversationRecordClock::read($handoff['payload_json']);
            if (!$when || $when>$sent || !is_int($after) || $after<0 || $after>$anchor) return [null,[],[],'handoff'];
            if ($handoff['reset_id']!==null) {
                $floor=ConversationRecordClock::read($handoff['reset_meta']);
                if (!$floor || $floor>$when) return [null,[],[],'reset'];
            }
        }
        $binary=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? 'BINARY' : 'BLOB';
        $q=$pdo->prepare("SELECT id,channel,sender_type,sender_id,direction,external_message_id,
            SUBSTR(CAST(text AS $binary),1,32769) AS body,SUBSTR(CAST(metadata_json AS $binary),1,65537) AS meta
            FROM messages WHERE conversation_id=? AND id<=? ORDER BY id DESC LIMIT 64");
        $q->execute([$row['conversation_id'],$anchor]);
        $turns=$sources=[];
        $prev=$sent;
        while ($m=$q->fetch(PDO::FETCH_ASSOC)) {
            $id=(int)$m['id'];
            $role=$m['sender_type'];
            $own=$role==='customer' && $m['direction']==='inbound' && trim((string)$row['external_user_id'])!==''
                && $m['sender_id']===$row['external_user_id'] && trim((string)$m['external_message_id'])!=='';
            if (!$sources && ($id!==$anchor || !$own || $m['channel']!==$row['channel'])) return [null,[],[],'peer'];
            $at=ConversationRecordClock::read($m['meta']);
            $fields=json_decode((string)$m['meta'],true,64);
            if (!$at || $at<=$floor || $at>$prev || $m['channel']!==$row['channel'] || !is_array($fields)
                || ($fields['project_key'] ?? 'anytour')!=='anytour' || ($fields['type'] ?? 'message')!=='message'
                || !self::original($fields) || !empty($fields['attachments']) || !is_string($m['body'])
                || strlen($m['body'])>($role==='manager'?32768:4096) || !preg_match('//u',$m['body'])
                || trim($m['body'])==='' || str_starts_with(ltrim($m['body']),'/')) break;
            if (!$own && ($m['direction']!=='outbound'
                || !(($role==='manager' && $m['sender_id']===$row['sender_id'] && trim((string)$m['external_message_id'])!=='')
                    || (in_array($role,['ai','system'],true) && $m['sender_id']===null)))) break;
            $sources[$id]=hash('sha256',json_encode(array_map('strval',$m),self::FLAGS));
            $turns[]=['id'=>$id,'role'=>$role,'at'=>$at,'text'=>$m['body'],'verified'=>true];
            $prev=$at;
        }
        $q->closeCursor();
        return $turns ? [$anchor,array_reverse($turns),$sources,'bound'] : [null,[],[],'input'];
    }
}

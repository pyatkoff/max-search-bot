<?php
declare(strict_types=1);
require_once __DIR__.'/TourOfferCardRenderer.php';

/**
 * Read-only counterpart of the publication, manifest and delivery checks in
 * ManagerPromiseSelectionService. The sender's transaction is never entered.
 * The private fit parser receives only one ordered set of complete options.
 */
final class Manager3PublishedOffers
{
    private const FLAGS=JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR;

    public static function read(PDO $pdo,array $groups): array
    {
        if (!$groups || count($groups)>16 || $pdo->inTransaction()) return [];
        $out=[];
        foreach (array_chunk($groups,4,true) as $page) {
            $publications=self::publications($pdo,$page);
            if (!$publications) continue;
            $cards=self::cards($pdo,array_column($publications,'publication_id'));
            foreach ($publications as $id=>$p) {
                try {
                    $options=self::verified($page[$id],$p,$cards[$p['publication_id']] ?? []);
                    if ($options!==null) $out[$id]=$options;
                } catch (InvalidArgumentException|JsonException $incomplete) {
                    // Invalid native material cannot fall back to text inference.
                }
            }
        }
        return $out;
    }

    private static function publications(PDO $pdo,array $groups): array
    {
        $marks=implode(',',array_fill(0,count($groups),'?'));
        $open=Manager3ReadAccess::openPredicate($pdo);
        $q=$pdo->prepare("SELECT p.publication_id,p.conversation_id,p.draft_hash,p.binding_json,p.selection_json,
                c.channel,c.customer_id,c.customer_channel_id,c.manager_id,c.external_chat_id,cc.external_user_id,
                (SELECT MAX(m.id) FROM messages m WHERE m.conversation_id=c.id) AS latest,
                (SELECT COUNT(*) FROM manager_tour_selection_cards k WHERE k.publication_id=p.publication_id) AS size
            FROM manager_tour_selection_publications p
            JOIN conversations c ON c.id=p.conversation_id
            JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel AND HEX(cc.external_chat_id)=HEX(c.external_chat_id)
            WHERE p.publication_id IN ($marks) AND c.id IN ($marks) AND $open AND c.status='manager'
                AND (c.lead_outcome IS NULL OR c.lead_outcome='open') AND p.draft_version>0
                AND LENGTH(p.binding_json)<=4096 AND LENGTH(p.selection_json)<=2097152
                AND NOT EXISTS (SELECT 1 FROM conversation_events e
                    WHERE e.conversation_id=c.id AND e.event_type='tour_booking_record')");
        $q->execute([...array_column($groups,'publication'),...array_keys($groups)]);
        $out=[];
        while ($p=$q->fetch(PDO::FETCH_ASSOC)) {
            $id=(int)$p['conversation_id'];
            $g=$groups[$id] ?? null;
            if ($g && $g['publication']===$p['publication_id'] && $g['manager']===(int)$p['manager_id']
                && $g['channel']===$p['channel'] && $g['customer']===(int)$p['customer_id']
                && $g['recipient']===(int)$p['customer_channel_id'] && $g['latest']===(int)$p['latest']
                && count($g['cards'])===(int)$p['size']) $out[$id]=$p;
        }
        return $out;
    }

    /** Project only non-secret receipt fields. A duplicate delivery event or
     * native mirror increases the row count and invalidates the entire set. */
    private static function cards(PDO $pdo,array $ids): array
    {
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $idx=$mysql ? ' FORCE INDEX (idx_conversation_events_conversation)' : '';
        $messages=$mysql ? ' FORCE INDEX (idx_messages_conversation)' : '';
        $event="CASE WHEN JSON_VALID(e.payload_json) THEN e.payload_json ELSE '{}' END";
        $receipt="CASE WHEN LENGTH(d.receipt_json)<=2097152 AND JSON_VALID(d.receipt_json) THEN d.receipt_json ELSE '{}' END";
        $mid="JSON_EXTRACT($receipt,'$.native.mid')";
        if ($mysql) $mid="JSON_UNQUOTE($mid)";
        $q=$pdo->prepare("SELECT k.publication_id,k.card_index,k.offer_id,k.callback_data,d.offer_hash,
                a.payload_json AS prepared,e.payload_json AS delivered,m.id AS mid,m.text,m.metadata_json,
                m.external_message_id,m.sender_id,m.channel,
                JSON_EXTRACT($receipt,'$.actor','$.native.mid','$.identity.chat','$.identity.user',
                    '$.image_hashes','$._manager_reply_boundary') AS proof
            FROM manager_tour_selection_cards k
            JOIN manager_tour_selection_deliveries d ON d.offer_id=k.offer_id AND d.state='delivered'
                AND HEX(d.callback_data)=HEX(k.callback_data)
            JOIN manager_tour_selection_publications p ON p.publication_id=k.publication_id AND p.conversation_id=d.conversation_id
            JOIN conversation_events a ON a.id=k.offer_id AND a.conversation_id=d.conversation_id
                AND a.event_type='tour_offer_prepared' AND LENGTH(a.payload_json)<=131072
            JOIN conversation_events e$idx ON e.conversation_id=d.conversation_id AND e.event_type='tour_offer_delivered'
                AND JSON_EXTRACT($event,'$.offer_id')=k.offer_id
            JOIN messages m$messages ON m.conversation_id=d.conversation_id AND HEX(m.external_message_id)=HEX($mid)
            WHERE k.publication_id IN ($marks) AND m.direction='outbound' AND m.sender_type='manager'
                AND LENGTH(m.text)<=32768 AND LENGTH(m.metadata_json)<=8192
            ORDER BY k.publication_id,k.card_index LIMIT 81");
        $q->execute($ids);
        $out=[];
        while ($row=$q->fetch(PDO::FETCH_ASSOC)) $out[$row['publication_id']][]=$row;
        return array_sum(array_map('count',$out))>80 ? [] : $out;
    }

    private static function verified(array $group,array $p,array $rows): ?array
    {
        $binding=['project_key'=>'anytour','channel'=>$p['channel'],'external_chat_id'=>(string)$p['external_chat_id'],
            'external_user_id'=>(string)$p['external_user_id']];
        $selection=json_decode($p['selection_json'],true,64,JSON_THROW_ON_ERROR);
        $offers=$selection['offers'] ?? null;
        if (!$rows || count($rows)!==count($group['cards']) || !is_array($offers) || !array_is_list($offers)
            || count($rows)!==count($offers) || !is_string($selection['title'] ?? null)
            || $p['binding_json']!==json_encode($binding,self::FLAGS)
            || $p['draft_hash']!==hash('sha256',$p['binding_json'].json_encode($selection,self::FLAGS))) return null;
        $options=$seen=[];
        foreach ($rows as $i=>$row) {
            $card=$group['cards'][$i];
            $offer=(int)$row['offer_id'];
            $snapshot=$offers[$i]['snapshot'] ?? null;
            $presentation=$offers[$i]['presentation'] ?? null;
            if ((int)$row['card_index']!==$i || $offer!==$card['offer'] || isset($seen[$offer])
                || !is_array($snapshot) || !is_array($presentation)
                || $row['offer_hash']!==hash('sha256',json_encode(compact('binding','snapshot','presentation'),self::FLAGS))
                || !preg_match('/\Atour_like_'.$offer.'_([a-f0-9]{24})\z/D',$row['callback_data'],$token)
                || $row['channel']!==$p['channel'] || (string)$row['sender_id']!==(string)$group['manager']
                || (int)$row['mid']!==$card['mid'] || $row['metadata_json']!==$card['meta'] || $row['text']!==$card['body']
                || !self::delivered($row,$binding,$group['manager'],$card['boundary'],$offer,$snapshot,$presentation,$token[1])) return null;
            $seen[$offer]=true;
            if ($snapshot['is_demo'] || $snapshot['currency']!=='RUB' || ($snapshot['price_qualifier'] ?? null)==='from'
                || !preg_match('/\A[1-9]\d*(?:\.0{1,2})?\z/D',$snapshot['amount'])) return [];
            $place=$presentation['destination'] ?? '';
            $departure=(new DateTimeImmutable($snapshot['date_from'],new DateTimeZone('Europe/Moscow')))->getTimestamp();
            $options[]=['departure'=>$departure,'nights'=>$snapshot['nights'],'amount'=>(int)$snapshot['amount'],
                'adults'=>$snapshot['adults'],'children'=>count($snapshot['child_ages']),
                'city_key'=>Manager3OfferGap::cityKey($snapshot['departure']),
                'destination'=>Manager3TripFit::destination($place),'resort'=>$place,'hotel'=>$snapshot['hotel'],
                'room'=>$snapshot['room'],'meal'=>$snapshot['meal']];
        }
        return $options;
    }

    private static function delivered(array $row,array $binding,int $actor,?array $boundary,int $id,
        array $snapshot,array $presentation,string $token): bool
    {
        $proof=json_decode((string)$row['proof'],true,16,JSON_THROW_ON_ERROR);
        if (!is_array($proof) || count($proof)!==6) return false;
        [$sender,$mid,$chat,$user,$images,$frontier]=$proof;
        if ($sender!==$actor || !is_string($mid) || !$mid || $row['external_message_id']!==$mid
            || !is_string($chat) || !$chat || $user!==$binding['external_user_id']
            || ($binding['channel']==='telegram' && ($chat!==$user || $chat!==$binding['external_chat_id']))
            || ($boundary['version'] ?? null)!==1 || !is_array($frontier)
            || !is_array($images) || !array_is_list($images) || !is_array($presentation['photos'] ?? null)
            || count($images)!==count($presentation['photos'])) return false;
        // MySQL JSON_EXTRACT may reorder fields inside the boundary object.
        ksort($frontier);
        ksort($boundary);
        if ($frontier!==$boundary) return false;
        foreach ($images as $hash) if (!is_string($hash) || !preg_match('/\A[a-f0-9]{64}\z/D',$hash)) return false;
        $prepared=json_decode($row['prepared'],true,64,JSON_THROW_ON_ERROR);
        $event=json_decode($row['delivered'],true,16,JSON_THROW_ON_ERROR);
        if (($prepared['schema'] ?? null)!==1 || ($prepared['binding'] ?? null)!==$binding
            || ($prepared['snapshot'] ?? null)!==$snapshot || ($prepared['token_hash'] ?? null)!==hash('sha256',$token)
            || $event!==['offer_id'=>$id,'native_mid'=>$mid,'native_chat_id'=>$chat]) return false;
        $rendered=TourOfferCardRenderer::render($snapshot,$presentation,$row['callback_data']);
        return $rendered['snapshot']===$snapshot &&
            $row['text']===htmlspecialchars($rendered['plain_text'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }
}

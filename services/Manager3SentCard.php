<?php
declare(strict_types=1);
require_once __DIR__.'/Manager3OfferGap.php';
require_once __DIR__.'/Manager3ReadAccess.php';
require_once __DIR__.'/ManagerReplyQueueService.php';
require_once __DIR__.'/TourOfferCardRenderer.php';

/** Archive only the single native mirror written by the delivery owner.
 * Manager3PublishedOffers reads fully delivered sets outside a transaction.
 * Here the receipt is still known and other cards can be pending. */
final class Manager3SentCard
{
    private const FLAGS=JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR;
    private const UNKNOWN=['state'=>'unknown','options'=>[]];

    public static function atSend(PDO $pdo,array $row,array $meta): array
    {
        $pub=$meta['tour_selection']??null;
        $offer=$meta['tour_offer_id']??null;
        $boundary=$meta[ManagerReplyQueueService::SEND_BOUNDARY]??null;
        $sent=ConversationRecordClock::read($row['metadata_json']??null);
        if (!is_string($pub) || !preg_match('/\A[a-f0-9]{32}\z/D',$pub) || !is_int($offer) || $offer<1
            || ($meta['project_key']??null)!=='anytour' || count($meta)!==6
            || !is_array($boundary) || count($boundary)!==3 || ($boundary['version']??null)!==1
            || !is_int($boundary['customer_message_id']??null) || $boundary['customer_message_id']<0
            || !is_int($boundary['request_event_id']??null) || $boundary['request_event_id']<0
            || ($row['sender_type']??null)!=='manager' || ($row['direction']??null)!=='outbound'
            || !in_array($row['channel']??null,['telegram','max'],true)
            || (int)($row['id']??0)<1 || (int)($row['conversation_id']??0)<1 || $boundary['customer_message_id']>=(int)$row['id']
            || $sent===null || $sent>time()
            || json_decode($row['metadata_json'],true,32)!==$meta) return self::UNKNOWN;
        try {
            $card=self::receipt($pdo,$row,$pub,$offer,$boundary);
            if (!$card) return self::UNKNOWN;
            return self::project($card,$meta,$boundary,$offer);
        } catch (PDOException|InvalidArgumentException|JsonException $invalid) {
            return self::UNKNOWN;
        }
    }

    /** Project only the proof used by the native reader, never the transport identity or message. */
    private static function receipt(PDO $pdo,array $row,string $pub,int $offer,array $boundary): ?array
    {
        $open=Manager3ReadAccess::openPredicate($pdo);
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $human=ManagerReplyQueueService::humanSql('h',$mysql);
        $receipt="CASE WHEN LENGTH(d.receipt_json)<=2097152 AND JSON_VALID(d.receipt_json) THEN d.receipt_json ELSE '{}' END";
        $event="CASE WHEN JSON_VALID(e.payload_json) THEN e.payload_json ELSE '{}' END";
        $q=$pdo->prepare("SELECT m.id,m.conversation_id,m.channel,m.sender_id,m.external_message_id,m.text,m.metadata_json,
                c.external_chat_id,cc.external_user_id,c.customer_id,c.customer_channel_id,c.manager_id,p.draft_hash,p.binding_json,p.selection_json,
                k.card_index,k.callback_data,d.offer_hash,d.state,a.payload_json AS prepared,e.payload_json AS delivered,
                JSON_EXTRACT($receipt,'$.actor','$.native.mid','$.identity.chat','$.identity.user',
                    '$.image_hashes','$._manager_reply_boundary') AS proof,
                JSON_EXTRACT($receipt,'$.native.rejected') AS rejected
            FROM messages m
            JOIN conversations c ON c.id=m.conversation_id AND c.channel=m.channel
            JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel AND HEX(cc.external_chat_id)=HEX(c.external_chat_id)
            JOIN manager_tour_selection_publications p ON p.publication_id=? AND p.conversation_id=c.id AND p.draft_version>0
                AND LENGTH(p.binding_json)<=4096 AND LENGTH(p.selection_json)<=2097152
            JOIN manager_tour_selection_cards k ON k.publication_id=p.publication_id AND k.offer_id=?
            JOIN manager_tour_selection_deliveries d ON d.offer_id=k.offer_id AND d.conversation_id=c.id
                AND d.state IN ('known','delivered') AND HEX(d.callback_data)=HEX(k.callback_data)
            JOIN conversation_events a ON a.id=k.offer_id AND a.conversation_id=c.id AND a.event_type='tour_offer_prepared'
                AND a.actor_type='system' AND LENGTH(a.payload_json)<=131072
            JOIN conversation_events e ON e.conversation_id=c.id AND e.event_type='tour_offer_delivered'
                AND e.actor_type='system' AND e.id>a.id AND JSON_EXTRACT($event,'$.offer_id')=k.offer_id
            WHERE m.id=? AND c.id=? AND $open AND c.status='manager' AND (c.lead_outcome IS NULL OR c.lead_outcome='open')
                AND m.direction='outbound' AND m.sender_type='manager' AND LENGTH(m.text)<=32768 AND LENGTH(m.metadata_json)<=8192
                AND (CAST(? AS SIGNED)=0 OR EXISTS (SELECT 1 FROM messages h WHERE h.id=? AND h.conversation_id=c.id
                    AND h.channel=c.channel AND HEX(h.sender_id)=HEX(cc.external_user_id) AND $human))
                AND (CAST(? AS SIGNED)=0 OR EXISTS (SELECT 1 FROM conversation_events w WHERE w.id=? AND w.conversation_id=c.id
                    AND w.event_type='waiting_manager' AND w.id<e.id))
                AND NOT EXISTS (SELECT 1 FROM conversation_events b WHERE b.conversation_id=c.id AND b.event_type='tour_booking_record')
                AND NOT EXISTS (SELECT 1 FROM messages x WHERE x.conversation_id=c.id AND x.id<>m.id
                    AND HEX(x.external_message_id)=HEX(m.external_message_id))
            LIMIT 2");
        $cid=$boundary['customer_message_id'];
        $eid=$boundary['request_event_id'];
        $q->execute([$pub,$offer,$row['id'],$row['conversation_id'],$cid,$cid,$eid,$eid]);
        $proof=$q->fetch(PDO::FETCH_ASSOC);
        if (!$proof || $q->fetch(PDO::FETCH_ASSOC) || ($proof['state']==='known' && !$pdo->inTransaction())
            || !in_array($proof['rejected'],[null,0,'false'],true)
            || (string)$proof['manager_id']!==(string)$proof['sender_id']) return null;
        foreach (['id','conversation_id','sender_id','channel','external_message_id','text','metadata_json',
            'external_user_id','external_chat_id'] as $name) {
            if (!isset($row[$name],$proof[$name]) || (string)$row[$name]!==(string)$proof[$name]) return null;
        }
        foreach (['customer_id','customer_channel_id'] as $name) {
            if (array_key_exists($name,$row) && (string)$row[$name]!==(string)$proof[$name]) return null;
        }
        return $proof;
    }

    private static function project(array $card,array $meta,array $boundary,int $offer): array
    {
        $binding=['project_key'=>'anytour','channel'=>$card['channel'],'external_chat_id'=>(string)$card['external_chat_id'],
            'external_user_id'=>(string)$card['external_user_id']];
        $proof=json_decode((string)$card['proof'],true,16,JSON_THROW_ON_ERROR);
        if (!is_array($proof) || count($proof)!==6) return self::UNKNOWN;
        [$actor,$mid,$chat,$user,$images,$frontier]=$proof;
        if ($actor!==(int)$card['manager_id'] || !is_string($mid) || !$mid || $mid!==$card['external_message_id']
            || !is_string($chat) || !$chat || !$user || $user!==$binding['external_user_id']
            || ($card['channel']==='telegram' && ($chat!==$user || $chat!==$binding['external_chat_id']))
            || !is_array($frontier) || !is_array($images) || !array_is_list($images)) return self::UNKNOWN;
        ksort($frontier);
        ksort($boundary);
        if ($frontier!==$boundary) return self::UNKNOWN;
        foreach ($images as $hash) if (!is_string($hash) || !preg_match('/\A[a-f0-9]{64}\z/D',$hash)) return self::UNKNOWN;
        $index=(int)$card['card_index'];
        $selection=json_decode($card['selection_json'],true,64,JSON_THROW_ON_ERROR);
        $snapshot=$selection['offers'][$index]['snapshot']??null;
        $presentation=$selection['offers'][$index]['presentation']??null;
        if (!is_array($snapshot) || !is_array($presentation) || !is_array($presentation['photos']??null)
            || count($images)!==count($presentation['photos']) || !array_is_list($selection['offers']) || count($selection['offers'])>20
            || !is_string($selection['title']??null) || $card['binding_json']!==json_encode($binding,self::FLAGS)
            || $card['draft_hash']!==hash('sha256',$card['binding_json'].json_encode($selection,self::FLAGS))
            || $card['offer_hash']!==hash('sha256',json_encode(compact('binding','snapshot','presentation'),self::FLAGS))
            || !preg_match('/\Atour_like_'.$offer.'_([a-f0-9]{24})\z/D',$card['callback_data'],$token)) return self::UNKNOWN;
        $prepared=json_decode($card['prepared'],true,64,JSON_THROW_ON_ERROR);
        $delivered=json_decode($card['delivered'],true,16,JSON_THROW_ON_ERROR);
        if (($prepared['schema']??null)!==1 || ($prepared['binding']??null)!==$binding || ($prepared['snapshot']??null)!==$snapshot
            || ($prepared['token_hash']??null)!==hash('sha256',$token[1])
            || $delivered!==['offer_id'=>$offer,'native_mid'=>$mid,'native_chat_id'=>$chat]) return self::UNKNOWN;
        $attachments=[];
        foreach ([0,1,2] as $i) {
            $url='tour-selection-photo.php?'.http_build_query(['conversation_id'=>(int)$card['conversation_id'],
                'publication_id'=>$meta['tour_selection'],'card'=>$index,'photo'=>$i]);
            $attachments[]=['type'=>'image','name'=>'Фото отеля','url'=>$url];
        }
        $rendered=TourOfferCardRenderer::render($snapshot,$presentation,$card['callback_data']);
        if (($meta['attachments']??null)!==$attachments || $rendered['snapshot']!==$snapshot || $snapshot['is_demo']
            || $card['text']!==htmlspecialchars($rendered['plain_text'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')) return self::UNKNOWN;
        $place=$rendered['presentation']['destination'];
        $country=Manager3TripFit::destination($place);
        $option=['departure'=>(new DateTimeImmutable($snapshot['date_from'],new DateTimeZone('Europe/Moscow')))->getTimestamp(),
            'nights'=>$snapshot['nights'],'adults'=>$snapshot['adults'],'children'=>count($snapshot['child_ages']),
            'city_key'=>Manager3OfferGap::cityKey($snapshot['departure']),'destination'=>$country,
            'quoted_resort'=>$country===null ? null : Manager3TripFit::resort($place,$country)];
        if ($snapshot['currency']==='RUB' && preg_match('/\A[1-9]\d*(?:\.0{1,2})?\z/D',$snapshot['amount'])
            && (int)$snapshot['amount']>=10000 && (int)$snapshot['amount']<=10000000) {
            $total=isset($option['city_key'],$option['destination']) && $snapshot['price_basis']==='party'
                && ($snapshot['price_qualifier']??'fixed')==='fixed';
            $option[$total?'amount':'display_rub']=(int)$snapshot['amount'];
        }
        return ['state'=>isset($option['amount'])?'parsed':'incomplete',
            'options'=>[array_filter($option,static fn($value)=>$value!==null)]];
    }
}

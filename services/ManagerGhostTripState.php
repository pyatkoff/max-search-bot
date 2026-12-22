<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerReplyQueueService.php';

/** Generation-only hints for a freshly authorized AnyTour Ghost packet. */
final class ManagerGhostTripState
{
    private const STAGES=['new','working','clarifying','selecting','offer_sent','waiting_customer','follow_up','booking','won','lost'];
    private const INSTRUCTIONS=<<<'PROMPT'


ghost_trip_state — ориентиры по диалогу. crm_stage — этап CRM, priced_draft_variants — позиции с суммой в рабочем черновике. Они не доказывают отправку или связь с текущим запросом. sent_card_message_ids — ранее отправленные карточки, sent_link_message_ids — только ссылки. Пустой список означает отсутствие подтверждения в этом окне.
Сначала сверь поездку и последние изменения условий. Не переноси старый расчёт на новый запрос. Если по этой поездке уже идёт подбор или есть расчёт, ответь по существу конкретного варианта или поправки. Не начинай сбор параметров заново, не переспрашивай известные даты и бюджет. Уточняй лишь то, без чего нельзя ответить. Не подтверждай текущую цену и наличие, не упоминай внутренние поля.
Если просят ссылки на предложенные отели, сначала ответь про ссылки. Без проверенных адресов подскажи, как найти отели по полному названию и курорту. Не выдумывай ссылки и не обещай отправку. Одного сравнения дат недостаточно.
При смене страны сохрани известный возраст того же ребёнка и город клиента. Предложенный город требует согласия. Ограничения рейсов по старому направлению не переноси.
Поправка «на 5-х» меняет число туристов. Сохрани ночи и месяц, уточни только неизвестный состав группы. Не предлагай трактовку в ночах. Если возраст ребёнка уже назван, уточняй его лишь при смене состава или риске изменения возраста к поездке.
При запросе цены сначала сравни новый период с числом ночей из анкеты, в том числе через Новый год. Если они расходятся, первый вопрос только о датах всей поездки или вылете в эти дни на прежнее число ночей. Если клиент уже уточнил смысл, не переспрашивай. Перечень проверок без полезного шага не подходит.
Проверка цены или подбор сами по себе не повод для пустого draft. При смене условий отрази новое условие и уточни существенную неоднозначность или объясни, как изменится расчёт. Если турист готов бронировать, объясни следующий шаг по выбранному варианту. Не обещай бронь и не запрашивай документы. Если ответить безопасно нельзя или контакт не нужен, оставь draft=null.
PROMPT;

    public static function enrich(PDO $pdo,array $packet,int $input): array
    {
        try {
            $context=$packet['context'];
            $cid=$context['conversation_id'];
            $messages=array_column($context['messages'],null,'id');
            if(($messages[$input]['sender_type']??null)!=='customer'||count($messages)>ManagerAiDraftService::MAX_MESSAGES)return $packet;
            $profile=$context['request_profile']??null;
            $boundary=(int)($profile['boundary_message_id']??0);
            $entry=0;
            foreach($messages as $id=>$row){
                if($id<=$input&&$row['sender_type']==='customer'&&(($row['event_type']??'unknown')!=='message'
                    ||preg_match('~^\s*/start(?:\s|@|$)~i',$row['text'])))$entry=$id;
            }
            $start=max($boundary,$entry);
            $ids=[$input];
            foreach($messages as $id=>$row){
                if($id>$start&&$id<$input&&$row['sender_type']==='manager')$ids[]=$id;
            }
            // Never inspect a message outside the provider's retained window.
            $slots=implode(',',array_fill(0,count($ids),'?'));
            $q=$pdo->prepare("SELECT c.lead_stage_key,m.id,m.external_message_id,
                CASE WHEN m.sender_type='manager' AND LENGTH(m.metadata_json)<=16384 AND m.metadata_json LIKE '%tour_selection%' THEN m.metadata_json END AS card
                FROM conversations c JOIN messages m ON m.conversation_id=c.id AND m.channel=c.channel
                WHERE c.id=? AND c.is_test=0 AND c.project_key='anytour' AND m.id IN ($slots)
                AND (c.status IN ('manager','waiting_manager') OR (c.status='ai' AND c.manager_id IS NULL))
                AND ((m.id=? AND m.direction='inbound' AND m.sender_type='customer')
                     OR (m.id<? AND m.direction='outbound' AND m.sender_type='manager'))");
            $q->execute([$cid,...$ids,$input,$input]);
            $rows=array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'id');
            if(!isset($rows[$input]))return $packet;
            $stage=$rows[$input]['lead_stage_key'];
            unset($rows[$input]);
            $usableProfile=!$profile||in_array($profile['status'],['fresh','needs_review'],true);
            if(!$usableProfile)$rows=[];
            $links=[];
            foreach($context['selection_snapshots']??[] as $snapshot){
                if($snapshot['source']!=='qui_quo_public_selection')continue;
                foreach($snapshot['source_messages'] as $source){
                    $id=$source['message_id'];
                    if($source['sender_type']==='manager'&&isset($rows[$id]))$links[$id]=$id;
                }
            }
            $trusted=$entry<=$boundary&&$usableProfile;
            $context['ghost_trip_state']=[
                'crm_stage'=>in_array($stage,self::STAGES,true)?$stage:'unknown',
                'boundary_message_id'=>$start?:null,
                'priced_draft_variants'=>$trusted?self::pricedVariants($context['working_selection']??null,$profile):[],
                'sent_card_message_ids'=>self::cards($pdo,$cid,$rows,$start,$trusted?($profile['trip_id']??''):''),
                'sent_link_message_ids'=>array_values($links),
                'current_price_verified'=>false,
            ];
            $instructions=$packet['instructions'].ManagerDraftClient::AUTOMATIC_IMMEDIATE_RULES.self::INSTRUCTIONS;
            $body=ManagerDraftClient::automaticBody($instructions,$context,[],true);
            if(strlen(json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))<=ManagerDraftClient::MAX_REQUEST_BYTES){
                $packet['context']=$context;
                $packet['instructions']=$instructions;
            }
        }catch(Throwable $ignored){/* Optional evidence cannot interrupt preparation. */}
        return $packet;
    }

    private static function pricedVariants(?array $working,?array $profile): array
    {
        if(($working['status']??null)!=='available')return [];
        // Both saves use UTC. A draft has no trip key, so never promote it to a confirmed quote.
        if($profile&&$working['saved_at']<=str_replace(' ','T',$profile['saved_at']).'Z')return [];
        $priced=[];
        foreach($working['offers'] as $offer)if($offer['amount']!=='')$priced[]=$offer['variant'];
        return $priced;
    }

    /** A publication may be prepared without delivery or explicitly bound to another request. */
    private static function cards(PDO $pdo,int $cid,array $rows,int $start,string $trip): array
    {
        $candidates=[];
        foreach($rows as $id=>$row){
            if(!is_string($row['card']))continue;
            $meta=json_decode($row['card'],true,16);
            $offer=$meta['tour_offer_id']??null;
            $publication=$meta['tour_selection']??null;
            if(!is_int($offer)||$offer<=0||!is_string($publication)||!preg_match('/\A[a-f0-9]{32}\z/D',$publication)
                ||($meta['project_key']??null)!=='anytour'||empty($row['external_message_id']))continue;
            $frontier=$meta[ManagerReplyQueueService::SEND_BOUNDARY]??[];
            if($start>0&&(($frontier['version']??0)!==1||!is_int($frontier['customer_message_id']??null)
                ||$frontier['customer_message_id']<$start||$frontier['customer_message_id']>=$id))continue;
            $candidates[$publication][$offer]=[$id,$row['external_message_id']];
        }
        if(!$candidates)return [];
        try {
            $slots=implode(',',array_fill(0,count($candidates),'?'));
            $q=$pdo->prepare("SELECT c.channel,c.external_chat_id,cc.external_user_id,p.publication_id,k.offer_id,
                CASE WHEN LENGTH(p.binding_json)<=4096 THEN p.binding_json END AS binding_json,
                JSON_EXTRACT(CASE WHEN LENGTH(d.receipt_json)<=65536 AND JSON_VALID(d.receipt_json)
                    THEN d.receipt_json ELSE '{}' END,'$.native.mid','$.identity.chat','$.identity.user') AS native_ids
                FROM manager_tour_selection_publications p JOIN conversations c ON c.id=p.conversation_id
                JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                    AND cc.project_key=c.project_key AND cc.channel=c.channel AND cc.external_chat_id=c.external_chat_id
                JOIN manager_tour_selection_cards k ON k.publication_id=p.publication_id
                JOIN manager_tour_selection_deliveries d ON d.offer_id=k.offer_id AND d.conversation_id=c.id
                WHERE c.id=? AND c.project_key='anytour' AND p.publication_id IN ($slots) AND d.state='delivered'
                AND NOT EXISTS (SELECT 1 FROM manager_promise_selection_intents i WHERE i.conversation_id=c.id
                    AND i.publication_id=p.publication_id AND i.state IN ('armed','completed') AND i.trip_id<>?)
                LIMIT 120");
            $q->execute([$cid,...array_keys($candidates),$trip]);
            $sent=[];
            while($row=$q->fetch(PDO::FETCH_ASSOC)){
                $candidate=$candidates[$row['publication_id']][$row['offer_id']]??null;
                if(!$candidate)continue;
                $binding=json_decode((string)$row['binding_json'],true,16);
                $native=json_decode((string)$row['native_ids'],true,16);
                if(($binding['project_key']??null)==='anytour'&&($binding['channel']??null)===$row['channel']
                    &&($binding['external_chat_id']??null)===$row['external_chat_id']&&($binding['external_user_id']??null)===$row['external_user_id']
                    &&$native===[$candidate[1],$row['external_chat_id'],$row['external_user_id']])$sent[]=$candidate[0];
            }
            sort($sent,SORT_NUMERIC);
            return $sent;
        }catch(Throwable $ignored){return [];}
    }
}

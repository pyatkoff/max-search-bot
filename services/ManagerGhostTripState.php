<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerReplyQueueService.php';
require_once __DIR__.'/ManagerGhostQuickReply.php';
require_once __DIR__.'/NativeReviewEvidence.php';
require_once __DIR__.'/DateParser.php';
require_once __DIR__.'/DateValueContract.php';

/** Generation-only hints for a freshly authorized AnyTour Ghost packet. */
final class ManagerGhostTripState
{
    private const STAGES=['new','working','clarifying','selecting','offer_sent','waiting_customer','follow_up','booking','won','lost'];
    private const INSTRUCTIONS=<<<'PROMPT'


ghost_trip_state — ориентиры по диалогу. crm_stage — этап CRM, priced_draft_variants — позиции с суммой в рабочем черновике. Они не доказывают отправку или связь с текущим запросом. sent_card_message_ids — ранее отправленные карточки, sent_link_message_ids — только ссылки. Даже при crm_stage=new и пустых списках учитывай текстовые предложения менеджера по этой поездке.
Сначала сверь поездку и последние изменения условий. Не переноси старый расчёт на новый запрос. Если по этой поездке уже идёт подбор или есть расчёт, ответь по существу конкретного варианта или поправки. Не начинай сбор параметров заново, не переспрашивай известные даты и бюджет. Уточняй лишь то, без чего нельзя ответить. Не подтверждай текущую цену и наличие, не упоминай внутренние поля.
Если просят ссылки на предложенные отели, сначала ответь про ссылки. Без проверенных адресов подскажи, как найти отели по полному названию и курорту. Не выдумывай ссылки и не обещай отправку. Одного сравнения дат недостаточно.
При смене страны сохрани известный возраст того же ребёнка и город клиента. Предложенный город требует согласия. Ограничения рейсов по старому направлению не переноси.
Поправка «на 5-х» меняет число туристов. Сохрани ночи и месяц, уточни только неизвестный состав группы. Не предлагай трактовку в ночах. Если возраст ребёнка уже назван, уточняй его лишь при смене состава или риске изменения возраста к поездке.
При запросе цены сначала сравни новый период с числом ночей из анкеты этой же поездки, в том числе через Новый год. Если они расходятся, первый вопрос только о датах всей поездки или вылете в эти дни на прежнее число ночей. Если клиент уже уточнил смысл, не переспрашивай. Перечень проверок без полезного шага не подходит.
Ночи из прошлого поиска и питание из поста о другой поездке переноси только по явной просьбе туриста. click показывает нажатие кнопки. Если после выбора страны бот перешёл к составу и турист ответил, учитывай эту страну до поправки. Само нажатие не доказывает применение.
Проверка цены или подбор сами по себе не повод для пустого draft. При смене условий отрази новое условие и уточни существенную неоднозначность или объясни, как изменится расчёт. Если турист готов бронировать, объясни следующий шаг по выбранному варианту. Не обещай бронь и не запрашивай документы. Если ответить безопасно нельзя или контакт не нужен, оставь draft=null.
PROMPT;

    private const TURN_RULES=<<<'PROMPT'


customer_turn — реплики туриста от from до текущей. Читай их вместе, учитывай более ранние открытые вопросы по тому же запросу. Дополнение о датах или составе само по себе не отменяет вопрос о цене. При after_manager учти предыдущую реплику менеджера. Если указан только from, не переноси прежнее предложение и условия через служебную запись, пока турист сам явно к ним не вернётся. Соседство не доказывает связь или согласие. При first_manager_reply коротко поздоровайся вместе с содержательным ответом. В продолжении повторяй приветствие лишь в ответ на новое приветствие туриста. Не выдумывай имя. Запрет контакта важнее. Одно приветствие не повод для draft.
Сначала прямо ответь на вопросы туриста. Если спросили, на кого была указана сумма, назови только подтверждённый состав именно того предложения. Если по доступным данным состав неясен, нужна сверка исходного предложения. Не угадывай по новой заявке или непрочитанному фото. Отделяй прежнюю сумму от нового расчёта на всех с доплатами. Короткое «да» не подтверждает цену или бронь.
Когда не хватает одного условия, задай один решающий вопрос без пересказа анкеты. Не добавляй вопросы ради продолжения разговора. Внутренний список проверок и преждевременные инструкции по брони опусти. Сохрани важные ограничения. По подтверждённым характеристикам вариантов покажи, чем они отвечают приоритету туриста и в чём компромисс. Это не доказывает текущую цену и наличие. Без данных не имитируй подборку.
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
            self::scopeSources($context,$input);
            $instructions=$packet['instructions'].ManagerDraftClient::AUTOMATIC_IMMEDIATE_RULES.self::INSTRUCTIONS;
            $turn=$usableProfile?self::customerTurn($context,$rows,$start,$input):null;
            if($turn!==null){
                $context['ghost_trip_state']['customer_turn']=$turn;
                $focused=$instructions.self::TURN_RULES;
                if(self::fits($focused,$context)){
                    $packet['context']=$context;
                    $packet['instructions']=$focused;
                    return $packet;
                }
                // Keep the original trip evidence when only the optional turn exceeds the budget.
                unset($context['ghost_trip_state']['customer_turn']);
            }
            if(self::fits($instructions,$context)){
                $packet['context']=$context;
                $packet['instructions']=$instructions;
            }
        }catch(Throwable $ignored){/* Optional evidence cannot interrupt preparation. */}
        return $packet;
    }

    private static function fits(string $instructions,array $context): bool
    {
        $body=ManagerDraftClient::automaticBody($instructions,$context,[],true);
        return strlen(json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))<=ManagerDraftClient::MAX_REQUEST_BYTES;
    }

    /** Point into the existing, authorized history. Adjacency alone never proves consent. */
    private static function customerTurn(array $context,array $managers,int $start,int $input): ?array
    {
        $messages=$context['messages'];
        $i=count($messages)-1;
        if(($context['as_of_message_id']??null)!==$input||$messages[$i]['id']!==$input||$start>=$input)return null;
        for(;$i>=0;--$i){
            $row=$messages[$i];
            if($row['id']<=$start||$row['sender_type']!=='customer')break;
            if(!empty($row['text_truncated']))return null;
        }
        $from=$messages[$i+1]['id'];
        if($i>=0&&isset($managers[$messages[$i]['id']]))return ['from'=>$from,'after_manager'=>$messages[$i]['id']];
        // A system notice separates the speakers. Only mark the customer's own
        // messages, never link consent or a reply across the notice.
        if($i>0&&$messages[$i]['sender_type']==='system'&&$messages[$i]['event_type']==='message'
            &&isset($managers[$messages[$i-1]['id']]))return ['from'=>$from];
        if($context['history_incomplete']===false&&!in_array('manager',array_column($messages,'sender_type'),true)){
            return ['from'=>$from,'first_manager_reply'=>true];
        }
        return null;
    }

    /** Label the evidence in place. A click is recorded before the controller accepts or rejects it. */
    private static function scopeSources(array &$context,int $input): void
    {
        $post=$context['origin_posts']['current']??null;
        [$advert,$months]=($context['origin_posts']['status']??null)==='available'&&is_array($post)
            &&empty($post['unavailable'])&&empty($post['text_truncated'])
            ?self::mentions(($post['title']??'').' '.($post['text']??'')):[null,[]];
        $country=$month=$nights=$request=null;
        foreach($context['messages'] as $i=>$row){
            if($row['id']>$input||$row['sender_type']!=='customer'||!empty($row['text_truncated']))continue;
            $text=$row['text'];
            $type=$row['event_type']??'message';
            if($type==='callback'&&preg_match('~\AНажата кнопка: ([a-z0-9_.]+)\z~u',$text,$m)){
                $click=NativeReviewEvidence::click($m[1]);
                if(($click['action']??null)==='pick_country'){
                    $context['messages'][$i]['click']=$click;
                    $country=ManagerGhostQuickReply::flightDestination(mb_strtolower($click['country'],'UTF-8'));
                    $month=$nights=$request=null;
                }elseif(preg_match('~\Anights_\d{1,2}(?:_\d{1,2})?\z~',$m[1])){
                    $nights=$i;
                }elseif(($date=DateValueContract::fromCallbackPayload($m[1]))!==null){
                    $month=(int)substr($date,3,2);
                }elseif(in_array($m[1],['restart','start_search','edit_country','pick_country_other'],true)){
                    $country=$month=$nights=$request=null;
                }
                continue;
            }
            if($type!=='message'||preg_match('~^\s*/start(?:\s|@|$)~i',$text)){
                $country=$month=$nights=$request=null;
                continue;
            }
            if((!$advert&&$nights===null)||!empty($row['media_unread']))continue;
            // A later reference can explicitly re-use earlier conditions even after a route change.
            if(preg_match('~\b(?:же|прежн\pL*|как (?:в|раньше|прежде)|сохран\pL*|остав\pL*|без изменени\pL*|вместо)\b~iu',$text)){
                $request=null;
                continue;
            }
            if(preg_match('~\bне\b~iu',$text))continue;
            [$route,$period]=self::mentions($text);
            if(!$route||!$period)continue;
            // Only compare with facts available before that specific request.
            $earlierNights=$country&&$route!==$country&&$month&&!isset($period[$month])?$nights:null;
            $otherPost=$advert&&$route!==$advert&&$months&&!array_intersect_key($months,$period);
            $request=[$row['id'],$earlierNights,$otherPost];
        }
        if(!$request)return;
        [$id,$earlierNights,$otherPost]=$request;
        if($earlierNights!==null)$context['messages'][$earlierNights]['requires_explicit_reuse_for_message_id']=$id;
        if($otherPost){
            $context['origin_posts']['current']['requires_explicit_reuse_for_message_id']=$id;
            unset($context['hotel_request_intent']);
        }
    }

    /** Compare a single named destination and non-overlapping months without inventing a year. */
    private static function mentions(string $text): array
    {
        $routes=$months=[];
        preg_match_all('~\b[а-яё]{3,}\b~u',mb_strtolower($text,'UTF-8'),$tokens);
        $words=array_unique($tokens[0]);
        foreach($words as $word){
            if($route=ManagerGhostQuickReply::flightDestination($word))$routes[$route]=true;
        }
        if(count($routes)!==1)return [null,[]];
        foreach($words as $word){
            if($month=DateParser::detectMonth($word)['month']??null)$months[$month]=true;
        }
        preg_match_all('~\b([0-3]?\d)\.(\d{2})(?:\.(?:20)?\d{2})?\b~u',$text,$dates,PREG_SET_ORDER);
        foreach($dates as $date)if(checkdate((int)$date[2],(int)$date[1],2000))$months[(int)$date[2]]=true;
        return [array_key_first($routes),$months];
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

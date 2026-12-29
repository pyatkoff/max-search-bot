<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerAiDraftProposal.php';
require_once __DIR__.'/ManagerRequestService.php';
require_once __DIR__.'/BudgetParser.php';
require_once __DIR__.'/MealParser.php';
require_once __DIR__.'/ManagerGhostOfferChange.php';
require_once __DIR__.'/TravelNames.php';

/** Pure, optional local draft. The worker owns preflight, ACL, freshness and the single durable completion. */
final class ManagerGhostQuickReply
{
    private const MONTHS='января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря';
    private const MEALS=[
        'bb'=>'BB — завтрак',
        'hb'=>'HB — полупансион, два приёма пищи в день',
        'fb'=>'FB — полный пансион, завтрак, обед и ужин',
        'ai'=>'AI — «всё включено»',
    ];

    /** A null action is the deadline path. Never override an explicit no-contact or another model decision. */
    public static function proposal(array $context,int $inputId,?string $action=null,int $imageCount=0): ?array
    {
        return self::candidate($context,$inputId,$action,$imageCount)['proposal']??null;
    }

    /** A verified turn can still support advice independent of the missing company or offer facts. */
    public static function afterEmptyCheck(array $context,int $inputId,bool $safetyOnly=false,int $imageCount=0,
        bool $allowChildQuestion=false): ?array
    {
        $rows=$context['messages'];
        $last=array_pop($rows);
        if(($last['id']??null)!==$inputId||$context['as_of_message_id']!==$inputId
            ||$last['sender_type']!=='customer'||($last['event_type']??'message')!=='message'
            ||!empty($last['text_truncated'])||!empty($last['media_unread'])||strlen($last['text'])>512)return null;
        $text=self::normalize($last['text']);
        $previous=end($rows);
        $ids=[$inputId];
        $draft=null;
        $check=null;
        $action='check_offer';
        // Never follow, repeat or authenticate a link. A short "is this you?"
        // must immediately follow the customer's own masked contact.
        $question=str_contains($last['text'],'?');
        $link=$question&&($previous['sender_type']??null)==='customer'&&($previous['event_type']??'message')==='message'
            &&empty($previous['text_truncated'])&&empty($previous['media_unread'])
            &&preg_match('/\A(?:(?:контакт|менеджер|аккаунт|профиль)[:\s]+)?\[ссылка не прочитана\]\z/iuD',trim($previous['text']))
            &&preg_match('/\Aэто (?:же |точно |действительно )?(?:вы|ваш (?:менеджер|аккаунт|контакт))\z/uD',rtrim($text,'?!) '));
        $identity=$question&&preg_match('/\A(?:(?:как (?:мне |нам )?(?:убедиться|проверить|узнать)'
            .'|какие (?:есть )?(?:гарантии|доказательства)'
            .'|(?:а )?(?:у вас )?есть (?:какие[ -]*то )?(?:гарантии или )?(?:подтверждающие )?документы)'
            .'[?,. ]+что )?вы (?:точно )?не мошенники\z/uD',$text);
        if($link||$identity){
            if($link)$ids=[$previous['id'],$inputId];
            $draft=$link?'По одной ссылке я не могу подтвердить, что это наш аккаунт. '
                :(str_contains($text,'документы')?'Какие документы можно предоставить для проверки, нужно уточнить. ':'');
            $draft.='До отправки документов или оплаты сверьте контакт через официальный канал агентства, который вы нашли самостоятельно. Сравните данные получателя платежа с реквизитами в договоре. При расхождениях ничего не отправляйте и не оплачивайте.';
            $check='Проверить принадлежность контакта и доступные подтверждающие документы.';
        }elseif(!$safetyOnly&&in_array($text,['цена','цены','стоимость'],true)){
            $post=self::currentPost($context,$imageCount);
            if(!$post)return null;
            require_once __DIR__.'/ManagerGhostIntakeAdvice.php';
            $quote=ManagerGhostIntakeAdvice::newQuote($context,$inputId,$post);
            if(!$quote)return null;
            [$draft,$ids]=$quote;
            $check='Сверить даты, перелёт и итоговую стоимость на выбранное число ночей.';
        }elseif((!$safetyOnly||$allowChildQuestion)&&self::missingChildren($context,$rows,trim($last['text']))){
            if($safetyOnly)$action='clarify';
            $ids=[$previous['id'],$inputId];
            $draft='С вами поедут дети? Если да, сколько лет будет каждому на дату поездки?';
            $check='Сверить полный состав перед расчётом.';
        }
        if($draft===null)return null;
        $proposal=['ok'=>true,'should_draft'=>true,'draft'=>$draft,'next_action'=>$action,
            'reason'=>'Дополнительная подсказка без подтверждения непроверенных сведений.','checks'=>[$check],
            'evidence_message_ids'=>$ids,'history_incomplete'=>$context['history_incomplete'],'manager_promises'=>[]];
        return ManagerAiDraftProposal::valid($proposal,array_fill_keys(array_column($context['messages'],'id'),true))?$proposal:null;
    }

    /** Only the first bot intake. Never interpret a standalone party of two as an open question. */
    private static function missingChildren(array $context,array $rows,string $text): bool
    {
        if(!preg_match('/\A(?:[12]|один|двое|два)(?: взросл(?:ый|ых))?[.!]?\z/iuD',$text)
            ||$context['history_incomplete']||$context['media_unread']||$context['selections_link_unread']
            ||($context['ghost_trip_state']['crm_stage']??null)!=='new'||!empty($context['request_profile'])
            ||!empty($context['working_selection'])||!empty($context['selection_snapshots']))return false;
        require_once __DIR__.'/MissingFieldQuestionService.php';
        $ask=array_pop($rows);
        if(($ask['sender_type']??null)!=='ai'||($ask['event_type']??'message')!=='message'
            ||$ask['text']!==MissingFieldQuestionService::question('adults'))return false;
        $cities=array_column($context['travel_reference']['departures']??[],'departure');
        foreach($rows as $i=>$row){
            if($row['sender_type']==='ai'){
                if(in_array($row['text'],[$ask['text'],MissingFieldQuestionService::question('children'),
                    MissingFieldQuestionService::question('child_ages')],true))return false;
                continue;
            }
            if($row['sender_type']!=='customer')return false;
            if(($row['event_type']??'message')==='callback'){
                if(!preg_match('/\AНажата кнопка «(?:В этот отель|Даты поездки|Любой вылет)»/u',$row['text']))return false;
                continue;
            }
            // Free-form history may already specify the party or a refusal.
            $value=trim($row['text']);
            if($i===0&&($row['event_type']??'message')==='message'
                &&preg_match('~\A/start(?:@[A-Za-z0-9_]+)?\s+p_[A-Za-z0-9_-]{1,62}\z~D',$value))continue;
            if(($row['event_type']??'message')!=='message'||(!in_array($value,$cities,true)
                &&!preg_match('/\A\d{1,2}\.\d{1,2}(?:[. ]\d{2,4})?(?: г(?:ода)?\.?)?(?:,? \d{1,2} ноч(?:ь|и|ей))?\z/uD',$value)))return false;
        }
        return true;
    }

    /** Keep the delivery decision outside the validated and persisted proposal. */
    public static function candidate(array $context,int $inputId,?string $action=null,int $imageCount=0): ?array
    {
        if($action!==null&&!in_array($action,['prepare_selection','check_offer'],true))return null;
        if($inputId<1||($context['history_incomplete']??null)!==false
            ||!is_array($context['messages']??null)||!array_is_list($context['messages'])||count($context['messages'])>120)return null;
        $sentLink=ManagerGhostOfferChange::linkedTurn($context,$inputId);
        if(($context['selections_link_unread']??null)!==false&&$sentLink===null)return null;
        if($action===null&&$imageCount===0&&$sentLink===null){
            $period=self::periodQuestion($context,$inputId);
            if($period!==null)return ['after_empty'=>$period,'ambiguous_period'=>true];
        }
        $rows=[];$last=0;
        foreach($context['messages'] as $row){
            $id=$row['id']??null;
            if(!is_int($id)||$id<=$last||!is_string($row['text']??null)||($row['event_type']??'message')!=='message'
                ||!in_array($row['sender_type']??null,['manager','customer','ai','system'],true)
                ||!empty($row['text_truncated'])||(!empty($row['selections_link_unread'])&&$id!==$sentLink)||!empty($row['links_redacted']))return null;
            $last=$id;
            if(in_array($row['sender_type']??null,['ai','system'],true)&&self::handoff($row['text']))continue;
            if($id>$inputId)return null;
            $rows[$id]=$row;
        }
        $input=$rows[$inputId]??null;
        if($last!==($context['as_of_message_id']??null)||($input['sender_type']??null)!=='customer'
            ||!empty($input['media_unread'])||strlen($input['text'])>1024)return null;
        $text=self::normalize($input['text']);
        if($text==='')return null;
        $ids=[$inputId];
        $kind='answer_question';
        $draft=null;
        $immediate=false;
        $afterEmptyOnly=false;
        $previous=$rows;
        unset($previous[$inputId]);
        $card=end($previous);
        $state=$context['ghost_trip_state']??[];
        if($imageCount===0&&($card['sender_type']??null)==='manager'&&($state['sent_card_message_ids']??null)===[$card['id']]){
            $draft=self::cardAnswer($text,$card['text']);
            if($draft!==null)$ids=[$card['id'],$inputId];
        }
        if($draft===null&&$imageCount===0){
            $change=ManagerGhostOfferChange::answer($rows,$text,$context);
            if($change!==null){
                [$draft,$ids]=$change;
                $kind='check_offer';
            }
        }
        if($draft===null){
            if($sentLink!==null||($context['media_unread']??null)!==false)return null;
            if($imageCount===0){
                $flight=$action===null?self::familyFlights($rows,$context):null;
                if($flight!==null){
                    [$draft,$ids]=$flight;
                    $immediate=true;
                    $kind='clarify';
                }elseif(($draft=self::insurance($text,$previous,$context))!==null){
                    $kind='clarify';
                    $afterEmptyOnly=true;
                }elseif(($draft=self::definition($text))!==null){
                    $immediate=$action===null&&self::standalone($previous,$context);
                }else{
                    $draft=self::website($text,$context['verified_company_facts']??[]);
                }
            }
        }
        $selectionOnly=false;
        if($draft===null){
            $selection=self::familyOffer($rows,$context,$imageCount);
            if($selection===null&&$action===null&&count($rows)===count($context['messages'])){
                $selection=self::repeatedAges($rows,$context,$imageCount);
                $selectionOnly=$selection!==null;
            }
            if($selection===null&&$imageCount===0)$selection=self::newSelection($rows,$context,$afterEmptyOnly);
            if($selection===null)return null;
            [$draft,$ids,$kind]=$selection;
        }
        $proposal=['ok'=>true,'should_draft'=>true,'draft'=>$draft,'next_action'=>$action??$kind,
            'reason'=>'Локальная подсказка по подтверждённым данным диалога.','checks'=>[],
            'evidence_message_ids'=>$ids,'history_incomplete'=>false,'manager_promises'=>[]];
        if(!ManagerAiDraftProposal::valid($proposal,$rows))return null;
        if($selectionOnly)return ['after_selection'=>$proposal];
        // Keep optional follow-ups for an empty decision or exhausted model budget.
        if($afterEmptyOnly&&$action===null)return ['after_empty'=>$proposal];
        return compact('proposal','immediate');
    }

    private static function handoff(string $text): bool
    {
        $text=trim($text);
        foreach([ManagerRequestService::sourceEntryMessageText(true),ManagerRequestService::sourceEntryMessageText(false),
            ManagerRequestService::onlineMessageText(),ManagerRequestService::outsideHoursMessageText()] as $greeting){
            if($text===$greeting||$text===strip_tags($greeting))return true;
        }
        return false;
    }

    private static function normalize(string $text): string
    {
        $text=str_replace('ё','е',mb_strtolower(trim($text),'UTF-8'));
        $text=preg_replace('/\s+/u',' ',$text);
        $text=preg_replace('/\A(?:здравствуйте|добрый (?:день|вечер)|доброе утро|привет)(?:[,.! ]+|\z)/u','',$text);
        $text=preg_replace('/\A(?:подскажите|скажите)(?:,? пожалуйста)?[, ]+/u','',$text);
        return rtrim($text,' .!?');
    }

    /** Only the uninterrupted exchange after the nights question is evidence here.
     * Earlier entry buttons cannot decide the meaning of a new range. */
    private static function periodQuestion(array $context,int $inputId): ?array
    {
        $state=$context['ghost_trip_state']??[];
        if(($context['as_of_message_id']??null)!==$inputId||($context['media_unread']??null)!==false
            ||!in_array($state['crm_stage']??null,['new','clarifying','working'],true)
            ||!empty($state['sent_card_message_ids'])||!empty($state['sent_link_message_ids'])
            ||!empty($state['priced_draft_variants'])||!empty($context['working_selection'])
            ||!empty($context['selection_snapshots'])||!empty($context['request_profile']))return null;
        $messages=$context['messages'];
        $input=array_pop($messages);
        $manager=array_pop($messages);
        if(($input['id']??null)!==$inputId||($input['sender_type']??null)!=='customer'
            ||($manager['sender_type']??null)!=='manager'||strlen($input['text'])>512)return null;
        $text=self::normalize($input['text']);
        if(!preg_match('~\A(?:рассчитать|рассчитайте|посчитайте|посчитать|сколько стоит) (?:стоимость )?тур[а]? '
            .'((?:в|во|на) [а-я]+) (с [\d./]+ по [\d./]+)'
            .'(?:,? (?:на )?[1-9] взросл(?:ый|ых|ого)(?:,? (?:и )?[1-9] (?:детей|ребенка|ребенок))?)?\z~uD',$text,$m)
            ||($destination=self::flightDestination($m[1]))===null)return null;
        $handoff=end($messages);
        if(in_array($handoff['sender_type']??null,['ai','system'],true)&&self::handoff($handoff['text']))array_pop($messages);
        $duration=array_pop($messages);
        $ask=array_pop($messages);
        require_once __DIR__.'/MissingFieldQuestionService.php';
        if(($duration['sender_type']??null)!=='customer'||($ask['sender_type']??null)!=='ai'
            ||trim($ask['text'])!==MissingFieldQuestionService::question('nights'))return null;
        $ids=[];
        $last=$state['boundary_message_id']??0;
        foreach(array_slice($context['messages'],count($messages)) as $row){
            if(!is_int($row['id'])||$row['id']<=$last||($row['event_type']??'message')!=='message'
                ||!empty($row['text_truncated'])||!empty($row['media_unread'])||!empty($row['links_redacted'])
                ||!empty($row['selections_link_unread']))return null;
            $ids[]=$last=$row['id'];
        }
        require_once __DIR__.'/DateParser.php';
        require_once __DIR__.'/NativeDateService.php';
        require_once __DIR__.'/NightsParser.php';
        $range=DateParser::numericPeriod($m[2]);
        $duration=NightsParser::parse($duration['text']);
        if(($range['kind']??null)!=='undecided'||!NativeDateService::isTodayOrFuture($range['from'])
            ||!ctype_digit($duration))return null;
        $n=(int)$duration;
        $days=(new DateTimeImmutable($range['from']))->diff(new DateTimeImmutable($range['to']))->days;
        if($days===$n||$days>31)return null;
        // A prior period prompt can be followed by a button, even before the
        // current entry boundary. Leave repeated ranges to contextual review.
        foreach([...$messages,$manager] as $prior){
            preg_match_all('~(?<![\d./])\d[\d./]{2,10}\s*(?:по|[-–—])\s*\d[\d./]{2,10}(?!\d)~iu',
                $prior['text']??'',$pairs);
            foreach($pairs[0] as $pair){
                if(DateParser::numericPeriod($pair)===$range)return null;
            }
        }
        $unit=self::nightUnit($n);
        $draft="Уточните, пожалуйста, $m[2] — это даты всей поездки $destination или в любой из этих дней можно вылететь на $n $unit?";
        $proposal=['ok'=>true,'should_draft'=>true,'draft'=>$draft,'next_action'=>'clarify',
            'reason'=>'Новый период расходится с ранее указанной длительностью.','checks'=>[],
            'evidence_message_ids'=>$ids,'history_incomplete'=>false,'manager_promises'=>[]];
        return ManagerAiDraftProposal::valid($proposal,array_fill_keys($ids,true))?$proposal:null;
    }

    /** Do not replace a question, a useful fact or a different decision. */
    public static function priceRecap(array $proposal): bool
    {
        if(!in_array($proposal['next_action'],['prepare_selection','check_offer'],true)
            ||!empty($proposal['manager_promises'])||str_contains($proposal['draft'],'?'))return false;
        return preg_match('~\A(?:для расчета тура (?:в|во|на) [а-я-]+(?: из [а-я-]+(?: [а-я-]+)?)?'
            .' с [\d./]+ по [\d./]+(?: на (?:\d|двоих|троих|четверых) взрослых(?: и ребенка)?)? )?'
            .'(?:нужно|надо|необходимо) проверить рейсы, (?:доступное )?размещение и (?:общую )?стоимость\z~uD',
            self::normalize($proposal['draft']))===1;
    }

    public static function nightUnit(int $n): string
    {
        return $n%10===1&&$n!==11?'ночь':($n%10>=2&&$n%10<=4&&($n<12||$n>14)?'ночи':'ночей');
    }

    /** First enquiry only. No inference about entry rules or an existing policy. */
    private static function insurance(string $text,array $previous,array $context): ?string
    {
        if(!preg_match('/\A(?:какая (?:медицинская )?страховка нужна|какой (?:медицинский )?полис нужен)'
            .' (?:для поездки|для путешествия|в поездку)( с (?:ребенком(?: (?:[1-9]|1[0-7]) (?:год|года|лет))?|детьми))?\z/uD',$text,$m)
            ||!empty($context['photo_evidence'])||!empty($context['promise_sources'])||!empty($context['manager_promises'])
            ||!empty($context['origin_posts']['history_truncated'])||!empty($context['ghost_trip_state']['current_price_verified']))return null;
        if(!self::standalone($previous,$context))return null;
        $lead='В какую страну едете? От этого зависят требования к страховке. ';
        if(empty($m[1]))return $lead.'Важно проверить, что полис покрывает экстренную помощь на весь срок поездки.';
        $who=str_contains($m[1],'детьми')?'всех детей':'ребёнка';
        return $lead."При оформлении важно включить $who в медполис и проверить покрытие экстренной помощи на весь срок поездки.";
    }

    /** Full questions only. No raw customer or hotel text is copied into the answer. */
    private static function definition(string $text): ?string
    {
        // An unqualified AI can also mean artificial intelligence.
        if(preg_match('/\bai\b/u',$text)&&!preg_match('/\b(?:питание|bb|hb|fb)\b/u',$text))return null;
        if(preg_match('/\A(?:что (?:значит|означает|такое) (?:питание )?(bb|hb|fb|ai)|(bb|hb|fb|ai) (?:это )?что(?: за питание)?)\z/u',$text,$m)){
            return 'В обозначениях питания '.self::MEALS[$m[1]?:$m[2]].'. Точный состав питания зависит от отеля.';
        }
        if(preg_match('/\A(?:чем (?:отличается|отличаются) (bb|hb|fb|ai) (?:от|и) (bb|hb|fb|ai))\z/u',$text,$m)&&$m[1]!==$m[2]){
            return self::MEALS[$m[1]].'. '.self::MEALS[$m[2]].'. Точный состав питания зависит от отеля.';
        }
        if(preg_match('/\A([1-9]|[1-5][0-9]|60) (?:ночь|ночи|ночей) (?:это )?сколько дней\z/u',$text,$m)){
            $days=(int)$m[1]+1;
            $unit=$days%10===1&&$days!==11?'календарный день':(in_array($days%10,[2,3,4],true)&&($days<12||$days>14)?'календарных дня':'календарных дней');
            return "От заезда до выезда включительно получается $days $unit. Сколько времени останется на отдых, зависит от времени прилёта и вылета.";
        }
        return null;
    }

    /** An isolated first enquiry with at most a manager's greeting. */
    private static function standalone(array $previous,array $context): bool
    {
        if(!self::initialEnquiry($context)||!empty($context['reference_coverage']))return false;
        foreach($previous as $row){
            if($row['sender_type']!=='manager'||!empty($row['media_unread'])
                ||!preg_match('/\A(?:(?:здравствуйте|добрый (?:день|вечер)|доброе утро|привет)[ !.,]*)?(?:чем (?:я )?могу помочь[?.! ]*)?\z/iu',trim($row['text']))
                ||trim($row['text'])==='')return false;
        }
        return true;
    }

    private static function website(string $text,array $facts): ?string
    {
        if(preg_match('/\A(?:какой у вас сайт|где (?:можно )?посмотреть туры|пришлите ссылку на (?:ваш )?сайт)\z/u',$text)){
            foreach($facts as $fact){
                if(($fact['id']??null)==='anytour.search_site'&&($fact['source']['field']??null)==='search.base_domain')return $fact['text'];
            }
        }
        return null;
    }

    /** Only the typed lines of a single, immediately preceding TourOfferCardRenderer delivery. */
    private static function cardAnswer(string $text,string $card): ?string
    {
        $lines=explode("\n",$card,7);
        if(count($lines)!==7||str_contains($card,'Демо:')||!str_contains($card,'Актуальность цены не проверена.')
            ||!preg_match('/\A(?:от )?[0-9 ]+(?:,[0-9]{1,2})? [₽€$] (за (?:одного|двоих|[0-9]{1,2} человек(?:а)?))\z/u',$lines[1],$basis)
            ||!preg_match('/\A📅 [^·]+ · ([1-9][0-9]? (?:ночь|ночи|ночей))\z/u',$lines[2],$duration))return null;
        if(preg_match('/\A(?:а )?(?:это |цена |сумма |цена указана )?за (?:одного|двоих|всех|человека)(?: или (?:за )?(?:одного|двоих|всех|человека))?\z/u',$text)){
            return 'В карточке сумма указана '.$basis[1].'. Текущая стоимость пока не подтверждена.';
        }
        if(preg_match('/\A(?:а )?(?:это )?(?:на )?сколько ночей\z/u',$text))return 'В карточке указана продолжительность тура — '.$duration[1].'.';
        if(preg_match('/\A(?:а )?какое (?:там )?питание(?: включено)?\z/u',$text)
            &&preg_match('/\A🍽️ (.+)\z/u',$lines[5],$meal)){
            $code=match(MealParser::parse($meal[1])){
                'breakfast'=>'bb','half_board'=>'hb','full_board'=>'fb','all_inclusive'=>'ai',default=>null,
            };
            if($code!==null)return 'В карточке указано '.self::MEALS[$code].'.';
        }
        return null;
    }

    /** Only the last text exchange establishes the request. An entry photo is not a hotel page. */
    public static function hotelFollowup(array $context,int $input,array $proposal,int $imageCount): ?array
    {
        $draft=$proposal['draft'];
        $address='~ссылк|https?://|www\.|[\p{L}\d-]\.\p{L}{2,}\b~iu';
        $rows=$context['messages'];
        $question=array_pop($rows);
        $offer=array_pop($rows);
        $state=$context['ghost_trip_state']??null;
        if(!$state||($context['as_of_message_id']??null)!==$input||($question['id']??null)!==$input
            ||($question['sender_type']??null)!=='customer'||($offer['sender_type']??null)!=='manager'
            ||$offer['id']<=($state['boundary_message_id']??0)||$offer['id']>=$input
            ||($context['history_incomplete']??null)!==false||($context['media_unread']??null)!==false
            ||($context['selections_link_unread']??null)!==false||!empty($context['selection_snapshots'])
            ||!empty($state['sent_card_message_ids'])||!empty($state['sent_link_message_ids'])
            ||($imageCount===0?!empty($context['photo_evidence']):self::currentPost($context,$imageCount)===null))return null;
        foreach([$offer,$question] as $row){
            if(($row['event_type']??'message')!=='message'||!empty($row['text_truncated'])||!empty($row['media_unread'])
                ||!empty($row['selections_link_unread'])||!empty($row['links_redacted']))return null;
        }
        if(!preg_match('/[1-5]\s*\*/u',$offer['text'])||!preg_match('/₽|руб|\bRUB\b/iu',$offer['text'])
            ||preg_match('/возврат|отмен|оплат/iu',$offer['text'])||preg_match($address,$offer['text']))return null;
        $text=self::normalize($question['text']);
        if(preg_match('/\A(?:а )?отель [а-яa-z][а-яa-z-]{2,39}\z/uD',$text)){
            return self::confirmHotelName($context,$proposal,$offer['id'],$input);
        }
        if(preg_match($address,$draft)||preg_match('/сайт|страниц|адрес|прикреп|найти|поиск/iu',$draft))return null;
        $date='/\b\d{1,2}(?:\.\d{2}|\s+(?:'.self::MONTHS.'))\b/iu';
        if(!preg_match('/\b(?:вылет|прил[её]т|дат[ауы]|обратн|период)/iu',$draft)&&preg_match_all($date,$draft)<2)return null;
        $request='(?:можно|пришлите|дайте|отправьте|скиньте|можете (?:прислать|отправить|скинуть))(?:,? пожалуйста)?';
        $links='ссылк[уи] на (?:(?:эти|предложенные) )?от[еэ]л[ьи]';
        if(!preg_match('/\A(?:'.$request.',? )?'.$links.'(?:,? (?:'.$request.'|пожалуйста))?\z/uD',$text))return null;

        $proposal['draft']='Прямые ссылки на отели нужно сверить. Пока можно найти каждый отель по полному названию и курорту. '.$draft;
        $proposal['reason']='Вопрос о ссылках на предложенные отели.';
        $proposal['checks'][]='Сверить названия и курорты, приложить проверенные ссылки на отели перед отправкой.';
        $proposal['evidence_message_ids']=[$offer['id'],$input];
        return $proposal;
    }

    /** A single name cannot establish a newly introduced property or its absence from an offer. */
    private static function confirmHotelName(array $context,array $proposal,int $offer,int $input): ?array
    {
        if(($context['hotel_reference']['status']??null)==='available'||!empty($context['working_selection'])||!empty($context['search3_inquiry'])
            ||!empty($context['request_profile'])||!empty($proposal['manager_promises'])||!empty($proposal['checks']))return null;
        // A later question about price/party does not qualify an earlier assertion of identity.
        $name=null;
        foreach(preg_split('/(?<=[.!?])\s+/u',$proposal['draft']) as $sentence){
            if(preg_match('/\?|если|возможно|в виду|уточните|подтвердите|пришлите/iu',$sentence))continue;
            if(preg_match('/\b(?:[a-z][a-z\x27-]{1,39}\h+){1,5}(?:hotel|resort|club|palace|spa|beach)\b/iu',$sentence,$match)){
                $name=self::normalize($match[0]);
                break;
            }
            if(preg_match('/подборк|списк|предлага/iu',$sentence)
                &&preg_match('/\b(?:нет|не было|не предлага\pL*|не вош\pL*)\b/iu',$sentence)
                &&preg_match('/\b(?:[A-ZА-ЯЁ][\pL-]+\h+){1,4}[A-ZА-ЯЁ][\pL-]+\b/u',$sentence,$match)){
                $name=self::normalize($match[0]);
                break;
            }
        }
        if($name===null)return null;
        $boundary=$context['ghost_trip_state']['boundary_message_id']??0;
        foreach($context['messages'] as $row){
            if($row['id']<=$boundary||$row['id']>=$input||($row['id']!==$offer&&$row['sender_type']!=='customer'))continue;
            if(preg_match('/(?<![\pL\d])'.preg_quote($name,'/').'(?![\pL\d])/u',self::normalize($row['text'])))return null;
        }
        $proposal['draft']='Уточните, пожалуйста, полное название отеля или пришлите ссылку на него. Так получится проверить именно ваш вариант.';
        $proposal['reason']='Короткое название не подтверждает конкретный отель.';
        $proposal['checks']=['Сверить отель и курорт до расчёта на условиях туриста.'];
        $proposal['evidence_message_ids']=[$offer,$input];
        return $proposal;
    }

    private static function currentFamilyPost(array $context,int $imageCount): ?array
    {
        $state=$context['ghost_trip_state']??[];
        if(($state['crm_stage']??null)!=='new'||!empty($state['boundary_message_id'])
            ||!empty($state['priced_draft_variants'])||!empty($state['sent_card_message_ids'])
            ||!empty($state['sent_link_message_ids'])||!empty($context['working_selection'])
            ||!empty($context['selection_snapshots'])||!empty($context['request_profile']))return null;
        return self::currentPost($context,$imageCount);
    }

    /** A publication image is not evidence of the customer's budget. */
    public static function onlyCurrentPostPhoto(array $context,int $imageCount): bool
    {
        return $imageCount===1&&self::currentPost($context,$imageCount)!==null;
    }

    private static function currentPost(array $context,int $imageCount): ?array
    {
        $posts=$context['origin_posts']??[];
        $post=$posts['current']??null;
        if(($posts['status']??null)!=='available'||($post['unavailable']??null)!==false
            ||($post['text_truncated']??null)!==false||empty($post['entry_id'])||empty($post['version_id'])
            ||!is_string($post['text']??null))return null;

        if($imageCount!==0){
            $photos=$context['photo_evidence']??[];
            $photo=$photos[0]??[];
            if($imageCount!==1||count($photos)!==1||($post['media_count']??null)!==1
                ||($post['media_unread']??null)!==false||($photo['kind']??null)!=='origin_post'
                ||($photo['status']??null)!=='attached'||($photo['image_index']??null)!==1
                ||($photo['entry_id']??null)!==$post['entry_id']||($photo['version_id']??null)!==$post['version_id'])return null;
        }
        return $post;
    }

    /** A completed intake can already establish why the advertised amount does not cover this family. */
    private static function familyOffer(array $rows,array $context,int $imageCount): ?array
    {
        if(count($rows)<6||($post=self::currentFamilyPost($context,$imageCount))===null)return null;
        // Only the explicit text in the current publication. Never quote a price, infer
        // terms from its photo or reuse the historical post when the current one is absent.
        $offer=mb_strtolower($post['text'],'UTF-8');
        if(!preg_match('/^\h*предложени[ея] для двоих взрослых с вылетом из \p{L}/mu',$offer)
            ||!preg_match('/\d[\d\h]{3,}\h*(?:₽|руб\b|рублей\b|rub\b)/u',$offer)
            ||preg_match_all('/взросл|двоих/u',$offer)!==2
            ||preg_match('/реб[её]н|дет(?:ск|ьми|ей|и|ям|ях)|семейн|малыш|\bchd\b/u',$offer))return null;
        foreach($rows as $m){
            if(!in_array($m['sender_type'],['customer','ai'],true)||!empty($m['media_unread']))return null;
            if($m['sender_type']==='customer'&&preg_match('/не пишите|не писать|не связывайтесь|отмен|отказ|не актуаль|неактуаль/iu',$m['text']))return null;
        }
        require_once __DIR__.'/MissingFieldQuestionService.php';
        $fields=['adults','children','child_ages'];
        $all=array_values($rows);
        $lastQuestion=$all[count($all)-2]['text'];
        if(in_array($lastQuestion,[MissingFieldQuestionService::question('nights'),
            MissingFieldQuestionService::question('nights',['trip_dates'=>true])],true)){
            if(count($all)<8||!preg_match('/\A([1-9]|[1-5][0-9]|60)(?:\h*[-–]\h*([1-9]|[1-5][0-9]|60))?\z/u',
                trim(end($all)['text']),$nights)||(isset($nights[2])&&(int)$nights[1]>(int)$nights[2]))return null;
            $fields[]='nights';
        }
        $tail=array_slice($all,-2*count($fields));
        foreach($fields as $i=>$field){
            if($tail[2*$i]['sender_type']!=='ai'||($field!=='nights'&&$tail[2*$i]['text']!==MissingFieldQuestionService::question($field))
                ||$tail[2*$i+1]['sender_type']!=='customer')return null;
        }
        if(!preg_match('/\A[1-6]\z/u',trim($tail[1]['text'])))return null;
        $children=trim($tail[3]['text']);$ages=trim($tail[5]['text']);
        if(preg_match('/\A(?:1|один)(?:\h+реб[её]нок)?\z/iu',$children)&&preg_match('/\A(?:[0-9]|1[0-7])\z/u',$ages)){
            $draft='В публикации указана стоимость для двоих взрослых. Для поездки с ребёнком нужен отдельный расчёт на всю семью с учётом возраста ребёнка и размещения.';
        }elseif(preg_match('/\A(?:2|два)(?:\h+реб[её]нка)?\z/iu',$children)
            &&preg_match('/\A(?:[0-9]|1[0-7])(?:\h*[,;]\h*|\h+и\h+)(?:[0-9]|1[0-7])\z/iu',$ages)){
            $draft='В публикации цены указаны на двоих взрослых. Для поездки с двумя детьми стоимость зависит от возраста каждого ребёнка и размещения в номере. Нужен расчёт на всю семью.';
        }else return null;
        return [$draft,array_column($tail,'id'),'prepare_selection'];
    }

    /** Leave even a possible contact restriction to contextual review. */
    public static function possibleContactRestriction(string $text): bool
    {
        return preg_match('~отмен|отказ|стоп|неактуал|звон|пиш|связ|удал|рассыл|отпи|хватит|\bне\b~iu',$text)===1;
    }

    /** Confirm only a repeated, unchanged answer to the bot in the first intake.
     * The post can explain an attached image but supplies no facts about this party. */
    private static function repeatedAges(array $rows,array $context,int $imageCount): ?array
    {
        if(count($rows)<4||!empty($context['hotel_request_intent'])||!empty($context['search3_inquiry'])
            ||($context['ghost_trip_state']['crm_stage']??null)!=='new'
            ||!empty($context['manager_promises'])||!empty($context['promise_sources'])
            ||!empty($context['origin_posts']['history'])||!empty($context['origin_posts']['history_truncated'])
            ||!empty($context['selections_link_unread']))return null;
        [$adults,$party,$ages,$repeat]=array_slice($rows,-4);
        if($adults['sender_type']!=='ai'||$party['sender_type']!=='customer'
            ||$ages['sender_type']!=='ai'||$repeat['sender_type']!=='customer'
            ||!preg_match('~\A\d{1,2}(?:(?:\h*,\h*|\h+и\h+)\d{1,2}){0,2}\h*(?:лет|года?)?[.!]?\z~iu',trim($repeat['text'])))return null;
        if(!empty($context['origin_posts']['current'])){
            $post=self::currentFamilyPost($context,$imageCount);
            if(!$post||!empty($post['media_unread'])||($post['media_count']??0)!==$imageCount)return null;
        }elseif($imageCount||!self::initialEnquiry($context))return null;
        if(!$imageCount&&!empty($context['photo_evidence']))return null;
        foreach($rows as $row){
            if(!in_array($row['sender_type'],['customer','ai'],true)||!empty($row['media_unread']))return null;
            if($row['id']>=$adults['id'])continue;
            $text=self::normalize($row['text']);
            if($row['sender_type']==='ai'){
                if(preg_match('~\d|взросл|дет(?:и|ей|ям)|ребен|состав|менеджер|семь[яию]|турист|младш|старш~u',$text)
                    ||!preg_match('~когда|дат[аыуе]|числ|период|откуда|город|куда|стран|направлен~u',$text))return null;
                continue;
            }
            // Earlier replies may name the departure, dates or a country and resort, never a free-form request.
            if(self::possibleContactRestriction($text))return null;
            $text=preg_replace('~\b(?:0?[1-9]|[12]\d|3[01])\h+(?:янв|фев|февр|мар|апр|май|июн|июл|авг|сен|сент|окт|ноя|дек)\b~u',' ',$text);
            $place=trim(preg_replace('~\b(?:с|по|до|из|вылет|'.self::MONTHS.'|\d{1,4})\b|[,.–—]~u',' ',$text),' -');
            $place=preg_replace('/\h+/u',' ',$place);
            if($place===''||TravelNames::field($place)!==null)continue;
            if(!preg_match('~\A((?:(?:в|во|на) )?[а-я-]+)(?: [а-я-]+)?\z~u',$place,$parts)
                ||self::flightDestination($parts[1])===null)return null;
        }
        require_once __DIR__.'/SolDialogueText.php';
        require_once __DIR__.'/NeedValueResolver.php';
        foreach(['adults'=>$adults,'child_ages'=>$ages] as $field=>$ask){
            if(SolDialogueText::question($field,['sol_field'=>$field,'sol_question'=>$ask['text']])===null)return null;
        }
        $family=NeedValueResolver::partyBreakdown($party['text'],null);
        if(empty($family['child_ages'])||ChildAgesParser::parse($repeat['text'],$family['children'])!==$family['child_ages'])return null;
        $values=$family['child_ages'];
        $last=array_pop($values);
        $years=($values?implode(', ',$values).' и ':'').$last.' '.match($last){1=>'год',2,3,4=>'года',default=>'лет'};
        $who=$family['adults']===1?'один взрослый':$family['adults'].' взрослых';
        $kids=$family['children']===1?'ребёнок':'дети';
        return ["Спасибо за уточнение! В поездке $who и $kids $years. Стоимость нужно проверить на всю семью.",
            [$adults['id'],$party['id'],$ages['id'],$repeat['id']],'prepare_selection'];
    }

    private static function initialEnquiry(array $context): bool
    {
        $state=$context['ghost_trip_state']??[];
        if(!in_array($state['crm_stage']??null,['new','working','clarifying'],true)
            ||!empty($state['boundary_message_id'])||!empty($state['priced_draft_variants'])
            ||!empty($state['sent_link_message_ids'])||!empty($state['sent_card_message_ids'])
            ||!empty($context['origin_posts']['current'])||!empty($context['origin_posts']['history'])
            ||($context['hotel_reference']['status']??null)==='available')return false;
        foreach(['request_profile','working_selection','selection_snapshots','search3_inquiry','hotel_request_intent'] as $key){
            if(!empty($context[$key]))return false;
        }
        return true;
    }

    /** A flight constraint immediately after an explicit destination. Only a
     * fully accounted-for intake can establish that no budget was provided. */
    private static function familyFlights(array $rows,array $context): ?array
    {
        if(!preg_match('/\A(?:только )?(?:прямые (?:рейсы|перел[её]ты)|прямыми (?:рейсами|перел[её]тами)|на прямых (?:рейсах|перел[её]тах)|без пересадок)[.!]*\z/iu',
            trim(end($rows)['text']))
            ||!self::initialEnquiry($context)||($context['ghost_trip_state']['crm_stage']??null)!=='new'
            ||!empty($context['reference_coverage'])||!empty($context['promise_sources'])||!empty($context['photo_evidence'])
            ||!empty($context['origin_posts']['history_truncated'])||!empty($context['ghost_trip_state']['current_price_verified'])
            ||count($rows)>20)return null;
        $travel=$context['travel_reference']??[];
        $departures=$travel['departures']??[];
        if(($travel['status']??null)!=='available'||!empty($travel['departures_truncated'])||!empty($travel['current_price_verified'])
            ||!is_array($departures)||count($departures)!==1||!is_string($departures[0]['departure']??null))return null;
        $city=self::normalize($departures[0]['departure']);
        if($city==='')return null;
        $customer=[];
        foreach($rows as $id=>$row){
            if(!empty($row['media_unread'])||strlen($row['text'])>2048)return null;
            if($row['sender_type']==='customer'){
                $customer[$id]=self::normalize($row['text']);
            }elseif($row['sender_type']!=='ai'||preg_match('/пересад|прям\p{L}*\s+(?:рейс|перел[её]т)|не лет|бюджет|рубл|тыс|\bцен[ауые]|стоимост|сумм|расч[её]т|смет|подборк|брони|[₽$€]|\d{3}(?!\s*%)|https?:|\[.*\]/iu',$row['text']))return null;
        }
        $ids=array_keys($customer);
        if(count($ids)<4||array_slice($ids,-2)!==array_slice(array_keys($rows),-2))return null;
        array_pop($customer);
        if(str_contains($rows[array_key_last($customer)]['text'],'?'))return null;
        $choice=array_pop($customer);
        $destination=self::flightDestination(preg_replace('/\A(?:тогда|выбираем|давайте) | тогда\z/u','',$choice));
        if($destination===null)return null;
        // Account for earlier turns by meaning, independent of bot prompts and field order.
        $seen=[];$intake=[];
        foreach($customer as $id=>$text){
            if($text==='')return null;
            if($text===$city){
                $field='city';
            }elseif(!isset($seen['city'])&&($alias=TravelNames::field($text))!==null){
                // An alias must match the later full city. Never discard an airport restriction.
                if($alias['kind']!=='city'||$alias['catalog']!==TravelNames::catalogLabel($city))return null;
                $field='code';
            }elseif(preg_match('/\bгде\b/u',$text)&&preg_match('/\bтепл(?:о|ое|ый|ая)\b/u',$text)){
                $weather='/\b(?:а|где|точно|гарантированно|гарантировано|наверняка|будет|тепло|теплое|теплый|теплая|море|вода|или|и|океан)\b/u';
                if(preg_match('/[^\s,.?!()\/]/u',preg_replace($weather,'',$text)))return null;
                $field='weather';
            }elseif(self::flightDestination(trim(preg_replace('/\Aне зна(?:ем|ю)[ ,.)!]+|\b(?:ну|может быть|может|наверное|наверно|возможно|думаю|скорее всего)\b/u','',$text),' ,.?!()'))===$destination){
                $field='country';
            }else{
                $intake[]=$text;
                continue;
            }
            if(isset($seen[$field]))return null;
            $seen[$field]=$id;
        }
        if(!isset($seen['city'])||!self::familyIntake(implode(' ',$intake)))return null;
        if(isset($seen['weather'])){
            $answered=false;
            foreach($rows as $id=>$row){
                if($id>$seen['weather']&&$row['sender_type']==='ai'&&preg_match('/тепл[^?]*[.!]|[12]\d\s*°/iu',$row['text']))$answered=true;
            }
            if(!$answered)return null;
        }
        return ["Какой примерно бюджет вы планируете на тур $destination для всей семьи с прямым перелётом туда и обратно? Что для вас важно в отеле? С ребёнком стоит учесть и время трансфера.",$ids];
    }

    public static function flightDestination(string $choice): ?string
    {
        return match(preg_replace('/\A(?:в|во|на) /u','',$choice)){
            'таиланд','тайланд'=>'в Таиланд','турция','турцию'=>'в Турцию','оаэ'=>'в ОАЭ',
            'египет'=>'в Египет','вьетнам'=>'во Вьетнам','мальдивы'=>'на Мальдивы',default=>null,
        };
    }

    /** Reject every unrecognised clause, including a limit, correction or second request. */
    private static function familyIntake(string $text): bool
    {
        $day='(?:0?[1-9]|[12]\d|3[01])';
        $months=self::MONTHS;
        $fields=[
            "/\b(?:с )?($day) *(?:[-–—,]|по|или) *($day) ($months)\b/u",
            '/\b(?:на )?([1-9]|[1-5]\d|60)(?: *[-–—] *([1-9]|[1-5]\d|60))? ноч(?:ь|и|ей)\b/u',
            '/\b(?:[1-6] вз(?:р|рослых|рослый)?\.?|двое взрослых) (?:и |с )?(?:1 )?реб(?:енок|енком)?\.? (?:[0-9]|1[0-7]) (?:год|года|лет)\b/u',
        ];
        foreach($fields as $pattern){
            if(!preg_match($pattern,$text,$m))return false;
            if(isset($m[2])&&(int)$m[1]>(int)$m[2])return false;
            if(isset($m[3])&&!checkdate(array_search($m[3],explode('|',$months),true)+1,(int)$m[2],2000))return false;
            $text=preg_replace($pattern,' ',$text,1);
        }
        return preg_match('/\A[ ,.]*(?:(?:хотим )?(?:к теплому морю|теплое море))?[ ,.]*\z/u',$text)===1;
    }

    /** An explicit change can be explained without the old price or any claim of availability. */
    private static function revisedNights(string $text,?string $previous,bool $dated): ?string
    {
        if(!preg_match('/\A(?:давайте |тогда )?(?:на )?([1-9]|[12]\d|30)(?: ноч(?:ь|и|ей))? вместо ([1-9]|[12]\d|30)(?: ноч(?:ь|и|ей))?\z/uD',$text,$m)
            ||!str_contains($text,' ноч')||$m[1]===$m[2])return null;
        if($previous!==null&&!preg_match('/\Aна '.$m[2].' ноч(?:ь|и|ей)\z/uD',$previous))return null;
        $n=(int)$m[1];
        $unit=self::nightUnit($n);
        return "Для тура на $n $unit нужно пересчитать проживание и проверить обратный рейс на новую дату."
            .($dated?'':' Когда планируете вылет?');
    }

    /** An earliest departure leaves the end of the search window open. Never assume a fixed date. */
    private static function flightWindow(string $text,array $known): ?string
    {
        if(isset($known['date'])||isset($known['city'])||isset($known['duration'])
            ||!isset($known['destination'],$known['party'])
            ||!preg_match('/\A(?:вылет|летим|хотим вылететь) (из .+?),? (?:можно )?с(?:о)? ([1-9]|[12]\d|3[01]) ('.self::MONTHS.') на ([1-9]|[12]\d|30) (ночь|ночи|ночей)\z/uD',$text,$m))return null;
        if(!checkdate(array_search($m[3],explode('|',self::MONTHS),true)+1,(int)$m[2],2001))return null;
        $route=[];
        if(!self::fields($m[1],$route)||!isset($route['city'])||array_diff_key($route,['city'=>1,'destination'=>1])
            ||($route['destination']??$known['destination'])!==$known['destination'])return null;
        $origin=TravelNames::origin($route['city']);
        $from=match($origin['kind']??null){
            'city'=>TravelNames::genitive($origin['catalog']),
            'airport'=>'аэропорта '.$origin['iata'],
            default=>null,
        };
        if(!$from)return null;
        $n=(int)$m[4];
        $unit=self::nightUnit($n);
        return "До какого числа вам удобно вылететь? Тогда можно будет сравнить цены на $n $unit с вылетом из $from начиная с $m[2] $m[3].";
    }

    /** Admit the complete intake, including known bot prompts. Never infer a field from the prompt itself. */
    private static function newSelection(array $rows,array $context,bool &$afterEmptyOnly): ?array
    {
        if(!self::initialEnquiry($context)||!empty($context['reference_coverage'])||!empty($context['promise_sources'])
            ||!empty($context['photo_evidence'])||!empty($context['origin_posts']['history_truncated'])||count($rows)>12)return null;
        require_once __DIR__.'/MissingFieldQuestionService.php';
        $prompts=[];
        foreach(['country'=>'destination','city'=>'city','date'=>'date','adults'=>'party','nights'=>'duration','meal'=>'meal'] as $name=>$key){
            $prompts[MissingFieldQuestionService::question($name)]=$key;
        }
        $fields=[];$ids=[];$question=null;$price=false;
        $from=null;$onlyAirport=null;
        foreach($rows as $id=>$row){
            if(!empty($row['media_unread'])||strlen($row['text'])>1024)return null;
            $text=self::normalize($row['text']);
            if(!$ids&&$text===''&&preg_match('/\A\s*(?:здравствуйте|добрый (?:день|вечер)|доброе утро|привет)[ !.]*\z/iu',$row['text']))continue;
            if(in_array($row['sender_type'],['ai','manager'],true)){
                if($question!==null)return null;
                $prompt=trim($row['text']);
                $question=$prompts[$prompt]??null;
                if($question===null&&preg_match('~\A(?:из какого города|откуда) (?:вы )?'
                    .'(?:вылетаете|летите|планируете (?:вылет|вылететь|лететь)|будете (?:вылетать|лететь))\?\z~iuD',$prompt)){
                    $question='city';
                }
                if($question===null||isset($fields[$question]))return null;
                $ids[]=$id;
                continue;
            }
            if($row['sender_type']!=='customer'||$text==='')return null;
            $ids[]=$id;
            $last=$id===array_key_last($rows);
            if($last&&$question===null&&$fields){
                $window=self::flightWindow($text,$fields);
                if($window!==null)return [$window,$ids,'clarify'];
            }
            // A glossary question can be answered independently of the unverified live availability.
            if($last&&preg_match('/\A(.+?)\? (?:и |а )?есть ли (?:свободные )?места\z/uD',$text,$parts)){
                $answer=self::definition($parts[1]);
                if($answer===null||($question!==null&&$question!=='meal'))return null;
                if($question===null)$afterEmptyOnly=true;
                $check=isset($fields['date'])?' Наличие мест на выбранные даты нужно проверить отдельно.'
                    :' На какие даты нужно проверить наличие мест?';
                return [$answer.$check,$ids,'check_offer'];
            }
            if($last&&($question==='duration'||isset($fields['duration']))&&!str_contains($row['text'],'?')){
                $change=self::revisedNights($text,$fields['duration']??null,isset($fields['date']));
                if($change!==null)return [$change,$ids,'check_offer'];
            }
            if(count($ids)===1){
                if(!preg_match('/\A(?:подберите|помогите подобрать|посоветуйте|хочу|хотим|ищем|ищу|интересует|нужен|сколько стоит)(?:,? пожалуйста,?)? (?:тур|отдых|путевку)(?=[ ,]|\z)/u',$text,$request))return null;
                $price=str_starts_with($request[0],'сколько стоит');
                if($price)$afterEmptyOnly=true;
                $text=substr($text,strlen($request[0]));
            }elseif(preg_match('/[?？]/u',$row['text']))return null;

            if($question==='destination'){
                $choice=preg_replace('/\A(?:выбираем|давайте|тогда) /u','',$text);
                $text=mb_strtolower(self::flightDestination($choice)??$choice,'UTF-8');
            }
            if($question==='city'){
                // Parse both sides separately. A rejected airport is never a second origin.
                if(preg_match('~\A(?:(?:вылет|вылетаем|летим) )?только из (.+?)(?:,? (?:но )?не из (.+))?\z~uD',$text,$pair)){
                    $origin=TravelNames::field($pair[1]);
                    if(($origin['kind']??null)!=='airport')return null;
                    if(isset($pair[2])){
                        $excluded=TravelNames::field($pair[2]);
                        if(($excluded['kind']??null)!=='airport'||$excluded['iata']===$origin['iata'])return null;
                    }
                    $onlyAirport=$origin['iata'];
                }else{
                    $origin=TravelNames::field(preg_replace('~\A(?:(?:вылет|вылетаем|летим) )?из ~u','',$text));
                }
                if(in_array($origin['kind']??null,['city','airport'],true)){
                    $from=$origin['kind']==='city'?TravelNames::genitive($origin['catalog']):'аэропорта '.$origin['iata'];
                    $fields['city']=$text;
                    $question=null;
                    continue;
                }
            }
            // An answer to the adults-only prompt may still leave children unknown.
            if($question==='party'&&preg_match('/\A(?:[1-6]|один|двое|два|трое|четверо)(?: взросл(?:ый|ых))?\z/uD',$text))return null;
            if(!self::fields($text,$fields)||($question!==null&&!isset($fields[$question])))return null;
            $question=null;
        }
        if(!$ids)return null;
        if(str_ends_with($fields['budget']??'',' за двоих')){
            if(isset($fields['child'])||isset($fields['party']))return null;
            $fields['party']='на двоих';
        }
        if(!isset($fields['destination']))$missing='country';
        elseif(!isset($fields['city']))$missing='city';
        elseif(!isset($fields['date']))$missing='date';
        elseif(!isset($fields['party'])&&!isset($fields['child']))$missing='adults';
        elseif(!isset($fields['duration']))$missing='nights';
        elseif(isset($fields['child'])&&!preg_match('/[0-9]/',$fields['child'])){
            return ['Сколько лет будет ребёнку на момент поездки?',$ids,'clarify'];
        }else{
            if($price||isset($fields['child'])||!in_array($fields['party']??null,['на двоих','двое взрослых','2 взрослых','два взрослых'],true))return null;
            $hotel=isset($fields['meal'])?'':' Что для вас важно в отеле?';
            $window=match(true){
                str_starts_with($fields['date'],'в ')=>'В какие даты вы готовы вылететь с учётом возможного сдвига?',
                str_starts_with($fields['date'],'с ')=>'До какого числа вам удобно вылететь?',
                default=>'',
            };
            if(!isset($fields['budget'])&&str_contains($fields['duration'],'ноч')){
                $afterEmptyOnly=true;
                $ask=$window?:'На какой примерный бюджет за тур на двоих ориентироваться?';
                return [$ask.$hotel,$ids,'clarify'];
            }
            // Only explicit per-adult caps in a party of two. This is arithmetic on the customer's limit.
            $budget=BudgetParser::parse($fields['budget']??'');
            $limit=$budget['changes']??[];
            if(empty($budget['only_budget'])||($limit['budget.basis']??null)!=='per_person'||($limit['budget.currency']??null)!=='RUB'
                ||!is_int($limit['budget.max']??null)||$limit['budget.max']>999999)return null;
            $total=number_format(2*$limit['budget.max'],0,',',' ');
            $limitText="На двоих ваш общий бюджет — до $total ₽. С ним нужно сравнить итог с обязательными доплатами.";
            return [$limitText.($window!==''?' '.$window:'').$hotel,$ids,'prepare_selection'];
        }
        $next=MissingFieldQuestionService::question($missing);
        if($onlyAirport!==null){
            if($missing==='date')$next='Какие даты вам удобны?';
            $next="Вылет только из $onlyAirport. ".$next;
        }elseif($missing==='country'&&$from!==null){
            $next="Куда хотите полететь из $from?";
        }
        return [$next,$ids,'clarify'];
    }

    private static function fields(string $text,array &$fields): bool
    {
        $tokens=[
            'destination'=>'в (?:турцию|египет|оаэ|тайланд|таиланд|китай|грецию|абхазию|сочи|тунис|индию|дубай|анталью)|во вьетнам|на (?:мальдивы|кубу|пхукет|бали|море)',
            'party'=>'(?:едем |летим |поедем )?вдвоем|на (?:одного|двоих|троих|четверых)|(?:[1-6]|двое|трое|четверо|два) взросл(?:ых|ый|ого)',
            'child'=>'(?:и |с )?ребен(?:ок|ком)(?: (?:[0-9]|1[0-7]) (?:год|года|лет))?',
            'date'=>'в (?:январе|феврале|марте|апреле|мае|июне|июле|августе|сентябре|октябре|ноябре|декабре)|(?:с |вылет )?(?:[1-9]|[12][0-9]|3[01]) (?:'.self::MONTHS.')',
            'duration'=>'на (?:неделю|(?:[1-9]|[1-5][0-9]|60) (?:ночь|ночи|ночей|день|дня|дней))',
            'meal'=>'все включено|с завтраками',
            'budget'=>'(?:бюджет (?:до )?|до )[1-9][0-9]{0,2}(?: ?[0-9]{3})?(?: (?:тыс|тысяч))?(?: (?:рублей|руб|₽))?(?: на человека| за двоих)?',
        ];
        $text=trim($text,' ,');
        while($text!==''){
            if(preg_match('/\A(?:(?:с вылетом|вылет) )?из /u',$text,$prefix)){
                if(isset($fields['city']))return false;
                $origin=TravelNames::origin($text);
                if(!in_array($origin['kind']??null,['city','airport'],true)||empty($origin['matched']))return false;
                $city=$prefix[0].str_replace('ё','е',mb_strtolower($origin['matched'],'UTF-8'));
                if(!str_starts_with($text,$city)||!in_array($text[strlen($city)]??'',['',',',' '],true))return false;
                $fields['city']=$city;
                $text=ltrim(substr($text,strlen($city)),' ,');
                continue;
            }
            foreach($tokens as $name=>$pattern){
                if(!preg_match('~\A(?:'.$pattern.')(?=[ ,]|\z)~u',$text,$match))continue;
                if(isset($fields[$name]))return false;
                $fields[$name]=$name==='party'&&str_ends_with($match[0],'вдвоем')?'на двоих':$match[0];
                $text=ltrim(substr($text,strlen($match[0])),' ,');
                continue 2;
            }
            return false;
        }
        return true;
    }
}

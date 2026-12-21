<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerAiDraftProposal.php';
require_once __DIR__.'/ManagerRequestService.php';
require_once __DIR__.'/BudgetParser.php';
require_once __DIR__.'/MealParser.php';
require_once __DIR__.'/ManagerGhostOfferChange.php';

/** Pure, optional local draft. The worker owns preflight, ACL, freshness and the single durable completion. */
final class ManagerGhostQuickReply
{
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
    public static function afterEmptyCheck(array $context,int $inputId): ?array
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
        }elseif(self::missingChildren($context,$rows,trim($last['text']))){
            $ids=[$previous['id'],$inputId];
            $draft='С вами поедут дети? Если да, сколько лет будет каждому на дату поездки?';
            $check='Сверить полный состав перед расчётом.';
        }
        if($draft===null)return null;
        $proposal=['ok'=>true,'should_draft'=>true,'draft'=>$draft,'next_action'=>'check_offer',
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
        if($inputId<1||($context['history_incomplete']??null)!==false||($context['selections_link_unread']??null)!==false
            ||!is_array($context['messages']??null)||!array_is_list($context['messages'])||count($context['messages'])>120)return null;
        $rows=[];$last=0;
        foreach($context['messages'] as $row){
            $id=$row['id']??null;
            if(!is_int($id)||$id<=$last||!is_string($row['text']??null)||($row['event_type']??'message')!=='message'
                ||!in_array($row['sender_type']??null,['manager','customer','ai','system'],true)
                ||!empty($row['text_truncated'])||!empty($row['selections_link_unread'])||!empty($row['links_redacted']))return null;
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
            if(($context['media_unread']??null)!==false)return null;
            if($imageCount===0){
                $flight=$action===null?self::familyFlights($rows,$context):null;
                if($flight!==null){
                    [$draft,$ids]=$flight;
                    $immediate=true;
                    $kind='clarify';
                }elseif(($draft=self::definition($text))!==null){
                    $immediate=$action===null&&self::standalone($previous,$context);
                }else{
                    $draft=self::website($text,$context['verified_company_facts']??[]);
                }
            }
        }
        if($draft===null){
            $selection=self::familyOffer($rows,$context,$imageCount);
            if($selection===null&&$imageCount===0)$selection=self::newSelection($rows,$context);
            if($selection===null)return null;
            [$draft,$ids,$kind]=$selection;
        }
        $proposal=['ok'=>true,'should_draft'=>true,'draft'=>$draft,'next_action'=>$action??$kind,
            'reason'=>'Локальная подсказка по подтверждённым данным диалога.','checks'=>[],
            'evidence_message_ids'=>$ids,'history_incomplete'=>false,'manager_promises'=>[]];
        return ManagerAiDraftProposal::valid($proposal,$rows)?compact('proposal','immediate'):null;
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

    /** Skip inference only for one self-contained glossary or calendar question. */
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

    /** A completed intake can already establish why the advertised amount does not cover this family. */
    private static function familyOffer(array $rows,array $context,int $imageCount): ?array
    {
        $state=$context['ghost_trip_state']??[];
        $posts=$context['origin_posts']??[];
        $post=$posts['current']??null;
        if(($state['crm_stage']??null)!=='new'||!empty($state['boundary_message_id'])
            ||!empty($state['priced_draft_variants'])||!empty($state['sent_card_message_ids'])
            ||!empty($state['sent_link_message_ids'])||!empty($context['working_selection'])
            ||!empty($context['selection_snapshots'])||!empty($context['request_profile'])
            ||($posts['status']??null)!=='available'||($post['unavailable']??null)!==false
            ||($post['text_truncated']??null)!==false||empty($post['entry_id'])||empty($post['version_id'])
            ||!is_string($post['text']??null)||count($rows)<6)return null;

        if($imageCount!==0){
            $photos=$context['photo_evidence']??[];
            $photo=$photos[0]??[];
            if($imageCount!==1||count($photos)!==1||($post['media_count']??null)!==1
                ||($post['media_unread']??null)!==false||($photo['kind']??null)!=='origin_post'
                ||($photo['status']??null)!=='attached'||($photo['image_index']??null)!==1
                ||($photo['entry_id']??null)!==$post['entry_id']||($photo['version_id']??null)!==$post['version_id'])return null;
        }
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
            }elseif(!isset($seen['city'])&&!in_array($text,['нет','без','или'],true)&&preg_match('/\A[а-я]{3}\z/u',$text)){
                // A short code never establishes the airport. Require the full city name too.
                $letters=preg_split('//u',$text,-1,PREG_SPLIT_NO_EMPTY);
                if(!preg_match('/\A'.implode('.*',$letters).'/u',$city))return null;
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
        return ["Какой примерно бюджет вы планируете на тур $destination для всей семьи с прямым перелётом туда и обратно? С ребёнком стоит учесть и время трансфера от аэропорта до отеля.",$ids];
    }

    private static function flightDestination(string $choice): ?string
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
        $months='января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря';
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

    /** Only a fully parsed first enquiry. Unknown words, corrections and duplicate fields defer to the model. */
    private static function newSelection(array $rows,array $context): ?array
    {
        if(!self::initialEnquiry($context))return null;
        $fields=[];$ids=[];
        foreach($rows as $id=>$row){
            if(!empty($row['media_unread'])||strlen($row['text'])>1024)return null;
            $text=self::normalize($row['text']);
            if($text===''&&preg_match('/\A\s*(?:здравствуйте|добрый (?:день|вечер)|доброе утро|привет)[ !.]*\z/iu',$row['text']))continue;
            if($row['sender_type']!=='customer'||count($ids)>=5)return null;
            if(!$ids){
                if(!preg_match('/\A(?:подберите|помогите подобрать|посоветуйте|хочу|хотим|ищем|ищу|интересует|нужен)(?:,? пожалуйста,?)? (?:тур|отдых|путевку)(?=[ ,]|\z)/u',$text,$request))return null;
                $text=substr($text,strlen($request[0]));
            }
            if(!self::fields($text,$fields))return null;
            $ids[]=$id;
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
            // Only explicit per-adult caps in a party of two. This is arithmetic on the customer's limit.
            if(isset($fields['child'])||!in_array($fields['party']??null,['на двоих','двое взрослых','2 взрослых','два взрослых'],true))return null;
            $budget=BudgetParser::parse($fields['budget']??'');
            $limit=$budget['changes']??[];
            if(empty($budget['only_budget'])||($limit['budget.basis']??null)!=='per_person'||($limit['budget.currency']??null)!=='RUB'
                ||!is_int($limit['budget.max']??null)||$limit['budget.max']>999999)return null;
            $total=number_format(2*$limit['budget.max'],0,',',' ');
            return ["На двоих ваш общий бюджет — до $total ₽. С этим лимитом стоит сравнивать итоговую стоимость тура с обязательными доплатами.",$ids,'prepare_selection'];
        }
        require_once __DIR__.'/MissingFieldQuestionService.php';
        return [MissingFieldQuestionService::question($missing),$ids,'clarify'];
    }

    private static function fields(string $text,array &$fields): bool
    {
        $tokens=[
            'destination'=>'в (?:турцию|египет|оаэ|тайланд|таиланд|китай|грецию|абхазию|сочи|тунис|индию|дубай|анталью)|во вьетнам|на (?:мальдивы|кубу|пхукет|бали|море)',
            'city'=>'(?:(?:с вылетом|вылет) )?из (?:москвы|казани|уфы|санкт-петербурга|петербурга|спб|питера|новосибирска|минеральных вод|екатеринбурга|самары|перми|челябинска|тюмени|сочи|краснодара|красноярска|нижнего новгорода)',
            'party'=>'на (?:одного|двоих|троих|четверых)|(?:[1-6]|двое|трое|четверо|два) взросл(?:ых|ый|ого)',
            'child'=>'(?:и |с )?ребен(?:ок|ком)(?: (?:[0-9]|1[0-7]) (?:год|года|лет))?',
            'date'=>'в (?:январе|феврале|марте|апреле|мае|июне|июле|августе|сентябре|октябре|ноябре|декабре)|(?:с |вылет )?(?:[1-9]|[12][0-9]|3[01]) (?:января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря)',
            'duration'=>'на (?:неделю|(?:[1-9]|[1-5][0-9]|60) (?:ночь|ночи|ночей|день|дня|дней))',
            'meal'=>'все включено|с завтраками',
            'budget'=>'(?:бюджет (?:до )?|до )[1-9][0-9]{0,2}(?: ?[0-9]{3})?(?: (?:тыс|тысяч))?(?: (?:рублей|руб|₽))?(?: на человека| за двоих)?',
        ];
        $text=trim($text,' ,');
        while($text!==''){
            foreach($tokens as $name=>$pattern){
                if(!preg_match('~\A(?:'.$pattern.')(?=[ ,]|\z)~u',$text,$match))continue;
                if(isset($fields[$name]))return false;
                $fields[$name]=$match[0];
                $text=ltrim(substr($text,strlen($match[0])),' ,');
                continue 2;
            }
            return false;
        }
        return true;
    }
}

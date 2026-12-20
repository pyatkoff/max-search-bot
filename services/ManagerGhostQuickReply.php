<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerAiDraftProposal.php';
require_once __DIR__.'/ManagerRequestService.php';
require_once __DIR__.'/BudgetParser.php';
require_once __DIR__.'/MealParser.php';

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
        if($draft===null){
            if(($context['media_unread']??null)!==false)return null;
            if($imageCount===0){
                $draft=self::definition($text);
                if($draft!==null){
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
        if($all[count($all)-2]['text']===MissingFieldQuestionService::question('nights')){
            if(count($all)<8||!preg_match('/\A([1-9]|[1-5][0-9]|60)(?:\h*[-–]\h*([1-9]|[1-5][0-9]|60))?\z/u',
                trim(end($all)['text']),$nights)||(isset($nights[2])&&(int)$nights[1]>(int)$nights[2]))return null;
            $fields[]='nights';
        }
        $tail=array_slice($all,-2*count($fields));
        foreach($fields as $i=>$field){
            if($tail[2*$i]['sender_type']!=='ai'||$tail[2*$i]['text']!==MissingFieldQuestionService::question($field)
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

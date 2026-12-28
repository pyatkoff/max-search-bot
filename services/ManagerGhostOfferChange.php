<?php
declare(strict_types=1);

require_once __DIR__.'/TravelNames.php';

/** A new term can be acknowledged without knowing the operator's current price. */
final class ManagerGhostOfferChange
{
    private const MONTHS=['января','февраля','марта','апреля','мая','июня','июля','августа','сентября','октября','ноября','декабря'];

    private const ORDINALS=[
        1=>['первый','первого','первому'],2=>['второй','второго','второму'],
        3=>['третий','третьего','третьему'],4=>['четвертый','четвертого','четвёртому'],
        5=>['пятый','пятого','пятому'],
    ];

    /** A link sent by the manager establishes a selection turn, not its contents.
     * Only the customer's own words can supply a variant number. */
    public static function linkedTurn(array $context,int $input): ?int
    {
        $messages=$context['messages']??[];
        $prev=$messages[count($messages)-2]??null;
        $id=$prev['id']??null;
        if(!is_int($id)||$id<1||$id>=$input||($prev['sender_type']??null)!=='manager'||!is_string($prev['text']??null)
            ||!is_array($context['selection_snapshots']??null)||($context['ghost_trip_state']['sent_link_message_ids']??null)!==[$id]
            ||count($context['selection_snapshots']??[])!==1)return null;
        $snapshot=$context['selection_snapshots'][0]??[];
        if(($snapshot['source']??null)!=='qui_quo_public_selection'||!is_array($snapshot['source_messages']??null)
            ||count($snapshot['source_messages'])!==1
            ||($snapshot['source_messages'][0]['message_id']??null)!==$id
            ||($snapshot['source_messages'][0]['sender_type']??null)!=='manager'
            ||!preg_match('~\A(?:(?:варианты|подборка|подробнее)[:\s]+)?\[(?:подборка прочитана|ссылка на подборку не прочитана)\]\z~iuD',trim($prev['text']??'')))return null;
        return $id;
    }

    /** ManagerGhostQuickReply already checked the complete ordered text window. */
    private static function followup(array $rows,string $text,array $context): ?array
    {
        if(!empty($context['media_unread'])||!empty($context['photo_evidence']))return null;
        $input=array_pop($rows);
        $link=self::linkedTurn($context,$input['id']);
        if(!empty($context['selection_snapshots'])&&$link===null)return null;
        $ids=[$input['id']];
        $prev=array_pop($rows);
        if(($prev['sender_type']??null)==='customer'){
            // Combine only an immediately preceding fragment that the same
            // complete-turn grammar can account for. Do not ignore a qualifier.
            if(!empty($prev['media_unread'])||strlen($prev['text'])>200||str_contains($prev['text'],'?'))return null;
            $part=self::plain($prev['text']);
            if($part==='')return null;
            $text=$part.' '.$text;
            array_unshift($ids,$prev['id']);
            $prev=array_pop($rows);
        }
        if(!empty($prev['media_unread'])||($prev['sender_type']??null)!=='manager'||$prev['id']<=($context['ghost_trip_state']['boundary_message_id']??0))return null;
        if(!self::safeHistory($rows,$context))return null;
        array_unshift($ids,$prev['id']);
        $prior=self::plain($prev['text']);
        if(!$rows&&$prior==='здравствуйте'&&empty($context['request_profile'])&&empty($context['working_selection'])
            &&preg_match('/\Aкогда (?:придет|поступит|ждать) возврат (?:предоплаты|денег) за отмененный тур\z/uD',$text)){
            return ['Срок возврата зависит от того, отправлены ли уже деньги. Вам подтвердили отправку средств или пока только отмену тура?',$ids];
        }
        $offer=preg_match('/\A(?:как вам (?:подборка|варианты)|(?:предложение|подборка) отправлен[ао]|'
            .'(?:отправил[аи]?|направил[аи]?) (?:вам )?(?:подборку|варианты|предложение)|какой вариант (?:выбрали|понравился))\z/uD',$prior);
        if(!$offer&&preg_match('/\Aвылет (?:\d{1,2}\.\d{2}|\d{1,2} (?:'.implode('|',self::MONTHS).'))\z/uD',$prior)){
            $when=self::departureCorrection($text,$input['text'],!$rows&&empty($context['request_profile']));
            return $when===null?null:[$when,$ids];
        }
        if(!$offer&&$link===null)return null;
        $open=!$rows&&empty($context['request_profile'])&&empty($context['working_selection'])
            &&preg_match('/подборк|вариант/u',$prior);
        $result=self::forOffer($text,str_contains($input['text'],'?'),null,$open);
        return $result===null?null:[$result,$ids];
    }

    /** A CRM stage or a quoted amount cannot override a real message. Promise
     * sources identify possible authors, so check the messages themselves. */
    private static function safeHistory(array $rows,array $context): bool
    {
        if(!empty($context['promise_sources']['sources_truncated']))return false;
        foreach($rows as $row){
            if($row['id']<=($context['ghost_trip_state']['boundary_message_id']??0))continue;
            if(!empty($row['media_unread'])||preg_match('~отказ|отмен|не\s*(?:пиш|писать|звон|беспоко|связыва|актуаль)'
                .'|стоп|отпис|купил|заброниров|оплатил|оплачен|подтвержд[её]н|возврат|предоплат|трансфер'
                .'|проверю|уточню|сообщу|пришлю|забронирую|\[ссылка|https?://~iu',$row['text']))return false;
        }
        return true;
    }

    private static function plain(string $text): string
    {
        return str_replace('ё','е',mb_strtolower(trim($text," \t\r\n.?!"),'UTF-8'));
    }

    private static function forOffer(string $text,bool $question,?string $card,bool $open=false): ?string
    {
        // Echo only an explicit ordinal, never an inferred hotel, room or amount.
        $variant='';
        foreach(self::ORDINALS as $n=>[$nom,$gen,$dat]){
            $remaining=preg_replace('~(?:\A| )(?:'.$nom.' вариант|у '.$gen.' варианта|вариант №? ?'.$n.')(?:[,.!]? |\z)~u',' ',$text,1,$count);
            if($count){
                $variant=$dat.' ';
                $text=trim($remaining);
                break;
            }
        }
        if(preg_match('/\A(?:а )?(?:цена|стоимость)(?: на сегодня)? (?:еще )?актуальна(?: на сегодня)?\z/uD',$text)){
            $first=$variant===''?'Цена':'По '.$variant.'варианту цена';
            return $first.' на сегодня пока не подтверждена. Нужен свежий расчёт на те же даты, с тем же номером и питанием, включая обязательные доплаты.';
        }
        $payment=preg_match('/\bкак (?:его )?оплатить\z/uD',$text);
        if($text==='как оплатить'||$text==='как его оплатить'){
            return ($open&&$variant===''?'Какой вариант вы выбрали? ':'')
                .'До оплаты нужно подтвердить итоговую сумму и сверить способ оплаты и реквизиты с договором.';
        }
        // A process question is not an instruction to book. Only an explicit
        // decision may include a separate payment question in the same turn.
        $process=preg_match('/\A(?:а )?как (?:(?:можно )?(?:(?:купить|забронировать)(?: (?:этот )?тур)?|его (?:купить|забронировать))'
            .'|проходит покупка(?: тура)?)\z/uD',$text);
        $ready=(!$question||$payment)&&preg_match('/\A(?:(?:готов[аы]?|хочу|хотим) (?:бронировать|забронировать|купить)(?: тур)?'
            .'|бронируем)(?:[.! ,]+как (?:его )?оплатить)?\z/uD',$text);
        if($process||$ready){
            $choice=$open&&$variant===''?'Какой вариант из подборки вас интересует? ':'';
            $first=$variant===''?'Сначала':'По '.$variant.'варианту сначала';
            return $choice.$first.' нужно сверить даты и состав туристов, проверить наличие мест и итоговую цену с обязательными доплатами. '
                .($payment?'Условия оплаты и отмены, включая способ и срок платежа, нужно сверить с договором. До сверки суммы и реквизитов ничего не переводите. '
                    :'Перед подписанием договора уточните условия оплаты и отмены. ')
                .'Для брони нужно отдельное подтверждение туроператора. Затем сверьте документы на поездку.';
        }
        if($variant===''&&preg_match('/\A(?:а )?(?:трансфер (?:включен|входит)(?: в (?:эту )?(?:стоимость|цену|тур))?|в (?:эту )?(?:стоимость|цену) входит трансфер)\z/uD',$text)){
            if($card!==null&&str_contains($card,'трансфер')){
                // Typed renderer lines only. A second mention or a free-form
                // qualification may change the meaning of the inclusion.
                if(substr_count($card,'трансфер')!==1)return null;
                if(preg_match('/^включено: (групповой|индивидуальный) трансфер\.?$/mu',$card,$m)){
                    return 'В карточке тура указан '.$m[1].' трансфер. Маршрут и время встречи нужно сверить с туроператором.';
                }
                if(!preg_match('/^(?:перелёт, трансфер и страховка включены\.|включено: трансфер\.?)$/mu',$card))return null;
                return 'В карточке тура трансфер указан в составе стоимости. Маршрут и тип трансфера нужно сверить с туроператором.';
            }
            return 'По общей цене этого не определить. В составе тура нужно проверить, включён ли трансфер из аэропорта в отель и обратно.';
        }
        return null;
    }

    /** A correction is a new lower bound, never a confirmed flight or a firm date. */
    private static function departureCorrection(string $text,string $original,bool $askEnd=false): ?string
    {
        if(str_contains($original,'?')||!preg_match('/\A(?:(?:нет|у вас не те(?: даты)?|даты не те)[, ]+)?'
            .'(?:(?:нужен )?вылет )?(с|со|только) (\d{1,2})(?:\.(\d{2})| ([а-я]+))\z/uD',$text,$m))return null;
        $day=(int)$m[2];
        $month=isset($m[4])?(array_flip(self::MONTHS)[$m[4]]??-1)+1:(int)$m[3];
        if(!checkdate($month,$day,2001))return null;
        $when=($m[1]==='только'?'только':($day===2?'со':'с')).' '.$day.' '.self::MONTHS[$month-1];
        if($askEnd&&$m[1]!=='только')return "Вылет $when. До какого числа включительно можно рассматривать вылеты?";
        return "Вылет $when. На новые даты нужно заново проверить рейсы, наличие номеров и итоговую стоимость тура.";
    }

    /** Only the two adjacent turns in the already filtered, complete text history. */
    public static function answer(array $rows,string $text,array $context): ?array
    {
        $state=$context['ghost_trip_state']??[];
        if(!in_array($state['crm_stage']??null,['new','working','clarifying','selecting','offer_sent','waiting_customer','follow_up'],true)
            ||!empty($context['manager_promises'])||($context['request_profile']['status']??'fresh')!=='fresh')return null;
        if(!empty($state['current_price_verified']))return null;
        $followup=self::followup($rows,$text,$context);
        if($followup!==null)return $followup;
        $last=array_pop($rows);
        $prev=array_pop($rows);
        if(!$prev||$prev['id']<=($state['boundary_message_id']??0)||$prev['sender_type']!=='manager')return null;
        foreach($rows as $row){
            if($row['sender_type']==='customer'&&preg_match('/отказ|отмен|не\s*(?:пиш|писать|звон|беспоко|связыва|актуаль)|стоп|отпис|купил|заброниров|оплатил/iu',$row['text']))return null;
        }
        $prior=mb_strtolower(trim($prev['text']),'UTF-8');
        $card=($state['sent_card_message_ids']??null)===[$prev['id']]
            &&preg_match('/\A[^\n]+\n(?:от )?[\d ]+(?:,\d{1,2})? [₽€$] за [^\n]+\n📅 [^\n]+ · \d{1,2} ноч(?:ь|и|ей)\n✈/u',$prior)
            &&str_contains($prior,'актуальность цены не проверена.')&&!str_contains($prior,'демо:');
        if(!$card&&(!empty($prev['media_unread'])||!empty($context['media_unread'])))return null;
        // A currency sign alone could be a deposit, a refund, or the price of a single night.
        $quoted=$card?false:preg_match('/\Aтур на \d{1,2} ноч(?:ь|и|ей)(?: с вылетом (\d{1,2})\.(\d{2}))?'
            .'(?:,? (?:стоимость|цена|за)| [—–-]) [\d ]+ (?:₽|рублей|руб)\.?\z/uD',$prior,$quote);
        $priced=$card||$quoted;
        $ids=[$prev['id'],$last['id']];
        // A single, delivered card and one exact replacement origin. Never quote a fare for the new route.
        if($card && preg_match('/^✈️? ([^·\n]+) · /mu',$prior,$flight)
            && preg_match('/\A(?:а )?(?:если )?из (.+)\z/uD',$text,$change)){
            $old=TravelNames::field($flight[1]);
            $new=TravelNames::field($change[1]);
            if(($old['kind']??null)!=='city')return null;
            if(($new['kind']??null)==='city'&&$old['catalog']!==$new['catalog']){
                $from=TravelNames::genitive($new['catalog']);
            }elseif(($new['kind']??null)==='airport'){
                $from='аэропорта '.$new['iata'];
            }
            if(!empty($from))return ["Для вылета из $from на те же даты нужно проверить рейсы и пересчитать тур. Из-за расписания может измениться число ночей в отеле.",$ids];
        }
        if($priced){
            if(self::safeHistory($rows,$context)&&empty($context['photo_evidence'])&&empty($context['selection_snapshots'])){
                $followup=self::forOffer($text,str_contains($last['text'],'?'),$card?$prior:null);
                if($followup!==null)return [$followup,$ids];
            }
            if(preg_match('/\A(?:а )?(?:если )?(?:на )?([1-9]|[12][0-9]|30) (ночь|ночи|ночей)(?: сколько (?:будет|стоит|получится))?\z/uD',$text,$m)){
                $n=(int)$m[1];
                $word=$n%10===1&&$n!==11?'ночь':($n%10>=2&&$n%10<=4&&($n<12||$n>14)?'ночи':'ночей');
                if($word!==$m[2]||preg_match_all('/\b(\d{1,2}) ноч(?:ь|и|ей)\b/u',$prior,$old)!==1
                    ||(int)$old[1][0]===$n)return null;
                return ["На $n $word нужен отдельный расчёт. Цена за ночь может меняться в зависимости от дат, поэтому по прежней сумме точную стоимость не определить.",$ids];
            }
            if(($card||isset($quote[1]))&&preg_match('/\A(?:а )?(в египет|в турцию|в таиланд|в оаэ|на мальдивы) на (?:эти|те) же даты\z/uD',$text,$m)){
                $where=match($m[1]){'в египет'=>'в Египет','в турцию'=>'в Турцию','в таиланд'=>'в Таиланд','в оаэ'=>'в ОАЭ','на мальдивы'=>'на Мальдивы'};
                return ["Для поездки $where на те же даты нужно отдельно проверить рейсы и стоимость тура. В прежнем расчёте могут отличаться условия перелёта и проживания.",$ids];
            }
            if(preg_match('/\A(?:а )?(?:можно |можете |прошу )?(?:рассчитать|посчитать|посмотрите|рассчитайте|посчитайте) другой отель на (?:эти|те) же даты\z/uD',$text)){
                return ['Для сравнения с другим отелем на те же даты важно сверить категорию номера, питание и итоговую стоимость за весь тур.',$ids];
            }
        }
        // A bare "с DD.MM" can mean payment, return or check-in. Require departure context.
        $departure=preg_match('/\A(?:с какой даты (?:возможен вылет|можете вылететь)|когда (?:планируете вылет|можете вылететь))\?\z/uD',$prior);
        if(str_contains($last['text'],'?')||(!$departure&&(!isset($quote[1])||!checkdate((int)$quote[2],(int)$quote[1],2001))))return null;
        $draft=self::departureCorrection($text,$last['text']);
        return $draft===null?null:[$draft,$ids];
    }
}

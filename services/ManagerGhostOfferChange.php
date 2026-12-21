<?php
declare(strict_types=1);

require_once __DIR__.'/TravelNames.php';

/** A new term can be acknowledged without knowing the operator's current price. */
final class ManagerGhostOfferChange
{
    private const MONTHS=['января','февраля','марта','апреля','мая','июня','июля','августа','сентября','октября','ноября','декабря'];

    /** Only the two adjacent turns in the already filtered, complete text history. */
    public static function answer(array $rows,string $text,array $context): ?array
    {
        $state=$context['ghost_trip_state']??[];
        if(!in_array($state['crm_stage']??null,['new','working','clarifying','selecting','offer_sent','waiting_customer','follow_up'],true)
            ||!empty($context['manager_promises'])||($context['request_profile']['status']??'fresh')!=='fresh')return null;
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
        if(!preg_match('/\A(?:вылет )?(с|со|только) (\d{1,2})\.(\d{2})\z/uD',$text,$m))return null;
        $day=(int)$m[2];$month=(int)$m[3];
        if(!checkdate($month,$day,2001))return null;
        $prefix=$m[1]==='только'?'только':($day===2?'со':'с');
        $when=$prefix.' '.$day.' '.self::MONTHS[$month-1];
        return ["Для вылета $when нужно сверить доступные рейсы и стоимость тура на новые даты.",$ids];
    }
}

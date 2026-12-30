<?php
declare(strict_types=1);

require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/Manager3TurnSignals.php';
require_once __DIR__.'/ModeledConversionTextSignals.php';
require_once __DIR__.'/Manager3TripFit.php';

/** Bounded hints for ordering only. Never resolve a turn or authorize contact from them. */
final class Manager3IdeaInterest
{
    /** Use the already admitted last human input. Never retain its text or metadata.
     * @return array{id:int,at:int,interest:?string,booking_question?:true,trip?:array,end?:int}|null */
    public static function evidence(array $row): ?array
    {
        $at = ConversationRecordClock::read($row['input_meta'] ?? null);
        $id = (int)($row['input_id'] ?? 0);
        if ($at === null || $id < 1) return null;
        $meta = json_decode($row['input_meta'],true,32);
        if (!self::direct($meta)) return null;
        $text=(string)($row['input_text'] ?? '');
        $out=['id'=>$id,'at'=>$at,'interest'=>self::interest($text,$meta,$bookingQuestion)];
        if ($bookingQuestion) $out['booking_question']=true;
        if (empty($meta['attachments']) && !isset($meta['edited_at']) && mb_strlen($text,'UTF-8')<=256
            && !in_array($out['interest'],['decline','pause','price','ping','courtesy'],true)
            && !in_array(Manager3TurnSignals::classify($text,$meta),['support','declined'],true)) {
            $trip=Manager3TripFit::request($text,$at);
            // A concrete departure and length answer the manager's date question.
            // Keep bare dates, incomplete ranges and hypothetical plans neutral.
            if ($out['interest']===null && isset($trip['from'],$trip['min_nights']) && $trip['from']>$at
                && empty($trip['unresolved']) && preg_match('~\A\s*с\s+\d{1,2}\s+\pL+(?:\s+20\d\d)?\s+на\s+'
                    .'\d{1,2}(?:\s*[-–—]\s*\d{1,2})?\s+ноч(?:ь|и|ей)[.! ]*\z~iu',$text)) {
                $out['interest']='request';
                $out['end']=$trip['from']+86400;
            }
            // A reference to a prior quote or request cannot confirm the new dates on its own.
            if (preg_match('~\b(?:те *же|эти *же|такие *же|прежние) (?:дат\pL*|срок\pL*|числ\pL*|услови\pL*)\b~iu',$text)) {
                $trip['unresolved']=true;
            }
            $destination=Manager3TripFit::destination($text);
            if ($destination!==null) $trip['destination']=$destination;
            if ($trip) $out['trip']=$trip;
        }
        // A standalone date range can expire. Never parse a complaint,
        // alternatives, a return problem or a year inferred in the past.
        if (empty($meta['attachments']) && preg_match('/\A\s*(\d{1,2})\s*[-–—]\s*(\d{1,2})\s+'
            .'(января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря)'
            .'(?:\s+(20\d\d))?\s*\.?\s*\z/iu',$text,$parts)) {
            $months=explode(' ','января февраля марта апреля мая июня июля августа сентября октября ноября декабря');
            $month=array_search(mb_strtolower($parts[3],'UTF-8'),$months,true)+1;
            $day=(new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0);
            $year=(int)($parts[4] ?? $day->format('Y'));
            if ((int)$parts[1]>0 && (int)$parts[1]<=(int)$parts[2] && checkdate($month,(int)$parts[2],$year)) {
                $end=$day->setDate($year,$month,(int)$parts[2])->modify('+1 day')->getTimestamp();
                if (isset($parts[4]) || $end>$at) $out['end']=$end;
            }
        }
        return $out;
    }

    private static function direct(array $meta): bool
    {
        return ($meta['type'] ?? 'message') === 'message' && empty($meta['is_deleted']) && empty($meta['is_bot'])
            && empty($meta['forwarded']) && empty($meta['is_forwarded']) && empty($meta['forward_origin'])
            && (empty($meta['linked_message']) || ($meta['linked_message']['type'] ?? null) === 'reply');
    }

    public static function classify(string $text, array $metadata): ?string
    {
        return self::interest($text,$metadata);
    }

    private static function interest(string $text,array $metadata,?bool &$bookingQuestion=null): ?string
    {
        // The obligations read has one extra character to detect a clipped reversal.
        if (mb_strlen($text,'UTF-8')>256 || !self::direct($metadata)
            || preg_match('~[«»"“”„>]|https?:~iu',$text)) return null;
        $text = trim(preg_replace('~\s+~u',' ',$text) ?? '');
        if ($text === '' || $text[0] === '/') return null;
        if (!empty($metadata['attachments'])) {
            // Only a self-contained question in the caption. Nothing inferred from the file.
            return preg_match('~\A(?:можно|расскажите) подробнее (?:по этому|об этом) '
                .'(?:предложению|предложении|варианту|варианте|туру|туре)\s*[?.!]*\z~iu',$text) ? 'offer' : null;
        }
        $type = Manager3TurnSignals::classify($text,$metadata);
        if ($type === 'support' || $type === 'declined') return null;
        if ($type === 'booking' || $type === 'courtesy') return $type;
        if (preg_match('~\A👌\x{FE0F}?[\x{1F3FB}-\x{1F3FF}]?\z~u',$text)) return 'courtesy';
        if (preg_match('~\A[! ]*[?？][?？! ]*\z~u',$text)) return 'ping';

        // A trailing question or a request for alternatives changes the action.
        $lead = '(?:(?:здравствуйте|добрый день|спасибо(?: большое)?|да|нет|мы|я|нам|мне|пока|уже)[,! .]+)*';
        if (preg_match('~\A'.$lead.'(?:не (?:поедем|едем|актуально|будем (?:бронировать|покупать|ехать))'
            .'|(?:больше )?не ?актуально|решили не ехать|поездка отменяется|отказ(?:ываемся|ались) от (?:тура|поездки)'
            .'|тур (?:нам )?не нужен|(?:купили|забронировали)(?: тур)? (?:в другом месте|у других|в другом агентстве))'
            .'(?:[,.! ]+спасибо)?[.!… ]*\z~iu',$text)) return 'decline';
        if (preg_match('~\A'.$lead.'(?:(?:ознакомил(?:ся|ась|ись)|посмотрел[аи]?)[,.! ]+)?'
            .'(?:(?:мы|я|ещ[её]|пока) )*(?:(?:по)?дума(?:ем|ю)|будем думать|обсудим)'
            .'(?:[ ,.!]+(?:спасибо|ещ[её]|пока|(?:мы )?(?:напишем|ответим|сообщим)))?[.!… ]*\z~iu',$text)) return 'pause';
        if (preg_match('~\A'.$lead.'(?:варианты |это |для нас |для меня )*(?:слишком |очень |немного )?'
            .'(?:дорог(?:о|ие|овато|оваты|ой|ая)(?: (?:варианты|тур|отель))?|выше бюджета|не по бюджету)'
            .'(?:[ ,]+(?:для нас|для меня|спасибо))?[.!… ]*\z~iu',$text)) return 'price';

        if (preg_match('~\b(?:если|говорят|раньше|уже купили|купили в другом месте|не надо|не нужно|не хотим'
            .'|не будем|не поедем|не интересует|не подбирайте|не ищите|отменили|не ?актуально|в прошлом году)\b~iu',$text)) return null;
        $signals = ModeledConversionTextSignals::scan($text);
        if ($signals['explicit_decline']) return null;
        // Explicit price and party after a handoff indicate continued demand.
        // Neither the full group size nor a total RUB budget follows from it.
        if (empty($metadata['is_hidden']) && empty($metadata['is_spam'])
            && empty($metadata['linked_message']) && !isset($metadata['edited_at'])
            && preg_match('~\A(?:цена|бюджет) (?:до )?[1-9]\d{1,3} *тыс\.?(?: (?:руб\.?|₽))? на '
                .'(?:двоих|троих|четверых|[1-6] (?:чел\.?|взрослых))[.!?]*\z~iu',$text)) return 'request';
        // Only a complete question about how to buy, never the state of an existing booking.
        if (empty($metadata['is_hidden']) && empty($metadata['is_spam']) && !isset($metadata['edited_at'])
            && preg_match('~\A(?:(?:а|и|подскажите|пожалуйста|спасибо|здравствуйте|добрый день)[ ,.!]+){0,3}'
                .'(?:как (?:у вас )?(?:(?:происходит|проходит) (?:у вас )?бронирование(?: тура)?'
                .'|бронирование(?: тура)? (?:происходит|проходит))(?: у вас)?'
                .'|как (?:(?:можно|мне|нам|у вас) ){0,2}(?:забронировать(?: (?:этот )?(?:тур|вариант|отель))?'
                .'|(?:купить|оформить) (?:этот )?тур|оформить бронь(?: на (?:этот )?тур)?)'
                .'|что (?:нужно|требуется) для бронирования(?: тура)?)'
                .'(?:[ ,]+пожалуйста)?[ .?!…]*\z~iu',$text)) {
            $bookingQuestion=true;
            return 'offer';
        }
        if (preg_match('~\Aможно (?:ли )?оплатить[ ?!.]*\z~iu',$text)) return 'offer';
        if (preg_match('~\b(?:как (?:можно )?оплатить|какая предоплата|можно (?:ли )?оплатить (?:картой|частями)'
            .'|подробнее (?:по этому (?:предложению|варианту|туру)|об этом (?:предложении|варианте|туре))'
            .'|(?:можно(?: ли)?|можете) добавить (?:ещ[её] )?реб[её]нка'
            .'|(?:какая (?:цена|стоимость)|сколько стоит|есть ли места) (?:на |в )?(?:этот|этом|тот|том|первый|второй) (?:тур|вариант|отел[ье]))\b~iu',$text)) return 'offer';
        if ($signals['price_alternative_continued_search'] || count($signals['criteria_families'])>=2
            || preg_match('~\b(?:(?:есть(?: ли)?|можно(?: ли)?|посмотрите|подберите|покажите|поищите|найдите|можете подобрать)'
                .' (?:нам |мне |что-нибудь |варианты |вариант |что-то )*(?:(?:по)?дешевле|бюджетнее)'
                .'|(?:по)?дешевле(?: есть)?(?= *\?)'
                .'|(?:можно(?: ли)?|можете) подобрать (?:нам |мне )?тур|за подбором тура'
                .'|(?:подберите|рассчитайте|посчитайте|пришлите|ищем|ищу) (?:нам |мне )?(?:тур|варианты|подборку|стоимость)'
                .'|(?:сколько стоит|цена на|стоимость) тур)\b~iu',$text)) return 'request';
        return null;
    }
}

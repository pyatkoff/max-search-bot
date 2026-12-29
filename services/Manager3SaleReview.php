<?php
declare(strict_types=1);
require_once __DIR__.'/Manager3TurnSignals.php';

/** Short-lived, private evidence for checking an unfinished purchase.
 * The only output is a review flag. Never carry a price, send or reply permission forward. */
final class Manager3SaleReview
{
    private const WINDOW=48*3600;

    public static function observe(array &$state,array $row,array $meta,int $at,int $now,bool $futureOffer): bool
    {
        $previous=$state;
        $state=[];
        $manager=$row['sender_type']==='manager';
        $body=trim(preg_replace('/\s+/u',' ',$row['body']) ?? '');
        $restart=!$manager && in_array($meta['type'] ?? 'message',['message','start','bot_started'],true)
            && preg_match('~^/start(?: \S+)?$~iD',$body);
        if ($at<=$now-2*self::WINDOW || (!$restart && ($meta['type'] ?? 'message')!=='message')
            || !empty($meta['forwarded']) || !empty($meta['forward_origin']) || !empty($meta['is_forwarded'])
            || !empty($meta['is_spam']) || !empty($meta['is_hidden']) || isset($meta['edited_at'])
            || !empty($meta['attachments']) || !empty($meta['linked_message'])
            || ($manager && ((string)$row['sender_id']!==(string)$row['manager_id']
                || !trim((string)$row['external_message_id'])))) return false;
        if ($manager && $futureOffer) {
            $state=['offer'=>$at];
            return false;
        }
        if (!isset($previous['offer']) || $at-$previous['offer']>self::WINDOW
            || $body==='' || mb_strlen($body,'UTF-8')>512) return false;
        // A service restart cannot renew or manufacture a purchase decision.
        if ($restart) {
            $state=$previous;
            return false;
        }
        if (Manager3TurnSignals::resolved($body)
            || preg_match('~[«»"“”>]|https?:|📅|🔥|\b(?:если|нет мест|мест нет|не (?:хочу|можем|будем|надо|нужно|подходит)'
                .'|неактуальн\pL*|передумал\pL*|отмен\pL*|отказ\pL*|решили|сами|напом\pL*|возвращаюсь'
                .'|забронировал\pL*|оформили|оплатил\pL*|купил\pL*|оплата (?:получена|прошла|поступила)'
                .'|оплачено|подтвержден\pL* (?:бронирование|бронь)|бронь подтверждена|бронирование подтверждено)\b~iu',$body)) return false;
        if (!$manager) {
            $clarification=preg_replace('~\b(?:доп ?оплат|доплат|сборов) не будет\b~iu','доплата',$body);
            if (preg_match('~\b(?:не|нет|никто|раньше|сказал\pL*|говорят|возможно|подума\pL*|подходит ли|понравил\pL* ли)\b~iu',
                isset($previous['intent']) ? $clarification : $body)) return false;
            $choice=preg_match('~\b(?:вариант|отель|тур)\b.{0,30}\b(?:понравил\pL*|подходит)\b|\b(?:выбрали|выбрал[а]?)\b~iu',$body);
            $intent=Manager3TurnSignals::classify($body,$meta)==='booking'
                || preg_match('~\bкак (?:можно |нам |мне )?(?:купить|забронировать|оплатить) (?:этот |выбранный )?(?:тур|вариант|отель)\b~iu',$body)
                || ($choice && preg_match('~\b(?:бронь|аванс|предоплат\pL*|забронировать|бронировани\pL*)\b~iu',$body));
            if ($intent) {
                $state=['offer'=>$previous['offer'],'intent'=>$at];
                return false;
            }
            // Before the decision, allow a clarification about the proposed tour.
            // After it, only explicit booking details may keep the decision alive.
            if (!preg_match('~\b(?:багаж\pL*|ручная кладь|трансфер\pL*|страхов\pL*|включен\pL*|доплат\pL*|топливн\pL*'
                .'|паспорт\pL*|договор\pL*|фото подойдет|завтра (?:отправлю|пришлю)|какие документы)\b~iu',$body)
                && !preg_match('~^(?:хорошо[,! ]*)?спасибо[!. ]*$~iu',$body)) return false;
        } elseif (isset($previous['answered']) && empty($previous['question'])) {
            // A second outbound cannot restart the clock or repeat a follow-up.
            return false;
        }
        $state=$previous;
        $state['question']=!$manager;
        if (!$manager || !isset($previous['intent'])) return false;
        $state['answered']=true;
        return $at<=$now-1800 && $previous['intent']>$now-self::WINDOW;
    }
}

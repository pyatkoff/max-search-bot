<?php
declare(strict_types=1);

/** Presentation hints for one current customer turn. No history or delivery decisions. */
final class Manager3TurnSignals
{
    public static function classify(string $text, array $metadata): string
    {
        // The extra character indicates a clipped turn. Its omitted tail could reverse the meaning.
        if (mb_strlen($text, 'UTF-8') >= 1025 || ($metadata['type'] ?? 'message') !== 'message'
            || !empty($metadata['is_deleted']) || !empty($metadata['is_bot'])
            || !empty($metadata['forwarded']) || !empty($metadata['forward_origin']) || !empty($metadata['is_forwarded'])
            || (!empty($metadata['linked_message']) && ($metadata['linked_message']['type'] ?? null) !== 'reply')) return 'reply';
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '' || preg_match('/[«»"“”„>]|https?:/iu', $text)) return 'reply';

        if (self::incident($text)) return 'support';
        if (self::booking($text)) return 'booking';
        if (!empty($metadata['attachments'])) return 'reply';
        // Only a self-contained request to stop contact. A channel preference is not an opt-out.
        if (preg_match('~\A(?:спасибо[ ,.!]+)?(?:пожалуйста[ ,]+)?(?:прошу )?(?:(?:больше|мне) ){0,2}'
            .'не (?:пишите|писать|беспокойте|беспокоить|связывайтесь|связываться)'
            .'(?:[ ,]+(?:больше|мне|меня|со мной|пожалуйста)){0,3}[ .!…]*\z~iu', $text)) return 'declined';
        if (empty($metadata['linked_message'])
            && preg_match('~\A(?:(?:спасибо(?: большое)?|большое спасибо|благодарю|и вам)[ .!…]*(?:[🙏👍][ .!…]*)*'
                .'|(?:[🙏👍][ .!…]*)+)\z~iu', $text)) return 'courtesy';
        return 'reply';
    }

    private static function incident(string $text): bool
    {
        // A hypothetical, reported or resolved incident is not evidence of a current emergency.
        if (preg_match('~\b(?:если|вдруг|допустим|например|раньше|когда-то|в прошлый раз|в прошлом году'
            .'|правда,? что|читал[аи]?|говорят|в отзывах|пишут|не срочно|(?:уже|вс[её]) (?:решили|решилось|хорошо)'
            .'|проблема решена|вс[её] в порядке)\b~iu', $text)) return false;
        if (preg_match('~\A(?:(?:срочно|помогите)[!,. ]+)?(?:(?:у нас )?(?:вылет|рейс) через '
            .'(?:полчаса|час|(?:[1-3]|два|три) часа?|[1-9]\d? минут[уы]?)'
            .'|(?:нас )?не пускают в отель|(?:мы )?застряли в аэропорту)(?=[ ,.!?…]|\z)~iu',$text)) return true;
        return preg_match('~\b(?:не (?:могу|можем) заселиться'
            .'|не (?:заселяют|заселили|могут заселить|(?:пускают|пустили) на (?:рейс|борт)|встретил трансфер)'
            .'|(?:в отеле|на ресепшене) не (?:видят|находят) (?:нашу )?бронь'
            .'|трансфер не (?:приехал|приш[её]л|забрал|встретил)|(?:прилетели|в аэропорту).{0,40}\bне встретил[аи]?'
            .'|(?:рейс|вылет) (?:отменили|отмен[её]н|задержали|задерживают)|(?<!не )отменили (?:наш )?рейс'
            .'|вылет (?:сегодня|через (?:час|полчаса|[1-9] час(?:а|ов)?)).{0,40}нет (?:билетов|документов|ваучера)'
            .'|(?<!не )(?:нужна скорая|вызовите скорую)'
            .'|(?<!не )(?:опоздал[аи]?|опаздыва(?:ю|ем)) на (?:рейс|самол[её]т)'
            .'|(?<!не )(?:потерял[аи]?|украли) (?:загран)?паспорт[аы]?'
            .')\b~iu', $text) === 1;
    }

    private static function booking(string $text): bool
    {
        // Accept an explicit decision, an instruction to pay, or the two in succession.
        $decision = '(?:(?:готов[аы]?|хочу|хотим|давайте) (?:за)?бронировать'
            .'|(?:давайте )?(?:за)?бронируем|(?:за)?бронируйте|забронируй'
            .'|готов[аы]? (?:оплатить|внести предоплату)|(?:давайте )?оформ(?:ляем|ляйте|лять)(?= (?:этот )?тур\b))'
            .'(?: (?:этот )?(?:тур|вариант|отель))?';
        $payment = '(?:куда (?:внести предоплату|перевести (?:деньги|предоплату)|оплатить)'
            .'|(?:пришлите|дайте|отправьте)(?:[ ,]+пожалуйста)?[ ,]+(?:мне |нам )?(?:ссылку|реквизиты) (?:на оплату|для оплаты))';
        return preg_match('~\A(?:здравствуйте[ ,.!]+)?(?:(?:да|хорошо|мы|я|тогда|пожалуйста)[ ,]+){0,3}'
            .'(?:'.$decision.'(?:[ ,.!]+'.$payment.'\??)?|'.$payment.'\??)(?:[ ,]+пожалуйста)?[ .!…]*\z~iu', $text) === 1;
    }
}

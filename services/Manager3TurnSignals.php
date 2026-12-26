<?php
declare(strict_types=1);

/** Presentation hints for one current customer turn. No history or delivery decisions. */
final class Manager3TurnSignals
{
    /** Telegram may persist /start as an ordinary message. Ignore only the
     * command or a single launch token, without moving the reply frontier. */
    public static function notRestartSql(string $alias): string
    {
        if(!in_array($alias,['m','x','h','t','last_input'],true))throw new InvalidArgumentException('invalid_message_alias');
        $text="LOWER(TRIM(REPLACE(REPLACE(REPLACE(COALESCE($alias.text,''),'\t',' '),'\n',' '),'\r',' ')))";
        return "($text<>'/start' AND (SUBSTR($text,1,7)<>'/start ' OR INSTR(TRIM(SUBSTR($text,8)),' ')>0))";
    }

    private static function directText(string $text, array $metadata): string
    {
        // The extra character indicates a clipped turn. Its omitted tail could reverse the meaning.
        if (mb_strlen($text, 'UTF-8') >= 1025 || ($metadata['type'] ?? 'message') !== 'message'
            || !empty($metadata['is_deleted']) || !empty($metadata['is_bot'])
            || !empty($metadata['forwarded']) || !empty($metadata['forward_origin']) || !empty($metadata['is_forwarded'])
            || (!empty($metadata['linked_message']) && ($metadata['linked_message']['type'] ?? null) !== 'reply')) return '';
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        return preg_match('/[«»"“”„>]|https?:/iu', $text) ? '' : $text;
    }

    public static function classify(string $text, array $metadata): string
    {
        $text = self::directText($text,$metadata);
        if ($text === '') return 'reply';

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

    /** A clarification is never an emergency or a booking decision on its own. */
    public static function continuation(string $text, array $metadata): ?string
    {
        if (!empty($metadata['attachments']) || !empty($metadata['linked_message'])) return null;
        $text = self::directText($text,$metadata);
        if ($text==='' || mb_strlen($text,'UTF-8')>160) return null;
        $prefix='~\A(?:(?:а|и|подскажите|пожалуйста)[ ,]+){0,3}';
        $end='(?:[ ,]+пожалуйста)?[ .?!…]*\z~iu';
        if (preg_match($prefix.'(?:что (?:нам |мне )?(?:теперь |дальше )?делать|как (?:нам |мне )?быть'
            .'|(?:куда|кому) (?:нам |мне )?(?:звонить|обращаться|позвонить)|помогите(?: нам| мне)?'
            .'|жд(?:у|[её]м)(?: (?:вашего |ваш )?ответа?)?|сколько (?:ещ[её] )?ждать|вы (?:тут|здесь|на связи)|ответьте'
            .'|с нами (?:реб[её]нок|дети)|нас (?:двое|трое|четверо|[1-9]))'.$end,$text)) return 'either';
        if (preg_match($prefix.'(?:(?:мы |я )?(?:уже |вс[её] ещ[её] )?(?:на (?:ресепшене|ресепшен|стойке регистрации)'
            .'|в (?:аэропорту|отеле|гостинице))|(?:стоим|жд[её]м) (?:уже )?\d{1,3} (?:минут[уы]?|час(?:а|ов)?))'.$end,$text)) return 'support_detail';
        if (preg_match($prefix.'(?:'.self::PAYMENT_QUESTION.'|на \d{1,2} (?:ночь|ночи|ночей|дней)'
            .'|какие (?:нужны документы|документы нужны)|куда (?:прислать|отправить) (?:данные|документы))'.$end,$text)) return 'booking_detail';
        return null;
    }

    private const PAYMENT_QUESTION = '(?:можно (?:ли )?(?:оплатить )?(?:картой|по карте|через сбп|частями)|как (?:можно )?оплатить|какая предоплата)';

    private const RESOLUTION = '~\b(?:(?:уже (?:вс[её] )?|вс[её] (?:уже )?)(?:решили|решилось|хорошо|уладили|разобрались)'
            .'|проблема решена|вс[её] в порядке|уже дома|вопрос закрыт|помощь (?:больше )?не нужна'
            .'|(?:нас|меня) (?:уже )?заселили|уже (?:заселились|оплатил[аи]?))\b~iu';

    public static function resolved(string $text): bool
    {
        return preg_match(self::RESOLUTION,$text)===1;
    }

    private static function incident(string $text): bool
    {
        // A new problem after resolution must still surface (e.g. hotel, then flight).
        $parts=preg_split(self::RESOLUTION,$text);
        $text=end($parts);
        // A conditional question after a stated incident does not undo that incident.
        $text=preg_split('~\bчто (?:нам |мне )?делать,? если\b~iu',$text,2)[0];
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
            .'|(?<!не )(?:отказали|отказывают|отказано) (?:нам |мне )?в заселении'
            .'|(?<!не )(?:отказались|отказываются) (?:нас |меня )?заселять'
            .'|(?:рейс|вылет) (?:отменили|отмен[её]н|задержан|задержали|задерживают)|(?<!не )отменили (?:наш )?рейс'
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
            .'(?:'.$decision.'(?:[ ,.!]+(?:'.$payment.'|'.self::PAYMENT_QUESTION.')\??)?|'.$payment.'\??)(?:[ ,]+пожалуйста)?[ .!…]*\z~iu', $text) === 1;
    }
}

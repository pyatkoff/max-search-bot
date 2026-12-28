<?php
declare(strict_types=1);

/** PRICE #2239. Existing @anytour photo captions only. No button or editorial changes. */
final class TelegramPriceCaption
{
    private const SHA = '642da71b70b0056796f6ecc763b1e55af3f97eff1ea7d2bbf1eda396fe21434d';

    private static function pins(): array
    {
        static $pins;
        if ($pins === null) {
            $raw = file_get_contents(__DIR__.'/telegram_price_caption_pins.json');
            if (!is_string($raw) || hash('sha256', $raw) !== self::SHA) return [];
            $pins = json_decode($raw, true, 5, JSON_THROW_ON_ERROR);
        }
        return $pins;
    }

    public static function allows(array $body): bool
    {
        if (PHP_SAPI !== 'cli' || array_keys($body) !== ['chat_id','message_id','caption','caption_entities','reply_markup']
            || $body['chat_id'] !== '-1001845835645' || !is_int($body['message_id'])
            || !is_string($body['caption']) || !is_array($body['caption_entities'])
            || !array_is_list($body['caption_entities']) || !mb_check_encoding($body['caption'], 'UTF-8')
            || strlen(mb_convert_encoding($body['caption'], 'UTF-16LE','UTF-8')) > 2048) return false;
        $pins = self::pins()[$body['message_id']] ?? null;
        if (!$pins) return false;
        [$editorial,$destination,$markup] = $pins;
        $url = $body['reply_markup']['inline_keyboard'][0][0]['url'] ?? null;
        if (!is_string($url) || hash('sha256',$url) !== $destination
            || $body['reply_markup'] !== ['inline_keyboard'=>[[['text'=>'✈️ Рассчитать на мои даты','url'=>$url]]]]) return false;
        $parts = explode("\n\n💰 ", $body['caption']);
        // The only unpriced form is the complete, byte-exact pinned editorial.
        // Partial price lines, a changed suffix or a changed keyboard still fail.
        if (!self::matchesEditorial($parts, $editorial)) return false;
        $canonical = [];
        foreach ($body['caption_entities'] as $entity) {
            if (!is_array($entity)) return false;
            if (($entity['type'] ?? '') === 'mention') {
                if (isset($entity['url']) || !is_int($entity['offset'] ?? null)
                    || ($entity['length'] ?? null) !== 12
                    || substr(mb_convert_encoding($parts[0],'UTF-16LE','UTF-8'), 2*$entity['offset'], 24)
                        !== mb_convert_encoding('@AnyTour_MSK','UTF-16LE','UTF-8')) return false;
                $entity['type'] = 'text_link';
                $entity['url'] = 'https://t.me/AnyTour_MSK';
            }
            ksort($entity,SORT_STRING);
            $canonical[] = $entity;
        }
        return !$canonical ? $markup === null : $markup === hash('sha256',
            json_encode($canonical,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }

    private static function matchesEditorial(array $parts, string $editorial): bool
    {
        return $parts[0] !== '' && hash('sha256', $parts[0]) === $editorial
            && (count($parts) === 1 || (count($parts) === 2 && self::validPrice($parts[1])));
    }

    public static function validPrice(string $block): bool
    {
        $pattern = '~\AОт (?:[1-9]\d{0,2}(?: \d{3}){0,2}(?:,\d{1,2})?) ₽ за двоих\n'
            .'✈️ Вылет из Москвы \d{2}\.\d{2}\.\d{4} · (?:[5-9]|1[0-4]) ночей\n👥 2 взрослых\n'
            .'🛏 ([^\p{C}\p{Zl}\p{Zp}₽💰]+)\n🍽 (?:Без питания|Завтраки|Завтрак и ужин|Полный пансион|Всё включено|Ультра всё включено)\n'
            .'Цена найдена мониторингом \d{2}\.\d{2}\.\d{4}, \d{2}:\d{2} МСК\. Стоимость и наличие могут измениться\.\z~uD';
        return preg_match($pattern,$block,$m) === 1 && trim($m[1]) !== ''
            && preg_match('~[#@]|(?:^|\s)(?:/|\$)[A-Za-z0-9_]+|(?:https?://|www\.)|[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,}\b|\d(?:[ ()+-]*\d){6}~iu',$m[1]) === 0;
    }
}

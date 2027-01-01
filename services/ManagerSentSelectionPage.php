<?php
declare(strict_types=1);

/** Bounded observation for one delivered manager message. Only capture() reads a page. */
final class ManagerSentSelectionPage
{
    private const VERSION = 1;
    private const MAX_MS = 1500;
    private const FIELDS = ['hotel','amount','display_rub','departure','date_from','nights','adults','children','room','meal'];
    private const MEALS = ['AI','UAI','FB','HB','BB','RO'];

    public static function eligible(string $managerText): bool
    {
        return self::sources($managerText, 1) !== [];
    }

    private static function sources(string $text, int $id): array
    {
        if (strlen($text) > 32768 || stripos($text, 'qui-quo.ru/') === false
            || preg_match('~[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]~u', $text) !== 0
            || preg_match_all('~qui-quo\.ru~i', $text) !== 1 || substr_count($text, '://') !== 1
            || !preg_match('~(?<![\pL\pN_/])https?://~iu', $text)) return [];
        require_once __DIR__.'/ManagerSelectionLinks.php';
        $sources = ManagerSelectionLinks::inMessage($text, $id, 'manager', '');
        return count($sources) === 1 && is_string($sources[0]['url']) ? $sources : [];
    }

    /**
     * Worker only. Caller verifies sender, project, message version and observation
     * window and binds the resulting facts to that exact row before storage.
     */
    public static function capture(int $conversationId, int $messageId, string $managerText,
        ?callable $transport = null, ?ManagerDraftMaterialBudget $budget = null, ?int &$reason = null): ?array
    {
        $reason = 20;
        if ($conversationId < 1 || $messageId < 1 || $budget?->remainingMilliseconds() === 0) return null;
        $sources = self::sources($managerText, $messageId);
        if (!$sources) return null;
        require_once __DIR__.'/ManagerSelectionSnapshot.php';
        $limit = new ManagerDraftMaterialBudget(min(self::MAX_MS, $budget?->remainingMilliseconds() ?? self::MAX_MS));
        $context = ['conversation_id'=>$conversationId, 'as_of_message_id'=>$messageId, 'messages'=>[
            ['id'=>$messageId, 'sender_type'=>'manager', 'text'=>$managerText],
        ]];
        try {
            $reason = 21;
            $view = ManagerSelectionSnapshot::read(['context'=>$context, 'selection_sources'=>$sources], $transport, $limit, strict:true);
            if ($limit->remainingMilliseconds() === 0) { $reason = 22; return null; }
            if ($view->completeMessageIds() !== [$messageId]) {
                $page = $view->forContext($context)['selection_snapshots'][0] ?? [];
                $status = $page['http_status'] ?? null;
                $reason = $status === null ? 23 : ($status === 200 ? 25 : 24);
                return null;
            }
            $reason = 26;
            $pages = $view->forContext($context)['selection_snapshots'] ?? [];
            if (count($pages) !== 1 || $pages[0]['offer_count'] !== count($pages[0]['offers'])) return null;
            $offers = [];
            foreach ($pages[0]['offers'] as $variant) {
                $hotel = trim(preg_replace('~\h*([1-5])\h*[*★⭐]\x{fe0f}?\z~u', ' $1★', $variant['hotel']));
                // Keep the previous hotel label while normalizing its abbreviation.
                // All other punctuation and identity checks still apply.
                $hotel = preg_replace('~\((ex|быв)\. +(?=\pL)~iu', '($1 ', $hotel);
                [$adults, $children, $room] = self::roomParty($variant['room_and_travellers']);
                $amount = $adults === null ? null : self::total($variant['price_text'], $adults, $children);
                // A bare numeral with currency is useful for coverage diagnostics.
                // Its basis is unknown and it must never be treated as a package price.
                $display = $amount ?? self::display($variant['price_text']);
                $offers[] = ['hotel'=>$hotel, 'amount'=>$amount,'display_rub'=>$display,
                    'departure'=>self::city($variant['departure_city']) ? $variant['departure_city'] : null,
                    'date_from'=>self::startDate($variant['dates_text']), 'nights'=>self::nights($variant['nights_text']),
                    'adults'=>$adults, 'children'=>$children, 'room'=>$room, 'meal'=>self::meal($variant['meal'])];
            }
            $snapshot = ['version'=>self::VERSION, 'observed_at_unix'=>strtotime($pages[0]['observed_at']),
                'ordinal_safe'=>self::ordinalSafe($offers), 'offers'=>$offers];
            if (!self::valid($snapshot)) return null;
            if ($limit->remainingMilliseconds() === 0 || $budget?->remainingMilliseconds() === 0) {
                $reason = 22;
                return null;
            }
            $reason = 0;
            return $snapshot;
        } catch (Throwable $ignored) {
            return null;
        }
    }

    /** Strict projection. Source binding, hash and temporal checks belong to the local reader. */
    public static function valid(mixed $snapshot): bool
    {
        if (!is_array($snapshot) || count($snapshot) !== 4 || ($snapshot['version'] ?? null) !== self::VERSION
            || !is_int($snapshot['observed_at_unix'] ?? null) || $snapshot['observed_at_unix'] <= 0
            || !is_bool($snapshot['ordinal_safe'] ?? null) || !is_array($snapshot['offers'] ?? null)
            || !$snapshot['offers'] || count($snapshot['offers']) > 12 || !array_is_list($snapshot['offers'])) return false;
        foreach ($snapshot['offers'] as $o) {
            if (!is_array($o) || count($o) !== count(self::FIELDS) || array_diff(self::FIELDS, array_keys($o))
                || !is_string($o['hotel']) || !self::hotel($o['hotel'])
                || ($o['departure'] !== null && (!is_string($o['departure']) || !self::city($o['departure'])))
                || ($o['room'] !== null && (!is_string($o['room']) || !self::room($o['room'])))
                || ($o['meal'] !== null && !in_array($o['meal'], self::MEALS, true))
                || ($o['date_from'] !== null && (!is_string($o['date_from']) || !self::date($o['date_from'])))
                || !self::number($o['nights'], 1, 60) || !self::number($o['adults'], 1, 20)
                || !self::number($o['children'], 0, 12) || !self::number($o['amount'], 10000, 10000000)
                || !self::number($o['display_rub'], 10000, 10000000)
                || ($o['amount'] !== null && $o['display_rub'] !== $o['amount'])
                || ($o['adults'] === null) !== ($o['children'] === null)
                || ($o['amount'] !== null && $o['adults'] === null)) return false;
        }
        return $snapshot['ordinal_safe'] === self::ordinalSafe($snapshot['offers'])
            && strlen(json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) <= 8192;
    }

    private static function number(mixed $n, int $min, int $max): bool
    {
        return $n === null || (is_int($n) && $n >= $min && $n <= $max);
    }

    /** The page parser flattens variants in document order, repeating their hotel's name. */
    private static function ordinalSafe(array $offers): bool
    {
        $names = array_map(static fn($o)=>mb_strtolower(preg_replace('~ [1-5]★\z~u', '', $o['hotel'])), $offers);
        return count(array_unique($names)) === count($names);
    }

    private static function hotel(string $label): bool
    {
        return strlen($label) <= 300 && trim($label) === $label && preg_match('~\pL{2}~u', $label)
            && preg_match('~\A[\pL0-9][\pL\pM0-9 &’\x27()-]{2,119}(?: [1-5]★)?\z~u', $label)
            && !preg_match('~(?:[0-9][ ()-]*){5}|\b[a-z0-9]{4}-[a-z0-9]{4}\b'
                .'|\b(?:телефон|адрес|почта|паспорт|фио|имя|фамилия|клиент|контакт|email|https?|www|telegram|whatsapp)\b'
                .'|\b[а-яё]{2,} [а-яё]{2,}(?:ов|ев|ин|ова|ева|ина|ович|евич|овна|евна|ична)\b~iu', $label);
    }

    private static function city(string $label): bool
    {
        return strlen($label) <= 120 && preg_match('~\A(?:[\pL-]{2,48}|Нижний Новгород|Минеральные Воды|Санкт Петербург|Набережные Челны)\z~iu', $label);
    }

    private static function room(string $label): bool
    {
        $word = '(?:standard|deluxe|superior|studio|family|double|twin|single|junior|suite|villa|bungalow|room|bedroom|'
            .'sea|garden|pool|view|side|land|city|mountain|partial|стандарт|стандартный|номер|семейный|делюкс|люкс|полулюкс|вилла|бунгало|с видом на море)';
        return strlen($label) <= 140 && preg_match('~\A'.$word.'(?: '.$word.'){0,6}\z~iu', $label);
    }

    private static function roomParty(string $text): array
    {
        $party = '([1-9][0-9]?) *(?:взрослы[йх]|взр\.?|adl?|adults?)'
            .'(?: *(?:\+|,| и )? *([0-9]{1,2}) *(?:реб[её]н(?:ок|ка)|реб\.?|детей|дет\.?|chd?|chl|children?))?';
        $separator = ' *[,/;–—-] *';
        if (!preg_match('~\A(?:(.+?)'.$separator.')?'.$party.'(?:'.$separator.'(.+))?\z~iu', $text, $m)) {
            return [null, null, self::room($text) ? $text : null];
        }
        $adults = (int)$m[2];
        $children = (int)($m[3] ?? 0);
        $room = trim($m[1].' '.($m[4] ?? ''));
        if ($adults > 20 || $children > 12 || ($room !== '' && !self::room($room))) return [null, null, null];
        return [$adults, $children, $room !== '' ? $room : null];
    }

    private static function meal(string $text): ?string
    {
        return match (mb_strtolower($text)) {
            'ai','all inclusive','все включено','всё включено'=>'AI',
            'uai','ultra all inclusive','ультра все включено','ультра всё включено'=>'UAI',
            'fb','full board','полный пансион'=>'FB',
            'hb','half board','полупансион'=>'HB',
            'bb','bed & breakfast','завтрак','завтраки'=>'BB',
            'ro','room only','без питания'=>'RO',
            default=>null,
        };
    }

    private static function date(string $date): bool
    {
        return preg_match('~\A(20[0-9]{2})-([0-9]{2})-([0-9]{2})\z~', $date, $m)
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    /** The right-hand year can label a whole range. Do not extrapolate
     * an undated stay from the worker clock or a weekday from another year. */
    private static function startDate(string $text): ?string
    {
        $parts=preg_split('~ *[-–—] *~u',mb_strtolower($text,'UTF-8'));
        if (count($parts)>2) return null;
        $months=explode(' ','января февраля марта апреля мая июня июля августа сентября октября ноября декабря');
        $week=explode(' ','пн вт ср чт пт сб вс');
        $end=null;
        $day='([0-9]{1,2})';
        $yearPart='((?:20)?[0-9]{2})';
        $weekday='(?: \(('.implode('|',$week).')\))?';
        foreach (array_reverse($parts) as $part) {
            if (preg_match('~\A'.$day.'\.([0-9]{1,2})(?:\.'.$yearPart.')?'.$weekday.'\z~uD',$part,$m)) {
                $month=(int)$m[2];
            } elseif (preg_match('~\A'.$day.' ('.implode('|',$months).')(?: '.$yearPart.')?'.$weekday.'\z~uD',$part,$m)) {
                $month=array_search($m[2],$months,true)+1;
            } else return null;
            if (isset($m[3]) && $m[3]!=='') {
                $year=(int)$m[3]+(strlen($m[3])===2 ? 2000 : 0);
            } elseif ($end!==null) {
                $year=(int)$end->format('Y')-(int)($month===12 && $end->format('n')==='1');
            } else return null;
            $iso=sprintf('%04d-%02d-%02d',$year,$month,(int)$m[1]);
            if (!self::date($iso)) return null;
            $date=new DateTimeImmutable($iso,new DateTimeZone('UTC'));
            if (isset($m[4]) && $m[4]!==$week[(int)$date->format('N')-1]) return null;
            if ($end!==null && ($date>=$end || $date->diff($end)->days>64)) return null;
            $end=$date;
        }
        return $iso;
    }

    private static function nights(string $text): ?int
    {
        return preg_match('~\A([1-9][0-9]?)(?: *\+ *[1-3])? *(?:ночь|ночи|ночей|н\.?|nights?)\z~iu', $text, $m)
            && (int)$m[1] <= 60 ? (int)$m[1] : null;
    }

    private static function display(string $text): ?int
    {
        if (!preg_match('~\A([1-9][0-9]{0,2}(?: [0-9]{3}){1,2}|[1-9][0-9]{4,7})(?:[.,]00)? *(?:₽|руб(?:лей|ля|ль)?\.?|RUB)\z~iu', $text, $m)) return null;
        $amount = (int)str_replace(' ', '', $m[1]);
        return self::number($amount, 10000, 10000000) ? $amount : null;
    }

    /** Only an explicit group basis inside the same price field proves a total. */
    private static function total(string $text, int $adults, int $children): ?int
    {
        $people = $adults + $children;
        $party = [2=>'двоих', 3=>'троих', 4=>'четверых', 5=>'пятерых'];
        // Match the exact room party, not just its size. A single-person rate
        // or a quote for the adults alone must not reprice a family.
        $group = $adults.' *(?:взрослы[йх]|взрослого|взр\.?)';
        if ($children) {
            $group .= ' *(?:\+|,| и ) *'.$children.' *(?:реб[её]н(?:ок|ка)|реб\.?|детей|дет\.?)';
        }
        $unit = '(?:(?:итого|цена|стоимость) за (?:весь )?тур|за (?:весь )?тур|общая стоимость(?: тура)?|(?:цена|стоимость) тура'
            .($people > 1 ? '|(?:(?:(?:цена|стоимость) )?(?:за|на)|(?:(?:цена|стоимость) тура|тур) на) '.$group : '')
            .'|(?:за|на) (?:всех(?: туристов)?|всю семью'
            .(isset($party[$people]) ? '|'.$party[$people] : '')
            .($people > 1 ? '|'.$people.' *(?:чел\.?|человек(?:а)?|турист(?:а|ов))' : '').'))';
        $amount = '([1-9][0-9]{0,2}(?: [0-9]{3}){1,2}|[1-9][0-9]{4,7})(?:[.,]00)? *(?:₽|руб(?:лей|ля|ль)?\.?|RUB)';
        if (!preg_match('~\A'.$unit.'(?: *: *| [–—-] | )'.$amount.'\z~iu', $text, $m)
            && !preg_match('~\A'.$amount.' +'.$unit.'\z~iu', $text, $m)) return null;
        $value = (int)str_replace(' ', '', $m[1]);
        return self::number($value, 10000, 10000000) ? $value : null;
    }
}

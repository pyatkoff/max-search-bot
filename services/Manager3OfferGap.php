<?php
declare(strict_types=1);
require_once __DIR__.'/ManagerSelectionPackagePrice.php';
require_once __DIR__.'/Manager3TripFit.php';
require_once __DIR__.'/TravelNames.php';

/** Private current-quote check. The caller owns admission, opt-outs, receipts
 * and complete future package parsing. These hints never grant contact. */
final class Manager3OfferGap
{
    private const CITY='[\pL-]{2,32}(?: [\pL-]{2,32}){0,2}';

    /** Match the literal rejected route. No address, catalogue entry or alternative airport is inferred. */
    private static function rejected(string $text): ?string
    {
        if (!str_contains($text,'не ') || preg_match('~[?？«»"“”>]|https?:|\b(?:если|может|возможно|наверное|'
            .'раньше|тогда|говорили|было|был|сначала|но|теперь|передумал\pL*)\b~u',$text)
            || preg_match_all('~\bиз\b~u',$text)!==1) return null;
        if (!preg_match('~(?:^|[.!)] *)(?:вылет |лететь )?(из '.self::CITY.'?) '
            .'(?:(?:вообще|совсем|категорически) )?не (?:вариант|подходит|подойдет)(?:[.!)]|$)~u',$text,$m)) return null;
        return hash('sha256',$m[1]);
    }

    private static function normalized(string $text): string
    {
        return str_replace('ё','е',mb_strtolower(trim(preg_replace('~\s+~u',' ',$text) ?? ''),'UTF-8'));
    }

    /** A complete field, not a city found inside a sentence or a choice of airports. */
    public static function cityKey(string $text): ?string
    {
        if (strlen($text)>128) return null;
        $city=TravelNames::field(preg_replace('~\Aиз ~u','',self::normalized($text)));
        return ($city['kind'] ?? null)==='city' ? hash('sha256',$city['catalog']) : null;
    }

    /** A short run of answers is only a prefilter. The journal must independently
     * confirm the exact city question, all other answers and the latest turn. */
    public static function observeForm(array &$answers,array $row,int $at,array $meta): void
    {
        if ($row['sender_type']!=='customer' || $row['direction']!=='inbound'
            || ($meta['type'] ?? 'message')!=='message' || strlen($row['body'])>128 || trim($row['body'])===''
            || str_starts_with(ltrim($row['body']),'/') || !empty($meta['is_deleted']) || !empty($meta['is_bot'])
            || !empty($meta['is_spam']) || !empty($meta['is_hidden']) || isset($meta['edited_at'])
            || !empty($meta['linked_message']) || !empty($meta['attachments'])
            || !empty($meta['forwarded']) || !empty($meta['is_forwarded']) || !empty($meta['forward_origin'])) {
            $answers=[];
            return;
        }
        $answers[]=['at'=>$at,'city'=>self::cityKey($row['body'])];
        if (count($answers)>7) array_shift($answers);
    }

    public static function formCandidate(array $answers,string $body,array $options,int $at,int $now,array $meta): ?string
    {
        if (count($answers)<6 || $at<=$now-86400 || $at>$now || $at-$answers[0]['at']>86400
            || end($answers)['at']-$answers[0]['at']>7200 || !empty($meta['attachments'])
            || !empty($meta['is_spam']) || !empty($meta['is_hidden']) || ($meta['type'] ?? 'message')!=='message') return null;
        $cities=array_filter(array_column($answers,'city'));
        if (count($cities)!==1 || !self::allRoutes($body,count($options))) return null;
        $city=reset($cities);
        return self::otherCity($options,$city,$now) ? $city : null;
    }

    private static function allRoutes(string $body,int $count): bool
    {
        return $count>0 && substr_count($body,'🔥')===$count && substr_count($body,'📅')===$count
            && preg_match_all('~→|↔|⇄|➜|➡|->~u',$body)===$count && preg_match_all('~\bиз\h+~iu',$body)===$count;
    }

    private static function otherCity(array $options,string $requested,int $now): bool
    {
        $first=null;
        foreach ($options as $option) {
            if (($option['departure'] ?? 0)<=$now || ($option['amount'] ?? 0)<10000 || !is_string($option['origin'] ?? null)) return false;
            $key=self::cityKey($option['origin']);
            if ($key===null || $key===$requested || ($first!==null && $key!==$first)) return false;
            $first=$key;
        }
        return $first!==null;
    }

    /** A copied chat footer can invalidate the final price. For origin review
     * only, recheck every route on the same quoted day without that footer.
     * Never return any recovered options, dates or prices to the forecast. */
    private static function stampedRoutes(string $body,int $sent,int $count,string $origin): bool
    {
        if ($count<2 || !preg_match('~\R\h*(\d{2}\.\d{2})\h*·\h*(?:[01]\d|2[0-3]):[0-5]\d\s*\z~u',$body,$stamp)) return false;
        $day=(new DateTimeImmutable('@'.$sent))->setTimezone(new DateTimeZone('Europe/Moscow'));
        if (!in_array($stamp[1],[$day->format('d.m'),$day->modify('-1 day')->format('d.m')],true)) return false;
        $batch=ManagerSelectionPackagePrice::parse(substr($body,0,-strlen($stamp[0])));
        if (count($batch)!==$count) return false;
        foreach ($batch as $item) {
            if (!$item['amount'] || !$item['nights'] || !$item['date_from'] || $item['date_from']!==$batch[0]['date_from']
                || hash('sha256',self::normalized($item['departure'] ?? ''))!==$origin) return false;
        }
        return true;
    }

    /** One explicit destination and departure in the latest human message.
     * The optional party does not establish a headcount or a child price. */
    private static function departure(string $text,int $at): ?array
    {
        if (!preg_match('~\A(?:в |во |на )?([\pL-]{2,32}),? (?:вылет )?с '
            .'(\d{1,2}(?:\.\d{2}(?:\.(?:20)?\d{2})?| \pL{3,10}(?: 20\d{2})?))'
            .'(?:,? [1-9] взросл(?:ый|ых|ые)(?: и (?:(?:1 )?ребенок|[2-4] ребенка))?)?[.!]?\z~u',$text,$m)) return null;
        $dates=Manager3TripFit::request($m[2],$at);
        $country=Manager3TripFit::destination($m[1]);
        if (!$country || !isset($dates['from']) || $dates['from']<=$at) return null;
        return ['since'=>$at,'step'=>'request','date'=>$dates['from'],'destination'=>$country];
    }

    /** A separate flight timetable has neither a hotel nor a package price.
     * Do not skip free text, an earlier batch, or an answer changing the dates. */
    private static function timetable(string $body): bool
    {
        $lines=preg_split('~\R~u',trim($body));
        if (count($lines)!==2) return false;
        $time='(?:[01]\d|2[0-3]):[0-5]\d';
        foreach ($lines as $line) {
            if (!preg_match('~\A[\pL .-]{2,35}\h+\d{1,2}\h+(?:янв|фев|мар|апр|ма[йя]|июн|июл|авг|сен|окт|ноя|дек)\h+'
                .$time.'\h+[\pL .-]{2,60}\h+➙\h+'.$time.'\h+[\pL .-]{2,60}\z~iu',trim($line))) return false;
        }
        return true;
    }

    /** Process the already bounded history in chronological order. A new customer
     * turn clears old evidence except for the two narrow continuations below. */
    public static function observe(array &$state,array $row,int $at,array $meta): void
    {
        $previous=$state;
        $state=[];
        $customer=$row['sender_type']==='customer' && $row['direction']==='inbound';
        if ((!$customer && !$previous) || $at<=0 || ($meta['type'] ?? 'message')!=='message'
            || !empty($meta['is_deleted']) || !empty($meta['is_bot']) || !empty($meta['is_spam'])
            || !empty($meta['is_hidden']) || isset($meta['edited_at'])
            || !empty($meta['forwarded']) || !empty($meta['is_forwarded']) || !empty($meta['forward_origin'])) return;
        $body=$row['body'];
        $media=!empty($meta['attachments']) || !empty($meta['linked_message']);
        if ($customer) {
            if (strlen($body)>1024 || (!empty($meta['linked_message']) && ($meta['linked_message']['type'] ?? null)!=='reply')) return;
            $text=self::normalized($body);
            // A direct question in a caption can ask about another hotel. Never
            // read the attachment, infer a count from it or use its quoted text.
            if (isset($previous['adults']) && $previous['step']==='quoted'
                && preg_match('~\A(?:а )?(?:на |в )(?:этот|другой) отель[?!.]?\z~u',$text)) {
                $state=$previous;
                $state['step']='replacement';
                return;
            }
            if ($media) return;
            if (preg_match('~\A(?:нас |на )?([2-9]|10) *(?:взрослых|взр)[.!]?\z~u',$text,$m)) {
                $state=['adults'=>(int)$m[1],'since'=>$at,'step'=>'request'];
            } elseif (($rejected=self::rejected($text))!==null) {
                $state=['origin'=>$rejected,'since'=>$at,'step'=>'request'];
            } elseif (preg_match('~\A(?:вылет )?только (из '.self::CITY.')[.!]?\z~u',$text,$m)
                && ($city=self::cityKey($m[1]))!==null) {
                $state=['requested'=>$city,'since'=>$at,'step'=>'request'];
            } elseif (isset($previous['adults']) && $previous['step']==='city'
                && preg_match('~\Aиз '.self::CITY.'[.!]?\z~u',$text)) {
                $state=$previous;
                $state['step']='route';
            } elseif (str_contains($text,' с ')) {
                $state=self::departure($text,$at) ?? [];
            }
            return;
        }
        if ($media || $row['sender_type']!=='manager' || $row['direction']!=='outbound'
            || (string)$row['sender_id']!==(string)$row['manager_id'] || !trim((string)$row['external_message_id'])
            || $at<$previous['since'] || $at-$previous['since']>(isset($previous['adults']) ? 7200 : 86400)
            || !in_array($previous['step'],['request','route','replacement'],true)) return;
        if ($row['mid']!==$row['latest_message_id']) {
            if (isset($previous['date']) && !isset($previous['flight_at']) && self::timetable($body)) {
                $state=$previous+['flight_at'=>$at];
                return;
            }
            // A previously delivered selection is not itself a mistake. Only a
            // subsequent explicit request for another hotel can carry the count.
            if (!isset($previous['adults']) || $previous['step']==='replacement') return;
            if ($previous['step']==='request' && preg_match('~\Aвылет из '.self::CITY.' *\?\z~u',self::normalized($body))) {
                $state=$previous;
                $state['step']='city';
            } elseif (str_contains($body,'✈') && str_contains($body,'📅') && str_contains($body,'🔥')) {
                $state=$previous;
                $state['step']='quoted';
            }
            return;
        }
        if (isset($previous['date']) && (!str_starts_with(ltrim($body),'✈')
            || substr_count($body,'✈')!==substr_count($body,'📅')
            || (isset($previous['flight_at']) && $at-$previous['flight_at']>300)
            || preg_match('~\b(?:вместо|альтернатив\pL*|другие даты|перенос\pL*)\b~iu',$body))) return;
        if (isset($previous['adults']) && preg_match('~\b(?:номер(?:а|ов)?|отдельно|раздельно|по \d|на двоих)\b~iu',$body)) return;
        $count=substr_count($body,'🔥');
        if ($count && $count===substr_count($body,'📅')) {
            if (!isset($previous['adults'])) {
                // An additional route, even without a complete price, can give
                // the customer a usable alternative. Do not ignore that line.
                if (!self::allRoutes($body,$count)) return;
                if (isset($previous['origin'])) $previous['stamped']=self::stampedRoutes($body,$at,$count,$previous['origin']);
            }
            $state=$previous+['sent'=>$at,'count'=>$count];
        }
    }

    /** Every quoted option must prove the same problem. An unparsed option,
     * a mixed group, child pricing or a valid alternative prevents promotion. */
    public static function detect(array $state,array $options,int $now): ?string
    {
        if (!isset($state['sent']) || $state['sent']>$now || $now-$state['sent']>=3*86400 || !$options) return null;
        $missing=$state['count']-count($options);
        if ($missing!==0 && !($missing===1 && isset($state['origin']) && !isset($state['date'])
            && !empty($state['stamped']))) return null;
        if (isset($state['requested'])) return self::otherCity($options,$state['requested'],$now) ? 'origin' : null;
        $count=null;
        foreach ($options as $option) {
            if (($option['departure'] ?? 0)<=$now || ($option['amount'] ?? 0)<10000) return null;
            if (isset($state['date'])) {
                // Allow nearby alternatives. Only flag a large shift on every
                // complete route to the requested country, while both dates are live.
                if ($state['date']<=$now || ($option['destination'] ?? null)!==$state['destination']
                    || abs($option['departure']-$state['date'])<28*86400) return null;
            } elseif (isset($state['origin'])) {
                if (!is_string($option['origin'] ?? null)
                    || hash('sha256',self::normalized($option['origin']))!==$state['origin']) return null;
            } else {
                $quoted=$option['adults'] ?? null;
                if (!is_int($quoted) || $quoted<1 || $quoted>=$state['adults']
                    || ($count!==null && $count!==$quoted) || ($option['children'] ?? 0)!==0) return null;
                $count=$quoted;
            }
        }
        if (isset($state['date'])) return 'date';
        return isset($state['origin']) ? 'origin' : 'party';
    }
}

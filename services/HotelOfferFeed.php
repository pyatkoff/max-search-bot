<?php

declare(strict_types=1);

/** Read-only projection of one catalogue revision onto the existing YML templates. */
final class HotelOfferFeed
{
    private const SOURCE = 'https://anytoour.ru/data/hotel-offers-ready-v2-read.php?ids=all';
    private const TELEGRAM_SOURCE = 'https://anytoour.ru/data/hotel-offers-ready-v2-read.php?ids=telegram';
    private const LIMIT = 4000000;
    // TVID => [unavailable or blocked @anytour copy, existing @any_toour original].
    // Only the public projections change. Keep the sealed templates and editing grants intact.
    public const TELEGRAM_ORIGINALS = [
        132 => [1793, 78], 2493 => [1797, 661], 4181 => [1798, 555],
        43676 => [1800, 642], 70048 => [1795, 523], 73974 => [1801, 207],
        236 => [1074, 1110], 358 => [328, 65], 393 => [1083, 85],
        1260 => [288, 548], 1273 => [1098, 355], 1589 => [1089, 1106],
        2458 => [1272, 686], 2522 => [1120, 1049], 2794 => [768, 1056],
        17595 => [862, 455], 26844 => [799, 1048], 43689 => [884, 878],
        61760 => [1714, 373], 64918 => [1020, 1046], 70030 => [982, 517],
        73082 => [588, 1025],
    ];
    // Pause only these Telegram offers until each has a verified destination of its own.
    public const TELEGRAM_PAUSED = ['tg_228', 'tg_516', 'tg_877', 'tg_1554', 'tg_1654'];
    // Sorted newline-terminated list of tab-separated offer IDs and decoded tracking URLs.
    private const ROUTES_SHA256 = '8632379137d0f13cd7c8273e818d2c08fd08a82414a1275fabcd34c58a977543';
    private const IDS_SHA256 = '5b84ee86e689d780af568b99b3ae4caa88af9f5346b37498c68d351b2adabae4';
    private const TELEGRAM_ROUTES_SHA256 = '4885049294f053f92e7d29f9f0934d043a5bee65656bdc8dc0b3ba602bd2c473';
    private const TELEGRAM_IDS_SHA256 = 'c4c8a38b690a5a6b139505c5d3c35fa852b1edb1f51dd9f7b26f6b32fe93647b';
    // The pinned Telegram templates reused publisher IDs as TVIDs for these eight posts.
    // The legacy5/remaining23 receipts identify other hotels. Never alter the valid MAX rows.
    private const TELEGRAM_PRICE_HOLDS = [
        'tg_228', 'tg_516', 'tg_877', 'tg_1554', 'tg_1654', 'tg_2077', 'tg_3726', 'tg_3737',
    ];
    private const MEALS = [2 => 'Без питания', 3 => 'Завтраки', 4 => 'Завтрак и ужин',
        5 => 'Полный пансион', 7 => 'Всё включено', 9 => 'Ультра всё включено'];
    private const CATALOG = '~<yml_catalog date="(\d{4}-\d\d-\d\d \d\d:\d\d)">~';
    private const PRICE = '~\n        <price>[0-9]+(?:\.[0-9]{1,2})?</price>\n        <currencyId>RUB</currencyId>~';
    private const TERMS = '~\n\n💰 От [0-9 ,]+ ₽ за двоих\n✈️ Вылет из Москвы \d\d\.\d\d\.\d{4} · (?:[5-9]|1[0-4]) ночей'
        . '\n👥 2 взрослых\n🛏 [^\n]+\n🍽 [^\n]+\nЦена найдена мониторингом \d\d\.\d\d\.\d{4}, \d\d:\d\d МСК\.'
        . ' Стоимость и наличие могут измениться\.(?=\n\n|\z)~u';
    private const MARKERS = '~💰|₽|Цена найдена мониторингом|Вылет из Москвы|Стоимость и наличие могут измениться~u';

    private static function ensure(bool $valid, string $code): void
    {
        if (!$valid) throw new RuntimeException('hotel_feed_' . $code);
    }

    /** Fixed endpoint only. No request-derived headers, query, credentials, proxy or redirects. */
    public static function snapshot(?int $timeoutSeconds = null, bool $telegram = false): array
    {
        $timeout = min(12, $timeoutSeconds ?? 12);
        self::ensure($timeout > 0, 'timeout');
        $body = '';
        $ch = curl_init($telegram ? self::TELEGRAM_SOURCE : self::SOURCE);
        self::ensure($ch !== false && curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout), CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Cache-Control: no-cache'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use (&$body): int {
                if (strlen($body) + strlen($data) > self::LIMIT) return 0;
                $body .= $data;
                return strlen($data);
            },
        ]), 'transport');
        self::ensure(curl_exec($ch) === true && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200
            && preg_match('~^application/json(?:;|$)~i', (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE)) === 1, 'source');
        $snapshot = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        self::ensure(is_array($snapshot), 'json');
        self::prices($snapshot, time(), $telegram);
        return $snapshot;
    }

    private static function exact(array $row, array $fields): void
    {
        foreach ($fields as $key => $value) {
            self::ensure(array_key_exists($key, $row) && $row[$key] === $value, 'contract_' . $key);
        }
    }

    private static function epoch($iso): int
    {
        self::ensure(is_string($iso) && strlen($iso) === 20 && ($value = strtotime($iso)) !== false
            && gmdate('Y-m-d\TH:i:s\Z', $value) === $iso, 'timestamp');
        return $value;
    }

    private static function moscow(int $epoch): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . $epoch))->setTimezone(new DateTimeZone('Europe/Moscow'));
    }

    /** An explicit no_fresh_observation erases both price and terms. A partial response fails the whole read. */
    private static function prices(array $snapshot, int $now, bool $telegram): array
    {
        self::exact($snapshot, [
            'ok' => true, 'format' => 'anytour-hotel-monitor-prices-v1',
            'catalogueVersion' => $telegram ? 'hotel-1589-v1' : 'hotel-1330-v1',
            'identityNamespace' => 'tourvisor', 'source' => 'scheduled_monitor', 'observationWindowHours' => 36,
            'timeBasis' => 'database-relative; stored observation timezone is not asserted',
            'supplierRequests' => 0, 'writes' => 0, 'automaticDispatch' => false, 'missingSemantics' => 'unknown_not_no_tours',
        ]);
        $generated = self::epoch($snapshot['generatedAt'] ?? null);
        $clock = self::moscow($now);
        self::ensure($generated <= $now + 60 && $generated >= $now - 120, 'clock');
        $scope = $snapshot['scope'] ?? null;
        $ids = $scope['tourvisorHotelIds'] ?? null;
        $items = $snapshot['items'] ?? null;
        self::ensure(is_array($scope) && is_array($ids) && is_array($items) && count($items) === ($telegram ? 1589 : 1330)
            && hash('sha256', json_encode($ids, JSON_THROW_ON_ERROR) . "\n") === ($telegram ? self::TELEGRAM_IDS_SHA256 : self::IDS_SHA256),
            'catalogue');
        if ($telegram) {
            self::ensure(is_string($snapshot['maxRevision'] ?? null)
                && preg_match('~^[0-9a-f]{64}$~D', $snapshot['maxRevision']) === 1, 'max_revision');
        }
        self::exact($scope, ['departureId' => 1, 'adults' => 2, 'childrenCount' => 0, 'currency' => 'RUB',
            'nightsFrom' => 5, 'nightsTo' => 14, 'dateFrom' => $clock->modify('+1 day')->format('Y-m-d'),
            'dateTo' => $clock->modify('first day of this month')->modify('+12 months -1 day')->format('Y-m-d')]);
        // An unavailable READY row is not a definitive empty market. Omit only
        // that row's price, retain its state, and never invalidate other routes.
        $ready = array_key_exists('readyGeneration',$snapshot) || array_key_exists('unreadIds',$snapshot);
        $unread = [];
        if ($ready) {
            self::ensure(is_string($snapshot['readyGeneration']??null)
                && preg_match('~^[0-9a-f]{64}$~D',$snapshot['readyGeneration'])===1
                && is_array($snapshot['unreadIds']??null) && array_is_list($snapshot['unreadIds']), 'ready_generation');
        }
        $rows = $prices = [];
        foreach ($ids as $index => $id) {
            $item = $items[$index] ?? null;
            $offers = $item['offers'] ?? null;
            $state=$item['state']??null;
            $missing=$ready && $state==='unread' && $offers===[];
            self::ensure(($item['tourvisorHotelId'] ?? null) === $id && is_array($offers) && count($offers) <= 1
                && ($missing || $state === ($offers ? 'observed' : 'no_fresh_observation')), 'item');
            if ($missing) $unread[]=$id;
            self::ensure(!$offers || is_array($offers[0] ?? null), 'minimum');
            $rows[] = [$id, $offers[0]['recordId'] ?? null];
            $prices[$id] = $offers ? self::terms($offers[0], $id, $scope, $generated, $now) : ['', ''];
        }
        if ($ready) self::ensure($snapshot['unreadIds']===$unread,'ready_unread');
        self::ensure(is_string($snapshot['revision'] ?? null)
            && hash('sha256', json_encode([$scope['dateFrom'], $scope['dateTo'], $rows], JSON_THROW_ON_ERROR))
                === $snapshot['revision'], 'revision');
        return $prices;
    }

    private static function terms(array $offer, int $id, array $scope, int $generated, int $now): array
    {
        self::exact($offer, ['tourvisorHotelId' => $id, 'departureId' => 1, 'adults' => 2, 'childrenCount' => 0,
            'currency' => 'RUB', 'source' => 'scheduled_monitor', 'priceKind' => 'listing_observation',
            'currentPriceVerified' => false, 'fullPackagePriceVerified' => false, 'fuelIncluded' => null, 'availabilityVerified' => false]);
        $price = $offer['price'] ?? null;
        $day = $offer['departureDate'] ?? null;
        $nights = $offer['nights'] ?? null;
        $meal = $offer['mealId'] ?? null;
        $room = $offer['roomType'] ?? null;
        self::ensure((is_int($price) || is_float($price)) && $price > 0 && $price < 1000000000
            && abs($price * 100 - round($price * 100)) < 0.00001, 'amount');
        self::ensure(is_string($day) && preg_match('~^\d{4}-\d\d-\d\d$~D', $day) === 1 && $day >= $scope['dateFrom']
            && $day <= $scope['dateTo'] && checkdate((int)substr($day, 5, 2), (int)substr($day, 8), (int)substr($day, 0, 4))
            && is_int($nights) && $nights >= 5 && $nights <= 14 && is_int($meal) && isset(self::MEALS[$meal])
            && is_string($offer['tourId'] ?? null) && trim($offer['tourId']) !== '', 'terms');
        self::ensure(is_string($room) && trim($room) !== '' && preg_match('~[\x00-\x1f\x7f\x{fffe}\x{ffff}]~u', $room) === 0
            && preg_match(self::MARKERS, $room) === 0, 'room');
        $age = $offer['ageSecondsAtExport'] ?? null;
        $expires = self::epoch($offer['expiresAt'] ?? null);
        self::ensure(is_int($age) && $age >= 0 && $age < 129600 && $expires > max($now, $generated)
            && $expires - $generated <= min(900, 129600 - $age), 'age');
        $identity = [];
        foreach (['tourvisorHotelId','tourId','searchId','observationId','departureId','countryId','departureDate',
            'nights','adults','childrenCount','mealId','roomId','roomType','operatorId','price','fuelCharge',
            'currency','observedAtRaw','source','priceKind'] as $key) {
            self::ensure(array_key_exists($key, $offer), 'identity');
            $identity[$key] = $offer[$key];
        }
        self::ensure(hash('sha256', json_encode($identity, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))
            === ($offer['recordId'] ?? null), 'record');
        $amount = rtrim(rtrim(number_format($price, 2, '.', ''), '0'), '.');
        $label = rtrim(rtrim(number_format($price, 2, ',', ' '), '0'), ',');
        $departure = implode('.', array_reverse(explode('-', $day)));
        $seen = self::moscow($generated - $age)->format('d.m.Y, H:i');
        $roomXml = htmlspecialchars($room, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        return [
            "\n        <price>$amount</price>\n        <currencyId>RUB</currencyId>",
            "\n\n💰 От $label ₽ за двоих\n✈️ Вылет из Москвы $departure · $nights ночей\n👥 2 взрослых\n🛏 $roomXml\n🍽 "
                . self::MEALS[$meal] . "\nЦена найдена мониторингом $seen МСК. Стоимость и наличие могут измениться.",
        ];
    }

    /** The combined document has one source snapshot. Derive and verify the MAX-only revision
     * from the independently pinned MAX routes before exposing it to existing MAX consumers. */
    private static function maxRevision(array $snapshot, array $routes): void
    {
        $rows = [];
        foreach ($snapshot['items'] as $item) {
            $id = $item['tourvisorHotelId'];
            if (isset($routes['max_' . $id])) $rows[] = [$id, $item['offers'][0]['recordId'] ?? null];
        }
        $scope = $snapshot['scope'];
        self::ensure(count($rows) === 1330
            && hash('sha256', json_encode([$scope['dateFrom'], $scope['dateTo'], $rows], JSON_THROW_ON_ERROR))
                === $snapshot['maxRevision'], 'max_revision');
    }

    /** Bind replacements to the complete set of approved IDs/links and plain XML elements. */
    private static function routes(string $xml, string $file): array
    {
        self::ensure(in_array($file, ['hotel-posts-max.xml', 'hotel-posts-telegram.xml', 'hotel-posts-all.xml'], true)
            && strlen($xml) <= self::LIMIT && str_starts_with($xml, '<?xml version="1.0" encoding="UTF-8"?>')
            && substr_count($xml, '<?') === 1 && preg_match('~<!(?!\[CDATA\[)~', $xml) === 0
            && !str_contains($xml, 'available=') && !str_contains($xml, 'xmlns'), 'template');
        $doc = new DOMDocument();
        self::ensure($doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING), 'xml');
        $offers = (new DOMXPath($doc))->query('/yml_catalog/shop/offers/offer');
        $total = match ($file) {
            'hotel-posts-max.xml' => 1330, 'hotel-posts-telegram.xml' => 1589, 'hotel-posts-all.xml' => 2919,
        };
        self::ensure($offers !== false && $offers->length === $total && $doc->getElementsByTagName('offer')->length === $total, 'count');
        $routes = [];
        foreach ($offers as $offer) {
            $id = $offer->getAttribute('id');
            self::ensure(!isset($routes[$id]) && $offer->attributes->length === 1 && preg_match('~^(max|tg)_[1-9]\d*$~D', $id) === 1, 'id');
            $telegram = str_starts_with($id, 'tg_');
            self::ensure($file === 'hotel-posts-all.xml' || $telegram === ($file === 'hotel-posts-telegram.xml'), 'channel');
            $fields = [];
            foreach ($offer->childNodes as $child) {
                if ($child instanceof DOMText && trim($child->textContent) === '') continue;
                $tag = $child->nodeName;
                // The two Telegram templates have different Catalog ID coverage. Preserve it exactly.
                $catalogId = $telegram && $tag === 'param';
                self::ensure($child instanceof DOMElement && !isset($fields[$tag])
                    && ($catalogId ? $child->attributes->length === 1 && $child->getAttribute('name') === 'Catalog ID'
                        && preg_match('~^[1-9][0-9]*$~D', $child->textContent) === 1 : !$child->hasAttributes())
                    && $child->childNodes->length === 1 && ($child->firstChild->nodeType === XML_TEXT_NODE
                        || ($tag === 'url' && $child->firstChild->nodeType === XML_CDATA_SECTION_NODE)), 'element');
                $fields[$tag] = $child->textContent;
            }
            if (isset($fields['param'])) {
                self::ensure($telegram && array_key_last($fields) === 'param', 'catalog_id');
                unset($fields['param']);
            }
            self::ensure(in_array(implode(',', array_diff(array_keys($fields), ['picture'])), [
                'url,price,currencyId,description,categoryId,name,custom_label_0,custom_label_1',
                'url,price,currencyId,categoryId,name,description,custom_label_0,custom_label_1',
                'url,description,categoryId,name,custom_label_0,custom_label_1',
                'url,categoryId,name,description,custom_label_0,custom_label_1',
            ], true) && $fields['custom_label_0'] === ($telegram ? 'telegram' : 'max'), 'fields');
            $routes[$id] = $fields['url'];
        }
        ksort($routes, SORT_STRING);
        $max = $tg = '';
        foreach ($routes as $id => $url) {
            if (str_starts_with($id, 'tg_')) $tg .= "$id\t$url\n";
            else $max .= "$id\t$url\n";
        }
        if ($file !== 'hotel-posts-telegram.xml') self::ensure(hash('sha256', $max) === self::ROUTES_SHA256, 'routes');
        if ($file !== 'hotel-posts-max.xml') self::ensure(hash('sha256', $tg) === self::TELEGRAM_ROUTES_SHA256, 'tg_routes');
        return $routes;
    }

    private static function replace(string $block, string $price, string $terms): string
    {
        $stripped = preg_replace(self::PRICE, '', $block, -1, $old);
        self::ensure(is_string($stripped) && $old <= 1 && !str_contains($stripped, '<price>')
            && !str_contains($stripped, '<currencyId>') && substr_count($stripped, '</url>') === 1, 'old_price');
        $result = preg_replace_callback('~<description>([^<]*)</description>~', static function ($match) use ($old, $terms) {
            $text = preg_replace(self::TERMS, '', $match[1], -1, $count);
            self::ensure(is_string($text) && $old === $count && trim($text) !== ''
                && preg_match(self::MARKERS, html_entity_decode($text, ENT_XML1 | ENT_QUOTES, 'UTF-8')) === 0, 'old_terms');
            $new = $count ? preg_replace_callback(self::TERMS, static fn() => $terms, $match[1]) : $text . $terms;
            return '<description>' . $new . '</description>';
        }, $stripped, -1, $changed);
        self::ensure(is_string($result) && $changed === 1, 'description');
        return str_replace('</url>', '</url>' . $price, $result);
    }

    private const OWNER_EXCLUDED = [269,302,330,342,541,548,560,622,671,731,738,783,796,797,968,1028,1258,1465,1554,1672,1998,2026,2045,2061,2077,2413,2478,2693,2721,2803,2822,2948,2968,2980,2981,2984,2986,2990,3006,3018,3021,3022,3027,3034,3726,3737,4262,4272,4283,4339,4369,4403,7449,7458,7470,7856,7871,7889,7898,7935,8017,8019,8020,8033,8094,8105,8169,9228,9395,9401,11401,12117,12141,12170,12201,13841,13935,15799,15852,15857,15859,15862,16943,17683,20963,22718,22771,22785,22789,22940,23253,23264,23721,23723,23738,23755,23756,23760,24744,24925,27647,28505,28662,28668,32213,32226,32412,33306,33311,35036,36449,37165,37172,37470,38640,40860,40880,40895,40897,40908,40913,41494,42509,42534,42552,43537,43743,44420,44442,44984,45232,45287,45544,45733,46569,47185,47213,47460,47461,47466,49176,49251,49287,50533,50546,50652,51931,52102,52256,53706,54709,55550,55569,55570,56471,57326,57332,57466,57631,58538,58676,60132,60163,60589,60787,60788,61602,61615,61633,62503,62505,62816,62819,63689,63901,64528,64555,64624,64632,64775,65249,65251,66371,66375,66450,66558,66561,66611,66666,67048,68194,68663,69130,69444,70050,70572,70778,71256,72910,74019,74110,74114,74122,74123,74239,74509,75658,75800,76121,76125,76208,77810,78456,78834,79974,80057,80074,80656,80748,80757,80856,81449,82106,82422,82545,82631,82676,83059,97001,99319,99608,100893,102031,102191,102321,102527,102774,103021,103124,103130,103222,103272,103273,103396,103733,103745,104035,104048,104626,108039,108372,109149,109335,109849,109889,110555,110940,111414,111488,111489,112109,112365,112751,112772,113096,113292,113553,113788,115812,115905,116451,116757,116764,116893,118713,121699,125550,125787,126013,126101,126102,126329,126756,127009,127988,128156,128830,129510,130774,131884,132315,143790,158417];

    // No HTTP parameter or environment variable can activate a different catalogue.
    private const ADMISSION = '/var/www/anytoour/data/hotel-price-monitor/max170-feed-admission-v1.json';
    private const ADMISSION_SHA = 'a3450b6a6cde0b3e5c49642f84af56f54490cb5d969d68c5853392eaf9756792';
    private const HELPER_SHA = '1cbaa2ee89a27200742fde9957172b86ee594f9f211305fe3ec0ac44d23f4171';

    public static function expandedEnabled(): bool
    {
        $path = self::ADMISSION;
        $dir = dirname($path);
        // An absent or inaccessible opt-in (including open_basedir) is the original release.
        try {
            clearstatcache(true, $dir);
            clearstatcache(true, $path);
            $base = @lstat($dir);
            $st = @lstat($path);
            if (!$base || !$st || $base['mode'] !== 0040700 || $st['mode'] !== 0100600
                || $st['size'] !== 471 || $st['nlink'] !== 1 || $base['uid'] !== $st['uid']
                || $st['uid'] !== @fileowner(__FILE__) || @realpath($path) !== $path) return false;
            $raw = @file_get_contents($path, false, null, 0, $st['size'] + 1);
            clearstatcache(true, $path);
            $after = @lstat($path);
            return is_string($raw) && $after && $after['ino'] === $st['ino'] && $after['dev'] === $st['dev']
                && $after['mode'] === $st['mode'] && $after['uid'] === $st['uid'] && $after['nlink'] === 1
                && hash('sha256', $raw) === self::ADMISSION_SHA;
        } catch (Throwable) {
            return false;
        }
    }

    private static function loadSupplement(): void
    {
        $path = __DIR__ . '/Max190FeedSupplement.php';
        self::ensure(realpath($path) === $path && is_file($path) && !is_link($path)
            && hash_file('sha256', $path) === self::HELPER_SHA, 'supplement_helper');
        require_once $path;
        self::ensure((new ReflectionClass(Max190FeedSupplement::class))->getFileName() === $path, 'supplement_identity');
    }

    /** The sealed MAX supplement predates these five exclusions. All five belong to
     * the original templates and none is in the pinned 190-row supplement. */
    private static function supplementExclusions(): array
    {
        return array_values(array_diff(self::OWNER_EXCLUDED, [2803, 22940, 24744, 28668, 109335]));
    }

    public static function max190Revision(array $snapshot): string
    {
        self::loadSupplement();
        return Max190FeedSupplement::revision($snapshot, self::supplementExclusions());
    }

    /** Pin the mode once for this response, from the READY request through both revision headers. */
    public static function response(string $xml, string $file): array
    {
        $expanded = $file !== 'hotel-posts-telegram.xml' && self::expandedEnabled();
        $snapshot = self::snapshot(null, $expanded || $file !== 'hotel-posts-max.xml');
        $body = self::renderInternal($xml, $file, $snapshot, time(), $expanded);
        return [self::advertised($body, $snapshot['unreadIds'] ?? []), $snapshot, $expanded ? self::max190Revision($snapshot) : null];
    }

    public static function render(string $xml, string $file, array $snapshot, int $now): string
    {
        $expanded = $file !== 'hotel-posts-telegram.xml' && self::expandedEnabled();
        $body = self::renderInternal($xml, $file, $snapshot, $now, $expanded);
        return self::advertised($body, $snapshot['unreadIds'] ?? []);
    }

    /** The existing-post publisher still needs a verified destination when withdrawing a price. */
    public static function routeXml(string $xml, string $file, array $snapshot, int $now): string
    {
        self::ensure(PHP_SAPI === 'cli', 'internal_routes');
        $expanded = $file !== 'hotel-posts-telegram.xml' && self::expandedEnabled();
        return self::renderInternal($xml, $file, $snapshot, $now, $expanded);
    }

    /** Filter only completed, validated blocks, including the MAX supplement.
     * Always rebuild from the full templates so a new observation restores the original URL. */
    private static function advertised(string $body, array $unread): string
    {
        $result = preg_replace_callback('~<offer id="(?:max|tg)_[1-9]\d*">.*?</offer>~s',
            static fn(array $m): string => str_contains($m[0], '<price>') ? $m[0] : '',
            $body, -1, $count);
        self::ensure(is_string($result) && $count === substr_count($body, '<offer ')
            && substr_count($result, '<offer ') === substr_count($result, '<price>'), 'priced_offers');
        // A valid no-price response is different from losing every remaining
        // offer to a read error. The body already omits archived and paused routes.
        if ($unread && !str_contains($result, '<offer ')) {
            self::ensure(preg_match_all('~<offer id="(?:max|tg)_([1-9]\d*)">~', $body, $ids) === $count
                && !array_intersect($unread, $ids[1]), 'unread_empty');
        }
        return $result;
    }

    /** Fill two missing Telegram images using the verified covers of the same MAX hotels.
     * routes() has already checked the complete TVID-to-post mapping. */
    private const TELEGRAM_COVERS = [
        'tg_381' => ['Путевки в Rehana Royal Beach Resort Aqua Park &amp; Spa', '381-49844772b81d.jpg'],
        'tg_469' => ['Путевки в Sultan Gardens Resort', '469-91e028fe0075.jpg'],
    ];

    private static function cover(string $key, string $block): string
    {
        if (!isset(self::TELEGRAM_COVERS[$key]) || str_contains($block, '<picture>')) return $block;
        [$name, $file] = self::TELEGRAM_COVERS[$key];
        $tag = '<name>' . $name . '</name>';
        if (!str_contains($block, $tag) || !str_contains($block, '<custom_label_1>Шарм эль Шейх</custom_label_1>')) return $block;
        $url = 'https://raw.githubusercontent.com/pyatkoff/max-search-bot/6dd2b8b74713562a8b9eeade22dbad93ac726d07/'
            . '.github/traffic-publish/feed-covers-20261229/' . $file;
        return str_replace($tag, '<picture>' . $url . "</picture>\n        " . $tag, $block);
    }

    private static function renderInternal(string $xml, string $file, array $snapshot, int $now, bool $expanded): string
    {
        if ($expanded) self::ensure(isset($snapshot['readyGeneration'], $snapshot['unreadIds']), 'supplement_ready');
        $prices = self::prices($snapshot, $now, $expanded || $file !== 'hotel-posts-max.xml');
        $routes = self::routes($xml, $file);
        if ($expanded || $file === 'hotel-posts-all.xml') self::maxRevision($snapshot, $routes);
        if ($expanded) {
            self::loadSupplement();
            $blocks = Max190FeedSupplement::blocks($routes, $prices, self::supplementExclusions());
        }
        $output = preg_replace_callback('~<offer id="((?:max|tg)_([1-9]\d*))">.*?</offer>~s', static function (array $match) use (&$routes, $prices) {
            [$block, $key, $id] = $match;
            self::ensure(isset($routes[$key], $prices[$id]), 'target');
            if (str_starts_with($key, 'tg_') && isset(self::TELEGRAM_ORIGINALS[$id])) {
                [$copy, $original] = self::TELEGRAM_ORIGINALS[$id];
                $before = 'https://t.me/anytour/' . $copy;
                self::ensure($routes[$key] === $before, 'telegram_copy');
                $block = str_replace('<url>' . $before . '</url>',
                    '<url>https://t.me/any_toour/' . $original . '</url>', $block, $changed);
                self::ensure($changed === 1, 'telegram_original');
            }
            unset($routes[$key]);
            if (in_array($key, self::TELEGRAM_PAUSED, true)) return '';
            if (in_array((int)$id, self::OWNER_EXCLUDED, true)) return '';
            if (in_array($key, self::TELEGRAM_PRICE_HOLDS, true)) return self::replace($block, '', '');
            return self::replace(self::cover($key, $block), ...$prices[$id]);
        }, $xml);
        self::ensure(is_string($output) && !$routes && strlen($output) <= self::LIMIT, 'projection');
        if ($expanded) {
            self::ensure(substr_count($output, '</offers>') === 1, 'supplement_boundary');
            $output = str_replace('</offers>', $blocks . "\n    </offers>", $output);
            self::ensure(strlen($output) <= self::LIMIT, 'supplement_size');
        }
        $date = self::moscow(self::epoch($snapshot['generatedAt']))->format('Y-m-d H:i');
        $output = preg_replace(self::CATALOG, '<yml_catalog date="' . $date . '">', $output, -1, $count);
        self::ensure(is_string($output) && $count === 1, 'date');
        return $output;
    }

    /** Compare every byte, including the omission of unpriced offers. Only a fresh catalogue clock may differ. */
    public static function verify(string $original, string $public, string $file, array $snapshot, int $now): bool
    {
        $expected = self::render($original, $file, $snapshot, $now);
        self::ensure(strlen($public) === strlen($expected) && preg_match(self::CATALOG, $public, $shown) === 1
            && preg_match(self::CATALOG, $expected, $wanted) === 1, 'public_size');
        $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $shown[1], new DateTimeZone('Europe/Moscow'));
        self::ensure($time && $time->format('Y-m-d H:i') === $shown[1]
            && abs($time->getTimestamp() - intdiv($now, 60) * 60) <= 120, 'public_clock');
        self::ensure(str_replace($shown[0], $wanted[0], $public) === $expected, 'public_bytes');
        return true;
    }
}

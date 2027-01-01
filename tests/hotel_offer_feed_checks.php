<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/services/HotelOfferFeed.php';

function checkFeed(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function rejectFeed(callable $run): void
{
    try {
        $run();
    } catch (RuntimeException $error) {
        return;
    }
    throw new RuntimeException('Invalid feed was accepted');
}

/** Fixture uses the approved route identities, never requests posts or prices. */
function fixtureFeedLinks(): array
{
    $base = 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_';
    $links = [];
    foreach (['canonical-map-v1055', 'supplement-v267'] as $map) {
        $raw = file_get_contents(dirname(__DIR__) . "/resources/max2-common-v2/$map.json");
        foreach (json_decode($raw, true, 32, JSON_THROW_ON_ERROR)['bindings_by_post_id'] as $binding) {
            $id = (int)$binding['hotel_id'];
            $ctx = json_encode(['post_id' => $binding['alias'], 'offer_id' => $binding['offer_id']], JSON_THROW_ON_ERROR);
            $links[$id] = $base . 'ctx1_' . rtrim(strtr(base64_encode($ctx), '+/', '-_'), '=');
        }
    }
    foreach ([228, 516, 877, 1554, 1654, 2077, 3726, 3737] as $id) $links[$id] = $base . 'hotel1_' . $id;
    ksort($links, SORT_NUMERIC);
    return $links;
}

function fixtureFeedOffer(int $id, int $now, float $price): array
{
    $fields = [
        'tourvisorHotelId' => $id, 'tourId' => "t-$id", 'searchId' => 's', 'observationId' => (string)$id,
        'departureId' => 1, 'countryId' => 7, 'departureDate' => '2027-01-03', 'nights' => 5, 'adults' => 2,
        'childrenCount' => 0, 'mealId' => 7, 'roomId' => 1, 'roomType' => 'deluxe <room> & view',
        'operatorId' => 2, 'price' => $price, 'fuelCharge' => 300, 'currency' => 'RUB',
        'observedAtRaw' => '2026-12-22 12:00:00', 'source' => 'scheduled_monitor', 'priceKind' => 'listing_observation'
    ];
    return $fields + [
        'recordId' => hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        'ageSecondsAtExport' => 60, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $now + 900),
        'currentPriceVerified' => false, 'fullPackagePriceVerified' => false, 'fuelIncluded' => null, 'availabilityVerified' => false,
    ];
}

function fixtureFeedSnapshot(array $links, int $now, bool $all = false): array
{
    $rows = $items = [];
    foreach ($links as $id => $url) {
        $prices = $all || $id === 228 || $id === 241 ? [fixtureFeedOffer($id, $now, 97890.25)] : [];
        $rows[] = [$id, $prices[0]['recordId'] ?? null];
        $items[] = ['tourvisorHotelId' => $id, 'state' => $prices ? 'observed' : 'no_fresh_observation', 'offers' => $prices];
    }
    return [
        'ok' => true, 'format' => 'anytour-hotel-monitor-prices-v1', 'catalogueVersion' => 'hotel-1330-v1',
        'generatedAt' => gmdate('Y-m-d\TH:i:s\Z', $now), 'revision' => hash('sha256', json_encode(['2026-12-23', '2027-11-30', $rows])),
        'scope' => ['tourvisorHotelIds' => array_keys($links), 'departureId' => 1, 'dateFrom' => '2026-12-23',
            'dateTo' => '2027-11-30', 'nightsFrom' => 5, 'nightsTo' => 14, 'adults' => 2, 'childrenCount' => 0, 'currency' => 'RUB'],
        'identityNamespace' => 'tourvisor', 'source' => 'scheduled_monitor', 'observationWindowHours' => 36,
        'timeBasis' => 'database-relative; stored observation timezone is not asserted', 'supplierRequests' => 0,
        'writes' => 0, 'items' => $items, 'missingSemantics' => 'unknown_not_no_tours', 'automaticDispatch' => false,
    ];
}

function fixtureFeedXml(array $links, string $extra): string
{
    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<yml_catalog date=\"2026-12-21 20:35\">\n  <shop>\n    <offers>\n" . $extra;
    foreach ($links as $id => $url) {
        $link = $id % 2 ? "<![CDATA[$url]]>" : $url;
        $xml .= "      <offer id=\"max_$id\">\n        <url>$link</url>\n";
        $text = "Отель №$id &amp; Пляж";
        if ($id === 106 || $id === 241) {
            $xml .= "        <price>88398</price>\n        <currencyId>RUB</currencyId>\n";
            $text .= "\n\n💰 От 88 398 ₽ за двоих\n✈️ Вылет из Москвы 22.12.2026 · 5 ночей\n👥 2 взрослых\n🛏 deluxe room\n🍽 Всё включено\n"
                . "Цена найдена мониторингом 21.12.2026, 08:14 МСК. Стоимость и наличие могут измениться.\n\n✈️ Подберём номер.";
        }
        $desc = "        <description>$text</description>\n";
        $facts = "        <categoryId>1</categoryId>\n        <name>Отель $id</name>\n";
        $xml .= ($id === 228 ? $facts . $desc : $desc . $facts)
            . "        <custom_label_0>max</custom_label_0>\n        <custom_label_1>Сиде</custom_label_1>\n      </offer>\n";
    }
    return $xml . "    </offers>\n  </shop>\n</yml_catalog>\n";
}

/** Public TVID / post pairs only. No provider calls, access tokens or user identifiers. */
function fixtureTelegramLinks(): array
{
    $pairs = json_decode(file_get_contents(__DIR__ . '/fixtures/hotel-telegram-links.json'), true, 8, JSON_THROW_ON_ERROR);
    $links = [];
    foreach ($pairs as $channel => $rows) {
        foreach ($rows as [$id, $post]) {
            checkFeed(!isset($links[$id]), 'duplicate Telegram fixture');
            $links[$id] = "https://t.me/$channel/$post";
        }
    }
    ksort($links, SORT_NUMERIC);
    return $links;
}

function fixtureTelegramSnapshot(array $links, int $now, bool $all = false): array
{
    $snapshot = fixtureFeedSnapshot($links, $now, $all);
    $snapshot['catalogueVersion'] = 'hotel-1589-v1';
    $snapshot['maxRevision'] = fixtureFeedSnapshot(fixtureFeedLinks(), $now, $all)['revision'];
    return $snapshot;
}

function fixtureTelegramBlocks(array $links): string
{
    $xml = '';
    foreach ($links as $id => $url) {
        $xml .= "      <offer id=\"tg_$id\">\n        <url>$url</url>\n";
        $text = "Гостиница $id &amp; Пляж";
        if ($id === 106 || $id === 241 || $id === 228) {
            $xml .= "        <price>88398</price>\n        <currencyId>RUB</currencyId>\n";
            $text .= "\n\n💰 От 88 398 ₽ за двоих\n✈️ Вылет из Москвы 22.12.2026 · 5 ночей\n👥 2 взрослых\n🛏 deluxe room\n🍽 Всё включено\n"
                . "Цена найдена мониторингом 21.12.2026, 08:14 МСК. Стоимость и наличие могут измениться.\n\nУзнать стоимость тура";
        }
        $name = match ($id) {
            381 => 'Путевки в Rehana Royal Beach Resort Aqua Park &amp; Spa',
            469 => 'Путевки в Sultan Gardens Resort',
            default => "Отель $id",
        };
        $area = in_array($id, [381,469], true) ? 'Шарм эль Шейх' : 'Сиде';
        $xml .= "        <description>$text</description>\n        <categoryId>1</categoryId>\n        <name>$name</name>\n"
            . "        <custom_label_0>telegram</custom_label_0>\n        <custom_label_1>$area</custom_label_1>\n";
        if ($id === 241) $xml .= "        <param name=\"Catalog ID\">81</param>\n";
        $xml .= "      </offer>\n";
    }
    return $xml;
}

function runFeedChecks(): void
{
    $links = fixtureFeedLinks();
    $now = strtotime('2026-12-22T09:01:00Z');
    $snapshot = fixtureFeedSnapshot($links, $now);
    $file = 'hotel-posts-max.xml';
    $original = fixtureFeedXml($links, '');
    $result = HotelOfferFeed::render($original, $file, $snapshot, $now);
    checkFeed(substr_count($result, '<offer ') === 2 && substr_count($result, '<price>97890.25</price>') === 2, 'new prices');
    checkFeed(substr_count($result, '💰 От 97 890,25 ₽ за двоих') === 2 && !str_contains($result, '88 398'), 'description');
    checkFeed(substr_count($result, "✈️ Вылет из Москвы 03.01.2027 · 5 ночей\n👥 2 взрослых\n🛏 deluxe &lt;room&gt; &amp; view\n🍽 Всё включено\n"
        . 'Цена найдена мониторингом 22.12.2026, 12:00 МСК.') === 2, 'terms and Moscow timestamp');
    checkFeed(HotelOfferFeed::verify($original, $result, $file, $snapshot, $now + 1), 'verify');
    rejectFeed(fn() => HotelOfferFeed::render($result, $file, $snapshot, $now));
    $telegram = 'hotel-posts-telegram.xml';
    $combined = 'hotel-posts-all.xml';
    $tLinks = fixtureTelegramLinks();
    $tSnap = fixtureTelegramSnapshot($tLinks, $now);
    $tg = fixtureTelegramBlocks($tLinks);
    $single = fixtureFeedXml([], $tg);
    $all = fixtureFeedXml($links, $tg);
    $published = HotelOfferFeed::render($single, $telegram, $tSnap, $now);
    $public = HotelOfferFeed::render($all, $combined, $tSnap, $now);
    checkFeed(substr_count($published, '<offer ') === 1 && substr_count($published, '<price>97890.25</price>') === 1,
        'Telegram price and identity count');
    checkFeed(str_contains($published, '<param name="Catalog ID">81</param>') && !str_contains($published, '88 398')
        && !str_contains($published, '<price>88398</price>') && substr_count($published, 'Узнать стоимость тура') === 1,
        'erase old Telegram terms only, keep attribution and CTA');
    checkFeed(HotelOfferFeed::verify($single, $published, $telegram, $tSnap, $now + 1), 'Telegram readback');
    checkFeed(HotelOfferFeed::verify($all, $public, $combined, $tSnap, $now + 1), 'combined readback');
    rejectFeed(fn() => HotelOfferFeed::render($published, $telegram, $tSnap, $now));
    foreach ([$result => ['max_228','max_241'], $published => ['tg_241'], $public => ['max_228','max_241','tg_241']] as $xml => $ids) {
        preg_match_all('~<offer id="([^"]+)">~', $xml, $matches);
        sort($matches[1]);
        checkFeed($matches[1] === $ids && count($ids) === substr_count($xml, '<price>'), 'only fresh offers');
    }
    $allPrices = fixtureTelegramSnapshot($tLinks, $now, true);
    $completeTg = HotelOfferFeed::render($single, $telegram, $allPrices, $now);
    $maxRoutes = HotelOfferFeed::routeXml($original, $file, $snapshot, $now);
    $tgRoutes = HotelOfferFeed::routeXml($single, $telegram, $tSnap, $now);
    $allRoutes = HotelOfferFeed::routeXml($all, $combined, $tSnap, $now);
    rejectFeed(fn() => HotelOfferFeed::verify($all, $allRoutes, $combined, $tSnap, $now));
    rejectFeed(fn() => HotelOfferFeed::verify($single, $completeTg, $telegram, $tSnap, $now));
    rejectFeed(fn() => HotelOfferFeed::verify($single, $published, $telegram, $allPrices, $now));
    checkFeed(!str_contains($published, 'tg_106') && str_contains($completeTg, 'tg_106'), 'fresh price restores route');
    checkFeed(HotelOfferFeed::render($single, $telegram, $tSnap, $now) === $published, 'withdraw again');
    $excluded = (new ReflectionClass(HotelOfferFeed::class))->getReflectionConstant('OWNER_EXCLUDED')->getValue();
    checkFeed(count($excluded) === 293 && hash('sha256', json_encode($excluded, JSON_THROW_ON_ERROR)) === 'e47ec1cfe45bbb902a52eb2d0540137dbaa8f55072399db3bcfe24132f3034cb', 'exact owner policy');
    checkFeed(!array_diff([342,738,1028,1258,1465,1554,2948,2984,4369,7898,9228,12170,13841,16943,22771,23721,27647,33311,37165,42509,43537,44442,47466,65249,66558,66561,69130,76121,76125,82106,103130,103222,103733,108372,109849,110555,111414,112751,113292,113788,116757,118713,125550,126102,126756,128156,143790],$excluded), 'exact 47 approved exclusions');
    $paused = ['tg_228', 'tg_516', 'tg_877', 'tg_1554', 'tg_1654'];
    $holds = (new ReflectionClass(HotelOfferFeed::class))->getReflectionConstant('TELEGRAM_PRICE_HOLDS')->getValue();
    checkFeed($holds === [...$paused, 'tg_2077', 'tg_3726', 'tg_3737'], 'keep all eight price holds');
    $originals = [132 => 78, 2493 => 661, 4181 => 555, 43676 => 642, 70048 => 523, 73974 => 207,
        236 => 1110, 358 => 65, 393 => 85, 1260 => 548, 1273 => 355,
        1589 => 1106, 2458 => 686, 2522 => 1049, 2794 => 1056, 17595 => 455,
        26844 => 1048, 43689 => 878, 61760 => 373, 64918 => 1046, 70030 => 517,
        73082 => 1025,
    ];
    foreach ($originals as $tv => $mid) {
        $url = 'https://t.me/any_toour/' . $mid;
        checkFeed(!in_array($url, $tLinks, true) && substr_count($completeTg, '<url>' . $url . '</url>') === 1,
            'unique original');
        rejectFeed(fn() => HotelOfferFeed::verify($single, str_replace($url, $tLinks[$tv], $completeTg), $telegram, $allPrices, $now));
        rejectFeed(fn() => HotelOfferFeed::render(str_replace($tLinks[$tv], $url, $single), $telegram, $tSnap, $now));
    }
    foreach ([$maxRoutes=>['max'=>$links],$tgRoutes=>['tg'=>$tLinks],$allRoutes=>['max'=>$links,'tg'=>$tLinks]] as $body=>$views) {
        $doc = new DOMDocument(); checkFeed($doc->loadXML($body,LIBXML_NONET),'filtered XML');
        $actual=[]; foreach((new DOMXPath($doc))->query('/yml_catalog/shop/offers/offer') as $offer) $actual[$offer->getAttribute('id')]=$offer->getElementsByTagName('url')->item(0)->textContent;
        $expected=[]; foreach($views as $channel=>$routes)foreach($routes as $id=>$url)if(!in_array($id,$excluded,true))$expected[$channel.'_'.$id]=$url;
        foreach ($paused as $key) unset($expected[$key]);
        if (isset($views['tg'])) foreach ($originals as $tv => $mid) $expected['tg_' . $tv] = 'https://t.me/any_toour/' . $mid;
        ksort($actual);ksort($expected);checkFeed($actual===$expected,'all and only approved active routes');
    }
    foreach ([$telegram => $single, $combined => $all] as $view => $template) {
        $full = HotelOfferFeed::render($template, $view, $allPrices, $now);
        $count = $view === $telegram ? 1292 : 2418;
        checkFeed(substr_count($full, '<offer ') === $count && substr_count($full, '<price>') === $count, 'all active routes priced');
        foreach ([2803,22940,24744,28668,109335] as $archived) {
            checkFeed(isset($links[$archived], $tLinks[$archived])
                && !str_contains($full, 'id="max_' . $archived . '"')
                && !str_contains($full, 'id="tg_' . $archived . '"'), 'owner exclusion overrides fresh prices');
        }
        foreach ([381 => '381-49844772b81d.jpg', 469 => '469-91e028fe0075.jpg'] as $id => $fileName) {
            checkFeed(preg_match('~<offer id="tg_' . $id . '">(.*?)</offer>~s', $full, $block) === 1
                && substr_count($block[1], '<picture>') === 1 && str_contains($block[1], $fileName . '</picture>'),
                'verified Telegram cover');
        }
        foreach ([228 => 498, 516 => 1146, 877 => 1981, 1554 => 9374, 1654 => 12111,
            2077 => 28666, 3726 => 109900, 3737 => 111045] as $id => $actual) {
            checkFeed(!str_contains($full, '<offer id="tg_' . $id . '">'), 'omit conflicting Telegram route');
            foreach ($view === $telegram || in_array($id,[1554,2077,3726,3737],true) ? ["tg_$actual"] : ["tg_$actual", "max_$id"] as $valid) {
                checkFeed(preg_match('~<offer id="' . $valid . '">(.*?)</offer>~s', $full, $block) === 1
                    && str_contains($block[1], '<price>97890.25</price>'), 'valid route still priced');
            }
        }
    }
    $other = str_replace('<name>Путевки в Sultan Gardens Resort</name>', '<name>Путевки в другой отель</name>', $single);
    checkFeed(!str_contains(HotelOfferFeed::render($other, $telegram, $allPrices, $now), '469-91e028fe0075.jpg'), 'wrong hotel');
    $existing = str_replace('<name>Путевки в Sultan Gardens Resort</name>',
        '<picture>https://example.org/verified.jpg</picture><name>Путевки в Sultan Gardens Resort</name>', $single);
    $kept = HotelOfferFeed::render($existing, $telegram, $allPrices, $now);
    checkFeed(!str_contains($kept, '469-91e028fe0075.jpg') && str_contains($kept, 'verified.jpg'), 'preserve template photo');
    checkFeed(count(array_diff_key($tLinks, $links)) === 259, 'Telegram-only roster');
    foreach ([$telegram => $single, $combined => $all] as $view => $template) {
        rejectFeed(fn() => HotelOfferFeed::render($template, $view, $snapshot, $now));
        rejectFeed(fn() => HotelOfferFeed::render($template, $view, $tSnap, $now + 121));
        rejectFeed(fn() => HotelOfferFeed::verify($template, $template, $view, $tSnap, $now));
        foreach (['tg_241', 't.me/anytour/968', 'Catalog ID', 'telegram</custom_label_0>', 'Цена найдена мониторингом'] as $field) {
            rejectFeed(fn() => HotelOfferFeed::render(str_replace($field, 'x', $template), $view, $tSnap, $now));
        }
    }
    foreach (['maxRevision', 'revision'] as $field) {
        $bad = $tSnap;
        $bad[$field] = str_repeat('f', 64);
        rejectFeed(fn() => HotelOfferFeed::render($all, $combined, $bad, $now));
    }
    $bad = $tSnap;
    array_pop($bad['items']);
    rejectFeed(fn() => HotelOfferFeed::render($single, $telegram, $bad, $now));
    rejectFeed(fn() => HotelOfferFeed::render($original, $file, $tSnap, $now));
    foreach (['97890.25', 'Отель №241', 'Всё включено', 'hotel1_228', 'custom_label_1', '2026-12-22 12:01'] as $field) {
        rejectFeed(fn() => HotelOfferFeed::verify($original, str_replace($field, 'x', $result), $file, $snapshot, $now));
    }
    rejectFeed(fn() => HotelOfferFeed::verify($original, $original, $file, $snapshot, $now));
    rejectFeed(fn() => HotelOfferFeed::render($original, 'hotel-posts-telegram.xml', $snapshot, $now));
    foreach (['hotel1_228', 'max_241', 'Цена найдена мониторингом', '💰 От', '<price>88398</price>'] as $field) {
        rejectFeed(fn() => HotelOfferFeed::render(str_replace($field, 'x', $original), $file, $snapshot, $now));
    }
    $pos = array_search(241, array_keys($links), true);
    foreach (['tourvisorHotelId' => 228, 'departureDate' => '2026-12-10', 'price' => -5, 'nights' => 17, 'currency' => 'USD',
              'roomType' => "x\n💰", 'recordId' => str_repeat('b', 64), 'ageSecondsAtExport' => 129600, 'fuelIncluded' => true,
              'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $now)] as $key => $value) {
        $bad = $snapshot;
        $bad['items'][$pos]['offers'][0][$key] = $value;
        rejectFeed(fn() => HotelOfferFeed::render($original, $file, $bad, $now));
    }
    $bad = $snapshot;
    array_pop($bad['items']);
    rejectFeed(fn() => HotelOfferFeed::render($original, $file, $bad, $now));
    $bad = $snapshot;
    $bad['items'][$pos]['offers'] = [];
    rejectFeed(fn() => HotelOfferFeed::render($original, $file, $bad, $now));
    echo "HOTEL OFFER FEED REGRESSION PASSED\n";
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) runFeedChecks();


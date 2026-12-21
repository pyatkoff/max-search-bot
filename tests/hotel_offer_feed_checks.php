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

function runFeedChecks(): void
{
    $links = fixtureFeedLinks();
    $now = strtotime('2026-12-22T09:01:00Z');
    $snapshot = fixtureFeedSnapshot($links, $now);
    $file = 'hotel-posts-max.xml';
    $original = fixtureFeedXml($links, '');
    $result = HotelOfferFeed::render($original, $file, $snapshot, $now);
    checkFeed(substr_count($result, '<offer ') === 1330 && substr_count($result, '<price>97890.25</price>') === 2, 'new prices');
    checkFeed(substr_count($result, '💰 От 97 890,25 ₽ за двоих') === 2 && !str_contains($result, '88 398'), 'description');
    checkFeed(substr_count($result, "✈️ Вылет из Москвы 03.01.2027 · 5 ночей\n👥 2 взрослых\n🛏 deluxe &lt;room&gt; &amp; view\n🍽 Всё включено\n"
        . 'Цена найдена мониторингом 22.12.2026, 12:00 МСК.') === 2, 'terms and Moscow timestamp');
    checkFeed(HotelOfferFeed::verify($original, $result, $file, $snapshot, $now + 1), 'verify');
    checkFeed(HotelOfferFeed::render($result, $file, $snapshot, $now) === $result, 'stable re-render');
    $tg = '';
    for ($i = 1; $i <= 1589; $i++) {
        $tg .= "      <offer id=\"tg_$i\"><url>https://t.me/anytour/$i</url><price>4</price><currencyId>RUB</currencyId>"
            . "<custom_label_0>telegram</custom_label_0></offer>\n";
    }
    $all = fixtureFeedXml($links, $tg);
    $public = HotelOfferFeed::render($all, 'hotel-posts-all.xml', $snapshot, $now);
    checkFeed(str_contains($public, $tg) && str_replace($tg, '', $public) === $result, 'Telegram unchanged');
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

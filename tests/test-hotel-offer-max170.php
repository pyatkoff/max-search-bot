<?php
declare(strict_types=1);
// No HTTP, real catalogue paths, production grants, edits or supplier requests.
if (PHP_SAPI !== 'cli') exit(2);
require __DIR__ . '/hotel_offer_feed_checks.php';

function extraRows(string $xml): array {
    preg_match_all('~<offer id="([^"]+)">.*?</offer>~s', $xml, $m);
    $rows = array_combine($m[1], $m[0]);
    checkFeed(count($rows) === count($m[0]), 'duplicate');
    return $rows;
}
function fixtureHeader(string $line): void {
    [$key, $value] = explode(': ', $line, 2);
    $GLOBALS['headers'][$key] = $value;
}
function offlineSnapshot(?int $timeout, bool $telegram): array {
    $GLOBALS['reads'][] = $telegram;
    if ($GLOBALS['flip']) ($GLOBALS['flip'])();
    return $GLOBALS[$telegram ? 'both' : 'mx'];
}
function feedRequest(string $file, string $method = 'GET'): array {
    $GLOBALS['headers'] = $GLOBALS['reads'] = [];
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REQUEST_URI'] = '/feed/' . $file . '?expanded=1';
    http_response_code(200);
    ob_start();
    require $GLOBALS['tmp'] . '/feed/hotel-offers.php';
    return [ob_get_clean(), $GLOBALS['headers'], http_response_code(), $GLOBALS['reads']];
}
function removeFeedFixture(string $dir): void {
    foreach (new FilesystemIterator($dir) as $file) {
        if (!$file->isLink() && $file->isDir()) removeFeedFixture($file->getPathname());
        else unlink($file->getPathname());
    }
    rmdir($dir);
}

umask(0077);
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/feed-' . bin2hex(random_bytes(10));
mkdir($tmp, 0700);
try {
    foreach (['services', 'resources', 'monitor', 'feed'] as $name) mkdir("$tmp/$name", 0700);
    $grant = "$tmp/monitor/max170-feed-admission-v1.json";
    $data = "$tmp/resources/max190-feed-supplement.json";
    $helper = "$tmp/services/Max190FeedSupplement.php";
    copy("$root/resources/max190-feed-supplement.json", $data);
    copy("$root/services/Max190FeedSupplement.php", $helper);
    $proof = json_encode([
        'schema' => 1, 'kind' => 'max170-feed-admission-v1', 'channels' => ['max','all'],
        'source' => 'ready-1589', 'retained' => 170, 'excluded' => 20,
        'canonical_sha256' => hash_file('sha256', "$root/resources/max2-common-v2/supplement-v190.json"),
        'supplement_sha256' => hash_file('sha256', $data), 'helper_sha256' => hash_file('sha256', $helper),
        'owner_exclusion_sha256' => '35d02d26c4baafa404d80ad7a0e21df363823de43f73dd041c1a494ed000a516'
    ], JSON_THROW_ON_ERROR) . "\n";
    // Redirect only the private file, HTTP transport and fixture clock in an isolated copy.
    $source = file_get_contents("$root/services/HotelOfferFeed.php");
    $source = str_replace('/var/www/anytoour/data/hotel-price-monitor/max170-feed-admission-v1.json', $grant, $source, $times);
    checkFeed($times === 1, 'private path');
    $source = str_replace('final class HotelOfferFeed', 'final class FixtureHotelOfferFeed', $source);
    $source = str_replace('self::snapshot(null,', 'offlineSnapshot(null,', $source, $times);
    checkFeed($times === 1, 'offline transport');
    $source = str_replace('$snapshot, time(), $expanded', '$snapshot, $GLOBALS["now"], $expanded', $source);
    file_put_contents("$tmp/services/HotelOfferFeed.php", $source);
    $endpoint = str_replace(["if (PHP_SAPI === 'cli') return;", 'header(', 'HotelOfferFeed::'],
        ['', 'fixtureHeader(', 'FixtureHotelOfferFeed::'], file_get_contents("$root/feed/hotel-offers.php"));
    file_put_contents("$tmp/feed/hotel-offers.php", $endpoint);
    require "$tmp/services/HotelOfferFeed.php";
    $now = strtotime('2026-12-22T09:01:00Z');
    $links = fixtureFeedLinks();
    $tLinks = fixtureTelegramLinks();
    $tg = fixtureTelegramBlocks($tLinks);
    $templates = ['hotel-posts-max.xml' => fixtureFeedXml($links, ''), 'hotel-posts-all.xml' => fixtureFeedXml($links, $tg),
        'hotel-posts-telegram.xml' => fixtureFeedXml([], $tg)];
    foreach ($templates as $file => $xml) file_put_contents("$tmp/feed/$file", $xml);
    $flip = null;
    $on = static function () use ($grant, $proof): void {file_put_contents($grant, $proof); chmod($grant, 0600);};
    $off = static function () use ($grant): void {unlink($grant);};
    checkFeed(!FixtureHotelOfferFeed::expandedEnabled(), 'absent');
    $on(); checkFeed(FixtureHotelOfferFeed::expandedEnabled(), 'exact');
    chmod($grant, 0644); checkFeed(!FixtureHotelOfferFeed::expandedEnabled(), 'public');
    chmod($grant, 0600); chmod(dirname($grant), 0755);
    checkFeed(!FixtureHotelOfferFeed::expandedEnabled(), 'directory');
    chmod(dirname($grant), 0700);
    link($grant, "$tmp/hard"); checkFeed(!FixtureHotelOfferFeed::expandedEnabled(), 'hardlink'); unlink("$tmp/hard");
    rename($grant, "$tmp/real"); symlink("$tmp/real", $grant);
    checkFeed(!FixtureHotelOfferFeed::expandedEnabled(), 'symlink'); $off();
    file_put_contents($grant, str_replace('"retained":170', '"retained":171', $proof));
    checkFeed(!FixtureHotelOfferFeed::expandedEnabled(), 'scope'); $off();
    $priceHeader = 'X-AnyTour-Price-Revision';
    $extraHeader = 'X-AnyTour-Max-Supplement-Revision';
    $tgHeader = 'X-AnyTour-Telegram-Revision';
    foreach ([false, true] as $priced) {
        $ready = ['readyGeneration' => str_repeat('b', 64), 'unreadIds' => []];
        $mx = fixtureFeedSnapshot($links, $now, $priced) + $ready;
        $both = fixtureTelegramSnapshot($tLinks, $now, $priced) + $ready;
        $extra = [];
        foreach ($templates as $file => $xml) {
            $max = $file !== 'hotel-posts-telegram.xml';
            $telegram = $file !== 'hotel-posts-max.xml';
            [$old, $headers, $status, $reads] = feedRequest($file);
            checkFeed($status === 200 && $reads === [$telegram] && !isset($headers[$extraHeader]), 'off');
            checkFeed($old === HotelOfferFeed::render($xml, $file, $telegram ? $both : $mx, $now), 'legacy bytes');
            $on();
            [$new, $headers, $status, $reads] = feedRequest($file);
            checkFeed($status === 200 && $reads === [true], 'single READY');
            checkFeed(($headers[$priceHeader] ?? null) === ($max ? $mx['revision'] : null), 'max header');
            checkFeed(($headers[$tgHeader] ?? null) === ($telegram ? $both['revision'] : null), 'tg header');
            checkFeed(($headers[$extraHeader] ?? null) === ($max ? FixtureHotelOfferFeed::max190Revision($both) : null), 'extra header');
            checkFeed(feedRequest($file, 'HEAD') === ['', $headers, 200, [true]], 'head');
            checkFeed(FixtureHotelOfferFeed::verify($xml, $new, $file, $both, $now), 'proof');
            $before = extraRows($old);
            $after = extraRows($new);
            checkFeed(!array_diff_assoc($before, $after), 'legacy drift');
            $extra[$file] = array_diff_key($after, $before);
            checkFeed(count($extra[$file]) === ($max && $priced ? 170 : 0), 'scope');
            checkFeed(substr_count(implode('', $extra[$file]), '<price>') === ($max && $priced ? 170 : 0), 'price');
            checkFeed(count($after) === substr_count($new, '<price>'), 'priced rows only');
            $routes = FixtureHotelOfferFeed::routeXml($xml, $file, $both, $now);
            checkFeed(count(extraRows($routes)) === ($max ? ($telegram ? 2588 : 1296) : 1292), 'full route index');
            if (!$priced) rejectFeed(fn() => FixtureHotelOfferFeed::verify($xml, $routes, $file, $both, $now));
            if ($max) rejectFeed(fn() => FixtureHotelOfferFeed::verify($xml, $old, $file, $both, $now));
            else checkFeed($new === $old, 'telegram unchanged');
            $off();
            checkFeed(feedRequest($file)[0] === $old, 'rollback');
        }
        checkFeed($extra['hotel-posts-max.xml'] === $extra['hotel-posts-all.xml'], 'max/all identity');
    }
    // Both directions of a mode change inside the simulated source request.
    $file = 'hotel-posts-max.xml';
    $old = feedRequest($file);
    $flip = $on; checkFeed(feedRequest($file) === $old, 'enable race');
    $flip = null; $new = feedRequest($file);
    $flip = $off; checkFeed(feedRequest($file) === $new, 'disable race');
    $flip = null; $on();
    $backup = $both;
    unset($both['readyGeneration'], $both['unreadIds']);
    checkFeed(feedRequest($file)[2] === 503, 'legacy snapshot');
    $both = $backup; $both['maxRevision'] = str_repeat('f', 64);
    checkFeed(feedRequest($file)[2] === 503, 'legacy subset');
    $both = $backup;
    $id = (int)substr(array_key_first($extra[$file]), 4);
    $i = array_search($id, array_column($both['items'], 'tourvisorHotelId'), true);
    $both['items'][$i]['offers'] = [];
    $both['items'][$i]['state'] = 'unread';
    $both['unreadIds'] = [$id];
    $rows = array_map(fn($r) => [$r['tourvisorHotelId'], $r['offers'][0]['recordId'] ?? null], $both['items']);
    $both['revision'] = hash('sha256', json_encode([$both['scope']['dateFrom'], $both['scope']['dateTo'], $rows]));
    [$out, $h, $status] = feedRequest($file);
    checkFeed($status === 200 && $h[$extraHeader] !== $new[1][$extraHeader] && $h[$priceHeader] === $new[1][$priceHeader], 'revision isolation');
    foreach ($templates as $name => $template) {
        $key = ($name === 'hotel-posts-telegram.xml' ? 'tg_' : 'max_') . $id;
        $expected = FixtureHotelOfferFeed::render($template, $name, $backup, $now);
        $seen = feedRequest($name)[0];
        $routes = FixtureHotelOfferFeed::routeXml($template, $name, $both, $now);
        checkFeed(isset(extraRows($routes)[$key]) && !isset(extraRows($seen)[$key]), 'withdraw unread');
        if ($name === 'hotel-posts-all.xml') checkFeed(!isset(extraRows($seen)['tg_' . $id]), 'both channels withdrawn');
        $unread = $both;
        $both['items'][$i]['state'] = 'no_fresh_observation';
        $both['unreadIds'] = [];
        checkFeed(feedRequest($name)[0] === $seen, 'withdraw stale');
        $both = $backup;
        checkFeed(feedRequest($name)[0] === $expected && isset(extraRows($expected)[$key]), 'restore on next snapshot');
        $both = $unread;
    }
    // A verified empty market may remove every offer. A read failure must not do that.
    $both = fixtureTelegramSnapshot($tLinks, $now) + $ready;
    $emptyRevision = static function (array $ids) use ($both): string {
        return hash('sha256', json_encode([$both['scope']['dateFrom'], $both['scope']['dateTo'],
            array_map(fn($id) => [$id, null], $ids)], JSON_THROW_ON_ERROR));
    };
    $both['revision'] = $emptyRevision(array_keys($tLinks));
    $both['maxRevision'] = $emptyRevision(array_keys($links));
    foreach ([[], [2803], [241], array_keys($tLinks)] as $unread) {
        $both['unreadIds'] = $unread;
        $missing = array_fill_keys($unread, true);
        foreach ($both['items'] as $key => $row) {
            $both['items'][$key]['offers'] = [];
            $both['items'][$key]['state'] = isset($missing[$row['tourvisorHotelId']]) ? 'unread' : 'no_fresh_observation';
        }
        foreach (array_keys($templates) as $name) {
            foreach (['GET', 'HEAD'] as $method) {
                [$body, $headers, $status] = feedRequest($name, $method);
                if (isset($missing[241])) {
                    checkFeed($status === 503 && $body === '' && ($headers['Retry-After'] ?? null) === '30', 'ambiguous empty');
                } else {
                    checkFeed($status === 200 && !str_contains($body, '<offer '), 'confirmed empty');
                }
            }
        }
    }
    $both = $backup;
    file_put_contents($data, ' ', FILE_APPEND);
    checkFeed(feedRequest($file)[2] === 503 && feedRequest('hotel-posts-telegram.xml')[2] === 200, 'data corruption');
    $off(); checkFeed(feedRequest($file) === $old, 'off without data');
    echo "MAX170 OK. Closed admission, READY, GET/HEAD, race, rollback, corruption, Telegram identity, unread price, revision parity.\n";
} finally {
    removeFeedFixture($tmp);
}

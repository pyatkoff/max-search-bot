<?php
declare(strict_types=1);

const APP = '/var/www/anytoour/data/www/app.anytoour.ru';
const OPS = '/var/www/anytoour/data/channel-post-operations';
const APP_HEAD = '6c43bb2e7074f44433a9fa2b31d9a0e58ced3f54';
const PRICE = '9d30a93c276578942748ff4975e0986f3f56f67de6e9670a956bd11648607f3e';
const PRICE_SLOT = 1796859000;
const FROM = 1796861700;
const UNTIL = 1796863200;
const BATCHES = [
    'commercial-channel-hotel-feeds-20261210-update1' => [10, 1282, 1055],
    'commercial-channel-hotel-feeds-20261210-update2' => [50, 1292, 1065],
];
const FEEDS = ['telegram','max','all'];

ini_set('display_errors','0');
ini_set('log_errors','0');

function need(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function bytes(string $path, int $limit = 4000000): string
{
    $data = file_get_contents($path,false,null,0,$limit+1);
    need(is_string($data) && $data !== '' && strlen($data)<=$limit,'file_read_failed');
    return $data;
}

function acquire(string $path, int $mode)
{
    need(realpath($path)===$path && is_file($path) && !is_link($path),'expected_lock_file_missing');
    $f=fopen($path,'rb');
    need(is_resource($f) && flock($f,$mode | LOCK_NB),'price_or_content_busy');
    $onDisk=stat($path); $open=fstat($f);
    need($onDisk['dev']===$open['dev'] && $onDisk['ino']===$open['ino'],'lock_identity_changed');
    return $f;
}

function appCheck(): void
{
    need(getcwd()===APP && realpath(APP)===APP && PHP_SAPI==='cli','app_root_changed');
    $head=trim((string)shell_exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false rev-parse HEAD'));
    $dirty=trim((string)shell_exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false status --porcelain --untracked-files=no'));
    need($head===APP_HEAD && $dirty==='','app_checkout_changed');
}

require APP . '/config.php';
require_once APP . '/services/ChannelPostRuntime.php';
require_once APP . '/services/PromotedHotelPriceWriter.php';

function retireDeletedTelegramPosts(string $raw): void
{
    $pdo = $timer = $editor = null;
    try {
        appCheck();
        need(hash_equals('0a1aa288dec091ed07c91f03eb053440e5ad8c304a5241f8730f8b684e791b95', hash('sha256', $raw)), 'approved_manifest_changed');
        $plan = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        need(array_values($plan['remove']) === array_map(static fn(int $id): string => 'https://t.me/anytour/' . $id, range(1820, 1834)), 'remove_scope_changed');
        $control = PromotedHotelPriceWriter::publicBytes('https://t.me/anytour/1141?embed=1&mode=tme', 1000000);
        need(preg_match('~data-post=["\x27]anytour/1141["\x27]~', $control) === 1, 'public_read_control_failed');
        foreach ($plan['remove'] as $url) {
            $body = PromotedHotelPriceWriter::publicBytes($url . '?embed=1&mode=tme', 1000000);
            need(preg_match('~data-post=["\x27]anytour/' . basename($url) . '["\x27]~', $body) === 0, 'target_still_visible');
        }
        $timer = acquire('/var/www/anytoour/data/hotel-price-monitor/timer.lock', LOCK_SH);
        $editor = acquire(OPS . '/monitor-price-after-collection-v1.jsonl', LOCK_EX);
        appCheck();

        $feeds = [];
        foreach (['telegram', 'max', 'all'] as $name) {
            $path = APP . '/feed/hotel-posts-' . $name . '.xml';
            need(realpath($path) === $path && !is_link($path) && is_file($path), 'feed_file_identity_changed');
            $feed = simplexml_load_string(bytes($path), SimpleXMLElement::class, LIBXML_NONET);
            need($feed !== false && isset($feed->shop->offers), 'invalid_live_feed');
            $ids = [];
            foreach ($feed->shop->offers->offer as $offer) {
                $id = (string)$offer['id'];
                need($id !== '' && !isset($ids[$id]), 'duplicate_live_offer');
                need(!array_key_exists($id, $plan['remove'])
                    && preg_match('~(?:https?://)?t\.me/(?:s/)?anytour/(?:182[0-9]|183[0-4])(?:[^0-9]|$)~i', (string)$offer->url) === 0,
                    'deleted_tg_route_remains');
                $ids[$id] = true;
            }
            $feeds[$name] = $ids;
        }
        $union = $feeds['telegram'] + $feeds['max'];
        need(count($union) === count($feeds['telegram']) + count($feeds['max'])
            && count($union) === count($feeds['all']) && !array_diff_key($union, $feeds['all']), 'combined_feed_not_exact_union');

        $pdo = ConversationDb::connection();
        $registry = new ChannelPostRegistryService($pdo);
        $select = $pdo->prepare("SELECT pp.id, pp.current_version_id FROM post_publications pp
            JOIN post_channels pc ON pc.id=pp.post_channel_id AND pc.source_id=pp.source_id
            JOIN projects p ON p.id=pc.project_id
            WHERE pc.id=6 AND p.project_key='anytour' AND pc.platform='telegram' AND pc.bot_key='anyru_bot'
                AND pc.channel_id='-1001845835645' AND pp.external_message_id=? FOR UPDATE");
        $update = $pdo->prepare('UPDATE post_publications SET current_version_id=NULL WHERE id=? AND current_version_id=?');
        $archived = $pdo->prepare("SELECT state FROM post_versions WHERE publication_id=? AND id=?");
        $pdo->beginTransaction();
        $retired = [];
        foreach ($plan['remove'] as $offer => $url) {
            $mid = basename($url);
            $tv = (int)substr($offer, 3);
            $select->execute([$mid]);
            $items = $select->fetchAll(PDO::FETCH_ASSOC);
            $select->closeCursor();
            need(count($items) === 1 && $items[0]['current_version_id'] !== null, 'registry_pointer_missing');
            $id = (int)$items[0]['id'];
            $version = (int)$items[0]['current_version_id'];
            $row = $registry->publication($id);
            need(is_array($row) && (int)$row['version_id'] === $version && $row['state'] === 'sent'
                && ($row['snapshot']['post_url'] ?? null) === $url
                && (int)($row['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $tv, 'registry_preimage_changed');
            $update->execute([$id, $version]);
            need($update->rowCount() === 1 && $registry->publication($id) === null
                && $registry->resolveToken('anytour', 'telegram', 'anyru_bot', $row['start_payload']) === null, 'registry_route_still_active');
            $archived->execute([$id, $version]);
            need($archived->fetchColumn() === 'sent', 'historical_receipt_changed');
            $archived->closeCursor();
            $retired[] = ['mid' => (int)$mid, 'tvid' => $tv, 'archived_version' => $version];
        }
        $pdo->commit();
        foreach ($retired as $item) {
            $select->execute([(string)$item['mid']]);
            $items = $select->fetchAll(PDO::FETCH_ASSOC);
            $select->closeCursor();
            need(count($items) === 1 && $items[0]['current_version_id'] === null
                && $registry->publication((int)$items[0]['id']) === null, 'registry_post_commit_readback_failed');
        }
        echo json_encode(['status' => 'committed', 'provider_writes' => 0, 'xml_writes' => 0,
            'xml_offer_counts' => array_map('count', $feeds), 'retired' => $retired], JSON_THROW_ON_ERROR) . "\n";
    } catch (Throwable $e) {
        if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
        $reason = $e instanceof RuntimeException && preg_match('/\A[a-z_]{1,100}\z/D', $e->getMessage()) === 1
            ? $e->getMessage() : 'unexpected_error';
        echo json_encode(['status' => 'reconcile_before_retry', 'reason' => $reason]) . "\n";
        exit(2);
    } finally {
        if (is_resource($editor)) fclose($editor);
        if (is_resource($timer)) fclose($timer);
    }
}

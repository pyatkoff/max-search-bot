<?php
declare(strict_types=1);

const PROJECT = 'anytour';
const BOT = 'anyru_bot';
const TARGET_CHANNEL = '-1001845835645';
const TARGET_SOURCE = 'tg_anytour_msk';
const OPERATIONS = '/var/www/anytoour/data/channel-post-operations';

ini_set('display_errors', '0');
ini_set('log_errors', '0');

function requireCondition(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function checkInstalled(string $expected, array &$receipt): void
{
    $installed = trim((string) shell_exec('git rev-parse --verify HEAD 2>/dev/null'));
    $dirty = [];
    exec('git status --porcelain --untracked-files=no -- services/ChannelPost* integrations/ChannelPost* 2>/dev/null', $dirty, $status);
    $receipt['app_check'] = [
        'expected' => $expected,
        'observed' => preg_match('/\A[a-f0-9]{40}\z/D', $installed) === 1 ? $installed : null,
        'git_status_read' => $status === 0,
        'channel_files_clean' => $status === 0 && $dirty === [],
    ];
    requireCondition($receipt['app_check']['observed'] !== null && $status === 0, 'installed_checkout_unreadable');
    requireCondition($installed === $expected, 'installed_application_sha_changed');
    requireCondition($dirty === [], 'installed_channel_files_dirty');
}

function destinationChannel(ChannelPostRegistryService $registry): array
{
    $identity = ChannelPostRuntime::identity('telegram');
    requireCondition(is_array($identity) && $identity['project_key'] === PROJECT
        && $identity['bot_key'] === BOT, 'bot_configuration_changed');
    $channel = $registry->channel(PROJECT, 'telegram', BOT, TARGET_CHANNEL);
    requireCondition(is_array($channel) && (int) $channel['id'] === 6
        && $channel['source_key'] === TARGET_SOURCE && !empty($channel['is_enabled'])
        && ($channel['post_mode'] ?? 'append_button') === 'append_button', 'target_configuration_changed');
    return $channel;
}

function provePublishRights(array $channel): void
{
    $check = (new ChannelPostButtonTransport())->verifyChannel($channel);
    requireCondition(($check['state'] ?? '') === 'ready', 'target_edit_rights_unavailable');
    $me = ChannelPostApiTransport::buttonRequest('telegram', 'POST', 'getMe', [], []);
    $bot = $me['data']['result'] ?? [];
    requireCondition(empty($me['transport_error']) && $me['http'] === 200
        && ($bot['username'] ?? '') === BOT && ($bot['is_bot'] ?? false) === true
        && is_int($bot['id'] ?? null), 'target_bot_identity_unavailable');
    $response = ChannelPostApiTransport::buttonRequest('telegram', 'POST', 'getChatMember', [], [
        'chat_id' => TARGET_CHANNEL,
        'user_id' => $bot['id'],
    ]);
    $member = $response['data']['result'] ?? [];
    requireCondition(empty($response['transport_error']) && $response['http'] === 200
        && ($member['user']['id'] ?? null) === $bot['id']
        && (($member['status'] ?? '') === 'creator' || (($member['status'] ?? '') === 'administrator'
            && ($member['can_post_messages'] ?? false) === true)), 'target_post_rights_unavailable');
}

function verifyCatalogue(array $row): void
{
    $tvid = $row['tvid'];
    $catalog = 'https://anytoour.ru/_preview/search3-local-candidate/data/hotel-details-read-v1.php'
        . '?catalog=anytour&legacyHotelIds%5B%5D=' . $tvid;
    $data = json_decode(publicGet($catalog, 1000000), true, 32, JSON_THROW_ON_ERROR);
    $links = array_values(array_filter($data['links'] ?? [], static fn(array $link): bool =>
        ($link['legacyHotelId'] ?? null) === $tvid));
    requireCondition(($data['ok'] ?? false) === true && ($data['source'] ?? '') === 'anytour-canonical-catalog'
        && count($links) === 1 && ($links[0]['anytourHotelId'] ?? null) === $row['catalog_id']
        && in_array($row['catalog_id'], array_column($data['items'] ?? [], 'id'), true), 'canonical_catalog_link_changed');
}

function publicGet(string $url, int $cap): string
{
    $body = '';
    $curl = curl_init($url);
    requireCondition($curl !== false, 'public_read_unavailable');
    curl_setopt_array($curl, [
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 16, CURLOPT_USERAGENT => 'Mozilla/5.0',
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $cap): int {
            if (strlen($body) + strlen($chunk) > $cap) return 0;
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($curl);
    $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    requireCondition($ok === true && $code === 200, 'public_read_unavailable');
    return $body;
}

function safeReason(Throwable $error): string
{
    $message = $error->getMessage();
    return $error instanceof RuntimeException && preg_match('/\A[a-z_]{1,80}\z/D', $message) === 1
        ? $message : 'preflight_unavailable';
}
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

function appendText(string $path, string $data): void
{
    $f=fopen($path,'xb');
    need(is_resource($f),'staged_file_create_failed');
    try {
        $done=0;
        while ($done<strlen($data)) {
            $count=fwrite($f,substr($data,$done));
            need(is_int($count) && $count>0,'staged_file_write_failed');
            $done+=$count;
        }
        need(fflush($f) && fsync($f),'staged_file_sync_failed');
    } finally { fclose($f); }
}

function offerIndex(string $xml): array
{
    need(!preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i',$xml),'unsafe_xml');
    $dom=new DOMDocument();
    need(@$dom->loadXML($xml,LIBXML_NONET),'invalid_xml');
    $xp=new DOMXPath($dom);
    $nodes=$xp->query('/yml_catalog/shop/offers/offer');
    need($nodes!==false && $nodes->length===$dom->getElementsByTagName('offer')->length,'bad_offer_envelope');
    $rows=[];
    foreach ($nodes as $node) {
        $id=$node->getAttribute('id');
        $url=$xp->query('./url',$node);
        need(preg_match('/\A(?:tg|max)_[1-9][0-9]*\z/D',$id)===1 && !isset($rows[$id]) && $url->length===1,'duplicate_or_bad_offer');
        $rows[$id]=$url->item(0)->textContent;
    }
    return $rows;
}

function offerXml(string $platform, int $id, array $post, array $labels, string $cover): string
{
    $esc=static fn(string $s):string=>htmlspecialchars($s,ENT_XML1|ENT_QUOTES,'UTF-8');
    $key=($platform==='telegram'?'tg_':'max_').$id;
    $name=($platform==='telegram'?'Путевки в ':'Туры в ').$labels['name'];
    $description='Фото и особенности отеля. Узнайте стоимость тура.';
    return '      <offer id="'.$key.'">'."\n"
        .'        <url>'.$esc($post['url'])."</url>\n"
        ."        <categoryId>1</categoryId>\n"
        .'        <picture>'.$esc($cover)."</picture>\n"
        .'        <name>'.$esc($name)."</name>\n"
        .'        <description>'.$esc($description)."</description>\n"
        .'        <custom_label_0>'.$platform."</custom_label_0>\n"
        .($labels['destination']===''?'':'        <custom_label_1>'.$esc($labels['destination'])."</custom_label_1>\n")
        ."      </offer>\n";
}


function step3Union(array $index,array $counts): void
{
    need(array_map('count',$index)===$counts,'offer_count_changed');
    foreach ($index['telegram'] as $id=>$v) need(str_starts_with($id,'tg_'),'wrong_telegram_offer');
    foreach ($index['max'] as $id=>$v) need(str_starts_with($id,'max_'),'wrong_max_offer');
    need(($index['telegram']+$index['max'])==$index['all'],'combined_feed_parity_changed');
}

function sendTelegramPhoto(string $cover, string $caption): array
{
    requireCondition(defined('TELEGRAM_BOT_TOKEN') && TELEGRAM_BOT_TOKEN !== '', 'telegram_token_unavailable');
    $request = curl_init('https://api.telegram.org/bot' . TELEGRAM_BOT_TOKEN . '/sendPhoto');
    requireCondition($request !== false, 'telegram_request_unavailable');
    $raw = '';
    curl_setopt_array($request, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_POSTFIELDS => [
            'chat_id' => TARGET_CHANNEL,
            'disable_notification' => 'true',
            'photo' => new CURLStringFile($cover, 'hotel.png', 'image/png'),
            'caption' => $caption,
        ],
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$raw): int {
            if (strlen($raw) + strlen($chunk) > 262144) {
                return 0;
            }
            $raw .= $chunk;
            return strlen($chunk);
        },
    ]);
    $executed = curl_exec($request);
    $http = (int) curl_getinfo($request, CURLINFO_HTTP_CODE);
    curl_close($request);
    $payload = json_decode($raw, true);
    requireCondition($executed === true && $http === 200 && ($payload['ok'] ?? false) === true
        && is_array($payload['result'] ?? null), 'telegram_send_unconfirmed_no_retry');
    return $payload['result'];
}


const APP = '/var/www/anytoour/data/www/app.anytoour.ru';
const PRICE_LOCK = '/var/www/anytoour/data/hotel-price-monitor/timer.lock';
const MANIFEST_SHA = '9851907c9c587ea78b1fbf038fd4101a9da28ad28ace408ddbedf83292268494';
const FEEDS = ['telegram', 'max', 'all'];

function coverUrl(array $row, string $commit): string
{
    $base = 'https://raw.githubusercontent.com/pyatkoff/max-search-bot/';
    if ($row['url'] !== null) {
        $url = $base . 'fcb9ed2a424fc8d7c6c2480522fbb06b5c5d88ad'
            . '/.github/traffic-publish/commercial-wave2-batch1-20261210/' . $row['tvid'] . '.png';
        requireCondition($row['url'] === $url, 'unexpected_pinned_cover_url');
        return $url;
    }
    requireCondition(preg_match('/\A[a-f0-9]{40}\z/D', $commit) === 1, 'cover_commit_unpinned');
    return $base . $commit . '/.github/traffic-publish/telegram-expansion-219/' . $row['tvid'] . '.png';
}

function journal($stream, array $row): void
{
    $line = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    requireCondition(fwrite($stream, $line) === strlen($line) && fflush($stream) && fsync($stream), 'journal_write_failed');
}

function verifyUnpublished(PDO $pdo, array $row): void
{
    $query = $pdo->query("SELECT v.snapshot_json FROM post_publications p JOIN post_versions v
        ON v.id=p.current_version_id AND v.publication_id=p.id WHERE p.post_channel_id=6 LIMIT 10001");
    $count = 0;
    while ($raw = $query->fetchColumn()) {
        $snap = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        $meta = $snap['metadata'] ?? [];
        requireCondition(++$count <= 10000
            && (int)($meta['hotel_catalog_id'] ?? 0) !== $row['tvid']
            && (int)($meta['anytour_canonical_id'] ?? 0) !== $row['catalog_id']
            && ($meta['logical_id'] ?? '') !== 'commercial-main-hotel-' . $row['tvid'] . '-v1'
            && mb_stripos($snap['text'] ?? '', $row['name']) === false, 'target_registry_match_requires_review');
    }
    $query->closeCursor();
}

function publishOne(PDO $pdo, ChannelPostRegistryService $registry, array $channel, array $row, string $coverCommit): array
{
    $tv = $row['tvid'];
    $operation = 'anytour-issue1566-tv-' . $tv . '-main-telegram-v1';
    $op = OPERATIONS . '/' . $operation;
    $result = ['tvid' => $tv, 'catalog_id' => $row['catalog_id'], 'operation' => $operation,
        'offer_id' => 'tg_' . $tv, 'cover_sha256' => $row['sha256']];
    $started = false;
    $locked = false;
    $log = null;
    $lockName = 'anytour-post-channel-6-hotel-' . $tv;
    try {
        $stmt = $pdo->prepare('SELECT GET_LOCK(?,0)');
        $stmt->execute([$lockName]);
        $locked = (int)$stmt->fetchColumn() === 1;
        $stmt->closeCursor();
        requireCondition($locked, 'same_target_busy');
        requireCondition(!file_exists($op) && !is_link($op), 'operation_exists_reconcile_first');
        verifyUnpublished($pdo, $row);
        verifyCatalogue($row);
        $cover = coverUrl($row, $coverCommit);
        $bytes = publicGet($cover, 1600000);
        $size = getimagesizefromstring($bytes);
        requireCondition(is_array($size) && $size[0] === 1080 && $size[1] === 1080 && $size[2] === IMAGETYPE_PNG
            && hash_equals($row['sha256'], hash('sha256', $bytes)), 'cover_changed');
        $caption = $row['text'];
        requireCondition(mb_check_encoding($caption, 'UTF-8')
            && strlen(mb_convert_encoding($caption, 'UTF-16LE', 'UTF-8')) <= 2048
            && !preg_match('~(?:₽|RUB|https?://)~ui', $caption), 'invalid_caption');
        $actual = destinationChannel($registry);
        requireCondition((int)$actual['config_version'] === (int)$channel['config_version'], 'target_configuration_changed');
        requireCondition(mkdir($op, 0700), 'operation_exists_reconcile_first');
        $log = fopen($op . '/receipt.jsonl', 'x');
        requireCondition(is_resource($log), 'journal_create_failed');
        journal($log, $result + ['state' => 'send_started']);
        $started = true;
        $msg = sendTelegramPhoto($bytes, $caption);
        $mid = (string)($msg['message_id'] ?? '');
        requireCondition((string)($msg['chat']['id'] ?? '') === TARGET_CHANNEL
            && ($msg['chat']['username'] ?? '') === 'anytour' && ($msg['chat']['type'] ?? '') === 'channel'
            && preg_match('/\A[1-9][0-9]{0,19}\z/D', $mid) === 1, 'telegram_returned_identity_mismatch');
        $url = 'https://t.me/anytour/' . $mid;
        $result += ['mid' => $mid, 'url' => $url, 'cover_url' => $cover];
        journal($log, $result + ['state' => 'native_message_observed']);
        $snap = ChannelPostIncomingAdapter::telegramSnapshot($msg);
        requireCondition(is_array($snap) && $snap['text'] === $caption && $snap['post_url'] === $url
            && ($snap['metadata']['capability'] ?? '') === 'supported' && count($snap['attachments']) === 1
            && is_string($snap['attachments'][0]['file_unique_id'] ?? null)
            && $snap['attachments'][0]['file_unique_id'] !== '' && empty($snap['keyboard']), 'telegram_returned_content_mismatch');
        $snap['content_hash'] = ChannelPostIncomingAdapter::contentFingerprint($snap, '', $channel['bot_url']);
        $snap['metadata']['observation_kind'] = 'provider_send_response';
        $snap['metadata']['logical_id'] = 'commercial-main-hotel-' . $tv . '-v1';
        $snap['metadata']['hotel_catalog_id'] = $tv;
        $snap['metadata']['anytour_canonical_id'] = $row['catalog_id'];
        $snap['metadata']['frozen_cover_sha256'] = $row['sha256'];
        $snap['metadata']['source_event_id'] = $operation . ':' . $mid;
        $p = $registry->registerPublication(PROJECT, 'telegram', BOT, TARGET_CHANNEL, $mid, $snap);
        requireCondition(is_array($p) && $p['external_message_id'] === $mid
            && ($p['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $tv, 'destination_registry_observation_mismatch');
        $pub = (int)$p['publication_id'];
        $version = (int)$p['version_id'];
        journal($log, $result + ['state' => 'registered', 'publication_id' => $pub, 'version_id' => $version]);
        if ($p['state'] !== 'sent') {
            (new ChannelPostAutomationService($registry))->processPublication(PROJECT, 'telegram', BOT, $pub, $version);
        }
        $final = $registry->publication($pub);
        requireCondition(is_array($final) && $final['state'] === 'sent' && !empty($final['receipt']['button_verified'])
            && !empty($final['receipt']['content_preserved']) && $final['external_message_id'] === $mid
            && $final['channel_id'] === TARGET_CHANNEL && $final['snapshot']['post_url'] === $url
            && $final['snapshot']['text'] === $caption
            && ($final['snapshot']['attachments'][0]['file_unique_id'] ?? null) === $snap['attachments'][0]['file_unique_id'],
            'telegram_button_readback_unconfirmed_no_retry');
        $payload = $final['start_payload'];
        $buttonUrl = ChannelPostButtonTransport::buttonUrl($final);
        requireCondition($buttonUrl !== '' && $buttonUrl === 'https://t.me/anyru_bot?start=' . $payload,
            'native_button_destination_unconfirmed');
        $entry = ChannelPostEntryService::resolve('telegram', $payload, $registry);
        requireCondition(is_array($entry) && (int)$entry['publication_id'] === $pub
            && (int)$entry['version_id'] === (int)$final['version_id']
            && $entry['source_key'] === TARGET_SOURCE && $entry['snapshot']['post_url'] === $url
            && ($entry['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $tv
            && ($entry['snapshot']['metadata']['anytour_canonical_id'] ?? 0) === $row['catalog_id'], 'canonical_hotel_context_unconfirmed');
        $public = verifyPublishedWidget($url, $mid, $caption, $msg['date'] ?? null);
        $result['public_html_sha256'] = $public['html_sha256'];
        $result['button_readback'] = 'native_telegram_editor_receipt';
        $result['button_url_sha256'] = hash('sha256', $buttonUrl);
        $result['publication_id'] = $pub;
        $result['version_id'] = (int)$final['version_id'];
        $result['state'] = 'published_and_verified';
        journal($log, $result);
        return $result;
    } catch (Throwable $e) {
        $reason = safeReason($e);
        $out = $result + ['state' => ($started || $reason === 'operation_exists_reconcile_first') ? 'unknown' : 'hold',
            'reason' => $reason, 'send_started' => $started];
        if (is_resource($log)) journal($log, $out);
        return $out;
    } finally {
        if (is_resource($log)) fclose($log);
        if ($locked) {
            $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([$lockName]);
        }
    }
}

function verifyPublishedWidget(string $url, string $mid, string $caption, mixed $published): array
{
    for ($read = 0; $read < 2; $read++) {
        try {
            $public = \AnyTour\ExistingPostBatch\parseTransferPublicWidget(
                \AnyTour\ExistingPostBatch\readTransferPublicUrl($url . '?embed=1&mode=tme'), 'anytour', $mid);
            requireCondition($public['single_photo'] && $public['caption'] === $caption
                && $public['published_unixtime'] === $published,
                'public_readback_unconfirmed_no_retry');
            return $public;
        } catch (RuntimeException $error) {
            if ($read !== 0) throw $error;
            sleep(3);
        }
    }
    throw new RuntimeException('public_readback_unconfirmed_no_retry');
}

function snapshots(): array
{
    $raw = $indexed = [];
    foreach (FEEDS as $feed) {
        $path = APP . '/feed/hotel-posts-' . $feed . '.xml';
        need(realpath($path) === $path && is_file($path) && !is_link($path), 'feed_file_identity_changed');
        $raw[$feed] = bytes($path);
        $indexed[$feed] = offerIndex($raw[$feed]);
    }
    step3Union($indexed, ['telegram' => count($indexed['telegram']), 'max' => count($indexed['max']),
        'all' => count($indexed['telegram']) + count($indexed['max'])]);
    return [$raw, $indexed];
}

function commitFeeds(string $dir, array $before, array $indexed, array $added, array $rows): array
{
    $offers = '';
    foreach ($added as $receipt) {
        $row = $rows[$receipt['tvid']];
        $offers .= offerXml('telegram', $row['tvid'], $receipt, ['name' => $row['name'], 'destination' => ''], $receipt['cover_url']);
    }
    $renamed = [];
    $hashes = array_map(static fn(string $xml): string => hash('sha256', $xml), $before);
    try {
        foreach (['telegram', 'all'] as $name) {
            $old = $before[$name];
            need(substr_count($old, '</offers>') === 1, 'feed_offer_envelope_changed');
            $new = str_replace('</offers>', $offers . '</offers>', $old);
            need(strlen($new) <= 4000000 && count(offerIndex($new)) === count($indexed[$name]) + count($added), 'feed_stage_count_changed');
            $path = APP . '/feed/hotel-posts-' . $name . '.xml';
            $mode = fileperms($path) & 0777;
            need(stat($dir)['dev'] === stat($path)['dev'], 'staging_not_same_filesystem');
            appendText($dir . '/' . $name . '.before.xml', $old);
            appendText($dir . '/' . $name . '.next.xml', $new);
            need(chmod($dir . '/' . $name . '.next.xml', $mode) && chmod($dir . '/' . $name . '.before.xml', $mode),
                'feed_staging_mode_failed');
            $hashes[$name] = hash('sha256', $new);
        }
        appendText($dir . '/feed-intent.json', json_encode(['hashes' => $hashes, 'rows' => $added], JSON_THROW_ON_ERROR));
        foreach (['telegram', 'all'] as $name) {
            $path = APP . '/feed/hotel-posts-' . $name . '.xml';
            need(bytes($path) === $before[$name], 'feed_preimage_changed');
            need(rename($dir . '/' . $name . '.next.xml', $path), 'feed_rename_failed');
            $renamed[] = $name;
        }
        [$disk, $post] = snapshots();
        foreach ($hashes as $name => $hash) need(hash('sha256', $disk[$name]) === $hash, 'feed_disk_readback_failed');
        foreach ($added as $receipt) {
            $id = $receipt['offer_id'];
            need(($post['telegram'][$id] ?? '') === $receipt['url'] && ($post['all'][$id] ?? '') === $receipt['url'],
                'feed_route_readback_failed');
        }
        return $hashes;
    } catch (Throwable $e) {
        foreach (array_reverse($renamed) as $name) {
            $path = APP . '/feed/hotel-posts-' . $name . '.xml';
            if (hash_file('sha256', $path) === $hashes[$name]) {
                rename($dir . '/' . $name . '.before.xml', $path);
            }
        }
        throw $e;
    }
}

function expansionBatch(string $manifestBytes, string $payloadBytes): void
{
    $summary = ['state' => 'stopped_before_send', 'rows' => [], 'xml_files_written' => 0];
    $timer = $editor = null;
    try {
        need(getcwd() === APP && realpath(APP) === APP && PHP_SAPI === 'cli', 'app_root_changed');
        need(hash_equals(MANIFEST_SHA, hash('sha256', $manifestBytes)), 'approved_manifest_changed');
        $plan = json_decode($manifestBytes, true, 32, JSON_THROW_ON_ERROR);
        $batch = json_decode($payloadBytes, true, 32, JSON_THROW_ON_ERROR);
        $ids = $batch['ids'];
        need(is_array($ids) && count($ids) >= 1 && count($ids) <= 10
            && count(array_unique($ids)) === count($ids) && $plan['channel'] === TARGET_CHANNEL && $plan['bot'] === BOT, 'publisher_manifest_scope_changed');
        need(is_int($batch['ordinal']) && $batch['ordinal'] >= 0 && $batch['ordinal'] < 23
            && is_int($batch['run_id']) && $batch['run_id'] > 0, 'batch_identity_changed');
        checkInstalled($plan['app'], $summary);
        $timer = acquire(PRICE_LOCK, LOCK_SH);
        $editor = acquire(OPERATIONS . '/monitor-price-after-collection-v1.jsonl', LOCK_EX);
        [$before, $indexed] = snapshots();
        foreach ($before as $name => $xml) {
            need(hash('sha256', $xml) === ($batch['expected_sha256'][$name] ?? ''), 'feed_preimage_changed');
        }
        need(count($indexed['telegram']) >= 1282 && count($indexed['telegram']) + count($ids) <= 1501, 'feed_count_outside_plan');
        $rows = array_column($plan['rows'], null, 'tvid');
        foreach ($ids as $id) {
            need(is_int($id) && isset($rows[$id]) && !isset($indexed['all']['tg_' . $id]), 'duplicate_or_unapproved_tvid');
        }
        ob_start();
        try {
            require APP . '/config.php';
            require_once APP . '/services/ChannelPostRuntime.php';
            require_once APP . '/services/ChannelPostAutomationService.php';
            require_once APP . '/services/ChannelPostEntryService.php';
            require_once APP . '/tools/anytour_existing_post_batch.php';
        } finally { ob_end_clean(); }
        $pdo = ConversationDb::connection();
        $registry = new ChannelPostRegistryService($pdo);
        $channel = destinationChannel($registry);
        requireCondition((int)$channel['config_version'] === 2, 'target_configuration_changed');
        provePublishRights($channel);
        $dir = OPERATIONS . '/telegram-expansion-219-' . $batch['run_id'] . '-' . $batch['ordinal'];
        need(realpath(OPERATIONS) === OPERATIONS && !file_exists($dir) && !is_link($dir) && mkdir($dir, 0700), 'batch_operation_already_exists');
        appendText($dir . '/batch-input.json', $payloadBytes);
        $summary['state'] = 'batch_started';
        $accepted = [];
        foreach ($ids as $id) {
            $item = publishOne($pdo, $registry, $channel, $rows[$id], $batch['cover_commit']);
            $summary['rows'][] = $item;
            if ($item['state'] === 'published_and_verified') $accepted[] = $item;
            if ($item['state'] === 'unknown') break;
        }
        $summary['state'] = 'reconciliation_required';
        if ($accepted !== []) {
            checkInstalled($plan['app'], $summary);
            $summary['files_sha256'] = commitFeeds($dir, $before, $indexed, $accepted, $rows);
            $summary['xml_files_written'] = 2;
        }
        $summary['state'] = in_array('unknown', array_column($summary['rows'], 'state'), true)
            ? 'reconciliation_required' : 'batch_complete';
        appendText($dir . '/receipt.json', json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
    } catch (Throwable $e) {
        if ($summary['state'] === 'batch_started') $summary['state'] = 'reconciliation_required';
        $summary['reason'] = safeReason($e);
    } finally {
        if (is_resource($editor)) fclose($editor);
        if (is_resource($timer)) fclose($timer);
    }
    echo json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
    if ($summary['state'] !== 'batch_complete') exit(2);
}

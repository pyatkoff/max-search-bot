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

function catalogueAndCover(array $row): void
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
    $expectedUrl = 'https://raw.githubusercontent.com/pyatkoff/max-search-bot/fcb9ed2a424fc8d7c6c2480522fbb06b5c5d88ad'
        . '/.github/traffic-publish/commercial-wave2-batch1-20261210/' . $tvid . '.png';
    requireCondition($row['url'] === $expectedUrl, 'cover_not_pinned');
    $bytes = publicGet($expectedUrl, 1600000);
    $size = getimagesizefromstring($bytes);
    requireCondition(is_array($size) && $size[0] === 1080 && $size[1] === 1080 && $size[2] === IMAGETYPE_PNG
        && hash_equals($row['sha256'], hash('sha256', $bytes)), 'cover_changed');
    requireCondition(mb_check_encoding($row['text'], 'UTF-8')
        && strlen(mb_convert_encoding($row['text'], 'UTF-16LE', 'UTF-8')) <= 2048
        && !preg_match('~(?:₽|RUB|https?://)~ui', $row['text']), 'invalid_caption');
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

$lease = null;
$output = ['state' => 'stopped_before_send', 'provider_write_attempts' => 0, 'rows' => []];
try {
    requireCondition(PHP_SAPI === 'cli', 'cli_runtime_required');
    $encoded = getenv('ANYTOUR_EXPANSION_PACKET');
    $raw = is_string($encoded) ? base64_decode($encoded, true) : false;
    requireCondition(is_string($raw) && hash_equals('9851907c9c587ea78b1fbf038fd4101a9da28ad28ace408ddbedf83292268494', hash('sha256', $raw)), 'approved_manifest_changed');
    $plan = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    requireCondition($plan['channel'] === TARGET_CHANNEL && $plan['bot'] === BOT, 'publisher_manifest_scope_changed');
    checkInstalled($plan['app'], $output);
    $root = getcwd();
    ob_start();
    try {
        require $root . '/config.php';
        require_once $root . '/services/ChannelPostRuntime.php';
        require_once $root . '/services/ChannelPostAutomationService.php';
    } finally { ob_end_clean(); }
    $path = OPERATIONS . '/monitor-price-after-collection-v1.jsonl';
    requireCondition(realpath(OPERATIONS) === OPERATIONS && is_file($path) && !is_link($path), 'price_lease_unknown');
    $lease = fopen($path, 'rb');
    requireCondition(is_resource($lease) && flock($lease, LOCK_SH | LOCK_NB), 'content_price_lease_busy');
    clearstatcache(true, $path);
    $held = fstat($lease);
    $live = lstat($path);
    requireCondition(is_array($held) && is_array($live) && !is_link($path)
        && $held['dev'] === $live['dev'] && $held['ino'] === $live['ino'], 'content_price_lease_changed');
    $pdo = ConversationDb::connection();
    $channel = destinationChannel(new ChannelPostRegistryService($pdo));
    provePublishRights($channel);
    $snapshots = $pdo->query("SELECT v.snapshot_json FROM post_publications p JOIN post_versions v
        ON v.id=p.current_version_id AND v.publication_id=p.id WHERE p.post_channel_id=6 LIMIT 10001")
        ->fetchAll(PDO::FETCH_COLUMN);
    requireCondition(count($snapshots) <= 10000, 'registry_read_limit');
    $decoded = array_map(static fn(string $raw): array => json_decode($raw, true, 64, JSON_THROW_ON_ERROR), $snapshots);
    foreach (array_slice($plan['rows'], 0, 7) as $row) {
        try {
            $id = $row['tvid'];
            $dir = OPERATIONS . '/anytour-issue1566-tv-' . $id . '-main-telegram-v1';
            requireCondition(!file_exists($dir) && !is_link($dir), 'operation_exists_no_replay');
            foreach ($decoded as $snapshot) {
                $meta = $snapshot['metadata'] ?? [];
                requireCondition((int)($meta['hotel_catalog_id'] ?? 0) !== $id
                    && (int)($meta['anytour_canonical_id'] ?? 0) !== $row['catalog_id']
                    && ($meta['logical_id'] ?? '') !== 'commercial-main-hotel-' . $id . '-v1'
                    && mb_stripos($snapshot['text'] ?? '', $row['name']) === false, 'target_registry_match_requires_review');
            }
            catalogueAndCover($row);
            $output['rows'][] = ['tvid' => $id, 'catalog_id' => $row['catalog_id'], 'cover_sha256' => $row['sha256'],
                'caption_sha256' => hash('sha256', $row['text']), 'state' => 'ready_read_only'];
        } catch (Throwable $e) {
            $output['rows'][] = ['tvid' => $row['tvid'], 'state' => 'hold', 'reason' => safeReason($e)];
        }
    }
    $output['state'] = 'observed_read_only';
    $output['app'] = $plan['app'];
    $output['channel_config_version'] = (int)$channel['config_version'];
} catch (Throwable $e) {
    $output['reason'] = safeReason($e);
} finally {
    if (is_resource($lease)) fclose($lease);
}
echo json_encode($output, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
exit($output['state'] === 'observed_read_only' ? 0 : 2);

function safeReason(Throwable $error): string
{
    $message = $error->getMessage();
    return $error instanceof RuntimeException && preg_match('/\A[a-z_]{1,80}\z/D', $message) === 1
        ? $message : 'preflight_unavailable';
}

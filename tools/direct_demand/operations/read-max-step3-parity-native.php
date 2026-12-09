<?php
declare(strict_types=1);

const APP = '/var/www/anytoour/data/www/app.anytoour.ru';
const MAIN = '-68765999669267';
const TARGET = '-72182945320979';
const APPROVED_SHA = 'f9f37d96d282e662c3d9f19f39ccc2502be5c7252236a5c418bd6d3d306dc453';

function requireProof(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function readMax(string $path, array $query = []): array
{
    $reply = ChannelPostApiTransport::buttonRequest('max', 'GET', $path, $query, null);
    $status = (int)($reply['http'] ?? 0);
    if ($status === 429 || $status === 503) throw new RuntimeException('provider_retry_after_stop');
    requireProof($status === 200 && empty($reply['transport_error']) && is_array($reply['data'] ?? null), 'provider_read_unconfirmed');
    return $reply['data'];
}
function readChannelArchive(string $id): array
{
    $cursor = (int)floor(microtime(true) * 1000);
    $posts = [];
    for ($page = 0; $page < 22; $page++) {
        $messages = readMax('/messages', ['chat_id'=>$id, 'from'=>$cursor, 'to'=>1, 'count'=>100])['messages'] ?? null;
        requireProof(is_array($messages) && array_is_list($messages) && count($messages) <= 100, 'archive_read_incomplete');
        $oldest = $cursor;
        foreach ($messages as $message) {
            $mid = $message['body']['mid'] ?? null;
            $timestamp = $message['timestamp'] ?? null;
            requireProof((string)($message['recipient']['chat_id'] ?? '') === $id
                && ($message['recipient']['chat_type'] ?? '') === 'channel'
                && is_string($mid) && preg_match('/\Amid[.][a-f0-9]{32}\z/D', $mid) === 1
                && is_int($timestamp) && $timestamp > 1 && $timestamp <= $cursor, 'archive_scope_changed');
            requireProof(!isset($posts[$mid]) || $timestamp === $cursor, 'archive_duplicate_outside_boundary');
            $oldest = min($oldest, $timestamp);
            $posts[$mid] = (string)($message['body']['text'] ?? '');
        }
        if (count($messages) < 100) return $posts;
        requireProof($oldest < $cursor, 'archive_boundary_unconfirmed');
        $cursor = $oldest;
    }
    throw new RuntimeException('archive_read_incomplete');
}


function auditMaxParity(string $approved): void
{
    requireProof(PHP_SAPI === 'cli' && getcwd() === APP, 'unexpected_server_root');
    requireProof(hash_equals(APPROVED_SHA, hash('sha256', $approved)), 'approved_sha_changed');
    $revision = trim((string)shell_exec('git rev-parse HEAD 2>/dev/null'));
    requireProof(preg_match('/\A[a-f0-9]{40}\z/D', $revision) === 1
        && trim((string)shell_exec('git status --porcelain --untracked-files=no 2>/dev/null')) === '',
        'installed_application_unconfirmed');
    $manifest = json_decode($approved, true, 64, JSON_THROW_ON_ERROR);
    $wanted = array_column($manifest['telegram_new_offer_inputs'], null, 'tvid');
    requireProof(count($wanted) === 227, 'unexpected_approved_count');

    require_once APP.'/config.php';
    require_once APP.'/services/ChannelPostRuntime.php';
    require_once APP.'/services/MaxTransport.php';
    $maxBot = ChannelPostRuntime::identity('max')['bot_key'] ?? '';
    requireProof(ProjectConfig::projectId() === 'anytour' && $maxBot === 'id9704048781_1_bot',
        'native_max_bot_changed');

    $pdo = ConversationDb::connection();
    $registry = new ChannelPostRegistryService($pdo);
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    $pdo->beginTransaction();
    try {
        $channels = [
            3 => $registry->channel('anytour', 'max', $maxBot, TARGET),
            4 => $registry->channel('anytour', 'max', $maxBot, MAIN),
        ];
        foreach ($channels as $id => $config) {
            requireProof((int)($config['id'] ?? 0) === $id, 'native_max_channel_registration_changed');
        }
        $query = $pdo->query('SELECT p.id, p.post_channel_id, p.external_message_id, v.id AS version_id, '
            . 'v.snapshot_json, v.receipt_json, v.state FROM post_publications p '
            . 'JOIN post_versions v ON v.id=p.current_version_id AND v.publication_id=p.id '
            . 'WHERE p.post_channel_id IN (3,4) LIMIT 10001');
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        requireProof(count($rows) <= 10000, 'native_registry_read_incomplete');
    } finally {
        $pdo->rollBack();
    }

    $membership = readMax('/chats/'.TARGET.'/members/me');
    $canWrite = ($membership['username'] ?? '') === $maxBot && ($membership['is_admin'] ?? false) === true
        && (in_array('write', $membership['permissions'] ?? [], true)
            || in_array('post_edit_delete_message', $membership['permissions'] ?? [], true));
    $archives = [3 => readChannelArchive(TARGET), 4 => readChannelArchive(MAIN)];
    $exact = [];
    $liveTarget = [];
    $occupied = [3 => [], 4 => []];
    foreach ($rows as $entry) {
        $snapshot = json_decode($entry['snapshot_json'], true, 64, JSON_THROW_ON_ERROR);
        $receipt = json_decode($entry['receipt_json'] ?? 'null', true, 64, JSON_THROW_ON_ERROR);
        $metadata = $snapshot['metadata'] ?? [];
        $channel = (int)$entry['post_channel_id'];
        $mid = $entry['external_message_id'];
        $isLive = array_key_exists($mid, $archives[$channel]);
        $ids = array_values(array_unique(array_filter(array_map('intval', [
            $metadata['hotel_catalog_id'] ?? 0, $metadata['tourvisor_hotel_id'] ?? 0,
            $metadata['tourvisor_id'] ?? 0, $receipt['hotel_id'] ?? 0,
        ]))));
        if ($isLive && count($ids) === 1) {
            $occupied[$channel][$mid] = true;
            if ($channel === 3 && $entry['state'] === 'sent') $liveTarget[$ids[0]] = true;
        }
        foreach ($ids as $tv) {
            if (!isset($wanted[$tv])) continue;
            $exact[$tv][] = ['tvid'=>$tv, 'native_mid'=>$mid, 'registry_channel'=>$channel,
                'channel_url'=>$channel === 3 ? 'https://max.ru/channel_anytoour' : 'https://max.ru/anytour',
                'publication_id'=>(int)$entry['id'], 'version_id'=>(int)$entry['version_id'],
                'post_url'=>$snapshot['post_url'] ?? null, 'state'=>$entry['state'], 'live_archive'=>$isLive,
                'binding_conflict'=>count($ids)>1];
        }
    }
    $report = ['app'=>$revision, 'observed_at'=>(new DateTimeImmutable('now',new DateTimeZone('Europe/Moscow')))->format(DATE_ATOM),
        'destination_chat_id'=>TARGET, 'canonical_route_source'=>1538, 'max_native_bot'=>$maxBot,
        'destination_bot_admin_can_post'=>$canWrite, 'registered_rows'=>count($rows),
        'native_archive_counts'=>array_map('count',$archives), 'bound_archive_counts'=>array_map('count',$occupied),
        'live_known_target_tvid'=>count($liveTarget), 'legacy_preparation_quota'=>350,
        'evidence_by_tvid'=>(object)$exact, 'production_writes'=>0];
    echo json_encode($report, JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR), PHP_EOL;
}

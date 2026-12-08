<?php
declare(strict_types=1);

// Read-only preparation for the existing #1566 MAX publisher.
const MAIN_CHANNEL = '-68765999669267';
const SECOND_CHANNEL = '-72182945320979';
const CHANNEL_QUOTA = 350;
const REPUBLICATION_REVIEW_INPUT = '267cf2889e76fc06cb1f04e85008dafd5bac8a18c4478c7d81c4e9516dcdabc9';
const DESTINATIONS = [
    'https://max.ru/anytour' => [MAIN_CHANNEL, 4],
    'https://max.ru/channel_anytoour' => [SECOND_CHANNEL, 3],
];
const SMALL_CHANNEL = '-80492244209683';
const APP = '/var/www/anytoour/data/www/app.anytoour.ru';
const OP_ROOT = '/var/www/anytoour/data/channel-post-operations';
const CTA = 'Рассчитать на мои даты';

function requireProof(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function packetRows(array $packet): array
{
    $rows = $packet['rows'] ?? null;
    $destination = $packet['destination'] ?? null;
    requireProof(($packet['issue'] ?? null) === 1566 && is_string($destination) && isset(DESTINATIONS[$destination])
        && is_array($rows) && array_is_list($rows) && count($rows) >= 1 && count($rows) <= 20,
        'invalid_packet');
    $seen = [];
    foreach ($rows as $row) {
        $id = $row['hotel_id'] ?? null;
        $name = $row['hotel_name'] ?? '';
        $caption = $row['caption_without_price'] ?? '';
        requireProof(is_int($id) && $id > 0 && !isset($seen[$id]) && ($row['offer_id'] ?? '') === 'max_' . $id
            && is_int($row['source_max_publication_id'] ?? null) && $row['source_max_publication_id'] > 0
            && preg_match('~\Ahttps://max[.]ru/channel_anytour/[A-Za-z0-9_-]{11}\z~D', $row['source_max_url'] ?? '') === 1
            && preg_match('~\Ahttps://raw[.]githubusercontent[.]com/pyatkoff/max-search-bot/[a-f0-9]{40}/[A-Za-z0-9/._-]+/' . $id . '[.]png\z~D', $row['photo_url'] ?? '') === 1
            && preg_match('/\A[a-f0-9]{64}\z/D', $row['photo_sha256'] ?? '') === 1
            && ($row['button_label'] ?? '') === CTA && is_string($name) && trim($name) === $name && $name !== ''
            && is_string($caption) && strlen($caption) <= 4096 && str_starts_with($caption, '✈️ ' . $name . "\n")
            && !preg_match('~https?://|₽|\b(?:RUB|EUR|USD|руб[а-я]*)\b|Доминикан~iu', $caption),
            'invalid_packet_row');
        $seen[$id] = true;
    }
    return $rows;
}

function readMax(string $path, array $query = []): array
{
    $reply = ChannelPostApiTransport::buttonRequest('max', 'GET', $path, $query, null);
    $status = (int)($reply['http'] ?? 0);
    if ($status === 429 || $status === 503) throw new RuntimeException('provider_retry_after_stop');
    requireProof($status === 200 && empty($reply['transport_error']) && is_array($reply['data'] ?? null), 'provider_read_unconfirmed');
    return $reply['data'];
}

function matchHotel(string $text, array $row): bool
{
    foreach ([$row['hotel_name'], ...($row['aliases'] ?? [])] as $alias) {
        if (is_string($alias) && mb_strlen($alias) >= 5 && mb_stripos($text, $alias) !== false) return true;
    }
    return false;
}

function sourcePhoto(array $source, array $row): array
{
    $mid = $source['external_message_id'] ?? '';
    requireProof(($source['state'] ?? '') === 'sent' && ($source['platform'] ?? '') === 'max'
        && ($source['channel_id'] ?? '') === SMALL_CHANNEL && preg_match('/\Amid[.][a-f0-9]{32}\z/D', $mid) === 1,
        'source_registry_mismatch');
    $slug = rtrim(strtr(base64_encode(hex2bin(substr($mid, -16))), '+/', '-_'), '=');
    requireProof($row['source_max_url'] === 'https://max.ru/channel_anytour/' . $slug, 'source_url_changed');
    $native = readMax('/messages/' . $mid);
    $snapshot = ChannelPostIncomingAdapter::maxSnapshot($native);
    $photo = $snapshot['attachments'][0] ?? [];
    $registered = $source['snapshot']['attachments'][0] ?? [];
    $catalogId = (int)($source['snapshot']['metadata']['hotel_catalog_id'] ?? 0);
    requireProof(($native['body']['mid'] ?? '') === $mid && (string)($native['recipient']['chat_id'] ?? '') === SMALL_CHANNEL
        && ($native['recipient']['chat_type'] ?? '') === 'channel' && is_array($snapshot)
        && ($catalogId === 0 || $catalogId === $row['hotel_id'])
        && ($catalogId === $row['hotel_id'] || matchHotel(mb_substr($snapshot['text'], 0, 300), $row))
        && count($snapshot['attachments']) === 1 && ($photo['type'] ?? '') === 'image' && !empty($photo['photo_id'])
        && (string)$photo['photo_id'] === (string)($registered['photo_id'] ?? ''),
        'source_native_photo_or_hotel_changed');
    return ['source_mid'=>$mid, 'source_version'=>(int)$source['version_id'], 'source_photo_id_sha256'=>hash('sha256', (string)$photo['photo_id'])];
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

function priorPublicationForReview(int $hotel, string $digest, string $destination, array $livePosts): ?array
{
    $path = OP_ROOT . '/issue1566-main-max-hotel-' . $hotel . '-v1/publication.json';
    if (!file_exists($path) && !is_link($path)) return null;

    // The owner-named seven-card input can be prepared again if its first send is fully reconciled.
    requireProof($destination === 'https://max.ru/anytour' && hash_equals(REPUBLICATION_REVIEW_INPUT, $digest)
        && realpath($path) === $path && is_file($path) && filesize($path) <= 65536, 'prior_operation_requires_reconciliation');
    $record = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    $mid = $record['mid'] ?? null;
    requireProof(($record['hotel_id'] ?? null) === $hotel && ($record['state'] ?? '') === 'published_native_verified'
        && ($record['post_write_attempts'] ?? null) === 1 && is_string($mid)
        && preg_match('/\Amid[.]ffffc1752b045fed[a-f0-9]{16}\z/D', $mid) === 1 && !isset($livePosts[$mid]),
        'prior_operation_requires_reconciliation');
    $response = ChannelPostApiTransport::buttonRequest('max', 'GET', '/messages/' . $mid, [], null);
    $status = (int)($response['http'] ?? 0);
    if ($status === 429 || $status === 503) throw new RuntimeException('provider_retry_after_stop');
    requireProof($status === 404 && empty($response['transport_error']), 'prior_operation_requires_reconciliation');

    return ['mid'=>$mid, 'receipt_sha256'=>hash_file('sha256', $path), 'provider_http'=>$status];
}

function runPreparation(array $rows, string $application, string $digest, string $destination): array
{
    requireProof(getcwd() === APP && preg_match('/\A[a-f0-9]{40}\z/D', $application) === 1
        && trim((string)shell_exec('git rev-parse HEAD 2>/dev/null')) === $application
        && trim((string)shell_exec('git status --porcelain --untracked-files=no 2>/dev/null')) === '',
        'installed_application_changed');
    require_once APP . '/config.php';
    require_once APP . '/services/ChannelPostRuntime.php';
    require_once APP . '/services/ChannelPostEntryService.php';
    require_once APP . '/services/ChannelPostAutomationService.php';
    require_once APP . '/services/MaxTransport.php';
    $map = json_decode(file_get_contents(APP . '/resources/max2-common-v2/canonical-map-v1055.json'), true, 32, JSON_THROW_ON_ERROR);
    $identity = ChannelPostRuntime::identity('max');
    $botKey = 'id9704048781_1_bot';
    requireProof(ProjectConfig::projectId() === 'anytour' && ($identity['bot_key'] ?? '') === $botKey, 'project_or_bot_changed');
    [$destinationChannel, $destinationRegistryId] = DESTINATIONS[$destination];
    $pdo = ConversationDb::connection();
    $registry = new ChannelPostRegistryService($pdo);
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    $pdo->beginTransaction();
    try {
        $channels = [];
        foreach (DESTINATIONS as [$id, $registryId]) {
            $channel = $registry->channel('anytour', 'max', $botKey, $id);
            requireProof((int)($channel['id'] ?? 0) === $registryId, 'destination_channel_changed');
            $channels[$id] = $channel;
        }
        $sourceRows = [];
        foreach ($rows as $row) $sourceRows[$row['hotel_id']] = $registry->publication($row['source_max_publication_id']);
        $query = $pdo->prepare('SELECT p.post_channel_id, p.external_message_id, v.snapshot_json, v.receipt_json FROM post_publications p '
            . 'JOIN post_versions v ON v.id=p.current_version_id AND v.publication_id=p.id '
            . 'WHERE p.post_channel_id IN (?, ?) LIMIT 10001');
        $query->execute(array_values(array_column(DESTINATIONS, 1)));
        $registered = $query->fetchAll(PDO::FETCH_ASSOC);
        requireProof(count($registered) <= 10000, 'registry_read_incomplete');
        $registrySnapshots = $targetHotelsByMid = [];
        foreach ($registered as $entry) {
            $snapshot = json_decode($entry['snapshot_json'], true, 64, JSON_THROW_ON_ERROR);
            $receipt = json_decode($entry['receipt_json'] ?? 'null', true, 64, JSON_THROW_ON_ERROR);
            $hotel = (int)($snapshot['metadata']['hotel_catalog_id'] ?? $receipt['hotel_id'] ?? 0);
            $registrySnapshots[] = ['hotel_id'=>$hotel, 'text'=>(string)($snapshot['text'] ?? ''),
                'mid'=>$entry['external_message_id'], 'post_channel_id'=>(int)$entry['post_channel_id']];
            if ((int)$entry['post_channel_id'] === $destinationRegistryId && $hotel > 0) {
                $targetHotelsByMid[$entry['external_message_id']] = $hotel;
            }
        }
    } finally {
        $pdo->rollBack();
    }

    $channel = $channels[$destinationChannel];
    $member = readMax('/chats/' . $destinationChannel . '/members/me');
    requireProof(($member['username'] ?? '') === $botKey && ($member['is_admin'] ?? false) === true
        && (in_array('write', $member['permissions'] ?? [], true)
            || in_array('post_edit_delete_message', $member['permissions'] ?? [], true)),
        'channel_publish_permission_unconfirmed');
    $archives = [];
    foreach (DESTINATIONS as [$id]) {
        $archives[$id] = readChannelArchive($id);
    }
    // Historical registry entries can refer to removed posts. Count live canonical hotels for quota.
    $targetHotels = array_unique(array_intersect_key($targetHotelsByMid, $archives[$destinationChannel]));
    $spots = max(0, CHANNEL_QUOTA - count($targetHotels));

    $results = [];
    foreach ($rows as $row) {
        $id = $row['hotel_id'];
        $proof = ['hotel_id'=>$id, 'offer_id'=>$row['offer_id'], 'state'=>'held'];
        try {
            $canonical = $map['bindings_by_post_id'][(string)$row['source_max_publication_id']] ?? null;
            requireProof((int)($canonical['hotel_id'] ?? 0) === $id && ($canonical['post_url'] ?? '') === $row['source_max_url']
                && ($canonical['offer_id'] ?? '') === $row['offer_id'], 'canonical_offer_changed');
            $prior = priorPublicationForReview($id, $digest, $destination, $archives[$destinationChannel]);
            foreach ($registrySnapshots as $snap) {
                if ($prior !== null && $snap['post_channel_id'] === $destinationRegistryId
                    && $snap['mid'] === $prior['mid'] && $snap['hotel_id'] === $id) {
                    continue;
                }
                requireProof($snap['hotel_id'] !== $id && !matchHotel($snap['text'], $row),
                    'hotel_already_in_large_channel_registry');
            }
            foreach ($archives as $posts) {
                foreach ($posts as $text) {
                    requireProof(!matchHotel($text, $row), 'hotel_already_in_large_channel_archive');
                }
            }
            requireProof($spots > 0, 'destination_hotel_quota_reached');
            $proof += sourcePhoto($sourceRows[$id] ?? [], $row);
            requireProof(method_exists($registry, 'registerReviewedMaxPhotoPublication')
                || ($channel['button_text'] ?? '') === CTA, 'publisher_button_label_requires_review');
            if ($prior !== null) {
                $proof['prior_publication'] = $prior;
            }
            $proof['state'] = $prior === null ? 'ready_for_admission' : 'ready_for_republication_review';
            $spots--;
        } catch (RuntimeException $error) {
            $reason = $error->getMessage();
            if ($reason === 'provider_retry_after_stop') throw $error;
            $proof['reason'] = preg_match('/\A[a-z_]{3,75}\z/D', $reason) ? $reason : 'read_unconfirmed';
        }
        $results[] = $proof;
    }
    requireProof(trim((string)shell_exec('git rev-parse HEAD 2>/dev/null')) === $application, 'installed_application_changed');
    return ['ok'=>true, 'application_sha'=>$application, 'run_id'=>(string)getenv('NATIVE_RUN_ID'),
        'input_sha256'=>$digest, 'observed_at'=>gmdate(DATE_ATOM), 'main_channel_config'=>(int)$channel['config_version'],
        'destination'=>$destination, 'destination_channel_id'=>$destinationChannel,
        'destination_registry_hotels'=>count($targetHotels), 'remaining_destination_quota'=>$spots,
        'archive_counts'=>array_map('count', $archives), 'production_writes'=>0, 'rows'=>$results];
}

function rejectPreparedPublication(array $rows, string $application, string $digest, string $receiptJson): array
{
    requireProof(hash_equals((string)getenv('MAX_NATIVE_SHA'), hash('sha256', $receiptJson)), 'prepared_receipt_digest_changed');
    $receipt = json_decode($receiptJson, true, 32, JSON_THROW_ON_ERROR);
    $timestamp = strtotime($receipt['observed_at'] ?? '') ?: 0;
    requireProof(($receipt['ok'] ?? false) === true && ($receipt['production_writes'] ?? null) === 0
        && ($receipt['application_sha'] ?? '') === $application && ($receipt['input_sha256'] ?? '') === $digest
        && $timestamp > 0 && $timestamp <= time() && time() - $timestamp <= 1800
        && array_column($receipt['rows'] ?? [], 'hotel_id') === array_column($rows, 'hotel_id'),
        'prepared_receipt_stale_or_outside_scope');
    return ['ok'=>false,'reason'=>'max_batch_publication_disabled','production_writes'=>0];
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');
ob_start();
try {
    $packet = base64_decode((string)getenv('MAX_PREPARE_PACKET'), true);
    requireProof(is_string($packet) && strlen($packet) > 0 && strlen($packet) <= 50000, 'invalid_input_size');
    $digest = hash('sha256', $packet);
    requireProof(hash_equals((string)getenv('MAX_PREPARE_SHA'), $digest), 'input_digest_mismatch');
    $input = json_decode($packet, true, 32, JSON_THROW_ON_ERROR);
    $rows = packetRows($input);
    $destination = $input['destination'];
    $app = (string)getenv('MAX_APPLICATION_SHA');
    $nativePacket = (string)getenv('MAX_APPLY_RECEIPT');
    if (getenv('MAX_VALIDATE_ONLY') === '1') {
        $out = ['ok'=>true, 'rows'=>count($rows), 'production_writes'=>0];
    } elseif ($nativePacket !== '') {
        $native = base64_decode($nativePacket, true);
        requireProof(is_string($native) && strlen($native) > 0 && strlen($native) <= 50000, 'invalid_prepared_receipt_size');
        $out = rejectPreparedPublication($rows, $app, $digest, $native);
    } else {
        $out = runPreparation($rows, $app, $digest, $destination);
    }
} catch (Throwable $error) {
    $message = $error->getMessage();
    $out = ['ok'=>false, 'reason'=>preg_match('/\A[a-z_]{3,75}\z/D', $message) ? $message : 'native_preparation_failed',
        'production_writes'=>0];
}
ob_end_clean();
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
exit($out['ok'] ? 0 : 2);

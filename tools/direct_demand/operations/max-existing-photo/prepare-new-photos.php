<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(2);

// The existing #1566 preparation stays read-only outside the one authorized packet.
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

function verifiedPreparedPublication(array $rows, string $application, string $digest, string $receiptJson): array
{
    requireProof(hash_equals((string)getenv('MAX_NATIVE_SHA'), hash('sha256', $receiptJson)), 'prepared_receipt_digest_changed');
    $receipt = json_decode($receiptJson, true, 32, JSON_THROW_ON_ERROR);
    $timestamp = strtotime($receipt['observed_at'] ?? '') ?: 0;
    requireProof(($receipt['ok'] ?? false) === true && ($receipt['production_writes'] ?? null) === 0
        && ($receipt['application_sha'] ?? '') === $application && ($receipt['input_sha256'] ?? '') === $digest
        && $timestamp > 0 && $timestamp <= time() && time() - $timestamp <= 1800
        && array_column($receipt['rows'] ?? [], 'hotel_id') === array_column($rows, 'hotel_id'),
        'prepared_receipt_stale_or_outside_scope');
    return $receipt;
}

function savePhotoReceipt(string $path, array $receipt): void
{
    $tmp = $path . '.tmp';
    $body = json_encode($receipt, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $file = fopen($tmp, 'xb');
    requireProof(is_resource($file), 'receipt_storage_failed');
    try {
        requireProof(fwrite($file, $body) === strlen($body) && fflush($file)
            && (!function_exists('fsync') || fsync($file)), 'receipt_storage_failed');
    } finally {
        fclose($file);
    }
    requireProof(chmod($tmp, 0600) && rename($tmp, $path), 'receipt_storage_failed');
}

function requirePhotoLease($lease, string $path): void
{
    clearstatcache(true, $path);
    $locked = fstat($lease);
    $current = stat($path);
    requireProof(!is_link($path) && is_array($locked) && is_array($current)
        && $locked['dev'] === $current['dev'] && $locked['ino'] === $current['ino'], 'editor_lease_identity_changed');
}

/** Reuse the reviewed photo sender with a separate durable receipt for this one approved attempt. */
function publishPreparedPhoto(array $row, array $proof, ChannelPostRegistryService $registry, PDO $pdo, $lease, string $leasePath, string $application, string $attemptDirectory): array
{
    $hotel = $row['hotel_id'];
    $operation = 'issue1566-max-approved-seven-16219794842-' . $hotel;
    $dir = $attemptDirectory . '/' . $hotel;
    $path = $dir . '/publication.json';
    $source = readMax('/messages/' . $proof['source_mid']);
    $snapshot = ChannelPostIncomingAdapter::maxSnapshot($source);
    $photo = $snapshot['attachments'][0] ?? [];
    $token = $photo['token'] ?? '';
    requireProof(($source['body']['mid'] ?? '') === $proof['source_mid']
        && (string)($source['recipient']['chat_id'] ?? '') === SMALL_CHANNEL
        && count($snapshot['attachments'] ?? []) === 1 && ($photo['type'] ?? '') === 'image'
        && is_string($token) && $token !== '' && strlen($token) <= 4096
        && hash_equals($proof['source_photo_id_sha256'], hash('sha256', (string)($photo['photo_id'] ?? ''))),
        'source_photo_reuse_unavailable');
    requirePhotoLease($lease, $leasePath);
    requireProof(trim((string)shell_exec('git rev-parse HEAD 2>/dev/null')) === $application
        && !file_exists($dir) && !is_link($dir) && mkdir($dir, 0700), 'prior_operation_requires_reconciliation');

    $record = ['operation'=>$operation, 'hotel_id'=>$hotel, 'state'=>'send_started',
        'caption_sha256'=>hash('sha256', $row['caption_without_price']), 'source_photo_id_sha256'=>$proof['source_photo_id_sha256'],
        'started_at'=>gmdate(DATE_ATOM), 'post_write_attempts'=>1];
    savePhotoReceipt($path, $record);
    $lockName = null;
    try {
        [$title, $body] = explode("\n", $row['caption_without_price'], 2);
        $text = '<b>' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</b>\n"
            . htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $sent = MaxTransport::request('https://platform-api2.max.ru', MAX_SEARCH_TOKEN, 'POST', '/messages',
            ['chat_id'=>MAIN_CHANNEL, 'disable_link_preview'=>'true'],
            ['text'=>$text, 'format'=>'html', 'attachments'=>[['type'=>'image', 'payload'=>['token'=>$token]]]], null);
        $mid = $sent['message']['body']['mid'] ?? '';
        if (method_exists(MaxTransport::class, 'lastRetryAfterAt') && MaxTransport::lastRetryAfterAt() !== null) {
            $record['retry_after'] = MaxTransport::lastRetryAfterAt();
        }
        requireProof(is_string($mid) && preg_match('/\Amid\.ffffc1752b045fed[0-9a-f]{16}\z/D', $mid) === 1,
            'send_outcome_unconfirmed_no_retry');
        $record['mid'] = $mid;
        $record['state'] = 'provider_posted';
        savePhotoReceipt($path, $record);

        $slug = rtrim(strtr(base64_encode(hex2bin(substr($mid, -16))), '+/', '-_'), '=');
        $url = 'https://max.ru/anytour/' . $slug;
        $observed = readMax('/messages/' . $mid);
        $snapshot = ChannelPostIncomingAdapter::maxSnapshot($observed);
        requireProof(($observed['body']['mid'] ?? '') === $mid
            && (string)($observed['recipient']['chat_id'] ?? '') === MAIN_CHANNEL
            && ($snapshot['text'] ?? '') === $row['caption_without_price']
            && count($snapshot['attachments'] ?? []) === 1
            && ($snapshot['attachments'][0]['type'] ?? '') === 'image'
            && !empty($snapshot['attachments'][0]['photo_id'])
            && basename((string)($snapshot['post_url'] ?? '')) === $slug, 'post_native_readback_failed');
        $snapshot['post_url'] = $url;
        $snapshot['metadata']['hotel_catalog_id'] = $hotel;
        $snapshot['metadata']['logical_id'] = 'commercial-main-hotel-' . $hotel . '-v2';
        $snapshot['metadata']['source_revision_ms'] = (string)($observed['timestamp'] ?? '');
        $snapshot['content_hash'] = ChannelPostIncomingAdapter::contentFingerprint($snapshot);

        $name = ChannelPostRegistryService::reviewedMaxMediaLockName($mid);
        $query = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $query->execute([$name]);
        $owned = (int)$query->fetchColumn() === 1;
        $query->closeCursor();
        requireProof($owned, 'published_mid_lock_unavailable');
        $lockName = $name;
        requirePhotoLease($lease, $leasePath);
        $registered = $registry->registerReviewedMaxPhotoPublication($mid, $snapshot);
        requireProof(is_array($registered) && ($registered['state'] ?? '') === 'pending', 'published_mid_requires_reconciliation');
        $record['publication_id'] = (int)$registered['publication_id'];
        $record['version_id'] = (int)$registered['version_id'];
        $record['state'] = 'button_started';
        savePhotoReceipt($path, $record);
        $button = (new ChannelPostAutomationService($registry))->processPublication(
            'anytour', 'max', 'id9704048781_1_bot', $record['publication_id'], $record['version_id']);
        $workerReason = (string)($button['reason'] ?? '');
        if (preg_match('/\A[a-z_]{3,75}\z/D', $workerReason)) {
            $record['button_worker_reason'] = $workerReason;
        }
        $final = $registry->publication($record['publication_id']);
        if (($button['state'] ?? '') !== 'sent' || empty($button['receipt']['button_verified'])) {
            // Complete the original claim only from a new, exact provider read.
            // A missing or mismatched button is still UNKNOWN and never retried.
            savePhotoReceipt($path, $record);
            requirePhotoLease($lease, $leasePath);
            requireProof(is_array($final) && (int)$final['version_id'] === $record['version_id']
                && ($final['external_message_id'] ?? '') === $mid && (int)($final['write_attempts'] ?? 0) === 1
                && trim((string)shell_exec('git rev-parse HEAD 2>/dev/null')) === $application
                && json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR) === $record
                && method_exists($registry, 'confirmReviewedMaxPhotoButton'), 'button_outcome_unconfirmed_no_retry');
            $readback = ChannelPostIncomingAdapter::maxSnapshot(readMax('/messages/' . $mid));
            requirePhotoLease($lease, $leasePath);
            requireProof(is_array($readback) && $registry->confirmReviewedMaxPhotoButton($final, $readback),
                'button_outcome_unconfirmed_no_retry');
            $record['button_reconciled'] = true;
            $final = $registry->publication($record['publication_id']);
        }
        requireProof(is_array($final) && ($final['state'] ?? '') === 'sent' && (int)$final['version_id'] === $record['version_id']
            && ($final['snapshot']['post_url'] ?? '') === $url && ChannelPostButtonTransport::buttonLabel($final) === CTA,
            'published_registry_readback_unconfirmed');
        $context = ChannelPostEntryService::resolve('max', $final['start_payload'], $registry);
        requireProof((int)($context['publication_id'] ?? 0) === $record['publication_id']
            && (int)($context['version_id'] ?? 0) === $record['version_id']
            && (int)($context['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $hotel, 'hotel_entry_readback_unconfirmed');
        $record['state'] = 'published_native_verified';
        $record['post_url'] = $url;
        $record['verified_at'] = gmdate(DATE_ATOM);
        $record['button_label'] = CTA;
        $record['photo_id_sha256'] = hash('sha256', (string)$snapshot['attachments'][0]['photo_id']);
        savePhotoReceipt($path, $record);
    } catch (Throwable $error) {
        $reason = $error->getMessage();
        $record['state'] = 'unknown_no_retry';
        $record['reason'] = preg_match('/\A[a-z_]{3,75}\z/D', $reason) ? $reason : 'publication_requires_reconciliation';
        savePhotoReceipt($path, $record);
    } finally {
        if ($lockName !== null) {
            $query = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $query->execute([$lockName]);
            $query->closeCursor();
        }
    }
    return $record;
}


function applyApprovedMaxSeven(array $rows, string $destination, string $application, string $digest, string $receiptJson,
    bool &$operationClaimed): array
{
    require_once __DIR__ . '/approved-seven-admission.php';
    requireProof(approvedMaxSevenScope($destination, $digest, array_column($rows, 'hotel_id')), 'max_batch_publication_disabled');

    $zip = base64_decode((string)getenv('MAX_APPROVED_MAX_ARCHIVE'), true);
    requireProof(is_string($zip) && strlen($zip) <= 20000
        && hash_equals(APPROVED_MAX_SEVEN_ARCHIVE_SHA, hash('sha256', $zip)), 'single_use_archive_digest_changed');
    $receipt = verifiedPreparedPublication($rows, $application, $digest, $receiptJson);
    requireProof(($receipt['destination'] ?? null) === $destination
        && ($receipt['destination_channel_id'] ?? null) === APPROVED_MAX_SEVEN_CHANNEL
        && array_column($receipt['rows'], 'state') === array_fill(0, count($rows), 'ready_for_republication_review'),
        'single_use_preparation_scope_changed');

    $leasePath = OP_ROOT . '/monitor-price-after-collection-v1.jsonl';
    requireProof(realpath(OP_ROOT) === OP_ROOT && is_file($leasePath) && !is_link($leasePath), 'shared_editor_lease_missing');
    $lease = fopen($leasePath, 'rb');
    requireProof(is_resource($lease) && flock($lease, LOCK_EX | LOCK_NB), 'editor_busy');
    try {
        requirePhotoLease($lease, $leasePath);
        // Only the existing release owner installs this private server-side permit.
        // Untrusted packet fields and workflow environment variables cannot issue it.
        $permitPath = OP_ROOT . '/approved-max-seven-16219794842.json';
        requireProof(realpath($permitPath) === $permitPath && is_file($permitPath)
            && (fileperms($permitPath) & 0777) === 0600 && filesize($permitPath) > 0
            && filesize($permitPath) <= 8192, 'single_use_permit_missing');
        $permitBytes = file_get_contents($permitPath);
        requireProof(is_string($permitBytes) && strlen($permitBytes) <= 8192, 'single_use_permit_missing');
        $permit = json_decode($permitBytes, true, 16, JSON_THROW_ON_ERROR);
        requireProof(is_array($permit), 'single_use_permit_invalid');
        $run = (string)getenv('NATIVE_RUN_ID');
        $preparationSha = hash('sha256', $receiptJson);
        verifyApprovedMaxSevenPermit($permit, $application, $run, $preparationSha, time());

        $attemptDirectory = OP_ROOT . '/used-max-seven-16219794842';
        requireProof(!file_exists($attemptDirectory) && !is_link($attemptDirectory), 'single_use_permit_already_claimed');
        $live = runPreparation($rows, $application, $digest, $destination);
        requireProof($live['rows'] === $receipt['rows']
            && $live['main_channel_config'] === ($receipt['main_channel_config'] ?? null), 'single_use_preparation_changed');
        $pdo = ConversationDb::connection();
        $registry = new ChannelPostRegistryService($pdo);
        requireProof(method_exists($registry, 'registerReviewedMaxPhotoPublication'), 'photo_cta_application_unavailable');
        requirePhotoLease($lease, $leasePath);
        verifyApprovedMaxSevenPermit($permit, $application, $run, $preparationSha, time());
        requireProof(function_exists('fsync'), 'single_use_durable_journal_unavailable');
        claimApprovedMaxSeven($attemptDirectory);
        $operationClaimed = true;
        savePhotoReceipt($attemptDirectory . '/claim.json', [
            'run_id' => $run,
            'application_sha' => $application,
            'artifact_id' => APPROVED_MAX_SEVEN_ARTIFACT,
            'permit_sha256' => hash('sha256', $permitBytes),
            'state' => 'claimed_no_retry',
        ]);


        $operationDirectory = fopen(OP_ROOT, 'r');
        requireProof(is_resource($operationDirectory), 'single_use_durable_journal_unavailable');
        try {
            requireProof(fsync($operationDirectory), 'single_use_durable_journal_unavailable');
        } finally {
            fclose($operationDirectory);
        }

        $results = [];
        foreach ($rows as $i => $row) {
            requirePhotoLease($lease, $leasePath);
            verifyApprovedMaxSevenPermit($permit, $application, $run, $preparationSha, time());
            $result = publishPreparedPhoto($row, $live['rows'][$i], $registry, $pdo, $lease, $leasePath, $application,
                $attemptDirectory);
            $results[] = $result;
            if ($result['state'] !== 'published_native_verified') {
                break;
            }
        }
        return [
            'ok' => count($results) === count($rows)
                && array_column($results, 'state') === array_fill(0, count($rows), 'published_native_verified'),
            'mode' => 'approved_single_use_max_seven',
            'application_sha' => $application,
            'destination' => $destination,
            'artifact_id' => APPROVED_MAX_SEVEN_ARTIFACT,
            'run_id' => $run,
            'rows' => $results,
        ];
    } finally {
        flock($lease, LOCK_UN);
        fclose($lease);
    }
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');
ob_start();
$publicationAttempt = false;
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
        if (getenv('MAX_APPROVED_MAX_ARCHIVE') !== false) {
            require_once __DIR__ . '/approved-seven-admission.php';
            requireProof(approvedMaxSevenScope($destination, $digest, array_column($rows, 'hotel_id')),
                'max_batch_publication_disabled');
            $out = applyApprovedMaxSeven($rows, $destination, $app, $digest, $native, $publicationAttempt);
        } else {
            verifiedPreparedPublication($rows, $app, $digest, $native);
            $out = ['ok'=>false,'reason'=>'max_batch_publication_disabled','production_writes'=>0];
        }
    } else {
        $out = runPreparation($rows, $app, $digest, $destination);
    }
} catch (Throwable $error) {
    $message = $error->getMessage();
    $out = ['ok'=>false, 'reason'=>preg_match('/\A[a-z_]{3,75}\z/D', $message) ? $message : 'native_preparation_failed',
        'production_writes'=>$publicationAttempt ? null : 0];
}
ob_end_clean();
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
exit($out['ok'] ? 0 : 2);

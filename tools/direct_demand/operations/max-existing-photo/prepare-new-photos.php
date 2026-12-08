<?php
declare(strict_types=1);

// Read-only preparation for the existing #1566 MAX publisher.
const MAIN_CHANNEL = '-68765999669267';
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
    requireProof(($packet['issue'] ?? null) === 1566 && ($packet['destination'] ?? '') === 'https://max.ru/anytour'
        && is_array($rows) && array_is_list($rows) && count($rows) >= 1 && count($rows) <= 10,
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

function runPreparation(array $rows, string $application, string $digest): array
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
    $pdo = ConversationDb::connection();
    $registry = new ChannelPostRegistryService($pdo);
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    $pdo->beginTransaction();
    try {
        $channel = $registry->channel('anytour', 'max', $botKey, MAIN_CHANNEL);
        requireProof((int)($channel['id'] ?? 0) === 4 && ($channel['source_key'] ?? '') === 'max_anytour_msk1', 'main_channel_changed');
        $sourceRows = [];
        foreach ($rows as $row) $sourceRows[$row['hotel_id']] = $registry->publication($row['source_max_publication_id']);
        $query = $pdo->prepare('SELECT v.snapshot_json FROM post_publications p JOIN post_versions v ON v.id=p.current_version_id AND v.publication_id=p.id WHERE p.post_channel_id=? LIMIT 10001');
        $query->execute([(int)$channel['id']]);
        $registered = $query->fetchAll(PDO::FETCH_COLUMN);
        requireProof(count($registered) <= 10000, 'registry_read_incomplete');
        $registrySnapshots = array_map(static fn(string $json): array => json_decode($json, true, 64, JSON_THROW_ON_ERROR), $registered);
    } finally {
        $pdo->rollBack();
    }

    $member = readMax('/chats/' . MAIN_CHANNEL . '/members/me');
    requireProof(($member['username'] ?? '') === $botKey
        && (in_array('write', $member['permissions'] ?? [], true)
            || in_array('post_edit_delete_message', $member['permissions'] ?? [], true)),
        'channel_publish_permission_unconfirmed');
    // Read only the new interval after the original completed 352-message inventory.
    $archiveEnd = 1795903724000;
    $newest = (int)ceil(microtime(true) * 1000);
    $delta = readMax('/messages', ['chat_id'=>MAIN_CHANNEL, 'from'=>$newest, 'to'=>$archiveEnd, 'count'=>100])['messages'] ?? null;
    requireProof(is_array($delta) && array_is_list($delta) && count($delta) < 100, 'archive_delta_incomplete');
    foreach ($delta as $message) {
        requireProof((string)($message['recipient']['chat_id'] ?? '') === MAIN_CHANNEL
            && ($message['recipient']['chat_type'] ?? '') === 'channel'
            && (int)($message['timestamp'] ?? 0) >= $archiveEnd
            && (int)($message['timestamp'] ?? 0) <= $newest, 'archive_delta_scope_changed');
    }

    $results = [];
    foreach ($rows as $row) {
        $id = $row['hotel_id'];
        $proof = ['hotel_id'=>$id, 'offer_id'=>$row['offer_id'], 'state'=>'held'];
        try {
            $canonical = $map['bindings_by_post_id'][(string)$row['source_max_publication_id']] ?? null;
            requireProof((int)($canonical['hotel_id'] ?? 0) === $id && ($canonical['post_url'] ?? '') === $row['source_max_url']
                && ($canonical['offer_id'] ?? '') === $row['offer_id'], 'canonical_offer_changed');
            requireProof(!file_exists(OP_ROOT . '/issue1566-main-max-hotel-' . $id . '-v1/publication.json'), 'prior_operation_requires_reconciliation');
            foreach ($registrySnapshots as $snap) {
                requireProof((int)($snap['metadata']['hotel_catalog_id'] ?? 0) !== $id
                    && !matchHotel((string)($snap['text'] ?? ''), $row), 'hotel_already_in_main_registry');
            }
            foreach ($delta as $message) {
                requireProof(!matchHotel((string)($message['body']['text'] ?? ''), $row), 'hotel_already_in_main_delta');
            }
            $proof += sourcePhoto($sourceRows[$id] ?? [], $row);
            requireProof(method_exists($registry, 'registerReviewedMaxPhotoPublication')
                || ($channel['button_text'] ?? '') === CTA, 'publisher_button_label_requires_review');
            $proof['state'] = 'ready_for_admission';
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
        'archive_delta_count'=>count($delta), 'production_writes'=>0, 'rows'=>$results];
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
    $rows = packetRows(json_decode($packet, true, 32, JSON_THROW_ON_ERROR));
    $app = (string)getenv('MAX_APPLICATION_SHA');
    $nativePacket = (string)getenv('MAX_APPLY_RECEIPT');
    if (getenv('MAX_VALIDATE_ONLY') === '1') {
        $out = ['ok'=>true, 'rows'=>count($rows), 'production_writes'=>0];
    } elseif ($nativePacket !== '') {
        $native = base64_decode($nativePacket, true);
        requireProof(is_string($native) && strlen($native) > 0 && strlen($native) <= 50000, 'invalid_prepared_receipt_size');
        $out = rejectPreparedPublication($rows, $app, $digest, $native);
    } else {
        $out = runPreparation($rows, $app, $digest);
    }
} catch (Throwable $error) {
    $message = $error->getMessage();
    $out = ['ok'=>false, 'reason'=>preg_match('/\A[a-z_]{3,75}\z/D', $message) ? $message : 'native_preparation_failed',
        'production_writes'=>0];
}
ob_end_clean();
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
exit($out['ok'] ? 0 : 2);

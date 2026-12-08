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


const FINAL_SEVEN_ZIP_SHA = '108b04b0bf1e9913f28a4804d0ae3409f04c4a409086f79593049d9979730884';
const FINAL_SEVEN_INPUT_SHA = '267cf2889e76fc06cb1f04e85008dafd5bac8a18c4478c7d81c4e9516dcdabc9';
const FINAL_SEVEN_ARTIFACT = 16219794842;
const FINAL_SEVEN_HOTELS = [15917, 1493, 37168, 37364, 970, 75040, 17669];
const FINAL_SEVEN_ORIGIN_APP = '7e8725f2cdadebcf90570cdda687563e6027df49';
const FINAL_SEVEN_JOURNAL = OP_ROOT . '/issue1566-main-max-final-seven-16219794842-v1';

function finalSevenAdmission(string $zipDigest, string $inputDigest, array $rows, bool $consumed): void
{
    requireProof(hash_equals(FINAL_SEVEN_ZIP_SHA, $zipDigest)
        && hash_equals(FINAL_SEVEN_INPUT_SHA, $inputDigest)
        && array_column($rows, 'hotel_id') === FINAL_SEVEN_HOTELS,
        'max_batch_publication_disabled');
    requireProof(!$consumed, 'final_seven_already_claimed_no_retry');
}

function finalSevenEntry(string $zip, string $entry): string
{
    $process = proc_open(['/usr/bin/unzip', '-p', $zip, $entry],
        [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']], $pipes);
    requireProof(is_resource($process), 'final_seven_artifact_unavailable');
    $content = stream_get_contents($pipes[1], 50001);
    fclose($pipes[1]);
    requireProof(proc_close($process) === 0 && is_string($content)
        && strlen($content) > 0 && strlen($content) <= 50000, 'final_seven_artifact_unavailable');
    return $content;
}

function readFinalSevenArtifact(string $zip): array
{
    requireProof(is_file($zip) && !is_link($zip) && filesize($zip) <= 50000, 'max_batch_publication_disabled');
    $sha = hash_file('sha256', $zip);
    requireProof(is_string($sha) && hash_equals(FINAL_SEVEN_ZIP_SHA, $sha), 'max_batch_publication_disabled');
    $input = finalSevenEntry($zip, 'input.json');
    $digest = hash('sha256', $input);
    $rows = packetRows(json_decode($input, true, 32, JSON_THROW_ON_ERROR));
    finalSevenAdmission($sha, $digest, $rows, false);
    $receipt = json_decode(finalSevenEntry($zip, 'native.json'), true, 32, JSON_THROW_ON_ERROR);
    requireProof(($receipt['ok'] ?? false) === true && ($receipt['production_writes'] ?? null) === 0
        && ($receipt['run_id'] ?? null) === '48166954296'
        && ($receipt['application_sha'] ?? '') === FINAL_SEVEN_ORIGIN_APP
        && ($receipt['input_sha256'] ?? '') === $digest
        && array_column($receipt['rows'] ?? [], 'hotel_id') === FINAL_SEVEN_HOTELS
        && array_column($receipt['rows'], 'state') === array_fill(0, 7, 'ready_for_admission'),
        'final_seven_original_receipt_changed');
    return [$sha, $digest, $rows, $receipt];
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

/** Use the original #1566 publication journal and the existing registry worker. */
function publishPreparedPhoto(array $row, array $proof, ChannelPostRegistryService $registry, PDO $pdo, $lease, string $leasePath, string $application): array
{
    $hotel = $row['hotel_id'];
    $operation = 'issue1566-main-max-hotel-' . $hotel . '-v1';
    $dir = OP_ROOT . '/' . $operation;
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
        $snapshot['metadata']['logical_id'] = 'commercial-main-hotel-' . $hotel . '-v1';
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

function applyFinalSevenOnce(string $zip, string $application): array
{
    [$zipDigest, $digest, $rows, $receipt] = readFinalSevenArtifact($zip);
    $path = OP_ROOT . '/monitor-price-after-collection-v1.jsonl';
    requireProof(realpath(OP_ROOT) === OP_ROOT && is_file($path) && !is_link($path), 'shared_editor_lease_missing');
    $lease = fopen($path, 'rb');
    requireProof(is_resource($lease) && flock($lease, LOCK_EX | LOCK_NB), 'editor_busy');
    try {
        requirePhotoLease($lease, $path);
        finalSevenAdmission($zipDigest, $digest, $rows, file_exists(FINAL_SEVEN_JOURNAL) || is_link(FINAL_SEVEN_JOURNAL));
        $live = runPreparation($rows, $application, $digest);
        requireProof($receipt['main_channel_config'] === $live['main_channel_config']
            && $receipt['rows'] === $live['rows'], 'final_seven_source_or_target_changed');
        $pdo = ConversationDb::connection();
        $registry = new ChannelPostRegistryService($pdo);
        requireProof(method_exists($registry, 'registerReviewedMaxPhotoPublication'), 'photo_cta_application_unavailable');
        requirePhotoLease($lease, $path);
        requireProof(mkdir(FINAL_SEVEN_JOURNAL, 0700), 'final_seven_already_claimed_no_retry');

        $journal = ['artifact_id'=>FINAL_SEVEN_ARTIFACT, 'artifact_sha256'=>$zipDigest,
            'application_sha'=>$application, 'run_id'=>(string)getenv('NATIVE_RUN_ID'),
            'state'=>'claimed_no_replay', 'rows'=>[]];
        $journalPath = FINAL_SEVEN_JOURNAL . '/publication.json';
        savePhotoReceipt($journalPath, $journal);
        foreach ($rows as $i => $row) {
            $written = publishPreparedPhoto($row, $live['rows'][$i], $registry, $pdo, $lease, $path, $application);
            $journal['rows'][] = $written;
            savePhotoReceipt($journalPath, $journal);
            if ($written['state'] !== 'published_native_verified') {
                break;
            }
        }
        $journal['state'] = count($journal['rows']) === count($rows)
            && array_column($journal['rows'], 'state') === array_fill(0, count($rows), 'published_native_verified')
            ? 'native_complete_pending_independent_readback' : 'requires_reconciliation_no_retry';
        savePhotoReceipt($journalPath, $journal);
        return ['ok' => $journal['state'] === 'native_complete_pending_independent_readback'] + $journal;
    } finally {
        flock($lease, LOCK_UN);
        fclose($lease);
    }
}

if (defined('MAX_FINAL_SEVEN_LIBRARY_ONLY')) return;

ini_set('display_errors', '0');
ini_set('log_errors', '0');
ob_start();
try {
    if (PHP_SAPI === 'cli' && count($argv) === 3 && $argv[1] === '--apply-final-seven') {
        $out = applyFinalSevenOnce($argv[2], (string)getenv('MAX_APPLICATION_SHA'));
    } else {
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
    }
} catch (Throwable $error) {
    $message = $error->getMessage();
    $finalPath = PHP_SAPI === 'cli' && ($argv[1] ?? '') === '--apply-final-seven';
    $out = ['ok'=>false, 'reason'=>preg_match('/\A[a-z_]{3,75}\z/D', $message) ? $message : 'native_preparation_failed',
        'production_writes'=>$finalPath && (file_exists(FINAL_SEVEN_JOURNAL) || is_link(FINAL_SEVEN_JOURNAL)) ? null : 0];
}
ob_end_clean();
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
exit($out['ok'] ? 0 : 2);

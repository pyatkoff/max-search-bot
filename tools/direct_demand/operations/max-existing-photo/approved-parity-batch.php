<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(2);

/**
 * Exact-scope data entry for the existing reviewed MAX photo operation.
 * Run on the installed APP as the existing release owner. This file does not
 * dispatch jobs, obtain release ownership, or publish ROUTE and XML.
 */

const APP = '/var/www/anytoour/data/www/app.anytoour.ru';
const OP_ROOT = '/var/www/anytoour/data/channel-post-operations';
const MAX_BOT = 'id9704048781_1_bot';
const MAIN_CHANNEL = '-68765999669267';
const PHOTO_MAX_BYTES = 3_000_000;
const FEED_URL = 'https://app.anytoour.ru/feed/hotel-posts-';

function nowMoscow(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow')))->format(DATE_ATOM);
}

function limitedFile(string $path, int $maxSize): string
{
    requireProof(is_file($path) && !is_link($path), 'operation_input_missing');
    $content = file_get_contents($path, false, null, 0, $maxSize + 1);
    requireProof(is_string($content) && $content !== '' && strlen($content) <= $maxSize, 'operation_input_size');
    return $content;
}

function readHttps(string $url, int $maxSize): string
{
    $request = curl_init($url);
    $bytes = '';
    curl_setopt_array($request, [
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$bytes, $maxSize): int {
            if (strlen($bytes) + strlen($chunk) > $maxSize) return 0;
            $bytes .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($request);
    $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    curl_close($request);
    requireProof($ok === true && $status === 200 && $bytes !== '', 'operation_https_read_unconfirmed');
    return $bytes;
}

function assertInstalled(string $app): void
{
    requireProof(getcwd() === APP && preg_match('/\A[a-f0-9]{40}\z/D', $app) === 1
        && trim((string)shell_exec('git rev-parse HEAD 2>/dev/null')) === $app
        && trim((string)shell_exec('git status --porcelain --untracked-files=no 2>/dev/null')) === '',
        'installed_application_changed');
}

function photoEvidence(string $path, string $sha): void
{
    $photo = limitedFile($path, PHOTO_MAX_BYTES);
    requireProof(hash_equals($sha, hash('sha256', $photo)), 'cover_changed');
    $image = getimagesizefromstring($photo);
    requireProof(is_array($image) && $image[0] === 1080 && $image[1] === 1080 && $image['mime'] === 'image/png',
        'cover_format_changed');
}

function readOffers(string $name): array
{
    $bytes = readHttps(FEED_URL . $name . '.xml', 6_000_000);
    requireProof(preg_match('/<!\s*(?:doctype|entity)\b/i', $bytes) === 0, 'feed_declaration_forbidden');
    $xml = simplexml_load_string($bytes, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    requireProof($xml instanceof SimpleXMLElement && $xml->getName() === 'yml_catalog', 'feed_read_unconfirmed');
    $offers = [];
    foreach ($xml->shop->offers->offer as $offer) {
        $id = (string)$offer['id'];
        requireProof($id !== '' && !isset($offers[$id]), 'duplicate_live_offer');
        $offers[$id] = [(string)$offer->picture, (string)$offer->url];
    }
    requireProof($offers !== [], 'feed_read_unconfirmed');
    return $offers;
}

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
    $directory = fopen(dirname($path), 'r');
    requireProof(is_resource($directory), 'receipt_storage_failed');
    try {
        requireProof(fsync($directory), 'receipt_storage_failed');
    } finally {
        fclose($directory);
    }
}

function requirePhotoLease($lease, string $path): void
{
    clearstatcache(true, $path);
    $locked = fstat($lease);
    $current = stat($path);
    requireProof(!is_link($path) && is_array($locked) && is_array($current)
        && $locked['dev'] === $current['dev'] && $locked['ino'] === $current['ino'], 'editor_lease_identity_changed');
}

function liveState(array $rows, ChannelPostRegistryService $registry): array
{
    $channel = $registry->channel('anytour', 'max', MAX_BOT, AnyTourMaxParityPublication::CHANNEL_ID);
    requireProof((int)($channel['id'] ?? 0) === 3 && ($channel['bot_url'] ?? '') === AnyTourMaxParityPublication::BOT_URL,
        'destination_registry_changed');
    $member = readMax('/chats/' . AnyTourMaxParityPublication::CHANNEL_ID . '/members/me');
    requireProof(($member['username'] ?? '') === MAX_BOT && ($member['is_admin'] ?? false) === true
        && (in_array('write', $member['permissions'] ?? [], true)
            || in_array('post_edit_delete_message', $member['permissions'] ?? [], true)), 'publisher_rights_changed');
    $max = readOffers('max');
    $tg = readOffers('telegram');
    $all = readOffers('all');
    requireProof(count($max) + count($tg) === count($all) && ($max + $tg) == $all, 'live_feed_union_changed');
    $posts = readChannelArchive(AnyTourMaxParityPublication::CHANNEL_ID) + readChannelArchive(MAIN_CHANNEL);
    foreach ($rows as $row) {
        $tv = $row['hotel_id'];
        $name = $row['hotel_name'];
        $caption = $row['source_caption'];
        requireProof(is_string($name) && trim($name) !== '' && is_string($caption)
            && mb_strlen($caption) >= 5 && mb_strlen($caption) <= 4000, 'caption_not_ready');
        requireProof(!isset($max[$row['offer_id']]) && !$registry->reviewedMaxHotelAlreadyBound($tv),
            'hotel_already_present');
        if ($row['telegram_url'] !== null) {
            requireProof(($tg['tg_' . $tv] ?? null) === [$row['cover_url'], $row['telegram_url']],
                'approved_telegram_source_changed');
        }
        foreach ($posts as $text) {
            requireProof(!str_contains($text, $caption) && mb_stripos($text, $name) === false, 'hotel_already_in_archive');
        }
    }
    return ['channel_config_version'=>(int)$channel['config_version'],
        'counts'=>['max'=>count($max), 'telegram'=>count($tg), 'all'=>count($all)]];
}

function nativePhoto(array $provider, string $mid, string $caption): array
{
    $snapshot = ChannelPostIncomingAdapter::maxSnapshot($provider);
    $photos = $snapshot['attachments'] ?? [];
    requireProof(($provider['body']['mid'] ?? '') === $mid
        && (string)($provider['recipient']['chat_id'] ?? '') === AnyTourMaxParityPublication::CHANNEL_ID
        && ($provider['recipient']['chat_type'] ?? '') === 'channel' && ($snapshot['text'] ?? '') === $caption
        && count($photos) === 1 && ($photos[0]['type'] ?? '') === 'image' && !empty($photos[0]['photo_id']),
        'native_post_readback_changed');
    return $snapshot;
}

function applyPhoto(array $row, AnyTourMaxParityPublication $scope, string $cover, string $attemptDirectory,
    ChannelPostRegistryService $registry, PDO $pdo, callable $verifyBeforeWrite): array
{
    $hotel = $row['hotel_id'];
    $path = $attemptDirectory . '/' . $hotel . '.json';
    $receipt = ['hotel_id'=>$hotel, 'offer_id'=>$row['offer_id'], 'catalog_anytour_id'=>$row['catalog_id'],
        'source_url'=>$row['telegram_url'], 'cover_url'=>$row['cover_url'], 'cover_sha256'=>$row['cover_sha256'],
        'caption_sha256'=>hash('sha256', $row['source_caption']), 'source_id'=>AnyTourMaxParityPublication::BITRIX_SOURCE_ID,
        'regions'=>AnyTourMaxParityPublication::REGIONS, 'started_at'=>nowMoscow(), 'state'=>'upload_started'];
    $lockName = null;
    savePhotoReceipt($path, $receipt);
    try {
        $photo = MaxTransport::uploadReviewedChannelPhoto($scope, $hotel, $cover);
        if ($photo === null) {
            $receipt['state'] = 'held_before_post_write';
            $receipt['reason'] = 'cover_upload_unconfirmed';
            $receipt['retry_after'] = MaxTransport::lastRetryAfterAt();
            savePhotoReceipt($path, $receipt);
            return $receipt;
        }

        $verifyBeforeWrite();
        requireProof(!$registry->reviewedMaxHotelAlreadyBound($hotel), 'hotel_already_present');
        $receipt['state'] = 'send_started_no_retry';
        savePhotoReceipt($path, $receipt);
        $send = MaxTransport::request('https://platform-api2.max.ru', MAX_SEARCH_TOKEN, 'POST', '/messages',
            ['chat_id'=>AnyTourMaxParityPublication::CHANNEL_ID, 'disable_link_preview'=>'true'],
            ['text'=>$row['source_caption'], 'attachments'=>[$photo]], null, true);
        $mid = $send['message']['body']['mid'] ?? '';
        $receipt['retry_after'] = MaxTransport::lastRetryAfterAt();
        requireProof(is_string($mid) && preg_match('/\Amid[.]ffffbe59992f6fed[a-f0-9]{16}\z/D', $mid) === 1,
            'post_outcome_unknown');
        $slug = rtrim(strtr(base64_encode(hex2bin(substr($mid, -16))), '+/', '-_'), '=');
        $url = AnyTourMaxParityPublication::CHANNEL_URL . '/' . $slug;
        $receipt['mid'] = $mid;
        $receipt['max_url'] = $url;
        $receipt['state'] = 'provider_posted';
        savePhotoReceipt($path, $receipt);
        $observed = readMax('/messages/' . $mid);
        $snapshot = nativePhoto($observed, $mid, $row['source_caption']);
        requireProof(basename((string)($snapshot['post_url'] ?? '')) === $slug, 'native_post_url_changed');
        $photoId = (string)$snapshot['attachments'][0]['photo_id'];
        $snapshot['post_url'] = $url;
        $snapshot['metadata']['hotel_catalog_id'] = $hotel;
        $snapshot['metadata']['logical_id'] = 'commercial-max2-hotel-' . $hotel . '-parity';
        $snapshot['metadata']['source_revision_ms'] = (string)($observed['timestamp'] ?? '');
        $snapshot['content_hash'] = ChannelPostIncomingAdapter::contentFingerprint($snapshot);

        $name = ChannelPostRegistryService::reviewedMaxMediaLockName($mid, AnyTourMaxParityPublication::CHANNEL_ID);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$name]);
        $owned = (int)$lock->fetchColumn() === 1;
        $lock->closeCursor();
        requireProof($owned, 'published_mid_lock_unavailable');
        $lockName = $name;
        $verifyBeforeWrite();
        $registered = $registry->registerReviewedMaxPhotoPublication($mid, $snapshot, $scope);
        requireProof(($registered['state'] ?? '') === 'pending', 'registry_publication_unknown');
        $receipt['publication_id'] = (int)$registered['publication_id'];
        $receipt['version_id'] = (int)$registered['version_id'];
        $receipt['state'] = 'button_started_no_retry';
        savePhotoReceipt($path, $receipt);
        $verifyBeforeWrite();
        $button = (new ChannelPostAutomationService($registry))->processPublication(
            'anytour', 'max', MAX_BOT, $receipt['publication_id'], $receipt['version_id']);
        $final = $registry->publication($receipt['publication_id']);
        $readback = readMax('/messages/' . $mid);
        $finalSnapshot = nativePhoto($readback, $mid, $row['source_caption']);
        if (($button['state'] ?? '') !== 'sent' || empty($button['receipt']['button_verified'])) {
            // Complete the existing claim from the exact native read. Never send another edit.
            $verifyBeforeWrite();
            requireProof(is_array($final) && ($final['external_message_id'] ?? '') === $mid
                && (int)($final['version_id'] ?? 0) === $receipt['version_id']
                && (int)($final['write_attempts'] ?? 0) === 1
                && $registry->confirmReviewedMaxPhotoButton($final, $finalSnapshot), 'button_outcome_unknown');
            $receipt['button_reconciled'] = true;
            $final = $registry->publication($receipt['publication_id']);
        }
        requireProof(($final['state'] ?? '') === 'sent' && (int)($final['version_id'] ?? 0) === $receipt['version_id']
            && ($final['snapshot']['post_url'] ?? '') === $url, 'button_outcome_unknown');
        $buttons = [];
        foreach ($readback['body']['attachments'] ?? [] as $attachment) {
            if (($attachment['type'] ?? '') === 'inline_keyboard') {
                foreach ($attachment['payload']['buttons'] ?? [] as $line) {
                    array_push($buttons, ...$line);
                }
            }
        }
        $buttonURL = ChannelPostButtonTransport::buttonUrl($final);
        requireProof(count($buttons) === 1 && ($buttons[0]['type'] ?? '') === 'link'
            && ($buttons[0]['text'] ?? '') === AnyTourMaxParityPublication::CTA
            && ($buttons[0]['url'] ?? '') === $buttonURL
            && str_starts_with($buttonURL, AnyTourMaxParityPublication::BOT_URL . '?start=')
            && (string)$finalSnapshot['attachments'][0]['photo_id'] === $photoId, 'native_button_or_photo_changed');
        $context = ChannelPostEntryService::resolve('max', $final['start_payload'], $registry);
        requireProof((int)($context['publication_id'] ?? 0) === $receipt['publication_id']
            && (int)($context['version_id'] ?? 0) === $receipt['version_id']
            && (int)($context['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $hotel, 'hotel_context_changed');
        $receipt['button_text'] = AnyTourMaxParityPublication::CTA;
        $receipt['photo_id_sha256'] = hash('sha256', $photoId);
        $receipt['state'] = 'published_native_verified';
        $receipt['verified_at'] = nowMoscow();
        savePhotoReceipt($path, $receipt);
    } catch (Throwable $error) {
        $receipt['state'] = 'unknown_no_retry';
        $receipt['reason'] = publicReason($error);
        savePhotoReceipt($path, $receipt);
    } finally {
        if ($lockName !== null) {
            $unlock = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $unlock->execute([$lockName]);
            $unlock->closeCursor();
        }
    }
    return $receipt;
}

function publicReason(Throwable $error): string
{
    $message = $error->getMessage();
    return preg_match('/\A[a-z_]{3,75}\z/D', $message) ? $message : 'operation_requires_reconciliation';
}

function parityReceipt(AnyTourMaxParityPublication $scope, array $rows, string $app, string $covers,
    ChannelPostRegistryService $registry): array
{
    $state = liveState($rows, $registry);
    foreach ($rows as $row) {
        $path = $covers . '/' . $row['hotel_id'] . '.png';
        if (!file_exists($path)) {
            $bytes = readHttps($row['cover_url'], PHOTO_MAX_BYTES);
            $image = getimagesizefromstring($bytes);
            requireProof(hash_equals($row['cover_sha256'], hash('sha256', $bytes))
                && is_array($image) && $image[0] === 1080 && $image[1] === 1080 && $image['mime'] === 'image/png',
                'approved_cover_changed');
            $file = fopen($path, 'xb');
            requireProof(is_resource($file), 'cover_storage_failed');
            try {
                requireProof(fwrite($file, $bytes) === strlen($bytes), 'cover_storage_failed');
            } finally {
                fclose($file);
            }
        }
        photoEvidence($path, $row['cover_sha256']);
    }
    assertInstalled($app);
    return [
        'state'=>'prepared_read_only', 'application_sha'=>$app, 'manifest_sha256'=>$scope->sourceSha,
        'batch'=>$scope->batch, 'channel_id'=>AnyTourMaxParityPublication::CHANNEL_ID,
        'source_id'=>AnyTourMaxParityPublication::BITRIX_SOURCE_ID, 'regions'=>AnyTourMaxParityPublication::REGIONS,
        'observed_at'=>nowMoscow(), 'live'=>$state,
        'rows'=>array_map(static fn(array $row): array => [
            'hotel_id'=>$row['hotel_id'], 'offer_id'=>$row['offer_id'], 'cover_sha256'=>$row['cover_sha256'],
            'caption_sha256'=>hash('sha256', $row['source_caption']),
        ], $rows),
        'production_writes'=>0,
    ];
}

function applyPreparedParity(AnyTourMaxParityPublication $scope, array $rows, string $app, string $covers,
    ChannelPostRegistryService $registry, PDO $pdo, string $raw, bool &$claimed): array
{
    $prepared = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    $preparedSha = hash('sha256', $raw);
    requireProof(($prepared['state'] ?? '') === 'prepared_read_only' && ($prepared['batch'] ?? null) === $scope->batch
        && ($prepared['manifest_sha256'] ?? '') === $scope->sourceSha && ($prepared['application_sha'] ?? '') === $app
        && ($prepared['channel_id'] ?? '') === AnyTourMaxParityPublication::CHANNEL_ID
        && ($prepared['source_id'] ?? null) === AnyTourMaxParityPublication::BITRIX_SOURCE_ID
        && ($prepared['regions'] ?? null) === AnyTourMaxParityPublication::REGIONS
        && ($prepared['rows'] ?? []) === array_map(static fn(array $row): array => [
            'hotel_id'=>$row['hotel_id'], 'offer_id'=>$row['offer_id'], 'cover_sha256'=>$row['cover_sha256'],
            'caption_sha256'=>hash('sha256', $row['source_caption']),
        ], $rows), 'preparation_scope_changed');
    foreach ($rows as $row) photoEvidence($covers . '/' . $row['hotel_id'] . '.png', $row['cover_sha256']);

    $run = (string)getenv('NATIVE_RUN_ID');
    $leasePath = OP_ROOT . '/monitor-price-after-collection-v1.jsonl';
    $permitPath = OP_ROOT . '/approved-max-parity-' . $scope->batch . '.json';
    requireProof(realpath(OP_ROOT) === OP_ROOT && realpath($leasePath) === $leasePath
        && is_file($leasePath), 'shared_editor_lease_missing');
    $lease = fopen($leasePath, 'rb');
    requireProof(is_resource($lease) && flock($lease, LOCK_EX | LOCK_NB), 'editor_busy');
    $leaseStarted = microtime(true);
    try {
        requirePhotoLease($lease, $leasePath);
        requireProof(realpath($permitPath) === $permitPath && (fileperms($permitPath) & 0777) === 0600,
            'current_owner_permit_missing');
        $permitBytes = limitedFile($permitPath, 8192);
        $permit = json_decode($permitBytes, true, 16, JSON_THROW_ON_ERROR);
        requireProof(is_array($permit), 'current_owner_permit_invalid');
        $verifyBeforeWrite = static function () use ($scope, $permitPath, $permitBytes, $permit,
            $app, $run, $preparedSha, $lease, $leasePath): void {
            requirePhotoLease($lease, $leasePath);
            clearstatcache(true, $permitPath);
            requireProof(realpath($permitPath) === $permitPath && (fileperms($permitPath) & 0777) === 0600
                && hash_equals($permitBytes, limitedFile($permitPath, 8192)), 'current_owner_permit_changed');
            assertInstalled($app);
            $scope->verifyPermit($permit, $app, $run, $preparedSha, time());
        };
        $verifyBeforeWrite();
        $live = liveState($rows, $registry);
        requireProof($live === ($prepared['live'] ?? null), 'prepared_live_state_changed');

        $verifyBeforeWrite();
        requireProof(function_exists('fsync'), 'durable_receipt_storage_unavailable');
        $attemptDirectory = OP_ROOT . '/used-max-parity-' . $scope->sourceSha . '-' . $scope->batch;
        requireProof(!file_exists($attemptDirectory) && !is_link($attemptDirectory) && mkdir($attemptDirectory, 0700),
            'prior_operation_requires_reconciliation');
        $claimed = true;
        savePhotoReceipt($attemptDirectory . '/claim.json', [
            'state'=>'claimed_no_retry', 'at'=>nowMoscow(), 'run_id'=>$run, 'application_sha'=>$app,
            'manifest_sha256'=>$scope->sourceSha, 'batch'=>$scope->batch, 'preparation_sha256'=>$preparedSha,
            'permit_sha256'=>hash('sha256', $permitBytes), 'release_slot_comment_id'=>$permit['release_slot_comment_id'],
        ]);
        $journal = fopen(OP_ROOT, 'r');
        requireProof(is_resource($journal), 'durable_receipt_storage_unavailable');
        try {
            requireProof(fsync($journal), 'durable_receipt_storage_unavailable');
        } finally {
            fclose($journal);
        }

        $results = [];
        foreach ($rows as $row) {
            $verifyBeforeWrite();
            $readback = applyPhoto($row, $scope, $covers . '/' . $row['hotel_id'] . '.png', $attemptDirectory,
                $registry, $pdo, $verifyBeforeWrite);
            $results[] = $readback;
            if ($readback['state'] !== 'published_native_verified') break;
        }
        $out = [
            'ok'=>array_column($results, 'state') === array_fill(0, count($rows), 'published_native_verified'),
            'mode'=>'approved_max_parity', 'application_sha'=>$app, 'run_id'=>$run,
            'batch'=>$scope->batch, 'manifest_sha256'=>$scope->sourceSha, 'preparation_sha256'=>$preparedSha,
            'channel_id'=>AnyTourMaxParityPublication::CHANNEL_ID, 'at'=>nowMoscow(),
            'lease_seconds'=>round(microtime(true) - $leaseStarted, 3), 'rows'=>$results,
        ];
        savePhotoReceipt($attemptDirectory . '/readback.json', $out);
        return $out;
    } finally {
        flock($lease, LOCK_UN);
        fclose($lease);
    }
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
ob_start();
$claimed = false;
try {
    $mode = $argv[1] ?? '';
    requireProof(in_array($mode, ['--prepare', '--apply-prepared'], true)
        && count($argv) === ($mode === '--prepare' ? 7 : 9), 'operation_usage_invalid');
    [, , $batch, $app, $manifest, $captions, $covers] = $argv;
    requireProof(ctype_digit($batch) && realpath($covers) === $covers && is_dir($covers)
        && (fileperms($covers) & 0777) === 0700 && realpath(OP_ROOT) === OP_ROOT
        && str_starts_with($covers, OP_ROOT . '/'), 'operation_inputs_invalid');
    assertInstalled($app);
    require_once APP . '/config.php';
    require_once APP . '/config/AnyTourMaxParityPublication.php';
    require_once APP . '/services/ChannelPostRuntime.php';
    require_once APP . '/services/ChannelPostEntryService.php';
    require_once APP . '/services/ChannelPostAutomationService.php';
    require_once APP . '/services/MaxTransport.php';
    requireProof(ProjectConfig::projectId() === 'anytour'
        && (ChannelPostRuntime::identity('max')['bot_key'] ?? '') === MAX_BOT, 'native_max_bot_changed');

    $scope = AnyTourMaxParityPublication::fromManifest(limitedFile($manifest, 160000), (int)$batch);
    $rows = $scope->withCaptions($captions === '-' ? '' : limitedFile($captions, 2_000_000));
    $pdo = ConversationDb::connection();
    $registry = new ChannelPostRegistryService($pdo);
    if ($mode === '--prepare') {
        $out = ['ok'=>true] + parityReceipt($scope, $rows, $app, $covers, $registry);
    } else {
        $receipt = limitedFile($argv[7], 32000);
        requireProof(hash_equals(hash('sha256', $receipt), $argv[8]), 'preparation_digest_changed');
        $out = applyPreparedParity($scope, $rows, $app, $covers, $registry, $pdo, $receipt, $claimed);
    }
} catch (Throwable $error) {
    $out = ['ok'=>false, 'reason'=>publicReason($error), 'at'=>nowMoscow(), 'production_writes'=>$claimed ? null : 0];
}
ob_end_clean();
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
exit($out['ok'] ? 0 : 2);

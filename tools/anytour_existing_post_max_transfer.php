<?php
declare(strict_types=1);

namespace AnyTour\ExistingPostBatch;

use ChannelPostApiTransport;
use ChannelPostButtonTransport;
use ChannelPostIncomingAdapter;
use ChannelPostRegistryService;
use ChannelPostRuntime;
use ConversationDb;
use PDO;
use ProjectConfig;
use PromotedHotelPriceWriter;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/anytour_existing_post_batch.php';

const MAX_TRANSFER_PLAN = 'config/anytour_existing_post_transfer_max_800.json';
const MAX_TRANSFER_DIGEST = '536eac513fc1491363b27d9a909043abfb3ef6fece67245327d1e49eac1f2ab6';
const MAX_TRANSFER_OPERATION = 'anytour_sugar_marina_max_transfer_20261123';
const MAX_TRANSFER_LEASE = 'anytour-issue1566-max-sugar-marina-800-v1';
const MAX_TRANSFER_ORIGINAL_RUN = '45286514435';
const MAX_TRANSFER_ORIGINAL_APPLICATION = 'cb63be5342d575cf6515a1f5ea408b186a5908d9';
const MAX_TRANSFER_PUBLIC_RECOVERY = MAX_TRANSFER_LEASE.'-public-caption';

function maxTransferPlan(string $root, string $approvedDigest): array
{
    requirePost(hash_equals(MAX_TRANSFER_DIGEST, $approvedDigest), 'max_transfer_plan_not_approved');
    $bytes = file_get_contents($root.'/'.MAX_TRANSFER_PLAN, false, null, 0, 4097);
    requirePost(is_string($bytes) && hash_equals($approvedDigest, hash('sha256', $bytes)), 'max_transfer_plan_changed');
    return json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
}

function maxTransferRead(array $row, array $allowedMedia = ['image']): array
{
    $response = ChannelPostApiTransport::buttonRequest('max', 'GET', '/messages/'.$row['message_id'], [], null);
    $message = $response['data'] ?? null;
    requirePost(($response['http'] ?? 0) === 200 && empty($response['transport_error']) && is_array($message)
        && ($message['body']['mid'] ?? '') === $row['message_id']
        && ($message['recipient']['chat_type'] ?? '') === 'channel'
        && (string)($message['recipient']['chat_id'] ?? '') === $row['channel_id']
        && ($message['url'] ?? '') === $row['url'], 'max_transfer_native_identity_mismatch');
    $snapshot = ChannelPostIncomingAdapter::maxSnapshot($message);
    requirePost(is_array($snapshot) && ($snapshot['metadata']['capability'] ?? '') === 'supported'
        && count($snapshot['attachments']) === 1
        && in_array($snapshot['attachments'][0]['type'] ?? '', $allowedMedia, true),
        $allowedMedia === ['image'] ? 'max_transfer_native_photo_unconfirmed' : 'max2_wave_single_media_unconfirmed');
    return [$message, $snapshot];
}

function maxTransferOriginal(array $snapshot, array $row): bool
{
    return hash_equals($row['photo_sha256'], hash('sha256', (string)$snapshot['attachments'][0]['photo_id']))
        && hash_equals($row['caption_sha256'], hash('sha256', $snapshot['text']));
}

function maxTransferNativeEditor(array $channel, array $target): void
{
    $identity = ChannelPostRuntime::identity('max');
    requirePost(($identity['project_key'] ?? '') === 'anytour' && ($identity['bot_key'] ?? '') === $channel['bot_key']
        && (int)$channel['config_version'] === $target['config_version'], 'max_transfer_channel_configuration_changed');
    // MAX omits sender for channel posts. Validate the documented edit permission.
    $publicUrl = match ($target['channel_id'] ?? null) {
        '-68765999669267' => 'https://max.ru/anytour',
        ChannelPostRegistryService::REVIEWED_MAX_SECOND_CHANNEL => 'https://max.ru/channel_anytoour',
        default => '',
    };
    requirePost($publicUrl !== '' && $channel['channel_id'] === $target['channel_id'],
        'max_transfer_rights_scope_invalid');
    $scope = ['expected_public_url'=>$publicUrl] + $channel;
    $read = static function (string $platform, string $method, string $path, array $query, ?array $body) use ($target): array {
        $chat = '/chats/'.$target['channel_id'];
        requirePost($platform === 'max' && $method === 'GET' && $query === [] && $body === null
            && in_array($path, ['/me', $chat, $chat.'/members/me'], true), 'max_transfer_rights_scope_invalid');
        return ChannelPostApiTransport::buttonRequest($platform, $method, $path, $query, $body);
    };
    $rights = (new ChannelPostButtonTransport($read))->verifyChannel($scope);
    requirePost(($rights['state'] ?? '') === 'ready' && ($rights['receipt']['write_attempts'] ?? null) === 0,
        'max_transfer_native_rights_unconfirmed');
}

function maxTransferPublicCaption(string $html, array $target): string
{
    // The public app exposes one full primary message and separate recommendation cards.
    $quoted = '"(?:[^"\\\\]|\\\\.)*"';
    $pattern = '~message:\{id:[1-9][0-9]{0,19},link:('.$quoted.'),createdAt:('.$quoted.')'
        .',updatedAt:(?:'.$quoted.'|null),text:('.$quoted.')~';
    requirePost(preg_match_all($pattern, $html, $matches, PREG_SET_ORDER) === 1, 'max_public_caption_unavailable');
    [, $link, $createdAt, $text] = $matches[0];
    $decodedDate = json_decode($createdAt, true, 16, JSON_THROW_ON_ERROR);
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $decodedDate, new \DateTimeZone('UTC'));
    requirePost(json_decode($link, true, 16, JSON_THROW_ON_ERROR) === $target['url']
        && $date instanceof \DateTimeImmutable && $date->format('Y-m-d\TH:i:s.v\Z') === $decodedDate
        && $date->format('Uv') === (string)$target['published_timestamp'], 'max_transfer_public_identity_changed');
    return html_entity_decode(json_decode($text, true, 16, JSON_THROW_ON_ERROR), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function maxTransferOriginalNoWrite(string $bytes, array $target): string
{
    requirePost(strlen($bytes) <= 16384 && str_ends_with($bytes, "\n"), 'max_transfer_original_journal_invalid');
    $lines = explode("\n", substr($bytes, 0, -1));
    requirePost(count($lines) === 2, 'max_transfer_original_journal_invalid');
    foreach (['preflight_started', 'hold'] as $index => $state) {
        $row = json_decode($lines[$index], true, 32, JSON_THROW_ON_ERROR);
        requirePost(is_array($row) && ($row['state'] ?? null) === $state
            && ($row['native_run_id'] ?? null) === MAX_TRANSFER_ORIGINAL_RUN
            && ($row['application_sha'] ?? null) === MAX_TRANSFER_ORIGINAL_APPLICATION
            && ($row['plan_sha256'] ?? null) === MAX_TRANSFER_DIGEST
            && ($row['target_url'] ?? null) === $target['url'] && ($row['hotel_id'] ?? null) === 800
            && ($row['operation'] ?? null) === MAX_TRANSFER_OPERATION && ($row['ok'] ?? null) === false
            && ($row['provider_write_attempts'] ?? null) === 0 && ($row['supplier_requests'] ?? null) === 0
            && ($row['bot_starts'] ?? null) === 0 && !isset($row['publication_id']) && !isset($row['version_id'])
            && ($row['reason'] ?? null) === ($index === 0 ? null : 'max_public_caption_unavailable'),
            'max_transfer_original_journal_invalid');
    }
    return hash('sha256', $bytes);
}

function maxTransferWithLease(PDO $pdo, array $plan, string $root, string $applicationSha, $journal, array &$result): void
{
    $registry = new ChannelPostRegistryService($pdo);
    $identity = ChannelPostRuntime::identity('max');
    $target = $plan['target'];
    $source = $plan['source'];
    $channel = $registry->channel('anytour', 'max', (string)($identity['bot_key'] ?? ''), $target['channel_id']);
    requirePost(is_array($channel), 'max_transfer_channel_configuration_changed');
    maxTransferNativeEditor($channel, $target);
    $sourceRegistry = $registry->publication($source['publication_id']);
    requirePost(is_array($sourceRegistry) && $sourceRegistry['project_key'] === 'anytour'
        && $sourceRegistry['platform'] === 'max' && $sourceRegistry['bot_key'] === $channel['bot_key']
        && $sourceRegistry['channel_id'] === $source['channel_id'] && $sourceRegistry['message_id'] === $source['message_id']
        && $sourceRegistry['version_id'] === $source['version_id'] && $sourceRegistry['state'] === 'sent'
        && hash_equals($source['content_sha256'], $sourceRegistry['content_hash']), 'max_transfer_source_registry_changed');
    [, $sourceSnapshot] = maxTransferRead($source);
    requirePost(maxTransferOriginal($sourceSnapshot, $source), 'max_transfer_source_photo_or_text_changed');
    $photoToken = $sourceSnapshot['attachments'][0]['token'] ?? null;
    requirePost(is_string($photoToken) && preg_match('/\A[\x21-\x7e]{1,2048}\z/D', $photoToken) === 1,
        'max_transfer_reusable_source_photo_missing');
    [$original, $oldSnapshot] = maxTransferRead($target);
    requirePost(maxTransferOriginal($oldSnapshot, $target) && $oldSnapshot['keyboard'] === []
        && (string)($original['timestamp'] ?? '') === (string)$target['published_timestamp'], 'max_transfer_target_changed');
    $publicBefore = maxTransferPublicCaption(PromotedHotelPriceWriter::publicBytes($target['url']), $target);
    requirePost($publicBefore === $oldSnapshot['text'], 'max_transfer_target_public_baseline_changed');
    $reservation = $registry->reserveMaxSugarMarinaTransfer($channel);
    $button = rtrim((string)$channel['bot_url'], '/').'?start='.rawurlencode($reservation['payload']);
    requirePost(in_array($channel['button_text'], ['Рассчитать на мои даты', '✈️ Рассчитать на мои даты'], true)
        && preg_match('~\Ahttps://max\.ru/[A-Za-z0-9_]{2,80}\?start=p_[A-Za-z0-9_-]{24}\z~D', $button) === 1,
        'max_transfer_button_configuration_changed');
    [, $freshSource] = maxTransferRead($source);
    $photoToken = $freshSource['attachments'][0]['token'] ?? null;
    requirePost(maxTransferOriginal($freshSource, $source) && is_string($photoToken)
        && preg_match('/\A[\x21-\x7e]{1,2048}\z/D', $photoToken) === 1, 'max_transfer_source_photo_or_text_changed');
    [$freshTarget, $freshSnapshot] = maxTransferRead($target);
    requirePost(maxTransferOriginal($freshSnapshot, $target) && $freshSnapshot['keyboard'] === []
        && (string)($freshTarget['timestamp'] ?? '') === (string)$target['published_timestamp'], 'max_transfer_target_changed');
    $registry->assertMaxSugarMarinaTransfer($channel, $reservation);
    transferRuntime($root, $applicationSha);
    transferJournal($journal, ['state'=>'write_started', 'publication_id'=>$reservation['id']]);
    $result['provider_write_attempts'] = 1;
    $response = ChannelPostApiTransport::maxHotelTransferRequest($target['channel_id'], $target['message_id'],
        $plan['text'], $photoToken, $channel['button_text'], $button);
    $result['provider_http'] = $response['http'] ?? 0;
    $result['provider_success'] = $response['data']['success'] ?? null;
    $code = $response['data']['code'] ?? null;
    if (is_string($code) && preg_match('/\A[a-zA-Z0-9_.-]{1,100}\z/D', $code)) {
        $result['provider_code'] = $code;
    }
    transferJournal($journal, ['state'=>'provider_result', 'http'=>$result['provider_http'],
        'success'=>$result['provider_success'], 'code'=>$result['provider_code'] ?? null]);
    // Reconcile by reading even after a timeout or a refusal. Never send a second PUT.
    [$published, $publishedSnapshot] = maxTransferRead($target);
    $saved = $registry->completeMaxSugarMarinaTransfer($channel, $reservation, $published, $plan, MAX_TRANSFER_DIGEST);
    $resolved = $registry->resolveToken('anytour', 'max', $channel['bot_key'], $reservation['payload']);
    requirePost(($resolved['version_id'] ?? null) === $saved['version_id'] && $saved['state'] === 'sent'
        && ($resolved['snapshot']['metadata']['hotel_catalog_id'] ?? null) === 800,
        'max_transfer_context_readback_mismatch');
    $result += ['publication_id'=>$saved['publication_id'], 'version_id'=>$saved['version_id'],
        'native_photo_sha256'=>hash('sha256', (string)$publishedSnapshot['attachments'][0]['photo_id']),
        'native_caption_sha256'=>hash('sha256', $publishedSnapshot['text']), 'button_hotel_id'=>800,
        'published_timestamp'=>$target['published_timestamp']];
    transferJournal($journal, ['state'=>'native_verified'] + $result);
    // Public caching changes the read schedule, not the number of writes.
    for ($i = 0; $i < 3; $i++) {
        if ($i !== 0) sleep(20);
        try {
            $caption = maxTransferPublicCaption(PromotedHotelPriceWriter::publicBytes($target['url']), $target);
            if ($caption === $plan['text']) {
                $result['public_caption_sha256'] = hash('sha256', $caption);
                transferJournal($journal, ['state'=>'public_verified'] + $result);
                $result['ok'] = true;
                return;
            }
        } catch (RuntimeException $ignored) {}
    }
    throw new RuntimeException('max_transfer_public_readback_pending');
}

function applyMaxTransfer(string $root, array $plan, string $applicationSha, string $nativeRunId, array &$result, bool $publicRecovery): void
{
    requirePost(preg_match('/\A[1-9][0-9]{0,19}\z/D', $nativeRunId) === 1, 'max_transfer_run_invalid');
    transferRuntime($root, $applicationSha);
    ob_start();
    try {
        require_once $root.'/config.php';
        require_once $root.'/services/PromotedHotelPriceWriter.php';
        require_once $root.'/services/ChannelPostRegistryService.php';
        require_once $root.'/services/ChannelPostButtonTransport.php';
        require_once $root.'/services/ChannelPostRuntime.php';
        require_once $root.'/integrations/ChannelPostApiTransport.php';
    } finally { ob_end_clean(); }
    requirePost(ProjectConfig::projectId() === 'anytour' && realpath(POST_OPS) === POST_OPS, 'max_transfer_runtime_changed');
    $priceLock = POST_OPS.'/monitor-price-after-collection-v1.jsonl';
    requirePost(is_file($priceLock) && !is_link($priceLock), 'max_transfer_shared_lease_unconfirmed');
    $lease = fopen($priceLock, 'rb');
    requirePost(is_resource($lease), 'max_transfer_shared_lease_unconfirmed');
    $pdo = null;
    $journal = null;
    $locked = false;
    $oldUmask = umask(0077);
    try {
        requirePost(flock($lease, LOCK_EX | LOCK_NB), 'max_transfer_content_editor_busy');
        $pdo = ConversationDb::connection();
        requirePost($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql', 'max_transfer_native_database_required');
        $q = $pdo->prepare('SELECT GET_LOCK(?,0)');
        $q->execute([MAX_TRANSFER_LEASE]);
        $locked = (int)$q->fetchColumn() === 1;
        $q->closeCursor();
        requirePost($locked, 'max_transfer_target_editor_busy');
        $directory = POST_OPS.'/'.MAX_TRANSFER_LEASE;
        if ($publicRecovery) {
            $previous = $directory.'/events.jsonl';
            requirePost(!is_link($directory) && realpath($directory) === $directory && !is_link($previous)
                && is_file($previous) && realpath($previous) === $previous, 'max_transfer_original_journal_invalid');
            $bytes = file_get_contents($previous, false, null, 0, 16385);
            requirePost(is_string($bytes), 'max_transfer_original_journal_invalid');
            $result['original_journal_sha256'] = maxTransferOriginalNoWrite($bytes, $plan['target']);
            $result['original_native_run_id'] = MAX_TRANSFER_ORIGINAL_RUN;
            $directory = POST_OPS.'/'.MAX_TRANSFER_PUBLIC_RECOVERY;
        }
        requirePost(!file_exists($directory) && !is_link($directory), 'max_transfer_previous_operation_readback_only');
        requirePost(mkdir($directory, 0700), 'max_transfer_journal_unavailable');
        $journal = fopen($directory.'/events.jsonl', 'xb');
        requirePost(is_resource($journal), 'max_transfer_journal_unavailable');
        transferJournal($journal, ['state'=>'preflight_started'] + $result);
        maxTransferWithLease($pdo, $plan, $root, $applicationSha, $journal, $result);
    } catch (Throwable $error) {
        if (is_resource($journal)) transferJournal($journal, ['state'=>'hold','reason'=>transferReason($error)] + $result);
        throw $error;
    } finally {
        if (is_resource($journal)) fclose($journal);
        if ($locked) {
            $q = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $q->execute([MAX_TRANSFER_LEASE]);
            $q->closeCursor();
        }
        fclose($lease);
        umask($oldUmask);
    }
}


const MAX2_FIRST_HOTEL = 127349;
const MAX2_FIRST_MID = 'mid.ffffbe59992f6fed019f0d62d9545fd5';

function maxSecondChannelApplyRow(ChannelPostRegistryService $registry, array $row, array $target,
    array $before, array $card, string $digest, string $root, string $applicationSha, array &$result): array
{
    $anchor = $row['mid'] === MAX2_FIRST_MID;
    $desired = $anchor ? $before : $card;
    $media = $desired['attachments'][0];
    $text = $anchor ? null : $card['text'];
    $desired['post_url'] = $before['post_url'];
    $desired['published_at'] = $before['published_at'];
    $desired['raw_body'] = $before['raw_body'];
    $desired['keyboard'] = [];
    if (!$anchor) {
        $desired['markup'] = [];
        $desired['metadata']['link'] = $before['metadata']['link'] ?? null;
    }
    $desired['metadata']['hotel_catalog_id'] = $row['tvid'];
    $desired['metadata']['reviewed_max2_wave_sha256'] = $digest;
    $desired['metadata']['reviewed_max2_wave_previous_version_id'] = $row['target_previous_version_id'];

    $publication = $registry->registerReviewedMaxMediaPublication($row['mid'], $desired, true, $target['channel_id']);
    requirePost(is_array($publication), 'max2_wave_reservation_refused');
    $id = $publication['publication_id'];
    $version = $publication['version_id'];
    $claim = $registry->claimPublication($id, $version);
    requirePost(is_array($claim), 'max2_wave_claim_refused');
    $url = ChannelPostButtonTransport::buttonUrl($claim);
    $mode = $media['type'] === 'video' ? 'scoped_media_button' : 'media_caption';
    $token = (string)($media['token'] ?? '');
    if (ChannelPostApiTransport::maxSecondChannelWavePayload($row['mid'], $text, $media['type'], $token, $url) === null) {
        $registry->finishPublication($id, $version, $claim['claim_token'], 'requires_attention', 'max2_wave_payload_refused');
        throw new RuntimeException('max2_wave_payload_refused');
    }
    transferRuntime($root, $applicationSha);
    requirePost($registry->markExternalWriteStarted($id, $version, $claim['claim_token']), 'max2_wave_write_not_started');
    $result['provider_write_attempts']++;
    // MAX permits at most two channel edits per second. No PUT may be replayed.
    usleep(510000);
    try {
        $reply = ChannelPostApiTransport::maxSecondChannelWaveRequest($row['mid'], $text, $media['type'], $token, $url);
        // A separate native GET is authoritative even when the PUT response is lost.
        [$message, $snapshot] = maxTransferRead($target, [$media['type']]);
        requirePost((string)($message['timestamp'] ?? '') === (string)$row['published_timestamp'], 'max2_wave_readback_date_changed');
        $receipt = ChannelPostRegistryService::reviewedMaxMediaReadbackReceipt($claim, $snapshot, $mode)
            + ['plan_digest'=>$digest, 'verified'=>true, 'button_verified'=>true, 'content_preserved'=>true,
                'http_status'=>(int)($reply['http'] ?? 0), 'write_attempts'=>1];
        requirePost($registry->finishPublication($id, $version, $claim['claim_token'], 'sent', 'verified', $receipt),
            'max2_wave_readback_not_saved');
        return ['status'=>'sent', 'publication_id'=>$id, 'version_id'=>$version,
            'post_url'=>$target['url'], 'media'=>$media['type']];
    } catch (Throwable $error) {
        try {
            $registry->finishPublication($id, $version, $claim['claim_token'], 'unknown', 'max2_wave_readback_required',
                ['plan_digest'=>$digest, 'write_attempts'=>1]);
        } catch (Throwable $ignored) {
            // The durable write_started marker still prevents another attempt.
        }
        throw new RuntimeException('max2_wave_readback_required', 0, $error);
    }
}

function maxSecondChannelWaveContext(string $root): array
{
    ob_start();
    try {
        require_once $root.'/config.php';
        require_once $root.'/services/ChannelPostRegistryService.php';
        require_once $root.'/services/ChannelPostButtonTransport.php';
        require_once $root.'/services/ChannelPostRuntime.php';
        require_once $root.'/integrations/ChannelPostApiTransport.php';
    } finally { ob_end_clean(); }
    requirePost(ProjectConfig::projectId() === 'anytour', 'max_transfer_runtime_changed');
    $channelId = ChannelPostRegistryService::REVIEWED_MAX_SECOND_CHANNEL;
    $canonical = json_decode((string)file_get_contents($root.'/resources/max2-common-v2/canonical-map-v1055.json'),
        true, 32, JSON_THROW_ON_ERROR);
    $bindings = $canonical['bindings_by_post_id'] ?? [];
    $sourceChannel = '-80492244209683';
    $botKey = 'id9704048781_1_bot';
    requirePost(($canonical['channel_id'] ?? '') === $sourceChannel && ($canonical['post_bot_key'] ?? '') === $botKey
        && ($canonical['project_key'] ?? '') === 'anytour' && count($bindings) === 1055
        && count(array_unique(array_column($bindings, 'offer_id'))) === count($bindings),
        'max2_wave_source_map_changed');
    $pdo = ConversationDb::connection();
    requirePost($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql', 'max_transfer_native_database_required');
    $registry = new ChannelPostRegistryService($pdo);
    $channel = $registry->channel('anytour', 'max', $botKey, $channelId);
    requirePost(is_array($channel), 'max_transfer_channel_configuration_changed');

    return [$pdo, $registry, $channel, $bindings, $sourceChannel, $botKey];
}

function maxSecondChannelPreimage(array $snapshot): string
{
    return hash('sha256', json_encode([ChannelPostIncomingAdapter::contentFingerprint($snapshot),
        $snapshot['keyboard']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

function maxSecondChannelCanonicalCard(ChannelPostRegistryService $registry, array $binding, string $sourceChannel,
    string $botKey, int $sourceId, int $hotel, ?int $version = null): array
{
    requirePost(($binding['offer_id'] ?? '') === 'max_'.$hotel && ($binding['hotel_id'] ?? '') === (string)$hotel,
        'max2_wave_hotel_not_available');
    $source = $registry->publication($sourceId);
    requirePost(is_array($source) && $source['project_key'] === 'anytour' && $source['platform'] === 'max'
        && $source['channel_id'] === $sourceChannel && $source['bot_key'] === $botKey
        && ($version === null || $source['version_id'] === $version) && $source['state'] === 'sent'
        && in_array((int)($source['snapshot']['metadata']['hotel_catalog_id'] ?? 0), [0, $hotel], true)
        && ($source['snapshot']['post_url'] ?? '') === ($binding['post_url'] ?? null), 'max2_wave_source_registry_changed');
    [, $card] = maxTransferRead(['channel_id'=>$sourceChannel,
        'message_id'=>$source['external_message_id'], 'url'=>$binding['post_url']], ['image', 'video']);
    requirePost(ChannelPostIncomingAdapter::containsOnlyButton($card,
            ChannelPostButtonTransport::buttonUrl($source), ChannelPostButtonTransport::buttonLabel($source))
        && ChannelPostIncomingAdapter::contentFingerprint($card) ===
            ChannelPostIncomingAdapter::contentFingerprint($source['snapshot'])
        && trim($card['text']) !== '' && !empty($card['attachments'][0]['token']), 'max2_wave_source_native_changed');
    return [$source, $card];
}

/** Select from the same existing channel archive captured at 2026-12-08 22:20:57 UTC. */
function maxSecondChannelPrepareWave(string $root, string $applicationSha): array
{
    transferRuntime($root, $applicationSha);
    [$pdo, $registry, $channel, $bindings, $sourceChannel, $botKey] = maxSecondChannelWaveContext($root);
    $channelId = $channel['channel_id'];
    $config = (int)$channel['config_version'];
    maxTransferNativeEditor($channel, ['channel_id'=>$channelId, 'config_version'=>$config]);
    $query = $pdo->prepare('SELECT external_message_id,id FROM post_publications WHERE post_channel_id=?');
    $query->execute([(int)$channel['id']]);
    $registered = $query->fetchAll(PDO::FETCH_KEY_PAIR);
    $query->closeCursor();
    $anchor = isset($registered[MAX2_FIRST_MID]) ? $registry->publication((int)$registered[MAX2_FIRST_MID]) : null;
    $started = ($anchor['state'] ?? '') === 'sent'
        && ($anchor['snapshot']['metadata']['hotel_catalog_id'] ?? null) === MAX2_FIRST_HOTEL;
    requirePost($started || !isset($registered[MAX2_FIRST_MID]), 'max2_wave_anchor_readback_missing');
    $targets = [];
    $complete = false;
    $cutoff = 1796768457999;
    $cursor = $cutoff;
    for ($page = 0; $page < 4; $page++) {
        $reply = ChannelPostApiTransport::buttonRequest('max', 'GET', '/messages',
            ['chat_id'=>$channelId, 'from'=>$cursor, 'to'=>1, 'count'=>100], null);
        $messages = $reply['data']['messages'] ?? null;
        requirePost(($reply['http'] ?? 0) === 200 && empty($reply['transport_error'])
            && is_array($messages) && array_is_list($messages), 'max2_wave_archive_read_failed');
        $minimum = $cursor;
        foreach ($messages as $message) {
            $mid = $message['body']['mid'] ?? '';
            $stamp = (int)($message['timestamp'] ?? 0);
            requirePost(is_string($mid) && preg_match('/\Amid\.ffffbe59992f6fed[0-9a-f]{16}\z/D', $mid) === 1
                && $stamp > 1 && $stamp <= $cursor && (string)($message['recipient']['chat_id'] ?? '') === $channelId
                && ($message['recipient']['chat_type'] ?? '') === 'channel', 'max2_wave_archive_identity_changed');
            $minimum = min($minimum, $stamp);
            $snapshot = ChannelPostIncomingAdapter::maxSnapshot($message);
            $media = $snapshot['attachments'] ?? [];
            if (count($media) !== 1 || !in_array($media[0]['type'] ?? '', ['image', 'video'], true)
                || ($snapshot['metadata']['capability'] ?? '') !== 'supported' || empty($snapshot['post_url'])) continue;
            $targets[$mid] = ['mid'=>$mid, 'published_timestamp'=>$stamp, 'target_media'=>$media[0]['type'],
                'target_sha256'=>maxSecondChannelPreimage($snapshot)];
        }
        if (count($messages) < 100) {
            $complete = true;
            break;
        }
        requirePost($minimum < $cursor, 'max2_wave_archive_cursor_stalled');
        $cursor = $minimum - 1;
    }
    requirePost($complete, 'max2_wave_archive_incomplete');
    if (!$started) requirePost(isset($targets[MAX2_FIRST_MID]), 'max2_wave_anchor_not_in_archive');
    $open = [];
    foreach ($started ? $targets : [MAX2_FIRST_MID=>$targets[MAX2_FIRST_MID]] as $mid=>$target) {
        $existing = isset($registered[$mid]) ? $registry->publication((int)$registered[$mid]) : null;
        if (isset($registered[$mid]) && (!is_array($existing) || !ChannelPostRegistryService::reviewedMax2UnboundTarget($existing)
            || $registry->reviewedMax2AcceptedVersion($existing['publication_id']) !== null)) continue;
        $open[] = $target + ['target_previous_version_id'=>$existing['version_id'] ?? 0];
    }
    usort($open, static fn(array $a, array $b): int => [$b['published_timestamp'], $b['mid']] <=> [$a['published_timestamp'], $a['mid']]);

    $rows = [];
    $limit = min(25, count($open));
    foreach ($bindings as $sourceId=>$binding) {
        if (count($rows) >= $limit) break;
        $hotel = (int)($binding['hotel_id'] ?? 0);
        if ($hotel <= 0 || (!$started && $hotel !== MAX2_FIRST_HOTEL) || $registry->reviewedMaxHotelAlreadyBound($hotel)) continue;
        try {
            [$source] = maxSecondChannelCanonicalCard($registry, $binding, $sourceChannel, $botKey, (int)$sourceId, $hotel);
        } catch (RuntimeException $error) { continue; }
        $rows[] = $open[count($rows)] + ['tvid'=>$hotel,
            'source_publication_id'=>(int)$sourceId, 'source_version_id'=>$source['version_id']];
    }
    $bytes = json_encode(['schema'=>'anytour-max2-existing-post-wave-v1', 'channel_config_version'=>$config, 'rows'=>$rows],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    return ['ok'=>count($rows) > 0, 'mode'=>'max2_wave_prepare', 'provider_write_attempts'=>0,
        'archive_singletons'=>count($targets), 'available_singletons'=>count($open), 'first_hotel_verified'=>$started,
        'plan_sha256'=>hash('sha256', $bytes), 'plan_json'=>$bytes];
}

/** Restore a native binding from its latest accepted revision and an independent GET. */
function maxSecondChannelReconcileBindings(string $root, string $applicationSha): array
{
    transferRuntime($root, $applicationSha);
    [$pdo, $registry, $channel] = maxSecondChannelWaveContext($root);
    $channelId = $channel['channel_id'];
    $priceLock = POST_OPS.'/monitor-price-after-collection-v1.jsonl';
    requirePost(realpath(POST_OPS) === POST_OPS && is_file($priceLock) && !is_link($priceLock),
        'max_transfer_shared_lease_unconfirmed');
    $lease = fopen($priceLock,'rb');
    requirePost(is_resource($lease), 'max_transfer_shared_lease_unconfirmed');
    $rows = [];
    try {
        requirePost(flock($lease,LOCK_EX|LOCK_NB), 'max_transfer_content_editor_busy');
        $q = $pdo->prepare('SELECT id FROM post_publications WHERE post_channel_id=? ORDER BY id');
        $q->execute([(int)$channel['id']]);
        $ids = $q->fetchAll(PDO::FETCH_COLUMN);
        $q->closeCursor();
        foreach ($ids as $id) {
            if (count($rows) >= 25) break;
            $current = $registry->publication((int)$id);
            if (($current['state'] ?? '') !== 'sent' || ($current['write_attempts'] ?? -1) !== 0
                || !empty($current['snapshot']['metadata']['hotel_catalog_id'])) continue;
            $origin = $registry->reviewedMax2AcceptedVersion((int)$id);
            if ($origin === null) continue;
            $mid = $current['external_message_id'];
            $lock = ChannelPostRegistryService::reviewedMaxMediaLockName($mid,$channelId);
            $q = $pdo->prepare('SELECT GET_LOCK(?,0)');
            $q->execute([$lock]);
            $owned = (int)$q->fetchColumn() === 1;
            $q->closeCursor();
            if (!$owned) {
                $rows[] = ['mid'=>$mid,'state'=>'hold','reason'=>'max2_wave_target_busy'];
                continue;
            }
            try {
                requirePost($registry->publication((int)$id) === $current, 'max2_wave_target_changed');
                $accepted = json_decode($origin['snapshot_json'],true,32,JSON_THROW_ON_ERROR);
                $url = $accepted['post_url'] ?? '';
                [$message] = maxTransferRead(['message_id'=>$mid,'channel_id'=>$channelId,'url'=>$url],['image','video']);
                transferRuntime($root,$applicationSha);
                $saved = $registry->registerProviderObservation('anytour',$channel['bot_key'],$channel,$message,1,true);
                requirePost(($saved['snapshot']['metadata']['reviewed_max2_origin_version_id'] ?? null) === (int)$origin['id']
                    && ($saved['snapshot']['metadata']['hotel_catalog_id'] ?? null) === ($accepted['metadata']['hotel_catalog_id'] ?? null),
                    'max2_native_binding_unconfirmed');
                $rows[] = ['mid'=>$mid,'state'=>'reconciled','tvid'=>$saved['snapshot']['metadata']['hotel_catalog_id'],
                    'publication_id'=>(int)$id,'version_id'=>$saved['version_id']];
            } catch (RuntimeException $error) {
                $rows[] = ['mid'=>$mid,'state'=>'hold','reason'=>transferReason($error)];
            } finally {
                $q = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $q->execute([$lock]);
                $q->closeCursor();
            }
        }
    } finally { fclose($lease); }
    return ['ok'=>count(array_filter($rows,static fn(array $r):bool=>$r['state']==='hold')) === 0,
        'mode'=>'max2_bindings_reconcile','provider_write_attempts'=>0,'rows'=>$rows];
}

/** Verify an immutable MAX2 wave against the existing canonical source map and native posts. */
function maxSecondChannelWave(string $root, string $applicationSha, string $path, string $digest, bool $apply, array &$result): void
{
    transferRuntime($root, $applicationSha);
    requirePost(preg_match('/\A[a-f0-9]{64}\z/D', $digest) === 1 && is_file($path) && !is_link($path),
        'max2_wave_plan_invalid');
    $bytes = file_get_contents($path, false, null, 0, 65537);
    requirePost(is_string($bytes) && strlen($bytes) <= 65536 && hash_equals($digest, hash('sha256', $bytes)),
        'max2_wave_plan_changed');
    $plan = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
    $rows = $plan['rows'] ?? null;
    requirePost(($plan['schema'] ?? '') === 'anytour-max2-existing-post-wave-v1'
        && is_int($plan['channel_config_version'] ?? null) && $plan['channel_config_version'] > 0
        && is_array($rows) && array_is_list($rows) && count($rows) >= 1 && count($rows) <= 25,
        'max2_wave_plan_invalid');

    [$pdo, $registry, $channel, $bindings, $sourceChannel, $botKey] = maxSecondChannelWaveContext($root);
    $channelId = $channel['channel_id'];
    maxTransferNativeEditor($channel, ['channel_id'=>$channelId, 'config_version'=>$plan['channel_config_version']]);

    $seenMids = $seenHotels = [];
    $result['plan_sha256'] = $digest;
    foreach ($rows as $row) {
        $mid = $row['mid'] ?? '';
        $hotel = $row['tvid'] ?? null;
        $sourceId = $row['source_publication_id'] ?? null;
        $media = $row['target_media'] ?? '';
        requirePost(is_string($mid) && preg_match('/\Amid\.ffffbe59992f6fed[0-9a-f]{16}\z/D', $mid) === 1
            && is_int($hotel) && $hotel > 0 && is_int($sourceId) && $sourceId > 0
            && is_int($row['source_version_id'] ?? null) && $row['source_version_id'] > 0
            && is_int($row['target_previous_version_id'] ?? null) && $row['target_previous_version_id'] >= 0
            && is_int($row['published_timestamp'] ?? null) && $row['published_timestamp'] > 0
            && in_array($media, ['image', 'video'], true)
            && is_string($row['target_sha256'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/D', $row['target_sha256']) === 1,
            'max2_wave_row_invalid');
        requirePost(!isset($seenMids[$mid]) && !isset($seenHotels[$hotel]), 'max2_wave_duplicate_row');
        $seenMids[$mid] = $seenHotels[$hotel] = true;
        requirePost(($mid === MAX2_FIRST_MID) === ($hotel === MAX2_FIRST_HOTEL)
            && ($mid !== MAX2_FIRST_MID || ($media === 'video' && count($rows) === 1)),
            'max2_wave_anchor_requires_exact_single_row');
    }

    $lease = null;
    if ($apply) {
        $priceLock = POST_OPS.'/monitor-price-after-collection-v1.jsonl';
        requirePost(realpath(POST_OPS) === POST_OPS && is_file($priceLock) && !is_link($priceLock),
            'max_transfer_shared_lease_unconfirmed');
        $lease = fopen($priceLock, 'rb');
        requirePost(is_resource($lease), 'max_transfer_shared_lease_unconfirmed');
    }
    try {
        if ($apply) requirePost(flock($lease, LOCK_EX | LOCK_NB), 'max_transfer_content_editor_busy');
        $targetQuery = $pdo->prepare('SELECT id FROM post_publications WHERE post_channel_id=? AND external_message_id=? LIMIT 1');
        if ($apply && !isset($seenMids[MAX2_FIRST_MID])) {
            $targetQuery->execute([(int)$channel['id'], MAX2_FIRST_MID]);
            $anchorId = (int)$targetQuery->fetchColumn();
            $targetQuery->closeCursor();
            $anchor = $anchorId > 0 ? $registry->publication($anchorId) : null;
            requirePost(($anchor['state'] ?? '') === 'sent'
                && ($anchor['snapshot']['metadata']['hotel_catalog_id'] ?? null) === MAX2_FIRST_HOTEL,
                'max2_wave_anchor_readback_missing');
        }
        foreach ($rows as $row) {
            $mid = $row['mid'];
            $hotel = $row['tvid'];
            $sourceId = $row['source_publication_id'];
            $media = $row['target_media'];
            $lock = null;
            try {
                if ($apply) {
                    $name = ChannelPostRegistryService::reviewedMaxMediaLockName($mid, $channelId);
                    $query = $pdo->prepare('SELECT GET_LOCK(?, 0)');
                    $query->execute([$name]);
                    $locked = (int)$query->fetchColumn() === 1;
                    $query->closeCursor();
                    requirePost($locked, 'max2_wave_target_busy');
                    $lock = $name;
                }
                $targetQuery->execute([(int)$channel['id'], $mid]);
                $existingId = (int)$targetQuery->fetchColumn();
                $targetQuery->closeCursor();
                $existing = $existingId > 0 ? $registry->publication($existingId) : null;
                if (($existing['state'] ?? '') === 'sent'
                    && ($existing['snapshot']['metadata']['hotel_catalog_id'] ?? null) === $hotel
                    && ($existing['snapshot']['metadata']['reviewed_max2_wave_sha256'] ?? '') === $digest) {
                    $result['rows'][] = ['mid'=>$mid, 'tvid'=>$hotel, 'status'=>'already_sent',
                        'publication_id'=>$existingId, 'version_id'=>$existing['version_id']];
                    continue;
                }
                $available = $existingId === 0 ? $row['target_previous_version_id'] === 0
                    : is_array($existing) && $existing['version_id'] === $row['target_previous_version_id']
                        && ChannelPostRegistryService::reviewedMax2UnboundTarget($existing)
                        && $registry->reviewedMax2AcceptedVersion($existingId) === null;
                requirePost($available, 'max2_wave_target_already_registered');
                requirePost(!$registry->reviewedMaxHotelAlreadyBound($hotel), 'max2_wave_hotel_not_available');
                $slug = rtrim(strtr(base64_encode(hex2bin(substr($mid, -16))), '+/', '-_'), '=');
                [, $card] = maxSecondChannelCanonicalCard($registry, $bindings[$sourceId] ?? [],
                    $sourceChannel, $botKey, $sourceId, $hotel, $row['source_version_id']);
                $target = ['channel_id'=>$channelId, 'message_id'=>$mid, 'url'=>'https://max.ru/channel_anytoour/'.$slug];
                [$message, $snapshot] = maxTransferRead($target, [$media]);
                $preimage = maxSecondChannelPreimage($snapshot);
                requirePost((string)($message['timestamp'] ?? '') === (string)$row['published_timestamp']
                    && hash_equals($row['target_sha256'], $preimage), 'max2_wave_target_changed');
                $outcome = $apply
                    ? maxSecondChannelApplyRow($registry, $row, $target, $snapshot, $card, $digest, $root, $applicationSha, $result)
                    : ['status'=>'preflight_ok'];
                $result['rows'][] = ['mid'=>$mid, 'tvid'=>$hotel, 'target_media'=>$media,
                    'source_media'=>$card['attachments'][0]['type']] + $outcome;
            } catch (RuntimeException $error) {
                $reason = transferReason($error);
                $result['rows'][] = ['mid'=>$mid, 'tvid'=>$hotel, 'status'=>'hold', 'reason'=>$reason];
                if ($reason === 'max2_wave_readback_required') break;
            } finally {
                if ($lock !== null) {
                    $query = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                    $query->execute([$lock]);
                    $query->closeCursor();
                }
            }
        }
        $result['ok'] = count(array_filter($result['rows'], static fn(array $r): bool =>
            in_array($r['status'], ['sent', 'already_sent', 'preflight_ok'], true))) === count($rows);
    } finally {
        if (is_resource($lease)) fclose($lease);
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    ini_set('display_errors', '0');
    ini_set('log_errors', '0');
    if (in_array($argv[1] ?? '', ['--prepare-max2-wave','--reconcile-max2-bindings'], true)) {
        $reconcile = $argv[1] === '--reconcile-max2-bindings';
        $result = ['ok'=>false, 'mode'=>$reconcile ? 'max2_bindings_reconcile' : 'max2_wave_prepare', 'provider_write_attempts'=>0];
        try {
            requirePost(count($argv) === 3, 'max2_wave_command_invalid');
            $result = $reconcile ? maxSecondChannelReconcileBindings(dirname(__DIR__),$argv[2])
                : maxSecondChannelPrepareWave(dirname(__DIR__),$argv[2]);
        } catch (Throwable $error) {
            $result['reason'] = transferReason($error);
        }
        echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit($result['ok'] ? 0 : 2);
    }
    if (in_array($argv[1] ?? '', ['--check-max2-wave', '--apply-max2-wave'], true)) {
        $apply = $argv[1] === '--apply-max2-wave';
        $result = ['ok'=>false, 'mode'=>$apply ? 'max2_wave_apply' : 'max2_wave_readonly',
            'provider_write_attempts'=>0, 'rows'=>[]];
        try {
            requirePost(count($argv) === 5, 'max2_wave_command_invalid');
            maxSecondChannelWave(dirname(__DIR__), $argv[2], $argv[3], $argv[4], $apply, $result);
        } catch (Throwable $error) {
            $result['reason'] = transferReason($error);
        }
        echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit($result['ok'] ? 0 : 2);
    }
    $result = ['operation'=>MAX_TRANSFER_OPERATION, 'hotel_id'=>800, 'ok'=>false,
        'provider_write_attempts'=>0, 'supplier_requests'=>0, 'bot_starts'=>0];
    try {
        $root = dirname(__DIR__);
        $plan = maxTransferPlan($root, $argv[2] ?? '');
        $result += ['target_url'=>$plan['target']['url'], 'plan_sha256'=>MAX_TRANSFER_DIGEST];
        if (count($argv) === 3 && $argv[1] === '--check-plan') {
            $result['ok'] = true;
            $result['mode'] = 'offline_plan_check';
        } elseif (count($argv) === 5 && in_array($argv[1], ['--apply', '--apply-public-caption-recovery'], true)) {
            $result += ['application_sha'=>$argv[3], 'native_run_id'=>$argv[4]];
            applyMaxTransfer($root, $plan, $argv[3], $argv[4], $result, $argv[1] === '--apply-public-caption-recovery');
        } else {
            throw new RuntimeException('max_transfer_explicit_command_required');
        }
    } catch (Throwable $error) {
        $result['reason'] = transferReason($error);
        $result['state'] = 'requires_readback';
        $result['ok'] = false;
    }
    echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($result['ok'] ? 0 : 2);
}

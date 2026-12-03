<?php
declare(strict_types=1);

namespace AnyTour\TelegramHotelRevision;

use ChannelPostIncomingAdapter;
use ChannelPostRegistryService;
use ConversationDb;
use PDO;
use ProjectConfig;
use RuntimeException;
use function AnyTour\ExistingPostBatch\assertTelegramMainHotelBindingJournals;
use function AnyTour\ExistingPostBatch\assertTelegramMainHotelBindingNoDuplicate;
use function AnyTour\ExistingPostBatch\requirePost;
use function AnyTour\ExistingPostBatch\telegramMainHotelBindingLogicalId;
use function AnyTour\ExistingPostBatch\telegramSourceBindingRow;
use function AnyTour\ExistingPostBatch\transferPublishedTimestamp;
use function AnyTour\ExistingPostBatch\transferRuntime;

require_once __DIR__.'/check_telegram_hotel_revision.php';

/** Check the application-owned assignment independently of the caller's candidate data. */
function assertPromotedTarget(array $targets, int $hotel, int $id, string $url): void
{
    $found = 0;
    foreach ($targets as $target) {
        requirePost(is_array($target) && isset($target['platform'], $target['publication_id'], $target['url'], $target['hotel_id']),
            'invalid_promoted_target');
        if ($target['publication_id'] !== $id && $target['url'] !== $url
            && !($target['platform'] === 'telegram' && $target['hotel_id'] === $hotel)) continue;
        requirePost($target['platform'] === 'telegram' && $target['hotel_id'] === $hotel
            && $target['publication_id'] === $id && $target['url'] === $url, 'promoted_target_conflict');
        ++$found;
    }
    requirePost($found === 1, 'promoted_target_missing_or_ambiguous');
}

/** All three immutable pins must belong to the same native publication. */
function historicalSnapshot(PDO $pdo, int $id, int $version, int $hotel, string $url, string $photo, string $captionHash,
    string $lock = ''): array
{
    $stored = telegramSourceBindingRow($pdo, 'SELECT state, snapshot_json FROM post_versions WHERE id=? AND publication_id=?'.$lock, [$version, $id]);
    requirePost($stored && $stored['state'] === 'sent', 'historical_native_version_missing_or_held');
    $snapshot = json_decode($stored['snapshot_json'], true, 32);
    $media = $snapshot['attachments'] ?? [];
    $meta = $snapshot['metadata'] ?? [];
    requirePost(is_array($snapshot) && is_array($meta) && ($meta['capability'] ?? '') === 'supported' && empty($meta['media_group_id'])
        && empty($snapshot['raw_body']['has_protected_content']) && ($snapshot['post_url'] ?? null) === $url
        && is_string($snapshot['text'] ?? null) && hash('sha256', $snapshot['text']) === $captionHash
        && is_array($media) && count($media) === 1 && ($media[0]['provider'] ?? null) === 'telegram' && ($media[0]['type'] ?? null) === 'image'
        && is_string($media[0]['file_unique_id'] ?? null) && 'telegram:'.$media[0]['file_unique_id'] === $photo,
        'historical_snapshot_changed');
    $bound = $meta['hotel_catalog_id'] ?? null;
    $logical = $meta['logical_id'] ?? '';
    requirePost(($bound === null || (is_int($bound) || is_string($bound)) && (string)$bound === (string)$hotel)
        && ($logical === '' || telegramMainHotelBindingLogicalId($logical) === (string)$hotel),
        'historical_hotel_identity_conflict');
    return $snapshot;
}

function assertNativeRevisionChain(PDO $pdo, array $case, array $m, array $o, array $n, array $channel,
    array $resolved, string $operation, array $targets, int $publicTime, string $lock = '', ?int $restoredVersion = null): void
{
    $mid = $case['mid'];
    $hotel = $case['hotel_id'];
    $id = $n['publication_id'];
    $url = 'https://t.me/anytour/'.$mid;
    $reason = 'live_revision_changed';
    assertPromotedTarget($targets, $hotel, $id, $url);
    requirePost($resolved['project_key'] === 'anytour' && $resolved['platform'] === 'telegram'
        && $resolved['bot_key'] === 'anyru_bot' && $resolved['channel_id'] === '-1001845835645'
        && (int)$resolved['channel']['id'] === 6 && $resolved['message_id'] === $mid
        && $resolved['publication_id'] === $id && $resolved['version_id'] === ($restoredVersion ?? $n['current_version_id'])
        && $resolved['state'] === 'sent' && is_string($resolved['start_payload'])
        && preg_match('/\Ap_[A-Za-z0-9_-]{24}\z/D', $resolved['start_payload']) === 1, $reason);
    $button = rtrim($channel['bot_url'], '/').'?start='.$resolved['start_payload'];
    requirePost(hash('sha256', $button) === $n['button_sha256'] && $channel['button_text'] === $o['button_text'], $reason);
    $old = historicalSnapshot($pdo, $id, $m['version_id'], $hotel, $url, $o['photo_signature'], $o['previous_text_sha256'], $lock);
    $saved = historicalSnapshot($pdo, $id, $o['version_id'], $hotel, $url, $o['photo_signature'], $o['text_sha256'], $lock);
    $current = historicalSnapshot($pdo, $id, $n['current_version_id'], $hotel, $url, $o['photo_signature'], $n['caption_sha256'], $lock);
    $expected = $current;
    if ($restoredVersion !== null) {
        // The caller already matched the native completion event and its entire receipt.
        $expected['title'] = $case['hotel_title'];
        $expected['metadata']['hotel_catalog_id'] = $hotel;
    }
    $date = static fn(array $s): int => transferPublishedTimestamp($s['published_at'] ?? '', 'historical_date_changed', false);
    requirePost($date($old) === $publicTime && $date($old) === $date($saved) && $date($old) === $date($current) && $resolved['snapshot'] === $expected
        && ($current['metadata']['hotel_catalog_id'] ?? null) === null && in_array($current['title'] ?? '', ['', $case['hotel_title']], true)
        && $saved['text'] === $m['new_text'] && $old['text'] === $m['old_text']
        && ($saved['metadata']['caption_correction_operation'] ?? null) === $operation
        && ($saved['metadata']['observation_kind'] ?? null) === 'authorized_admin_content_edit'
        && ($saved['metadata']['source_event_id'] ?? null) === $operation.':telegram:'.$id
        && ($current['metadata']['caption_correction_operation'] ?? null) === $operation
        && unchangedPriceRevision($saved['text'], $current['text'])
        && ChannelPostIncomingAdapter::containsOnlyButton($current, $button, $channel['button_text'])
        && $resolved['content_hash'] === $n['content_sha256']
        && ChannelPostIncomingAdapter::contentFingerprint($current) === $n['content_sha256'], $reason);
    foreach ([$old, $saved] as $snapshot) {
        requirePost(empty($snapshot['keyboard'])
            || ChannelPostIncomingAdapter::containsOnlyButton($snapshot, $button, $channel['button_text']), $reason);
    }
    $markup = $current['markup'] ?? [];
    requirePost(is_array($markup) && array_is_list($markup), 'unexpected_caption_link');
    foreach ($markup as $span) {
        requirePost(is_array($span) && !isset($span['url'])
            && !in_array($span['type'] ?? '', ['link', 'url', 'text_link', 'text_mention'], true), 'unexpected_caption_link');
    }
    $eventVersion = static function (array $snapshot) use ($pdo, $id, $lock): int {
        $key = hash('sha256', $snapshot['metadata']['source_event_id']);
        $event = telegramSourceBindingRow($pdo, 'SELECT version_id FROM post_observations WHERE publication_id=? AND source_event_key=?'.$lock, [$id, $key]);
        return (int)($event['version_id'] ?? 0);
    };
    requirePost($eventVersion($saved) === $o['version_id'], 'historical_edit_not_observed');
    if ($n['current_version_id'] !== $o['version_id']) {
        requirePost(($current['metadata']['observation_kind'] ?? null) === 'authorized_admin_content_edit'
            && preg_match('/\Apromoted-price:'.preg_quote((string)$id,'/').':[1-9][0-9]*\z/D',
                $current['metadata']['source_event_id'] ?? '') === 1
            && $eventVersion($current) === $n['current_version_id'], 'price_edit_origin_unconfirmed');
    }
    requirePost(!telegramSourceBindingRow($pdo, "SELECT id FROM post_versions WHERE publication_id=?
        AND (state IN ('claimed','write_started','unknown') OR claim_token IS NOT NULL OR claimed_at IS NOT NULL) LIMIT 1".$lock, [$id]),
        'historical_publication_held');
    assertTelegramMainHotelBindingNoDuplicate($pdo, 6, ['hotel_id'=>$hotel, 'source_publication_id'=>$id], $lock);
}

/** Read the deployed configuration and verify it against the exact application commit. */
function installedPromotedTargets(string $root, string $appSha): array
{
    requirePost(preg_match('/\A[a-f0-9]{40}\z/D', $appSha) === 1, 'promoted_target_file_changed');
    $path = 'config/promoted_hotel_price_targets.json';
    $bytes = file_get_contents(localFile($root.'/'.$path, 1_000_000));
    requirePost(is_string($bytes), 'promoted_target_file_changed');
    $blob = []; $status = 1;
    exec('GIT_OPTIONAL_LOCKS=0 git --no-replace-objects -C '.escapeshellarg($root).' -c core.fsmonitor=false rev-parse --verify '
        .escapeshellarg($appSha.':'.$path), $blob, $status);
    requirePost($status === 0 && $blob === [sha1('blob '.strlen($bytes)."\0".$bytes)], 'promoted_target_file_changed');
    $targets = document($bytes);
    requirePost(array_is_list($targets), 'invalid_promoted_target');
    return [$targets, hash('sha256', $bytes)];
}

/** Runs inside the installed editor. This profile has no publisher admission or write path. */
function checkInstalledRevisions(string $root, array $args): array
{
    requirePost(count($args) === 8, 'historical_read_arguments_required');
    $appSha = $args[6];
    transferRuntime($root, $appSha);
    [$cases, $manifest, $original, $native] = readReviewInputs($args);
    $review = review($cases, $manifest, $original, $native);
    [$targets, $targetDigest] = installedPromotedTargets($root, $appSha);
    ob_start();
    try {
        require_once $root.'/config.php';
        require_once $root.'/services/ProjectConfig.php';
        require_once $root.'/services/ChannelPostRegistryService.php';
    } finally {
        ob_end_clean();
    }
    requirePost(ProjectConfig::projectId() === 'anytour', 'historical_project_changed');
    $operations = \AnyTour\ExistingPostBatch\POST_OPS;
    requirePost(realpath($operations) === $operations && is_dir($operations), 'historical_operations_unavailable');
    $pdo = ConversationDb::connection();
    requirePost($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && !$pdo->inTransaction(), 'historical_database_changed');
    $server = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
    $limit = stripos($server, 'mariadb') === false ? 'SET SESSION MAX_EXECUTION_TIME=600' : 'SET SESSION max_statement_time=0.6';
    requirePost($pdo->exec($limit) !== false && $pdo->exec('SET SESSION TRANSACTION READ ONLY') !== false
        && $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ') !== false, 'historical_snapshot_unavailable');
    $registry = new ChannelPostRegistryService($pdo);
    $lookup = static function (array $n) use ($registry, $native): array {
        $channel = $registry->channel('anytour', 'telegram', 'anyru_bot', '-1001845835645');
        requirePost($channel && (int)$channel['id'] === 6 && $channel['source_key'] === 'tg_anytour_msk'
            && (int)$channel['config_version'] === $native['channel']['config_version'], 'historical_channel_changed');
        $current = $registry->publication($n['publication_id']);
        $resolved = $current ? $registry->resolveToken('anytour', 'telegram', 'anyru_bot', $current['start_payload']) : null;
        requirePost(is_array($resolved), 'historical_token_changed');
        return [$channel, $resolved];
    };
    return readInstalledRevisionRows($review, $cases, $manifest, $original, $native, $targets, $pdo, $lookup)
        + ['targets_sha256'=>$targetDigest];
}

function readInstalledRevisionRows(array $review, array $cases, array $manifest, array $original, array $native,
    array $targets, PDO $pdo, callable $lookup): array
{
    $expires = strtotime($native['finished_at_utc']) + \AnyTour\ExistingPostBatch\TELEGRAM_MAIN_BINDING_TTL;
    foreach ($cases as $i => $case) {
        if ($review['rows'][$i]['state'] !== 'historical_identity_matches') continue;
        $mid = $case['mid'];
        requirePost(!$pdo->inTransaction(), 'historical_snapshot_unavailable');
        try {
            $m = oneRow($manifest['rows'], 'message_id', $mid, true);
            $o = oneRow($original['posts'], 'message_id', $mid, true);
            $n = oneRow($native['rows'], 'mid', $mid);
            // Both historical snapshots and the current version belong to this publication.
            $row = ['source_message_id'=>$mid, 'source_publication_id'=>$n['publication_id'],
                'identity_publication_id'=>$n['publication_id']];
            requirePost(time() < $expires, 'historical_read_expired');
            requirePost(is_int($review['rows'][$i]['public_unixtime'] ?? null)
                && $review['rows'][$i]['public_unixtime'] > 0, 'historical_date_changed');
            assertTelegramMainHotelBindingJournals($row);
            requirePost($pdo->beginTransaction(), 'historical_snapshot_unavailable');
            try {
                [$channel, $resolved] = $lookup($n);
                assertNativeRevisionChain($pdo, $case, $m, $o, $n, $channel, $resolved, $manifest['operation'], $targets, $review['rows'][$i]['public_unixtime']);
            } finally {
                if ($pdo->inTransaction()) $pdo->rollBack();
            }
            assertTelegramMainHotelBindingJournals($row);
            requirePost(time() < $expires, 'historical_read_expired');
            $review['rows'][$i]['state'] = 'historical_identity_confirmed_in_registry';
        } catch (\Throwable $error) {
            $reason = $error->getMessage();
            if (preg_match('/\A[a-z0-9_]{1,96}\z/D', $reason) !== 1) $reason = 'historical_read_unavailable';
            $review['rows'][$i] = ['mid'=>$mid, 'state'=>'held', 'reason'=>$reason];
        }
    }
    return $review + ['ok'=>true, 'mode'=>'read_only', 'production_writes'=>0, 'provider_writes'=>0];
}

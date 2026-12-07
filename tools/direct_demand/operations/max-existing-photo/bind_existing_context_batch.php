<?php
declare(strict_types=1);

require_once __DIR__ . '/editor.php';
require_once __DIR__ . '/legacy-original-context.php';

const EXISTING_CONTEXT_LEASE = '/var/www/anytoour/data/channel-post-operations/monitor-price-after-collection-v1.jsonl';
const EXISTING_CONTEXT_COMPLETION = 'existing_max_same_hotel_context_v1';

function existingContextJson(string $path, int $maxBytes = 100000): array
{
    $bytes = file_get_contents($path);
    maxEditNeed(is_string($bytes) && strlen($bytes) < $maxBytes, 'context_input_unavailable');
    $data = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
    maxEditNeed(is_array($data), 'context_input_invalid');
    return $data;
}

function existingContextField(array $row, string $key): string
{
    $value = $row[$key] ?? null;
    maxEditNeed(is_string($value) && $value !== '', 'context_row_invalid');
    return $value;
}

function existingContextTitle(string $text, string $name): bool
{
    $clean = static function (string $value): string {
        $text = mb_strtolower($value, 'UTF-8');
        return ' ' . trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '') . ' ';
    };
    return str_contains($clean($text), $clean($name));
}

function existingContextLatest(PDO $pdo, int $publication): array
{
    $query = $pdo->prepare("SELECT id,version_number,state,claim_token,claimed_at,snapshot_json
        FROM post_versions WHERE publication_id=? ORDER BY version_number DESC LIMIT 1");
    $query->execute([$publication]);
    $latest = $query->fetch(PDO::FETCH_ASSOC);
    $query->closeCursor();
    maxEditNeed(is_array($latest) && $latest['state'] === 'sent' && $latest['claim_token'] === null
        && $latest['claimed_at'] === null, 'existing_context_held');
    return $latest;
}

function existingContextCheckConflicts(PDO $pdo, int $publication, int $hotel): void
{
    $q = $pdo->prepare("SELECT COUNT(*) FROM post_publications p JOIN post_versions v
        ON p.current_version_id=v.id AND p.id=v.publication_id
        WHERE p.post_channel_id=? AND p.id<>? AND CASE WHEN JSON_VALID(v.snapshot_json)
        THEN JSON_UNQUOTE(JSON_EXTRACT(v.snapshot_json,'$.metadata.hotel_catalog_id')) END=?");
    $q->execute([MAIN_REGISTRY, $publication, (string)$hotel]);
    $conflicts = (int)$q->fetchColumn();
    $q->closeCursor();
    maxEditNeed($conflicts === 0, 'hotel_already_bound_elsewhere');
}

function existingContextApproval(array $r, array $approved, string $checkpoint): void
{
    $routeMatches = isset($r['original_form_url'])
        ? existingContextLegacyRouteAbsent($r, $approved['legacy_route'] ?? [])
        : ($approved['regions'] ?? []) === ['1'=>$r['current_route'], '213'=>$r['current_route']];
    maxEditNeed(($approved['checkpoint_sha256'] ?? '') === $checkpoint
        && ($approved['source_url'] ?? '') === $r['source_url']
        && ($approved['target_url'] ?? '') === $r['target_url']
        && $routeMatches
        && ($approved['public_feeds_verified'] ?? false) === true
        && ($approved['route_writes'] ?? null) === 0 && ($approved['post_writes'] ?? null) === 0
        && ($approved['ad_clicks'] ?? null) === 0, 'approved_route_or_checkpoint_changed');
    maxEditRequireFreshRoute($approved['observed_at'] ?? null, microtime(true));
}

function existingContextWrite(PDO $pdo, int $publication, array $latest, string $fingerprint,
    array $updated, array $receipt, string $checkpoint): int
{
    $now = gmdate('Y-m-d H:i:s');
    $append = $pdo->prepare("INSERT INTO post_versions
        (publication_id,version_number,content_hash,snapshot_json,state,write_attempts,error_reason,receipt_json,created_at,updated_at)
        VALUES (?,?,?,?,'sent',0,'',?,?,?)");
    $append->execute([$publication, (int)$latest['version_number']+1, $fingerprint,
        maxEditJson($updated), maxEditJson($receipt), $now, $now]);
    $version = (int)$pdo->lastInsertId();
    $move = $pdo->prepare('UPDATE post_publications SET current_version_id=? WHERE id=? AND current_version_id=?');
    $move->execute([$version, $publication, (int)$latest['id']]);
    maxEditNeed($move->rowCount() === 1, 'existing_context_pointer_changed');
    $observation = $pdo->prepare('INSERT INTO post_observations
        (publication_id,source_event_key,version_id,created_at) VALUES (?,?,?,?)');
    $observation->execute([$publication, hash('sha256', EXISTING_CONTEXT_COMPLETION . ':' . $checkpoint), $version, $now]);
    return $version;
}

/**
 * Only this reviewed historical row can carry its pre-stable-video hash.
 * Recompute from the saved snapshot with the installed adapter before accepting it.
 */
function existingContextLegacyMerakiEquivalent(
    array $plan, array $target, array $native, string $fingerprint, string $button, string $label, string $botUrl
): bool {
    if (($plan['hotel_id'] ?? null) !== 80964 || ($plan['target_publication'] ?? null) !== 160
        || ($plan['target_version'] ?? null) !== 247 || ($plan['source_publication'] ?? null) !== 286
        || ($plan['source_version'] ?? null) !== 17603
        || ($plan['target_mid'] ?? '') !== 'mid.ffffc1752b045fed01a19c183f535af2'
        || ($plan['source_mid'] ?? '') !== 'mid.ffffb6caf0606fed01a19e8a7a112d24'
        || (int)($target['version_id'] ?? 0) !== 247
        || ($target['content_hash'] ?? '') !== '999f41cc06eca1f8705507ee310b1d4aadc57dd1f5ac95b0760ce772c3f47f50'
        || $fingerprint !== '6898f66e735a803066582cae86e88576b0f2a2c94d8b0bfbc8d372696e46ca4e') {
        return false;
    }
    $saved = $target['snapshot'];
    $live = $native['snapshot'];
    $video = ChannelPostIncomingAdapter::maxVideoIds($saved);

    return array_column($saved['attachments'] ?? [], 'type') === ['video']
        && array_column($live['attachments'] ?? [], 'type') === ['video']
        && preg_match('/\A[0-9]+\z/D', $video[0] ?? '') === 1
        && $video === ChannelPostIncomingAdapter::maxVideoIds($live)
        && ($saved['text'] ?? null) === ($live['text'] ?? null)
        && ($saved['markup'] ?? []) === ($live['markup'] ?? [])
        && ($saved['raw_body']['body']['mid'] ?? null) === $plan['target_mid']
        && ($saved['raw_body']['timestamp'] ?? null) === ($native['message']['timestamp'] ?? null)
        && ChannelPostIncomingAdapter::containsOnlyButton($live, $button, $label)
        && hash_equals($fingerprint, ChannelPostIncomingAdapter::contentFingerprint($saved, $button, $botUrl));
}

function existingContextLegacyPapillonEquivalent(
    array $plan, array $target, array $native, string $fingerprint, string $button, string $label, string $botUrl
): bool {
    if (($plan['hotel_id'] ?? null) !== 1422 || ($plan['target_publication'] ?? null) !== 1366
        || ($plan['target_version'] ?? null) !== 4376 || ($plan['source_publication'] ?? null) !== 438
        || ($plan['source_version'] ?? null) !== 19492
        || ($plan['target_mid'] ?? '') !== 'mid.ffffc1752b045fed01a1d51e37477878'
        || ($plan['source_mid'] ?? '') !== 'mid.ffffb6caf0606fed01a1a9bbc857077d'
        || (int)($target['version_id'] ?? 0) !== 4376
        || ($target['content_hash'] ?? '') !== '74b01efc063d6868a3857cb9d30dad20abda0d39ac8f099caa69b75558cd882f'
        || $fingerprint !== '1140524f76edc5a6b8eea6e1b45cd68b293e4db38fec2e1ab31b86dd222ee66b') {
        return false;
    }
    $stored = $target['snapshot'];
    $live = $native['snapshot'];
    $normalize = static function (array $nodes): array {
        $quotes = $visible = [];
        foreach ($nodes as $node) {
            if (($node['type'] ?? '') === 'quote') {
                $quotes[] = $node;
                continue;
            }
            ksort($node);
            $visible[] = maxEditJson($node);
        }
        sort($visible);
        return [count($quotes), $visible];
    };
    [$oldQuotes, $oldMarkup] = $normalize($stored['markup'] ?? []);
    [$newQuotes, $newMarkup] = $normalize($live['markup'] ?? []);
    $photos = maxEditPhotos($stored);

    return $oldQuotes === 1 && $newQuotes === 0 && $oldMarkup === $newMarkup
        && count($photos) === 1 && $photos === maxEditPhotos($live)
        && ($stored['text'] ?? null) === ($live['text'] ?? null)
        && ($stored['raw_body']['body']['mid'] ?? null) === $plan['target_mid']
        && ($stored['raw_body']['timestamp'] ?? null) === ($native['message']['timestamp'] ?? null)
        && ChannelPostIncomingAdapter::containsOnlyButton($live, $button, $label)
        && hash_equals($target['content_hash'], ChannelPostIncomingAdapter::contentFingerprint($stored, $button, $botUrl));
}

function existingContextRow(PDO $pdo, ChannelPostRegistryService $registry, array $map,
    array $plan, string $app, ?array $approved, $lease): array
{
    $apply = $approved !== null;
    $hotel = (int)$plan['hotel_id'];
    $id = (int)$plan['target_publication'];
    $sourceId = (int)$plan['source_publication'];
    $mid = existingContextField($plan, 'target_mid');
    $sourceMid = existingContextField($plan, 'source_mid');
    $url = maxEditUrl($mid, MAIN_MAX);
    $sourceUrl = maxEditUrl($sourceMid, HOTEL_MAX);
    $name = existingContextField($plan, 'name');
    $legacyOriginal = isset($plan['original_form_url']);
    $nameKey = 'commercial-main-hotel-' . $hotel . '-v1';
    $binding = $map[$sourceId] ?? [];
    maxEditNeed($hotel > 0 && $id > 0 && $sourceId > 0 && $url === $plan['target_url']
        && $sourceUrl === $plan['source_url'], 'publication_identity_changed');
    if ($legacyOriginal) {
        maxEditNeed(existingContextLegacySourceUnmapped($plan, $map), 'legacy_source_has_canonical_mapping');
        existingContextVerifyOriginalForm($plan);
    } else {
        maxEditNeed(in_array(existingContextField($plan, 'current_route'), [$sourceUrl, $url], true)
            && (int)($binding['hotel_id'] ?? 0) === $hotel && ($binding['post_url'] ?? '') === $sourceUrl
            && ($binding['offer_id'] ?? '') === 'max_' . $hotel && preg_match('/\Ah1_[a-f0-9]{32}\z/D', $binding['alias'] ?? '') === 1,
            'canonical_hotel_source_changed');
    }
    $lockName = ChannelPostRegistryService::reviewedMaxMediaLockName($mid);
    $locked = false;
    $startedWrite = false;
    $base = ['hotel_id'=>$hotel, 'target_url'=>$url, 'target_mid'=>$mid, 'publication_id'=>$id,
        'source_url'=>$sourceUrl, 'source_publication'=>$sourceId, 'db_writes'=>0];
    try {
        if ($apply) {
            $lock = $pdo->prepare('SELECT GET_LOCK(?,0)');
            $lock->execute([$lockName]);
            $locked = (int)$lock->fetchColumn() === 1;
            $lock->closeCursor();
            maxEditNeed($locked, 'same_target_edit_in_progress');
        } else {
            maxEditNeed($pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY') !== false,
                'read_only_snapshot_unavailable');
        }

        maxEditNeed($pdo->beginTransaction(), 'existing_context_transaction_unavailable');
        $pointer = $pdo->prepare('SELECT post_channel_id,external_message_id,current_version_id
            FROM post_publications WHERE id=?' . ($apply ? ' FOR UPDATE' : ''));
        $pointer->execute([$id]);
        $identity = $pointer->fetch(PDO::FETCH_ASSOC);
        $pointer->closeCursor();
        maxEditNeed(is_array($identity) && (int)$identity['post_channel_id'] === MAIN_REGISTRY
            && $identity['external_message_id'] === $mid, 'existing_target_identity_changed');

        $channel = $registry->channel(MAX_PROJECT, 'max', MAX_BOT, MAIN_MAX);
        $target = $registry->publication($id);
        $source = $registry->publication($sourceId);
        maxEditNeed((int)($channel['id'] ?? 0) === MAIN_REGISTRY && ($channel['source_key'] ?? '') === MAX_MAIN_SOURCE
            && ($target['state'] ?? '') === 'sent' && ($target['external_message_id'] ?? '') === $mid
            && ($source['state'] ?? '') === 'sent' && (int)($source['channel']['id'] ?? 0) === HOTEL_REGISTRY
            && ($source['external_message_id'] ?? '') === $sourceMid
            && in_array((int)($source['snapshot']['metadata']['hotel_catalog_id'] ?? 0), [0, $hotel], true),
            'publication_identity_changed');

        $native = maxEditRead($mid, MAIN_MAX);
        $liveSource = maxEditRead($sourceMid, HOTEL_MAX);
        $button = ChannelPostButtonTransport::buttonUrl($target);
        $label = ChannelPostButtonTransport::buttonLabel($target);
        $botUrl = (string)($channel['bot_url'] ?? '');
        maxEditNeed($button !== '' && $label !== '' && $botUrl !== ''
            && ChannelPostIncomingAdapter::containsOnlyButton($native['snapshot'], $button, $label),
            'existing_target_button_changed');
        $fingerprint = ChannelPostIncomingAdapter::contentFingerprint($native['snapshot'], $button, $botUrl);
        $nativeDate = $native['message']['timestamp'] ?? null;
        $legacyPapillon = existingContextLegacyPapillonEquivalent($plan, $target, $native, $fingerprint, $button, $label, $botUrl);
        $legacyMeraki = existingContextLegacyMerakiEquivalent($plan, $target, $native, $fingerprint, $button, $label, $botUrl);
        maxEditNeed(is_int($nativeDate) && $nativeDate > 0 && is_string($target['content_hash'] ?? null)
            && (hash_equals($target['content_hash'], $fingerprint) || $legacyMeraki || $legacyPapillon), 'existing_target_native_snapshot_changed');
        maxEditNeed(existingContextTitle((string)$native['snapshot']['text'], $name)
            && existingContextTitle(mb_substr((string)$liveSource['snapshot']['text'], 0, 330, 'UTF-8'), $name),
            'same_hotel_title_unconfirmed');

        $startPayload = (string)($target['start_payload'] ?? '');
        $current = ChannelPostEntryService::resolve('max', $startPayload, $registry);
        $latest = existingContextLatest($pdo, $id);
        maxEditNeed((int)($current['publication_id'] ?? 0) === $id && (int)($current['version_id'] ?? 0) === (int)$latest['id']
            && (int)$identity['current_version_id'] === (int)$latest['id'], 'existing_context_version_changed');
        $snapshot = json_decode($latest['snapshot_json'], true, 32, JSON_THROW_ON_ERROR);
        maxEditNeed(is_array($snapshot) && is_array($snapshot['metadata'] ?? null)
            && in_array($snapshot['post_url'] ?? '', ['', $url], true), 'existing_context_preimage_changed');
        if ((int)($snapshot['metadata']['hotel_catalog_id'] ?? 0) === $hotel
            && ($target['receipt']['completion_kind'] ?? '') === EXISTING_CONTEXT_COMPLETION) {
            $pdo->rollBack();
            return ['state'=>'already_bound', 'version_id'=>(int)$latest['id']] + $base;
        }

        maxEditNeed((int)$latest['id'] === (int)$plan['target_version']
            && (int)$source['version_id'] === (int)$plan['source_version']
            && (int)($snapshot['metadata']['hotel_catalog_id'] ?? 0) === 0
            && in_array($snapshot['metadata']['logical_id'] ?? '', ['', $nameKey], true),
            'existing_context_preimage_changed');
        existingContextCheckConflicts($pdo, $id, $hotel);
        if ($legacyOriginal) {
            existingContextVerifyLegacySource($pdo, $registry, $plan, $source, $liveSource, $native, $fingerprint);
        }
        $checkpoint = hash('sha256', maxEditJson(['plan'=>$plan, 'app'=>$app, 'target_hash'=>$fingerprint,
            'target_snapshot_sha256'=>hash('sha256', $latest['snapshot_json']),
            'source_snapshot_sha256'=>ChannelPostIncomingAdapter::contentFingerprint($liveSource['snapshot']),
            'target_button_sha256'=>hash('sha256', $button), 'target_published_ms'=>$nativeDate,
            'channel_config_version'=>(int)$channel['config_version']]));
        if (!$apply) {
            $pdo->rollBack();
            return ['state'=>'ready_read_only', 'checkpoint_sha256'=>$checkpoint, 'version_id'=>(int)$latest['id'],
                'legacy_meraki_preimage_verified'=>$legacyMeraki, 'legacy_papillon_preimage_verified'=>$legacyPapillon] + $base;
        }

        existingContextApproval($plan, $approved, $checkpoint);
        maxEditAssertLeaseIdentity($lease, EXISTING_CONTEXT_LEASE);
        maxEditInstalled($app);
        if ($legacyPapillon) {
            $snapshot['markup'] = $native['snapshot']['markup'] ?? [];
            $snapshot['raw_body'] = $native['snapshot']['raw_body'];
        }
        $snapshot['metadata']['hotel_catalog_id'] = $hotel;
        $snapshot['metadata']['logical_id'] = $nameKey;
        $snapshot['post_url'] = $url;
        $receipt = ['completion_kind'=>EXISTING_CONTEXT_COMPLETION, 'prior_version_id'=>(int)$latest['id'],
            'hotel_id'=>$hotel, 'source_publication'=>$sourceId, 'source_version'=>(int)$source['version_id'],
            'native_content_verified'=>true, 'button_verified'=>true, 'provider_writes'=>0, 'write_attempts'=>0];
        if ($legacyOriginal) {
            $receipt['original_form_verified'] = $plan['original_form_url'];
        }
        if ($legacyMeraki || $legacyPapillon) {
            $receipt['legacy_stored_fingerprint'] = $target['content_hash'];
        }
        $startedWrite = true;
        $version = existingContextWrite($pdo, $id, $latest, $fingerprint, $snapshot, $receipt, $checkpoint);
        $resolved = ChannelPostEntryService::resolve('max', $startPayload, $registry);
        $after = $registry->publication($id);
        maxEditNeed((int)($resolved['publication_id'] ?? 0) === $id && (int)($resolved['version_id'] ?? 0) === $version
            && ($resolved['snapshot'] ?? null) === $snapshot
            && ChannelPostButtonTransport::buttonUrl($after) === $button
            && ChannelPostButtonTransport::buttonLabel($after) === $label, 'existing_context_readback_unconfirmed');
        $pdo->commit();
        return ['state'=>'bound', 'version_id'=>$version, 'db_writes'=>1] + $base;
    } catch (Throwable $e) {
        $reason = $e->getMessage();
        return ['state'=>$startedWrite ? 'write_unconfirmed' : 'held',
            'reason'=>preg_match('/\A[a-z_]{1,90}\z/D', $reason) ? $reason : 'existing_context_operation_failed'] + $base;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($locked) {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
            $release->closeCursor();
        }
    }
}

function existingContextBatch(array $args): array
{
    [$script, $mode, $app, $planPath] = array_pad($args, 4, '');
    $legacy = in_array($mode, ['--check-legacy-form','--apply-legacy-form'], true);
    $apply = in_array($mode, ['--apply','--apply-legacy-form'], true);
    maxEditNeed(in_array($mode, ['--check','--apply','--check-legacy-form','--apply-legacy-form'], true) && count($args) === ($apply ? 5 : 4)
        && preg_match('/\A[a-f0-9]{40}\z/D', $app) === 1, 'exact_mode_and_app_required');
    $plan = existingContextJson($planPath);
    $remal = false;
    if ($legacy) {
        $remal = $plan === existingContextJson(__DIR__ . '/legacy-remal-context-20261207.json')
            && existingContextIsExactRemal($plan[0]);
        maxEditNeed($plan === existingContextJson(__DIR__ . '/legacy-original-context-20261207.json') || $remal,
            'legacy_plan_outside_exact_reviewed_scope');
    } else {
        maxEditNeed(array_is_list($plan) && count($plan) === 8 && count(array_unique(array_column($plan,'target_mid'))) === 8
            && count(array_unique(array_column($plan,'hotel_id'))) === 8
            && array_column($plan, 'original_form_url') === [], 'unique_reviewed_batch_required');
    }
    $approved = $apply ? existingContextJson($args[4]) : [];
    if ($apply) {
        maxEditNeed(($approved['state'] ?? '') === 'returned_to_hotel_content'
            && ($approved['application_sha'] ?? '') === $app
            && ($approved['plan_sha256'] ?? '') === hash_file('sha256', $planPath)
            && is_array($approved['rows'] ?? null) && count($approved['rows']) > 0
            && (!$remal || array_keys($approved['rows']) === [496]), 'batch_approval_unavailable');
    }
    $lease = $apply ? maxEditBatchLease(EXISTING_CONTEXT_LEASE, true) : null;
    try {
        maxEditInstalled($app);
        $root = getcwd();
        ob_start();
        try {
            require $root . '/config.php';
            require_once $root . '/services/ChannelPostRuntime.php';
            require_once $root . '/services/ChannelPostEntryService.php';
        } finally {
            ob_end_clean();
        }
        $map = existingContextJson($root . '/resources/max2-common-v2/canonical-map-v1055.json', 3000000);
        $pdo = ConversationDb::connection();
        $registry = new ChannelPostRegistryService($pdo);
        $rows = [];
        foreach ($plan as $row) {
            $permit = $approved['rows'][$row['hotel_id']] ?? null;
            if ($apply && !is_array($permit)) {
                continue;
            }
            $rows[] = $result = existingContextRow($pdo, $registry, $map['bindings_by_post_id'], $row, $app, $permit, $lease);
            if ($result['state'] === 'write_unconfirmed') {
                break;
            }
        }
        return ['state'=>'batch_complete', 'phase'=>$apply ? 'apply' : 'check', 'application_sha'=>$app,
            'plan_sha256'=>hash_file('sha256', $planPath), 'provider_writes'=>0, 'new_posts'=>0, 'rows'=>$rows];
    } finally {
        if (is_resource($lease)) {
            fclose($lease);
        }
    }
}

if (PHP_SAPI === 'cli' && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    try {
        echo maxEditJson(existingContextBatch($argv)), "\n";
    } catch (Throwable $e) {
        $reason = $e->getMessage();
        echo maxEditJson(['state'=>'stopped_or_unconfirmed', 'reason'=>preg_match('/\A[a-z_]{1,90}\z/D', $reason)
            ? $reason : 'existing_context_batch_failed', 'provider_writes'=>0, 'new_posts'=>0]), "\n";
        exit(2);
    }
}

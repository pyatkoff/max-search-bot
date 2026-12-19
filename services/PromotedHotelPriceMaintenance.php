<?php
declare(strict_types=1);

require_once __DIR__.'/PromotedHotelPriceWriter.php';

const PROMOTED_APP = '/var/www/anytoour/data/www/app.anytoour.ru';
const PROMOTED_OPERATIONS = '/var/www/anytoour/data/channel-post-operations';
const PROMOTED_PLAN_MAX_BYTES = 4_000_000;

// Original PRICE window: 53 MAX and 32 Telegram publications. Bind each ID to its
// platform, hotel and URL even when a later registry adds or reorders targets.
const PROMOTED_LEGACY_PUBLICATIONS = [
    20, 23, 3574, 3575, 3600, 3601, 3602, 3604, 3605, 3606, 3607, 3608,
    3609, 3610, 3611, 3612, 3613, 3614, 3615, 3616, 3617, 3618, 3619, 3620,
    3621, 3622, 3623, 3624, 3625, 3626, 3627, 3628, 3629, 3630, 3631, 3632,
    3633, 3634, 3659, 3660, 3661, 3662, 3663, 3664, 3665, 3666, 3667, 3668,
    3669, 3670, 3671, 3673, 3676, 3677, 3678, 3679, 3681, 3683, 3685, 3686,
    3687, 3688, 3689, 3690, 3825, 3827, 3828, 3832, 3833, 3834, 3835, 3836,
    3837, 3838, 3839, 3840, 3841, 3842, 3843, 3844, 3845, 3846, 3862, 3863, 3864,
];
const PROMOTED_LEGACY_BINDINGS_SHA256 = 'ba84e29caaf32782a713716c8259314a9f5f20d75c0a67c3ffe5003755388021';

/** An expanded publisher window grants the exact installed Git blob only. */
function anytourPromotedPricePublicationScope(string $targetBytes, ?string $authorizedTargetBlob): ?array
{
    if ($authorizedTargetBlob !== null) {
        $actualBlob = sha1('blob '.strlen($targetBytes)."\0".$targetBytes);
        if (!hash_equals($actualBlob, $authorizedTargetBlob)) {
            throw new RuntimeException('promoted_target_scope_changed');
        }
        return null;
    }

    $legacy = array_fill_keys(PROMOTED_LEGACY_PUBLICATIONS, true);
    $bindings = [];
    foreach (json_decode($targetBytes, true, 32, JSON_THROW_ON_ERROR) as $row) {
        $id = $row['publication_id'] ?? null;
        if (is_int($id) && isset($legacy[$id])) {
            $bindings[] = [$id, $row['platform'], $row['hotel_id'], $row['url']];
        }
    }
    usort($bindings, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
    $canonical = json_encode($bindings, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (!hash_equals(PROMOTED_LEGACY_BINDINGS_SHA256, hash('sha256', $canonical))) {
        throw new RuntimeException('promoted_legacy_bindings_changed');
    }
    return PROMOTED_LEGACY_PUBLICATIONS;
}

/** Source failures affect a window only if it could otherwise update that hotel's publication. */
function anytourPromotedPriceHolds(string $targetBytes, array $hotelHolds, ?array $allowedPublicationIds,
    ?int $maxPublicationId = null): array
{
    $allowed = $allowedPublicationIds === null ? null : array_fill_keys($allowedPublicationIds, true);
    $writableHotels = $heldTargets = [];
    foreach (json_decode($targetBytes, true, 32, JSON_THROW_ON_ERROR) as $target) {
        $id = $target['publication_id'];
        if (($allowed !== null && !isset($allowed[$id])) || ($maxPublicationId !== null && $id !== $maxPublicationId)) {
            continue;
        }
        if (isset($target['hold'])) {
            $heldTargets[] = $target;
        } else {
            $writableHotels[$target['hotel_id']] = true;
        }
    }
    $sourceHeld = array_values(array_filter($hotelHolds, static fn(array $row): bool =>
        $row['reason'] !== 'all_targets_held' && isset($writableHotels[$row['hotel_id']])));
    return ['source_held'=>$sourceHeld, 'held_targets'=>$heldTargets];
}

/**
 * Called by the native PRICE publisher while it owns the existing journal lock.
 * The callback checks the source receipt, current owner and time left for a write.
 */
function anytourApplyPromotedPricesUnderPriceLock($journalLock, Closure $requireWindow,
    ?string $authorizedTargetBlob = null): array
{
    return anytourMaintainPromotedHotelPrices($journalLock, true, null, $requireWindow, $authorizedTargetBlob);
}

/** Run only the installed, digest-authorized Telegram transfer scope. */
function anytourApplyTransferredHotelPricesUnderPriceLock($journalLock, Closure $requireWindow, string $targetBlob): array
{
    return anytourMaintainPromotedHotelPrices($journalLock, true, null, $requireWindow, $targetBlob, true);
}

/** The original CLI and the native publisher share the same preparation and writer. */
function anytourMaintainPromotedHotelPrices($journalLock, bool $apply, ?int $maxPublicationId,
    ?Closure $requireWindow, ?string $authorizedTargetBlob = null, bool $transferred = false): array
{
    if (PHP_SAPI !== 'cli' || realpath(__DIR__.'/..') !== PROMOTED_APP || !is_resource($journalLock)) {
        throw new RuntimeException('invalid_invocation');
    }
    $path = PROMOTED_OPERATIONS.'/monitor-price-after-collection-v1.jsonl';
    clearstatcache(true, $path);
    $expected = lstat($path);
    $actual = fstat($journalLock);
    if (!is_array($actual) || !is_array($expected) || ($expected['mode'] & 0170000) !== 0100000
        || $actual['dev'] !== $expected['dev'] || $actual['ino'] !== $expected['ino']) {
        throw new RuntimeException('original_price_lock_missing');
    }
    if (!flock($journalLock, ($apply ? LOCK_EX : LOCK_SH) | LOCK_NB)) throw new RuntimeException('shared_editor_busy');
    if ($requireWindow !== null) $requireWindow();
    if ($authorizedTargetBlob !== null && (!$apply || $requireWindow === null)) {
        throw new RuntimeException('promoted_target_window_required');
    }
    $allowedPublicationIds = null;
    if ($transferred && ($authorizedTargetBlob === null || $maxPublicationId !== null)) {
        throw new RuntimeException('promoted_target_window_required');
    }
    $targetBytes = file_get_contents(__DIR__.'/../config/'.($transferred
        ? 'promoted_hotel_price_transfers_204.json' : 'promoted_hotel_price_targets.json'));
    if (!is_string($targetBytes)) throw new RuntimeException('promoted_targets_unavailable');
    if ($apply) {
        $allowedPublicationIds = anytourPromotedPricePublicationScope($targetBytes, $authorizedTargetBlob);
        if ($maxPublicationId !== null && $allowedPublicationIds !== null
            && !in_array($maxPublicationId, $allowedPublicationIds, true)) {
            throw new RuntimeException('promoted_publication_outside_window');
        }
    }
    $journal = PROMOTED_OPERATIONS.'/promoted-hotel-price-revisions-v1';
    if (is_link($journal)) throw new RuntimeException('invalid_journal_path');
    if ($apply && !is_dir($journal) && !mkdir($journal,0700)) throw new RuntimeException('cannot_create_journal');
    if (is_dir($journal) && (realpath($journal) !== $journal || (fileperms($journal) & 0077) !== 0)) {
        throw new RuntimeException('invalid_journal_permissions');
    }

    $feed = PromotedHotelPriceWriter::publicBytes('https://app.anytoour.ru/feed/hotel-posts-all.xml');
    $command = ['/usr/bin/python3',__DIR__.'/../tools/prepare_promoted_hotel_prices.py','-'];
    if ($transferred) $command[] = '--transferred-204';
    $process = proc_open($command,
        [['pipe','r'],['pipe','w'],['file','/dev/null','w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('price_planner_unavailable');
    $sent = fwrite($pipes[0],$feed);
    fclose($pipes[0]);
    $result = stream_get_contents($pipes[1], PROMOTED_PLAN_MAX_BYTES + 1);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || $sent !== strlen($feed) || !is_string($result)
        || strlen($result) > PROMOTED_PLAN_MAX_BYTES) {
        throw new RuntimeException('price_planner_failed');
    }
    $plan = json_decode($result,true,32,JSON_THROW_ON_ERROR);
    $feedHash = hash('sha256',$feed);
    if (!is_array($plan) || ($plan['feed_sha256'] ?? null) !== $feedHash || !is_array($plan['plans'] ?? null)
        || ($plan['targets_sha256'] ?? null) !== hash('sha256', $targetBytes) || !is_array($plan['held'] ?? null)) {
        throw new RuntimeException('price_plan_mismatch');
    }

    ob_start();
    try {
        require_once __DIR__.'/../config.php';
        require_once __DIR__.'/ChannelPostRuntime.php';
        require_once __DIR__.'/../integrations/ChannelPostApiTransport.php';
    } finally {
        ob_end_clean();
    }
    $pdo = ConversationDb::connection();
    $registry = new ChannelPostRegistryService($pdo);
    $writer = new PromotedHotelPriceWriter($pdo,$registry,$journal, null, $requireWindow);
    $holds = anytourPromotedPriceHolds($targetBytes, $plan['held'], $allowedPublicationIds, $maxPublicationId);
    $rows = $writer->run($plan,$feedHash,$apply,$maxPublicationId,$allowedPublicationIds,
        $transferred ? $authorizedTargetBlob : null);
    $last = $rows === [] ? [] : $rows[array_key_last($rows)];
    return $holds + ['feed_sha256'=>$feedHash, 'rows'=>$rows,
        'window_stop'=>($last['result'] ?? null) === 'window_closed_before_write' ? $last['reason'] : null];
}

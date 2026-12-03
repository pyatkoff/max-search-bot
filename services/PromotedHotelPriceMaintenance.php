<?php
declare(strict_types=1);

require_once __DIR__.'/PromotedHotelPriceWriter.php';

const PROMOTED_APP = '/var/www/anytoour/data/www/app.anytoour.ru';
const PROMOTED_OPERATIONS = '/var/www/anytoour/data/channel-post-operations';
const PROMOTED_PLAN_MAX_BYTES = 4_000_000;

/**
 * Called by the native PRICE publisher while it owns the existing journal lock.
 * The callback checks the source receipt, current owner and time left for a write.
 */
function anytourApplyPromotedPricesUnderPriceLock($journalLock, Closure $requireWindow): array
{
    return anytourMaintainPromotedHotelPrices($journalLock, true, null, $requireWindow);
}

/** The original CLI and the native publisher share the same preparation and writer. */
function anytourMaintainPromotedHotelPrices($journalLock, bool $apply, ?int $maxPublicationId, ?Closure $requireWindow): array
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
    $journal = PROMOTED_OPERATIONS.'/promoted-hotel-price-revisions-v1';
    if (is_link($journal)) throw new RuntimeException('invalid_journal_path');
    if ($apply && !is_dir($journal) && !mkdir($journal,0700)) throw new RuntimeException('cannot_create_journal');
    if (is_dir($journal) && (realpath($journal) !== $journal || (fileperms($journal) & 0077) !== 0)) {
        throw new RuntimeException('invalid_journal_permissions');
    }

    $feed = PromotedHotelPriceWriter::publicBytes('https://app.anytoour.ru/feed/hotel-posts-all.xml');
    $process = proc_open(['/usr/bin/python3',__DIR__.'/../tools/prepare_promoted_hotel_prices.py','-'],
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
    if (!is_array($plan) || ($plan['feed_sha256'] ?? null) !== $feedHash || !is_array($plan['plans'] ?? null)) {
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
    $rows = $writer->run($plan,$feedHash,$apply,$maxPublicationId);
    $last = $rows === [] ? [] : $rows[array_key_last($rows)];
    return ['feed_sha256'=>$feedHash, 'source_held'=>$plan['held'], 'rows'=>$rows,
        'window_stop'=>($last['result'] ?? null) === 'window_closed_before_write' ? $last['reason'] : null];
}

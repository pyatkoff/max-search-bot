<?php
declare(strict_types=1);

require_once __DIR__.'/../services/PromotedHotelPriceMaintenance.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$lock = null;
try {
    $mode = $argv[1] ?? '';
    $maxOnly = in_array($mode, ['--inspect-max-publication','--apply-max-publication'], true);
    $maxPublicationId = null;
    if ($maxOnly && isset($argv[2]) && preg_match('/\A[1-9][0-9]{0,9}\z/D', $argv[2]) === 1) {
        $maxPublicationId = (int)$argv[2];
    }
    if (realpath(__DIR__.'/..') !== PROMOTED_APP
        || ($maxOnly && (count($argv) !== 3 || $maxPublicationId === null))
        || (!$maxOnly && (count($argv) !== 2 || !in_array($mode, ['--inspect','--apply'], true)))) {
        throw new RuntimeException('invalid_invocation');
    }
    $apply = $mode === '--apply' || $mode === '--apply-max-publication';
    $path = PROMOTED_OPERATIONS.'/monitor-price-after-collection-v1.jsonl';
    if (!is_file($path) || is_link($path)) throw new RuntimeException('original_price_lock_missing');
    $lock = fopen($path,'rb');
    if (!$lock) throw new RuntimeException('shared_editor_busy');
    $result = anytourMaintainPromotedHotelPrices($lock, $apply, $maxPublicationId, null);
    unset($result['window_stop']);
    echo 'PROMOTED_HOTEL_PRICE_RESULT='.json_encode(['mode'=>$mode]+$result,JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),PHP_EOL;
} catch (Throwable $error) {
    $reason = $error->getMessage();
    echo 'PROMOTED_HOTEL_PRICE_ERROR='.(preg_match('/^[a-z0-9_]{1,100}$/D',$reason) ? $reason : 'runtime_failure'),PHP_EOL;
    exit(1);
} finally {
    if (is_resource($lock)) fclose($lock);
}

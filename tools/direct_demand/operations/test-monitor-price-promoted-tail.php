<?php
declare(strict_types=1);
// Exercise the actual native tail with isolated APP, permit and writer fixtures.
function hook_need(bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}
function hook_runtime(): string { return 'fixture-app'; }
function hook_git(array $args, string $error): string {
    global $pins, $drift;
    return match ($args[0]) {
        'rev-parse' => $args[1] === 'HEAD' ? hook_runtime() : $pins[explode(':', $args[1], 2)[1]],
        'hash-object' => $drift ? 'wrong' : implode("\n", array_map(fn($file) => $pins[$file], array_slice($args, 2))),
        default => throw new RuntimeException($error),
    };
}
function anytourApplyPromotedPricesUnderPriceLock($lock, Closure $check): array {
    global $expectedLock, $writerCalls, $receipt;
    hook_need($lock === $expectedLock, 'wrong_existing_lock');
    $writerCalls++;
    $check();
    return $receipt;
}
$driver = file_get_contents(__DIR__.'/monitor-price-after-collection.php');
$start = strpos($driver, 'function hook_native_promoted(');
$end = strpos($driver, "\n}\n", $start);
hook_need($start !== false && $end !== false, 'missing_native_promoted_tail');
eval(substr($driver, $start, $end - $start + 2));
$pins = [
    'services/PromotedHotelPriceMaintenance.php'=>'0f437c1c0bbff2fb3990be62fd9e094adbc746be',
    'services/PromotedHotelPriceWriter.php'=>'70625a8f83d530b3f4bb84bd411c3f7cbcde93df',
    'tools/prepare_promoted_hotel_prices.py'=>'3a378680889ed1e64bff76272c797b23bdc39cc7',
    'config/promoted_hotel_price_targets.json'=>'472c62f554297a7374d984a11ba3c98d87eef4e8',
];
$root = sys_get_temp_dir().'/promoted-tail-'.bin2hex(random_bytes(8));
$expectedLock = tmpfile();
hook_need(flock($expectedLock, LOCK_EX | LOCK_NB), 'fixture_lock_unavailable');
try {
    foreach ($pins as $file => $pin) {
        $dir = dirname($root.'/'.$file);
        if (!is_dir($dir)) mkdir($dir, 0700, true);
        file_put_contents($root.'/'.$file, '<?php');
    }
    $scenarios = ['updated', 'pin_drift', 'initial_window_closed', 'window_closed_before_write',
        'unknown_after_write', 'provider_verified_public_pending', 'revoked_with_prior_pending',
        'previous_edit_reconciled', 'no_eligible_offers'];
    foreach ($scenarios as $scenario) {
        $out = ['updated_pairs'=>2, 'primary_cycle_completed'=>true];
        $drift = $scenario === 'pin_drift';
        $writerCalls = $windowChecks = 0;
        $receipt = ['feed_sha256'=>str_repeat('a', 64), 'source_held'=>[], 'rows'=>[['result'=>$scenario]],
            'window_stop'=>$scenario === 'window_closed_before_write' ? 'fixture_revoked' : null];
        if ($scenario === 'revoked_with_prior_pending') {
            $receipt['rows'] = [['result'=>'window_closed_before_write','pending_result'=>'provider_verified_public_pending']];
            $receipt['window_stop'] = 'fixture_revoked';
        } elseif ($scenario === 'no_eligible_offers') {
            $receipt['rows'] = [];
            $receipt['source_held'] = [['hotel_id'=>174,'reason'=>'no_eligible_offer']];
        }
        $window = static function () use (&$windowChecks, $scenario): void {
            $windowChecks++;
            hook_need($scenario !== 'initial_window_closed', 'fixture_revoked');
        };
        $error = null;
        try { hook_native_promoted($expectedLock, $root, hook_runtime(), $window, $out); }
        catch (RuntimeException $e) { $error = $e->getMessage(); }
        $expectedError = match ($scenario) {
            'pin_drift'=>'hook_promoted_app_changed', 'initial_window_closed'=>'fixture_revoked',
            'window_closed_before_write'=>'hook_promoted_window_closed',
            'unknown_after_write', 'provider_verified_public_pending', 'revoked_with_prior_pending'=>'hook_promoted_original_readback_required',
            default=>null,
        };
        hook_need($error === $expectedError, 'wrong_tail_result_'.$scenario);
        $called = !in_array($scenario, ['pin_drift','initial_window_closed'], true);
        hook_need($writerCalls === (int)$called && $windowChecks === ($called ? 2 : 1), 'unexpected_writer_or_lease_checks');
        hook_need($out['updated_pairs'] === 2 && $out['primary_cycle_completed'] === true, 'changed_primary_receipt');
        if ($called) hook_need($out['promoted_posts']['rows'] === $receipt['rows'], 'lost_promoted_receipt');
        $expectedStatus = match ($scenario) {
            'pin_drift', 'initial_window_closed'=>'held_before_write',
            'updated'=>'checked_eligible', 'window_closed_before_write'=>'window_closed',
            'previous_edit_reconciled', 'no_eligible_offers'=>'partial',
            default=>'requires_original_receipt',
        };
        hook_need($out['promoted_posts']['status'] === $expectedStatus, 'incorrect_promoted_status_'.$scenario);
        if ($called) {
            hook_need($out['promoted_posts']['reported_posts'] === count($receipt['rows'])
                && $out['promoted_posts']['source_held_hotels'] === count($receipt['source_held']), 'mixed_post_and_hotel_counts');
        }
    }
    $terminal = strpos($driver, "\$out['nightly_cycle_completed']=\$state['nightly_cycle']['state']==='completed'");
    $nativeTail = strpos($driver, "if (\$out['primary_cycle_completed'])");
    $call = strpos($driver, 'hook_native_promoted($lock, $root, $installed, $checkWindow, $out)');
    hook_need($terminal !== false && $terminal < $nativeTail && $nativeTail < $call, 'promoted_before_terminal_primary');
    echo 'PROMOTED_NATIVE_TAIL_OK cases='.count($scenarios)." primary_receipt_preserved\n";
} finally {
    foreach (array_keys($pins) as $file) if (is_file($root.'/'.$file)) unlink($root.'/'.$file);
    foreach (['config','services','tools'] as $dir) if (is_dir($root.'/'.$dir)) rmdir($root.'/'.$dir);
    if (is_dir($root)) rmdir($root);
    fclose($expectedLock);
}

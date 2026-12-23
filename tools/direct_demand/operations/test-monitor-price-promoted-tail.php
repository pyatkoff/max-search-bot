<?php
declare(strict_types=1);
require_once __DIR__.'/telegram-delivery-routes.php';
// Exercise the actual native tail with isolated APP, permit and writer fixtures.
require_once __DIR__.'/monitor-price-hook-contract.php';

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
function anytourApplyPromotedPricesUnderPriceLock($lock, Closure $check, ?string $targetBlob = null): array {
    global $expectedLock, $writerCalls, $receipt, $receivedArgs;
    $receivedArgs = [func_num_args(), $targetBlob];
    hook_need($lock === $expectedLock, 'wrong_existing_lock');
    $writerCalls++;
    $check();
    return $receipt;
}
function anytourApplyTransferredHotelPricesUnderPriceLock($lock, Closure $check, string $targetBlob): array {
    global $expectedLock, $transferCalls, $receipt;
    hook_need($lock === $expectedLock && $targetBlob === '8dbaaf14cc57e928dcca346af3d46d0bdce37e2d', 'wrong_transfer_scope');
    $transferCalls++;
    $check();
    return $receipt;
}
$driver = file_get_contents(__DIR__.'/monitor-price-after-collection.php');
$timing = strpos($driver, 'function hook_measure(');
$readFile = strpos($driver, 'function hook_read(', $timing);
hook_need($timing !== false && $readFile !== false, 'missing_driver_metrics');
eval(substr($driver, $timing, $readFile - $timing));
$start = strpos($driver, 'function hook_native_require_window(');
$tail = strpos($driver, 'function hook_native_promoted(', $start);
$end = strpos($driver, "\n}\n", $tail);
hook_need($start !== false && $end !== false, 'missing_native_promoted_tail');
eval(substr($driver, $start, $end - $start + 2));
$legacyPins = [
    'services/PromotedHotelPriceMaintenance.php'=>'0f437c1c0bbff2fb3990be62fd9e094adbc746be',
    'services/PromotedHotelPriceWriter.php'=>'70625a8f83d530b3f4bb84bd411c3f7cbcde93df',
    'tools/prepare_promoted_hotel_prices.py'=>'3a378680889ed1e64bff76272c797b23bdc39cc7',
    'config/promoted_hotel_price_targets.json'=>'472c62f554297a7374d984a11ba3c98d87eef4e8',
];
$expandedPins = [
    'services/PromotedHotelPriceMaintenance.php'=>'d317d34587c69c0d24b07d2d2478ca61a3c5e37e',
    'services/PromotedHotelPriceWriter.php'=>'96e6d20e777a84b06e64b0e585d94a5e22bf395b',
    'tools/prepare_promoted_hotel_prices.py'=>'15c9e8fd248d46ffe1c84a5bb28d0ef4c2e331ea',
    'config/promoted_hotel_price_targets.json'=>'f8872646c7304d74ebf0fe6bcf4fe5f9698ee093',
];
$pins = $legacyPins;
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
        'previous_edit_reconciled', 'no_eligible_offers', 'registered_holds_only'];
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
        if ($scenario === 'registered_holds_only') {
            $receipt['rows'] = [['result'=>'already_current']];
            $receipt['held_targets'] = [['publication_id'=>4142,'reason'=>'protected_post']];
        }
        $window = static function (?array &$permit = null) use (&$windowChecks, $scenario): void {
            $permit = [];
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
            'updated', 'registered_holds_only'=>'checked_eligible', 'window_closed_before_write'=>'window_closed',
            'previous_edit_reconciled', 'no_eligible_offers'=>'partial',
            default=>'requires_original_receipt',
        };
        hook_need($out['promoted_posts']['status'] === $expectedStatus, 'incorrect_promoted_status_'.$scenario);
        if ($called) {
            if (isset($receipt['held_targets'])) {
                hook_need($out['promoted_posts']['held_targets'] === $receipt['held_targets'], 'registered_holds_lost');
            }
            hook_need($out['promoted_posts']['reported_posts'] === count($receipt['rows'])
                && $out['promoted_posts']['source_held_hotels'] === count($receipt['source_held']), 'mixed_post_and_hotel_counts');
        }
    }
    $transferPath='config/promoted_hotel_price_transfers_204.json';
    $transfer='8dbaaf14cc57e928dcca346af3d46d0bdce37e2d';
    file_put_contents($root.'/'.$transferPath, '[]');
    $transferPins=array_replace($expandedPins, [
        $transferPath=>$transfer,
        'services/PromotedHotelPriceMaintenance.php'=>'95fb94ed756cafde7404f94e0e4e827465344abe',
        'services/PromotedHotelPriceWriter.php'=>'a2459c55163e51d28e1a01ab2c83ce3f4a15c69f',
        'tools/prepare_promoted_hotel_prices.py'=>'b48ef1fa5414b3a3c62bc83f04d1d5aa676327d0',
    ]);
    foreach ([true,false] as $transferGranted) {
        $pins=$transferPins; $transferCalls=$writerCalls=0; $drift=false;
        $output=[]; $receipt=['source_held'=>[],'rows'=>[['result'=>'updated']],'window_stop'=>null];
        $grant = static function (?array &$permit = null) use ($transferGranted,$transfer): void {
            $permit=$transferGranted?['promoted_targets_blob'=>$transfer]:[];
        };
        hook_native_promoted($expectedLock,$root,hook_runtime(),$grant,$output);
        hook_need($transferCalls===(int)$transferGranted&&$writerCalls===(int)!$transferGranted,'transfer_scope_not_isolated');
    }
    unlink($root.'/'.$transferPath);
    $target = $expandedPins['config/promoted_hotel_price_targets.json'];
    // Outcomes are observed at the actual APP call boundary. A legacy APP takes two arguments.
    $scopes = [
        'original'=>[$legacyPins, [], null, [2, null], null],
        'old_window_on_expanded'=>[$expandedPins, [], null, [3, null], null],
        'explicit_expanded'=>[$expandedPins, ['promoted_targets_blob'=>$target], null, [3, $target], null],
        'unknown_grant'=>[$expandedPins, ['promoted_targets_blob'=>str_repeat('0', 40)], null, null, 'hook_promoted_scope_mismatch'],
        'null_grant'=>[$expandedPins, ['promoted_targets_blob'=>null], null, null, 'hook_promoted_scope_mismatch'],
        'expanded_grant_on_legacy'=>[$legacyPins, ['promoted_targets_blob'=>$target], null, null, 'hook_promoted_scope_mismatch'],
        'revoked'=>[$expandedPins, ['promoted_targets_blob'=>$target], [], [3, $target], 'hook_promoted_scope_changed'],
        'added_mid_pass'=>[$expandedPins, [], ['promoted_targets_blob'=>$target], [3, null], 'hook_promoted_scope_changed'],
        'unrecognized_registry'=>[array_replace($expandedPins, ['config/promoted_hotel_price_targets.json'=>str_repeat('a',40)]), [], null, null, 'hook_promoted_app_not_installed'],
        'mixed_code_and_targets'=>[array_replace($expandedPins, ['services/PromotedHotelPriceWriter.php'=>$legacyPins['services/PromotedHotelPriceWriter.php']]), [], null, null, 'hook_promoted_app_not_installed'],
    ];
    foreach ($scopes as $name => [$pins, $initial, $next, $expectedArgs, $expectedError]) {
        $checks = 0;
        $receivedArgs = null;
        $error = null;
        $out = ['primary_cycle_completed'=>true];
        $drift = false;
        $window = static function (?array &$permit = null) use (&$checks, $initial, $next): void {
            $permit = $checks++ === 0 || $next === null ? $initial : $next;
        };
        try { hook_native_promoted($expectedLock, $root, hook_runtime(), $window, $out); }
        catch (RuntimeException $e) { $error = $e->getMessage(); }
        hook_need($error === $expectedError && $receivedArgs === $expectedArgs, 'scope_fixture_failed_'.$name);
        hook_need($out['primary_cycle_completed'] === true, 'primary_receipt_changed_'.$name);
    }
    $binding = ['receipt_sha256'=>str_repeat('a',64), 'workflow_sha'=>str_repeat('b',40),
        'bundle_sha256'=>str_repeat('c',64), 'app_sha'=>str_repeat('d',40), 'handoff_updated_at'=>'2026-12-04T12:00:00Z'];
    $expires = time() + 180;
    $permit = array_diff_key($binding, ['handoff_updated_at'=>true])
        + ['expires_at'=>gmdate('Y-m-d\TH:i:s\Z', $expires), 'purpose'=>'native-top500-price',
            'content_issue_updated_at'=>'2026-12-04T11:59:00Z', 'promoted_targets_blob'=>$target];
    $authority = [
        'main'=>['object'=>['sha'=>$binding['workflow_sha']]],
        'content'=>['updated_at'=>$permit['content_issue_updated_at']],
        'feed'=>['body'=>'{"state":"FEED55_PERMIT_NONE"}'],
        'handoff'=>['user'=>['login'=>'pyatkoff'], 'updated_at'=>$binding['handoff_updated_at'],
            'body'=>"previous text\nPRICE_NATIVE_WINDOW ".json_encode($permit, JSON_THROW_ON_ERROR)],
    ];
    $read = static function (string $key) use (&$authority): array { return $authority[$key]; };
    $validated = null;
    hook_need(hook_native_require_window($binding, $read, $validated) === $expires && $validated === $permit,
        'approved_scope_lost_after_permit_validation');
    $validated = null;
    $authority['handoff']['user']['login'] = 'different-owner';
    try { hook_native_require_window($binding, $read, $validated); throw new LogicException('unauthorized_permit_accepted'); }
    catch (RuntimeException $error) {
        hook_need($validated === null && $error->getMessage() === 'hook_native_permit_changed_stop', 'unvalidated_scope_exposed');
    }
    $terminal = strpos($driver, "\$out['nightly_cycle_completed']=\$state['nightly_cycle']['state']==='completed'");
    $nativeTail = strpos($driver, "if (\$out['primary_cycle_completed'] || \$reservedTime)");
    $call = strpos($driver, 'hook_native_promoted($lock, $root, $installed, $checkWindow, $promotedOut)');
    hook_need($terminal !== false && $terminal < $nativeTail && $nativeTail < $call, 'promoted_before_terminal_primary');
    echo 'PROMOTED_NATIVE_TAIL_OK cases='.(count($scenarios)+count($scopes)+4)." primary_receipt_preserved\n";
} finally {
    foreach (array_keys($pins) as $file) if (is_file($root.'/'.$file)) unlink($root.'/'.$file);
    foreach (['config','services','tools'] as $dir) if (is_dir($root.'/'.$dir)) rmdir($root.'/'.$dir);
    if (is_dir($root)) rmdir($root);
    fclose($expectedLock);
}

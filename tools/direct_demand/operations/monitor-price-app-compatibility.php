<?php
declare(strict_types=1);

/** Use the same trusted verifier as APP pre-install, with no application bootstrap. */
function monitor_price_verify_app_compatibility(string $root, string $head): void
{
    monitor_price_require(preg_match('/\A[a-f0-9]{40}\z/D', $head) === 1, 'hook_runtime_changed');
    $private = PRICE_COMPAT_DIRECTORY;
    // The collector invokes this file. The editor is emitted by that same
    // bundle and runs on stdin, so its __FILE__ is not a filesystem path.
    $package = dirname($private) . '/www/anytoour.ru/data/monitor-price-hook.php';
    $stdinEditor = __FILE__ === 'Standard input code' && defined('APPROVED_UPDATE_TOURVISOR_ID');
    monitor_price_require(__FILE__ === $package || $stdinEditor, 'hook_compatibility_entry_changed');
    $verifier = $private . '/verify.py';
    $publicKey = $private . '/public.pem';
    $evidence = $private . '/evidence/' . $head . '.json';
    foreach ([$verifier, $publicKey, $evidence, $package] as $path) {
        monitor_price_require(realpath($path) === $path && is_file($path), 'hook_compatibility_missing');
    }
    foreach ([$verifier => PRICE_COMPAT_VERIFIER_SHA256, $publicKey => PRICE_COMPAT_KEY_SHA256] as $path => $digest) {
        $observed = hash_file('sha256', $path);
        monitor_price_require(is_string($observed) && hash_equals($digest, $observed), 'hook_compatibility_trust_changed');
    }
    $arguments = [$verifier, 'verify', $evidence, $publicKey, PRICE_COMPAT_FIXTURE_SHA256,
        PRICE_COMPAT_PUBLISHER_SHA, $root, $head, '--installed', '--package-file', $package];
    $lines = [];
    $status = 1;
    exec('/usr/bin/env -i PATH=/usr/bin:/bin LC_ALL=C /usr/bin/python3 -I '
        . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>/dev/null', $lines, $status);
    monitor_price_require($status === 0 && count($lines) === 1, 'hook_publishing_surface_changed');
    $result = json_decode($lines[0], true, 8, JSON_THROW_ON_ERROR);
    monitor_price_require(is_array($result) && ($result['status'] ?? null) === 'compatible'
        && ($result['app_commit'] ?? null) === $head, 'hook_publishing_surface_changed');
}

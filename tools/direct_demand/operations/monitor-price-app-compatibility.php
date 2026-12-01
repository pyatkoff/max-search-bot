<?php
declare(strict_types=1);

/** Use the same trusted verifier as APP pre-install, with no application bootstrap. */
function monitor_price_verify_app_compatibility(string $root, string $head): void
{
    monitor_price_require(preg_match('/\A[a-f0-9]{40}\z/D', $head) === 1, 'hook_runtime_changed');
    $private = PRICE_COMPAT_DIRECTORY;
    // Parent executes a sealed generation. The generated child receives that
    // same filename in its trusted PHP header, independently of current selection.
    $package = __FILE__;
    if ($package === 'Standard input code' && defined('APPROVED_UPDATE_TOURVISOR_ID')) {
        $package = defined('PRICE_COMPAT_PARENT_PACKAGE_FILE') ? PRICE_COMPAT_PARENT_PACKAGE_FILE : '';
    }
    monitor_price_require(is_string($package)
        && dirname($package) === '/var/lib/anytour-price-publisher/releases'
        && preg_match('/\A[a-f0-9]{64}\.php\z/D', basename($package)) === 1, 'hook_compatibility_entry_changed');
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

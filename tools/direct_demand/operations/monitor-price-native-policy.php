<?php
declare(strict_types=1);
/** A revocable owner grant for the baseline roster, bound to one original timer cutoff at runtime. */
function monitor_hook_native_standing_permit(array $handoff, array $feed, array $main, array $binding, int $now): int {
    monitor_price_require(($handoff['user']['login'] ?? null) === 'pyatkoff'
        && ($handoff['user']['id'] ?? null) === 226193297
        && ($main['object']['sha'] ?? null) === $binding['workflow_sha'], 'hook_native_permit_changed_stop');
    $prefix = 'PRICE_NATIVE_POLICY ';
    $line = '';
    foreach (explode("\n", (string) ($handoff['body'] ?? '')) as $candidate) {
        if (str_starts_with($candidate, $prefix)) $line = $candidate;
    }
    monitor_price_require($line !== '' && hash_equals($binding['standing_policy_sha256'], hash('sha256', $line)),
        'hook_native_permit_changed_stop');
    try {
        $policy = json_decode(substr($line, strlen($prefix)), true, 8, JSON_THROW_ON_ERROR);
        $feedState = json_decode((string) ($feed['body'] ?? ''), true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('hook_native_permit_invalid_stop');
    }
    monitor_price_require(is_array($policy) && count($policy) === 3
        && ($policy['state'] ?? null) === 'active' && ($policy['scope'] ?? null) === 'price-1000-and-baseline-85'
        && ($feedState['state'] ?? null) === 'FEED55_PERMIT_NONE', 'hook_native_permit_changed_stop');
    $until = $policy['expires_at'] ?? null;
    $expires = is_string($until) && str_ends_with($until, 'Z')
        ? monitor_hook_preflight_utc_time(substr($until, 0, -1) . '+00:00') : null;
    monitor_price_require($expires !== null, 'hook_native_permit_invalid_stop');
    $expiry = min($expires, $binding['receipt_cutoff']);
    monitor_price_require($now < $expiry, 'hook_native_permit_expired_stop');
    return $expiry;
}

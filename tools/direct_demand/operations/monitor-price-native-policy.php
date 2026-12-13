<?php
declare(strict_types=1);
/** Start a separate writer window using an original, recently completed collection. */
function monitor_hook_standalone_receipt(string $raw, string $expectedSha, int $writerStart): array {
    monitor_price_require(strlen($raw) <= 262144, 'hook_native_receipt_changed');
    try {
        $terminal = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('hook_native_receipt_invalid');
    }
    $finishedAt = monitor_hook_preflight_utc_time($terminal['finished_at'] ?? null);
    monitor_price_require($finishedAt !== null && $finishedAt <= $writerStart, 'hook_native_time_invalid');
    monitor_price_require($writerStart < $finishedAt + 600, 'hook_native_writer_start_elapsed');
    // Validate the immutable source receipt at its completion. Its historical
    // collection deadline does not spend the new writer's time budget.
    $receipt = monitor_hook_native_receipt($raw, $expectedSha, $finishedAt);
    $receipt['collection_deadline'] = $receipt['deadline'];
    $receipt['deadline'] = $writerStart + 1800;
    return $receipt;
}

/** A revocable grant for the baseline roster within the current writer cutoff. */
function monitor_hook_native_standing_permit(array $handoff, array $feed, array $main, array $binding, int $now, ?string &$check = null): int {
    // Name only the first failing predicate. A different policy line alone
    // cannot distinguish revocation from a renewal or a formatting change.
    $check = 'handoff_owner';
    monitor_price_require(($handoff['user']['login'] ?? null) === 'pyatkoff'
        && ($handoff['user']['id'] ?? null) === 226193297, 'hook_native_permit_changed_stop');
    $sha = $main['object']['sha'] ?? null;
    if ($sha !== $binding['workflow_sha']) {
        $check = is_string($sha) && preg_match('/\A[a-f0-9]{40}\z/D', $sha)
            ? 'main_sha_mismatch' : 'main_sha_unavailable';
        throw new RuntimeException('hook_native_permit_changed_stop');
    }
    $prefix = 'PRICE_NATIVE_POLICY ';
    $line = '';
    foreach (explode("\n", (string) ($handoff['body'] ?? '')) as $candidate) {
        if (str_starts_with($candidate, $prefix)) $line = $candidate;
    }
    $check = $line === '' ? 'policy_line_missing' : 'policy_line_mismatch';
    monitor_price_require($line !== '' && hash_equals($binding['standing_policy_sha256'], hash('sha256', $line)),
        'hook_native_permit_changed_stop');
    try {
        $check = 'policy_json';
        $policy = json_decode(substr($line, strlen($prefix)), true, 8, JSON_THROW_ON_ERROR);
        $check = 'feed_json';
        $feedState = json_decode((string) ($feed['body'] ?? ''), true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('hook_native_permit_invalid_stop');
    }
    $check = 'policy_scope_or_state';
    monitor_price_require(is_array($policy) && count($policy) === 3
        && ($policy['state'] ?? null) === 'active' && ($policy['scope'] ?? null) === 'price-1000-and-baseline-85',
        'hook_native_permit_changed_stop');
    $check = 'feed_state';
    monitor_price_require(($feedState['state'] ?? null) === 'FEED55_PERMIT_NONE', 'hook_native_permit_changed_stop');
    $check = 'policy_expiry_format';
    $until = $policy['expires_at'] ?? null;
    $expires = is_string($until) && str_ends_with($until, 'Z')
        ? monitor_hook_preflight_utc_time(substr($until, 0, -1) . '+00:00') : null;
    monitor_price_require($expires !== null, 'hook_native_permit_invalid_stop');
    $expiry = min($expires, $binding['receipt_cutoff']);
    $check = $expiry === $expires ? 'policy_expired' : 'receipt_cutoff';
    monitor_price_require($now < $expiry, 'hook_native_permit_expired_stop');
    $check = null;
    return $expiry;
}

/** The existing standing handoff can opt into the exact reviewed FEED55 subset. */
function monitor_hook_feed55_approved(array $handoff): bool {
    $prefix = 'PRICE_NATIVE_FEED55 ';
    $grants = [];
    foreach (explode("\n", (string) ($handoff['body'] ?? '')) as $line) {
        if (str_starts_with($line, $prefix)) $grants[] = substr($line, strlen($prefix));
    }
    if ($grants === []) return false;
    monitor_price_require(count($grants) === 1 && defined('HOOK_FEED55_SCOPE_SHA256')
        && hash_equals(HOOK_FEED55_SCOPE_SHA256, $grants[0]), 'hook_feed55_scope_changed_stop');
    return true;
}

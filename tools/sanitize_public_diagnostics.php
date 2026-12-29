<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Use the same projection at collection, composition and publication. A real
// coverage defect has counts. A failed or incomplete probe cannot invent them.
function publicManager3Feed(mixed $value): array
{
    if (!is_array($value) || !is_bool($value['ok'] ?? null)) return ['ok'=>false];
    $summary = ['ok'=>$value['ok']];
    foreach (['open','eligible','forecasted','baseline','missing_forecast','pending','covered_pending',
        'active','deferred','excluded','assigned_pending','owner_missing','missing','duplicates','pages'] as $name) {
        $count = $value[$name] ?? null;
        if (!is_int($count) || $count < 0) return ['ok'=>false];
        $summary[$name] = $count;
    }
    // Older reports have neither reconciliation. Publish both complete sets
    // or fail closed, never an apparent zero for unavailable evidence.
    $keys=[];
    foreach (['first','unassigned'] as $prefix) {
        foreach (['total','shown','outside','queued','manual','suspended','unexplained'] as $name) {
            $keys[]=$prefix.'_'.$name;
        }
    }
    foreach ([$keys,
        ['contextual','aged','backlog','pending_backlog','offer_reviews','top_replies','top_bookings','top_urgent',
            'top_tasks','top_offers','top_other','top_old_waits','top_under_day'],
        ['priced_reviews','top_priced_offers','top_requests'],
        ['departure_estimates','fit_matches','fit_partial','fit_mismatches','top_departures','top_fit_checked','top_individual'],
        ['delivery_checks'],
        ['validation_recorded','validation_observations','validation_matched','validation_sales'],
        ['retro_closed','retro_matched','retro_sales','retro_signals','retro_signal_sales'],
        ['recent14_open','recent14_eligible','recent14_forecasted','recent14_individual',
            'recent14_behavioural','recent14_general','recent14_missing','recent14_valued',
            'recent14_departures','recent14_compared','recent14_customers','recent14_customer_individual',
            'recent14_answered','recent14_answered_individual','recent14_pending','recent14_pending_individual',
            'unknown_activity_clock'],
        ['recent14_general_no_input','recent14_general_clock','recent14_general_blocked',
            'recent14_general_receipt','recent14_general_profile','recent14_general_other'],
        ['recent14_history_only'],
    ] as $group) {
        if (!array_intersect_key($value,array_flip($group))) continue;
        foreach ($group as $key) {
            $count=$value[$key] ?? null;
            if (!is_int($count) || $count<0) return ['ok'=>false];
            $summary[$key]=$count;
        }
    }
    return $summary;
}

/**
 * Remove customer/operator identifiers and per-conversation evidence before a
 * diagnostic document is committed to the public diagnostics branch.
 * Detailed snapshots stay ephemeral inside the workflow that validates them.
 */
function publicDiagnosticSensitiveKey(string $key): bool
{
    $key = strtolower(trim($key));
    if ($key === '') return false;
    if (preg_match('/(^|_)(conversation|manager|actor|customer|chat|user|source)_ids?$/', $key)) return true;
    return in_array($key, [
        'text','message','payload','message_tail','recent_messages',
        'flagged_sessions','recent_events',
        'login','display_name','phone','email','username','external_chat_id',
        'external_user_id','recent_manager_priority_events','recent_manager_push_events',
        'manager_ai_feedback_private','draft_id','proposed_text','current_sent_text',
        'ai_invocation_metadata_private',
        'sent_text_sha256','context_revision','instruction_revision','proposal_json',
    ], true);
}

function publicDiagnosticSensitiveCollectionKey(string $key): bool
{
    return in_array(strtolower(trim($key)), [
        'sessions','messages','requests','events','working_managers',
        'manager_visibility','manager_usage','website_attribution',
    ], true);
}

function sanitizePublicDiagnosticValue($value)
{
    if (!is_array($value)) return $value;
    $out = [];
    foreach ($value as $key => $item) {
        if (is_string($key) && publicDiagnosticSensitiveKey($key)) continue;
        if (is_string($key) && is_array($item) && publicDiagnosticSensitiveCollectionKey($key)) continue;
        $out[$key] = is_string($key) && strtolower(trim($key)) === 'manager3_feed'
            ? publicManager3Feed($item) : sanitizePublicDiagnosticValue($item);
    }
    return $out;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;

try {
    $path = (string)($argv[1] ?? '');
    if ($path === '' || !is_file($path) || !is_readable($path)) throw new RuntimeException('diagnostic_input_missing');
    $decoded = json_decode((string)file_get_contents($path), true);
    if (!is_array($decoded)) throw new RuntimeException('diagnostic_input_invalid_json');
    $sanitized = sanitizePublicDiagnosticValue($decoded);
    $sanitized['public_redacted'] = true;
    $json = json_encode($sanitized, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) throw new RuntimeException('public_diagnostic_json_encode_failed');
    echo $json . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, json_encode(['ok'=>false,'error'=>$e->getMessage()], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) . "\n");
    exit(1);
}

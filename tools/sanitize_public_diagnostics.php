<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Use the same projection at collection, composition and publication. A real
// coverage defect has counts. A failed or incomplete probe cannot invent them.
function publicManager3Feed(mixed $value): array
{
    if (!is_array($value) || !is_bool($value['ok'] ?? null)) return ['ok'=>false];
    if (!array_key_exists('checks',$value)) return publicManager3Inventory($value);
    if (!is_array($value['checks'])) return ['ok'=>false];
    $checks=[];
    $extra=[];
    $groups=publicManager3OutcomeGroups($value);
    // Earlier snapshots did not measure dialogue recording.
    if (!array_key_exists('observations',$value['checks'])) {
        $value=array_diff_key($value,array_flip($groups['observations']));
        unset($groups['observations']);
    }
    foreach (['inventory'=>[]]+$groups as $probe=>$keys) {
        $check=$value['checks'][$probe] ?? null;
        if (!is_array($check) || !array_is_list($check) || count($check)!==2
            || !in_array($check[0],['complete','invalid','database','changed','type','json','limit','access','unavailable'],true)
            || !is_int($check[1]) || $check[1]<0 || $check[1]>60000) return ['ok'=>false];
        $checks[$probe]=$check;
        if ($probe==='inventory') continue;
        $group=array_intersect_key($value,array_flip($keys));
        $value=array_diff_key($value,$group);
        if ($check[0]!=='complete') continue;
        if (count($group)!==count($keys)
            || array_filter($group,static fn($n)=>!is_int($n) || $n<0)
            || ($probe==='crm' && !publicManager3ComparisonValid($group))
            || ($probe==='observations' && !publicManager3ObservationsValid($group))
            || ($probe==='dialogue' && !publicManager3DialogueValid($group))) {
            $checks[$probe][0]='invalid';
            continue;
        }
        $extra+=$group;
    }
    // Unknown or incomplete inventory never becomes zero. Outcomes remain
    // separately readable even when the all-conversation scan timed out.
    $core=['ok'=>false];
    if ($checks['inventory'][0]==='complete') {
        $core=publicManager3Inventory($value);
        if (!isset($core['open'])) $checks['inventory'][0]='invalid';
    }
    return $core+['checks'=>$checks]+$extra;
}

function publicManager3OutcomeGroups(array $input=[]): array
{
    // Older reports have no provisional outcomes. Once a field is present,
    // require all four counters from the same observation probe.
    $ledger=['observations_closed','observations_closed_sales','observations_pending','observations_pending_sales'];
    if (!array_intersect_key($input,array_flip($ledger))) $ledger=[];
    $scores=static fn(string $p)=>[$p.'_quality_ready',$p.'_brier_ppm',$p.'_proxy_ready',$p.'_proxy_error_bps'];
    $measured=$scores('observations');
    $trip=['crm_trip_pending','crm_trip_pending_sales','crm_trip_matched','crm_trip_sales','crm_trip_priced',...$scores('crm_trip')];
    if (!array_intersect_key($input,array_flip($trip))) $trip=[];
    if (!array_intersect_key($input,array_flip($measured))) $measured=[];
    return [
        'collect'=>['validation_recorded','validation_observations','validation_matched','validation_sales'],
        'retrospective'=>['retro_closed','retro_matched','retro_sales','retro_signals','retro_signal_sales'],
        'crm'=>['crm_total','crm_total_sales','crm_closed','crm_sales','crm_priced_sales',
            'crm_bound','crm_bound_sales','crm_forecasted','crm_matched','crm_matched_sales',
            'crm_amount_pairs','crm_limited','crm_quality_ready','crm_brier_ppm','crm_proxy_ready','crm_proxy_error_bps',...$trip],
        'dialogue'=>publicManager3DialogueCounters($input),
        'observations'=>['observations_total','observations_individual','observations_matched',
            'observations_sales','observations_priced','observations_compared',
            'observations_compared_matched','observations_compared_sales',...$ledger,...$measured],
    ];
}

function publicManager3ScoresValid(array $a,string $p): bool
{
    $losses=$a[$p.'_matched']-$a[$p.'_sales'];
    $quality=$losses>=10 && $a[$p.'_sales']>=10;
    $money=$losses>=10 && $a[$p.'_priced']>=10;
    return $losses>=0 && $a[$p.'_priced']<=$a[$p.'_sales']
        && $a[$p.'_quality_ready']===(int)$quality && $a[$p.'_brier_ppm']<=($quality ? 1000000 : 0)
        && $a[$p.'_proxy_ready']===(int)$money && $a[$p.'_proxy_error_bps']<=($money ? 10000 : 0);
}

function publicManager3ObservationsValid(array $a): bool
{
    if (isset($a['observations_quality_ready'])
        && (!isset($a['observations_closed']) || !publicManager3ScoresValid($a,'observations'))) return false;
    if (isset($a['observations_closed'])) {
        $pending=$a['observations_pending'];
        $wins=$a['observations_pending_sales'];
        $closed=$a['observations_closed'];
        $sales=$a['observations_closed_sales'];
        if ($closed>$a['observations_total'] || $sales>$closed || $wins>$pending
            || $wins+$a['observations_sales']>$sales
            || $pending-$wins+$a['observations_matched']-$a['observations_sales']>$closed-$sales) return false;
    }
    return $a['observations_individual']<=$a['observations_total']
        && $a['observations_matched']<=$a['observations_total']
        && $a['observations_sales']<=$a['observations_matched']
        && $a['observations_priced']<=$a['observations_sales']
        && $a['observations_compared']<=$a['observations_individual']
        && $a['observations_compared_matched']<=min($a['observations_compared'],$a['observations_matched'])
        && $a['observations_compared_sales']<=min($a['observations_compared_matched'],$a['observations_sales']);
}

/** Unversioned reports use a single strict projection. Preserve field order. */
function publicManager3Inventory(array $value): array
{
    $groups=publicManager3OutcomeGroups($value);
    $offerGaps=['offers_gap_history_window','offers_gap_scope','offers_gap_receipt','offers_gap_clock',
        'offers_gap_delivery','offers_gap_cards','offers_gap_request_context','offers_gap_reply_context',
        'offers_gap_form','offers_gap_other'];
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
        ['sales_total','sales_top50','sales_after50','sales_above_floor','sales_unlisted','sales_unlisted_handoff',
            'sales_outside_booking','sales_outside_soon','sales_order_errors'],
        $groups['collect'],$groups['retrospective'],
        ['recent14_open','recent14_eligible','recent14_forecasted','recent14_individual',
            'recent14_behavioural','recent14_general','recent14_missing','recent14_valued',
            'recent14_departures','recent14_compared','recent14_customers','recent14_customer_individual',
            'recent14_answered','recent14_answered_individual','recent14_pending','recent14_pending_individual',
            'unknown_activity_clock'],
        ['recent14_general_no_input','recent14_general_clock','recent14_general_blocked',
            'recent14_general_receipt','recent14_general_profile','recent14_general_other'],
        ['recent14_history_only'],
        ['all_individual','all_general','all_behavioural','all_history_only',
            'all_general_no_input','all_general_clock','all_general_blocked',
            'all_general_receipt','all_general_profile','all_general_other'],
        ['offers_total','offers_compared','offers_no_options','offers_no_request','offers_changed',
            'offers_expired','offers_unverified','offer_scan_failed','recent14_offers_detected','top_offers_detected',
            'offers_prior_only','recent14_prior_only','offers_date_changed'],
        ['index_rows','index_forecasted','index_live','index_skipped','index_missed'],
        ['archive_sends','archive_bound','archive_requests','archive_partial','archive_options','archive_cards','archive_links','archive_pages'],
        $groups['crm'],$groups['dialogue'],$groups['observations'],$offerGaps,
    ] as $group) {
        if (!array_intersect_key($value,array_flip($group))) continue;
        foreach ($group as $key) {
            $count=$value[$key] ?? null;
            if (!is_int($count) || $count<0) return ['ok'=>false];
            $summary[$key]=$count;
        }
    }
    if (isset($summary['sales_total'])) {
        $total=$summary['sales_total'];
        if ($total>$summary['active'] || $summary['sales_top50']>50
            || $total!==$summary['sales_top50']+$summary['sales_after50']
            || $summary['sales_above_floor']>$summary['sales_after50']
            || $summary['sales_unlisted_handoff']>$summary['sales_unlisted']
            || $summary['sales_unlisted']+$total>$summary['open']
            || $summary['sales_outside_booking']+$summary['sales_outside_soon']>$summary['sales_unlisted']+$summary['sales_after50']
            || ($summary['ok'] && ($summary['sales_order_errors'] || $summary['sales_above_floor']
                || $summary['sales_top50']!==min(50,$total)))) return ['ok'=>false];
    }
    if (isset($summary['archive_sends']) && ($summary['archive_bound']>$summary['archive_sends']
        || $summary['archive_requests']+$summary['archive_partial']>$summary['archive_bound']
        || $summary['archive_options']>$summary['archive_sends']
        || $summary['archive_cards']+$summary['archive_links']>$summary['archive_sends']
        || $summary['archive_pages']>$summary['archive_links'])) return ['ok'=>false];
    if (isset($summary['all_individual'])) {
        $reasons=0;
        foreach (['no_input','clock','blocked','receipt','profile','other'] as $name) {
            $reasons+=$summary['all_general_'.$name];
        }
        if ($summary['all_individual']+$summary['all_general']!==$summary['forecasted']
            || $summary['all_general']!==$reasons || $summary['all_history_only']>$summary['all_behavioural']
            || $summary['all_behavioural']>$summary['all_individual']) return ['ok'=>false];
    }
    if (isset($summary['offers_gap_other']) && array_sum(array_intersect_key($summary,array_flip($offerGaps)))
        !==($summary['offers_unverified'] ?? null)) return ['ok'=>false];
    if (isset($summary['offers_total'])) {
        $sum=0;
        foreach (['compared','no_options','no_request','changed','expired','unverified'] as $name) {
            $sum+=$summary['offers_'.$name];
        }
        if ($sum!==$summary['offers_total'] || $sum+$summary['offer_scan_failed']>$summary['forecasted']
            || $summary['recent14_offers_detected']>$sum || $summary['top_offers_detected']>min(10,$sum)
            || !isset($summary['fit_matches'],$summary['recent14_compared'])
            || $summary['offers_compared']!==$summary['fit_matches']+$summary['fit_partial']+$summary['fit_mismatches']
            || $summary['top_fit_checked']>$summary['top_offers_detected']
            || $summary['offers_date_changed']>$summary['offers_changed']
            || $summary['offers_prior_only']+$summary['offers_compared']>$sum
            || $summary['recent14_prior_only']>$summary['offers_prior_only']
            || $summary['recent14_prior_only']+$summary['recent14_compared']>$summary['recent14_offers_detected']
            || $summary['recent14_compared']>min($summary['recent14_offers_detected'],$summary['offers_compared'])) return ['ok'=>false];
    }
    if (isset($summary['observations_total']) && !publicManager3ObservationsValid($summary)) return ['ok'=>false];
    if (isset($summary['crm_total']) && !publicManager3ComparisonValid($summary)) return ['ok'=>false];
    if (isset($summary['dialogue_closed']) && !publicManager3DialogueValid($summary)) return ['ok'=>false];
    return $summary;
}

/** Separate from the trip audit. A dialogue may contain more than one trip. */
function publicManager3DialogueCounters(array $input=[]): array
{
    $keys=[];
    foreach (['closed','dated','v3','v3_strong','replay','replay_strong',
        'v3_missing','v3_invalid','v3_late','v3_expired',
        'replay_no_input','replay_clock','replay_late','replay_unverified'] as $name) {
        $keys[]='dialogue_'.$name;
        $keys[]='dialogue_'.$name.'_sales';
    }
    $reasons=[];
    foreach (['before_records','no_prior','prior_unverified','prior_confirmed'] as $name) {
        $reasons[]='dialogue_'.$name;
        $reasons[]='dialogue_'.$name.'_sales';
    }
    return array_intersect_key($input,array_flip($reasons)) ? [...$keys,...$reasons] : $keys;
}

function publicManager3DialogueValid(array $a): bool
{
    // Both independent checks must account for each eligible result exactly
    // once, including unknowns. A missing prediction cannot count as a loss.
    $wins=$losses=[];
    foreach (publicManager3DialogueCounters($a) as $key) {
        if (str_ends_with($key,'_sales')) continue;
        $n=$a[$key];
        $sold=$a[$key.'_sales'];
        if ($n>100 || $sold>$n) return false;
        $name=substr($key,9);
        $wins[$name]=$sold;
        $losses[$name]=$n-$sold;
    }
    foreach ([$wins,$losses] as $set) {
        if (isset($set['before_records']) && $set['dated']!==$set['before_records']+$set['no_prior']
            +$set['prior_unverified']+$set['prior_confirmed']) return false;
        if ($set['dated']>$set['closed'] || $set['v3_strong']>$set['v3']
            || $set['replay_strong']>$set['replay']
            || $set['dated']!==$set['v3']+$set['v3_missing']+$set['v3_invalid']+$set['v3_late']+$set['v3_expired']
            || $set['dated']!==$set['replay']+$set['replay_no_input']+$set['replay_clock']
                +$set['replay_late']+$set['replay_unverified']) return false;
    }
    return true;
}

/** Anonymous counts only. No small-sample scores, transaction amounts or private keys. */
function publicManager3ComparisonValid(array $a): bool
{
    if (isset($a['crm_trip_matched'])) {
        $wins=$a['crm_trip_sales']+$a['crm_trip_pending_sales'];
        $losses=$a['crm_trip_matched']+$a['crm_trip_pending']-$wins;
        if (!publicManager3ScoresValid($a,'crm_trip') || $a['crm_trip_pending_sales']>$a['crm_trip_pending']
            || $wins>$a['crm_bound_sales'] || $losses>$a['crm_bound']-$a['crm_bound_sales']
            || $a['crm_trip_priced']>$a['crm_priced_sales']) return false;
    }
    $losses=$a['crm_matched']-$a['crm_matched_sales'];
    $priced=$a['crm_amount_pairs']-$losses;
    $quality=$losses>=10 && $a['crm_matched_sales']>=10;
    $money=$losses>=10 && $priced>=10;
    return $a['crm_closed']===min(100,$a['crm_total'])
        && $a['crm_limited']===(int)($a['crm_total']>100)
        && $a['crm_total_sales']<=$a['crm_total'] && $a['crm_sales']<=$a['crm_total_sales']
        && $a['crm_sales']<=$a['crm_closed'] && $a['crm_priced_sales']<=$a['crm_sales']
        && $a['crm_bound']<=$a['crm_closed'] && $a['crm_bound_sales']<=min($a['crm_sales'],$a['crm_bound'])
        && $a['crm_forecasted']<=$a['crm_bound'] && $a['crm_matched']<=$a['crm_forecasted']
        && $a['crm_matched_sales']<=$a['crm_bound_sales'] && $losses>=0
        && $priced>=0 && $priced<=min($a['crm_priced_sales'],$a['crm_matched_sales'])
        && $a['crm_quality_ready']===(int)$quality && $a['crm_brier_ppm']<=($quality ? 1000000 : 0)
        && $a['crm_proxy_ready']===(int)$money && $a['crm_proxy_error_bps']<=($money ? 10000 : 0);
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

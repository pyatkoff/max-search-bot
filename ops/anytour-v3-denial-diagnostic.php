<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '0');

$stage = 'bootstrap';
try {
    if (PHP_SAPI !== 'cli' || $argc !== 1) throw new RuntimeException('check');
    $root = '/var/www/anytoour/data/www/app.anytoour.ru';
    ob_start();
    try { require_once $root.'/config.php'; } finally { ob_end_clean(); }
    require_once $root.'/services/ConversationDb.php';
    require_once $root.'/services/ProjectAccessService.php';
    require_once $root.'/services/AnyTourArchiveBenchmarkCheckpoint.php';
    require_once $root.'/services/VirtualReplySourceReader.php';
    require_once $root.'/services/VirtualReplySampling.php';
    if (ProjectConfig::projectId() !== 'anytour') throw new RuntimeException('check');
    ProjectAccessService::initializeReadOnly();
    $pdo = ConversationDb::connection();
    $reader = new VirtualReplySourceReader($pdo);
    $sampling = new VirtualReplySampling($pdo,static fn(): int => time());
    if (!$sampling->available()) throw new RuntimeException('check');

    $stage = 'checkpoint';
    $dir = dirname($root,2).'/private/anytour-archive-benchmark-v3';
    if (!ManagerQwenShadowLedger::privateDirectory($dir) ||
        !ManagerQwenShadowLedger::privateFile($dir.'/split.key') ||
        ManagerQwenShadowLedger::present($dir.'/state.pending.json')) throw new RuntimeException('check');
    $key = file_get_contents($dir.'/split.key');
    $state = ManagerQwenShadowLedger::read($dir.'/state.json',65536);
    if (!is_string($key) || strlen($key) !== 32
        || !hash_equals(AnyTourArchiveBenchmarkCheckpoint::contract($key),$state['contract'] ?? '')
        || !is_int($state['last_scanned_id'] ?? null) || ($state['legacy_after'] ?? null) !== 0
        || !is_array($state['cases'] ?? null) || count($state['cases']) !== 16) throw new RuntimeException('check');
    $edge = $state['last_scanned_id'];
    $stateSignature = hash_file('sha256',$dir.'/state.json');
    if (!is_string($stateSignature)) throw new RuntimeException('check');

    $stage = 'window';
    $ids = [];
    $rank = 0;
    $after = 0;
    $windowStart = null;
    do {
        $page = $reader->scan('telegram_archive',$after,600);
        foreach ($page['source_ids'] as $id) {
            if ($id > $edge) break 2;
            if ($id <= $after) throw new RuntimeException('check');
            $after = $id;
            $rank++;
            if ($rank === 5888) $windowStart = $id;
            if ($rank > 5888) $ids[] = $id;
            if ($rank > 11951) throw new RuntimeException('check');
        }
    } while ($after < $edge && $page['has_more']);
    if ($after !== $edge || $rank !== 11951 || count($ids) !== 6063 || $windowStart === null) throw new RuntimeException('check');

    $stage = 'diagnosis';
    $pdoQuery = $pdo->prepare('SELECT a.group_key,g.cohort FROM virtual_reply_sampling_aliases a'
        .' LEFT JOIN virtual_reply_sampling_groups g ON g.group_key=a.group_key AND g.project_key=a.project_key'
        .' WHERE a.project_key=? AND a.identity_key=?');
    $seen = array_fill_keys(array_column($state['cases'],'peer'),true);
    $samplingReasons = array_fill_keys(['alias_missing','group_missing','reserved','legacy','other_cohort',
        'development_gate_denied','identity_unresolved'],0);
    $pair = [];
    $other = [];
    $caseData = $state['cases'];
    $cursor = $windowStart;
    $total = 0;
    $accepted = 0;
    $taxonomy = array_fill_keys(AnyTourArchiveBenchmarkPilot::CATEGORIES,0);
    $read = static function(int $id) use ($reader,$sampling,$key,$pdoQuery,$seen,&$samplingReasons): array {
        $denied = null;
        $countable = false;
        $ineligible = null;
        $value = $reader->archiveBenchmarkPair($id,static function(string $peer) use (
            $sampling,$key,$pdoQuery,$seen,&$denied,&$countable
        ): bool {
            if (!AnyTourArchiveBenchmarkPilot::evalPeer($peer,$key)) return false;
            if ($sampling->allowsArchiveDevelopmentReplay($peer)) return true;
            if (isset($seen[$peer])) return false;
            $countable = true;
            $pdoQuery->execute(['anytour',$peer]);
            $row = $pdoQuery->fetch(PDO::FETCH_ASSOC);
            $pdoQuery->closeCursor();
            $denied = $row === false ? 'alias_missing' : match($row['cohort'] ?? null) {
                null=>'group_missing','reserved'=>'reserved','legacy'=>'legacy',
                'development'=>'development_gate_denied',default=>'other_cohort',
            };
            return false;
        },$ineligible);
        if ($countable && ($value['benchmark_pair_reason'] ?? null) === 'no_pair_sampling_permission') {
            $samplingReasons[$denied ?? 'identity_unresolved']++;
        }
        return $value ?? ['benchmark_ineligible_reason'=>$ineligible];
    };
    for ($tick = 0; $tick < 30 && $cursor < $edge; $tick++) {
        $result = AnyTourArchiveBenchmarkPilot::collect(
            static function(int $after,int $limit) use ($ids,$edge): array {
                $window = array_slice(array_values(array_filter($ids,static fn(int $id): bool => $id > $after)),0,$limit);
                $last = $window ? end($window) : $after;
                return ['source_ids'=>$window,'last_id'=>$last,'has_more'=>$last < $edge];
            },$read,$key,40,$cursor,$caseData
        );
        $summary = $result['summary'];
        $total += $summary['scanned'];
        $accepted += $summary['accepted'];
        foreach ($summary['categories'] as $category=>$count) $taxonomy[$category] += $count;
        foreach ($summary['rejected'] as $reason=>$count) $other[$reason] = ($other[$reason] ?? 0)+$count;
        foreach ($summary['rejection_details'] as $reason=>$count) if (str_starts_with($reason,'no_pair_')) {
            $pair[$reason] = ($pair[$reason] ?? 0)+$count;
        }
        if ($result['after'] <= $cursor) break;
        $cursor = $result['after'];
        $caseData = $result['cases'];
    }
    $stage = 'summary';
    if ($cursor !== $edge || $total !== 6063 || $stateSignature !== hash_file('sha256',$dir.'/state.json')
        || array_sum($samplingReasons) !== ($pair['no_pair_sampling_permission'] ?? 0)) throw new RuntimeException('check');
    echo ManagerQwenShadowLedger::json([
        'scanned'=>$total,'accepted'=>$accepted,
        'categories'=>$taxonomy,'rejected'=>$other,'no_pair_reasons'=>$pair,
        'sampling_reasons'=>$samplingReasons,
    ])."\n";
} catch (Throwable $ignored) {
    fwrite(STDERR,"v3_diagnostic_failed stage=$stage\n");
    exit(1);
}

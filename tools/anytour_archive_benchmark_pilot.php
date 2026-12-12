<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$inspect = $argc === 2 && $argv[1] === '--status';
$resume = ($argv[1] ?? null) === '--resume';
if ($resume && ($argc > 3 || ($argc === 3 && !preg_match('/\A(?:20|25|30|35|40|45|50)\z/D', $argv[2])))) {
    fwrite(STDERR, "Usage: php tools/anytour_archive_benchmark_pilot.php --resume [20|25|30|35|40|45|50]\n");
    exit(2);
}
if (!$inspect && !$resume && ($argc > 3 || ($argc >= 2 && preg_match('/\A(?:20|25|30|35|40|45|50)\z/D', $argv[1]) !== 1)
    || ($argc === 3 && (filter_var($argv[2], FILTER_VALIDATE_INT) === false || (int)$argv[2] < 0)))) {
    fwrite(STDERR, "Usage: php tools/anytour_archive_benchmark_pilot.php [20|25|30|35|40|45|50] [after_row] or --status or --resume\n");
    exit(2);
}

require_once dirname(__DIR__) . '/services/AnyTourArchiveBenchmarkCheckpoint.php';
require_once dirname(__DIR__) . '/services/VirtualReplySourceReader.php';
require_once dirname(__DIR__) . '/services/VirtualReplySampling.php';


/** Classify the previous local write without returning a filename or archive text. */
function archiveBenchmarkOutputState(string $directory): string
{
    if (@lstat($directory) === false) {
        return is_dir(dirname($directory)) && is_readable(dirname($directory)) ? 'absent' : 'unknown';
    }
    if (!ManagerQwenShadowLedger::privateDirectory($directory)) return 'unknown';
    $files = @scandir($directory);
    if ($files === false) return 'unknown';
    $found = false;
    foreach ($files as $name) {
        if (in_array($name, ['state.json', 'state.pending.json'], true)) {
            if (!ManagerQwenShadowLedger::privateFile($directory . '/' . $name)) return 'unknown';
            $found = true;
            continue;
        }
        if (!str_starts_with($name, 'pilot-')) continue;
        if (preg_match('/\Apilot-[0-9]{8}-[0-9]{6}-[a-f0-9]{12}\.jsonl\z/D', $name) !== 1
            || !ManagerQwenShadowLedger::privateFile($directory . '/' . $name)) return 'unknown';
        $found = true;
    }
    return $found ? 'published' : 'empty';
}

$root = dirname(__DIR__);
$legacyPrivate = dirname($root, 2) . '/private/anytour-archive-benchmark';
$private = $legacyPrivate . '-v3';
$stage = 'output_guard';
try {
    umask(0077);
    if ($inspect) {
        echo 'ARCHIVE_BENCHMARK_STATE ' . archiveBenchmarkOutputState($private) . "\n";
        exit;
    }
    $output = archiveBenchmarkOutputState($private);
    if ($output === 'unknown' || ($resume && $output !== 'published') || (!$resume && $output === 'published')) {
        throw new RuntimeException('benchmark_output_guard');
    }
    $stage = 'app_configuration';
    require_once $root . '/config.php';
    require_once $root . '/services/ProjectAccessService.php';
    $stage = 'app_project';
    if (ProjectConfig::projectId() !== 'anytour') throw new RuntimeException('benchmark_project_invalid');
    $stage = 'app_access';
    ProjectAccessService::initializeReadOnly();
    $stage = 'database_scope';
    $pdo = ConversationDb::connection();
    $reader = new VirtualReplySourceReader($pdo);
    $sampling = new VirtualReplySampling($pdo, static fn(): int => time());
    if (!$sampling->available()) throw new RuntimeException('benchmark_scope_unavailable');

    $stage = 'private_directory';
    if (!ManagerQwenShadowLedger::privateDirectory($private) && !@mkdir($private, 0700)) {
        throw new RuntimeException('benchmark_private_directory_unavailable');
    }
    if (!ManagerQwenShadowLedger::privateDirectory($private)) throw new RuntimeException('benchmark_public_directory');
    $stage = 'private_lock';
    $lockPath = $private . '/pilot.lock';
    $lock = @fopen($lockPath, 'c');
    if ($lock === false || !ManagerQwenShadowLedger::privateFile($lockPath) || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('benchmark_pilot_busy');
    }
    $stage = 'output_guard';
    $output = archiveBenchmarkOutputState($private);
    if ($output !== ($resume ? 'published' : 'empty')) throw new RuntimeException('benchmark_output_guard');
    $stage = 'split_key';
    $keyPath = $private . '/split.key';
    if (@lstat($keyPath) === false) {
        if ($resume) throw new RuntimeException('benchmark_key_write');
        $previousPrivate = ManagerQwenShadowLedger::present($legacyPrivate . '-v2')
            ? $legacyPrivate . '-v2'
            : $legacyPrivate;
        $legacyKey = $previousPrivate . '/split.key';
        $seed = random_bytes(32);
        if (ManagerQwenShadowLedger::present($legacyKey)) {
            if (!ManagerQwenShadowLedger::privateDirectory($previousPrivate)
                || !ManagerQwenShadowLedger::privateFile($legacyKey)) {
                throw new RuntimeException('benchmark_key_mode');
            }
            $seed = file_get_contents($legacyKey, false, null, 0, 33);
        }
        if (!is_string($seed) || strlen($seed) !== 32 || file_put_contents($keyPath, $seed, LOCK_EX) !== 32) {
            throw new RuntimeException('benchmark_key_write');
        }
    }
    if (!ManagerQwenShadowLedger::privateFile($keyPath)) throw new RuntimeException('benchmark_key_mode');
    $key = file_get_contents($keyPath, false, null, 0, 33);
    if (!is_string($key) || strlen($key) !== 32) throw new RuntimeException('benchmark_key_invalid');

    $allows = static fn(string $peer): bool => AnyTourArchiveBenchmarkPilot::evalPeer($peer, $key)
        && $sampling->allowsArchiveDevelopmentReplay($peer);
    $target = (int)($argv[$resume ? 2 : 1] ?? 40);
    $stage = 'checkpoint_load';
    $checkpoint = new AnyTourArchiveBenchmarkCheckpoint($private, AnyTourArchiveBenchmarkCheckpoint::contract($key), $target);
    $loaded = $checkpoint->load($resume, $resume ? 0 : (int)($argv[2] ?? 0));
    $state = $loaded['state'];
    $stage = 'archive_scan';
    $result = AnyTourArchiveBenchmarkPilot::collect(
        static fn(int $after, int $limit): array => $reader->scan('telegram_archive', $after, $limit),
        static function (int $id) use ($reader, $allows): array {
            $reason = null;
            return $reader->archiveBenchmarkPair($id, $allows, $reason) ?? ['benchmark_ineligible_reason' => $reason];
        },
        $key, $target, max($state['last_scanned_id'], $state['legacy_after']), $state['cases']
    );
    $stage = 'checkpoint_commit';
    $checkpoint->commit($loaded, $result);
    echo ManagerQwenShadowLedger::json(
        $result['summary'] + ['private_jsonl_written' => $result['summary']['total_accepted'] > 0]
    ) . "\n";
} catch (Throwable $ignored) {
    if ($stage === 'checkpoint_load' && $ignored instanceof RuntimeException
        && $ignored->getMessage() === 'benchmark_contract_changed') {
        $stage = 'checkpoint_contract';
    }
    fwrite(STDERR, 'archive_pilot_stage=' . $stage . "\n");
    exit(1);
}


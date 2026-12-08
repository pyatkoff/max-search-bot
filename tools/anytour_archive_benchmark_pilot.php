<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$inspect = $argc === 2 && $argv[1] === '--status';
if (!$inspect && ($argc > 3 || ($argc >= 2 && preg_match('/\A(?:20|25|30|35|40|45|50)\z/D', $argv[1]) !== 1)
    || ($argc === 3 && (filter_var($argv[2], FILTER_VALIDATE_INT) === false || (int)$argv[2] < 0)))) {
    fwrite(STDERR, "Usage: php tools/anytour_archive_benchmark_pilot.php [20|25|30|35|40|45|50] [after_row] or --status\n");
    exit(2);
}

require_once dirname(__DIR__) . '/services/AnyTourArchiveBenchmarkPilot.php';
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
        if (!str_starts_with($name, 'pilot-')) continue;
        if (preg_match('/\Apilot-[0-9]{8}-[0-9]{6}-[a-f0-9]{12}\.jsonl\z/D', $name) !== 1
            || !ManagerQwenShadowLedger::privateFile($directory . '/' . $name)) return 'unknown';
        $found = true;
    }
    return $found ? 'published' : 'empty';
}

$root = dirname(__DIR__);
$private = dirname($root, 2) . '/private/anytour-archive-benchmark';
$stage = 'output_guard';
try {
    umask(0077);
    if ($inspect) {
        echo 'ARCHIVE_BENCHMARK_STATE ' . archiveBenchmarkOutputState($private) . "\n";
        exit;
    }
    if (archiveBenchmarkOutputState($private) === 'unknown') throw new RuntimeException('benchmark_output_unknown');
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
    if (archiveBenchmarkOutputState($private) !== 'empty') throw new RuntimeException('benchmark_output_exists');
    $stage = 'split_key';
    $keyPath = $private . '/split.key';
    if (@lstat($keyPath) === false && file_put_contents($keyPath, random_bytes(32), LOCK_EX) !== 32) {
        throw new RuntimeException('benchmark_key_write');
    }
    if (!ManagerQwenShadowLedger::privateFile($keyPath)) throw new RuntimeException('benchmark_key_mode');
    $key = file_get_contents($keyPath, false, null, 0, 33);
    if (!is_string($key) || strlen($key) !== 32) throw new RuntimeException('benchmark_key_invalid');

    $allows = static fn(string $peer): bool => AnyTourArchiveBenchmarkPilot::evalPeer($peer, $key)
        && $sampling->allowsArchiveDevelopmentReplay($peer);
    $stage = 'archive_scan';
    $result = AnyTourArchiveBenchmarkPilot::collect(
        static fn(int $after, int $limit): array => $reader->scan('telegram_archive', $after, $limit),
        static fn(int $id): ?array => $reader->archiveBenchmarkPair($id, $allows),
        $key, (int)($argv[1] ?? 40), (int)($argv[2] ?? 0)
    );
    $written = false;
    if ($result['rows']) {
        $stage = 'private_write';
        $path = $private . '/pilot-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.jsonl';
        $temporary = $path . '.tmp';
        $bytes = implode("\n", array_map(ManagerQwenShadowLedger::json(...), $result['rows'])) . "\n";
        if (file_put_contents($temporary, $bytes, LOCK_EX) !== strlen($bytes)
            || !ManagerQwenShadowLedger::privateFile($temporary) || !rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('benchmark_jsonl_write');
        }
        $written = true;
    }
    echo ManagerQwenShadowLedger::json($result['summary'] + ['private_jsonl_written' => $written]) . "\n";
} catch (Throwable $ignored) {
    fwrite(STDERR, 'archive_pilot_stage=' . $stage . "\n");
    exit(1);
}

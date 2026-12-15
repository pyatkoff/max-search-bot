<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$mode = $argv[1] ?? 'sample';
if ($argc > 2 || !in_array($mode, ['sample', 'archive-list', 'archive-sample'], true)) exit(2);

require_once dirname(__DIR__) . '/services/ManagerQwenSshTransport.php';

function benchmarkArchiveReader(string $root): callable
{
    require_once $root . '/config.php';
    require_once $root . '/services/AnyTourArchiveQwenReplayReader.php';
    require_once $root . '/services/VirtualReplySourceReader.php';
    require_once $root . '/services/VirtualReplySampling.php';
    if (ProjectConfig::projectId() !== 'anytour') throw new RuntimeException('project');
    ProjectAccessService::initializeReadOnly();
    $pdo = ConversationDb::connection();
    $sources = new VirtualReplySourceReader($pdo);
    $cohorts = new VirtualReplySampling($pdo, static fn(): int => time());
    if (!$cohorts->available()) throw new RuntimeException('archive_scope');
    $reader = AnyTourArchiveQwenReplayReader::forApp($root);
    // This namespace is local to the APP worker. MCP uses its separate OAuth-bound references.
    $namespace = 'app-qwen-benchmark-v1';
    return static function (?string $reference = null) use ($reader, $namespace, $sources, $cohorts): array {
        if ($reference === null) {
            $status = $reader->status(time(), $namespace);
            return $status['recent_ready'] ?? [];
        }
        return $reader->readCase(
            $reference, time(), $namespace,
            static fn(string $key, array $claim): bool => AnyTourArchiveQwenReplay::caseSourceMatches(
                $key, $claim, $sources->snapshot('telegram_archive', $claim['source_id']),
                $cohorts->allowsArchiveDevelopmentReplay(...)
            ),
            true
        );
    };
}

try {
    $root = dirname(__DIR__);
    $archive = $mode === 'sample' ? null : benchmarkArchiveReader($root);
    if ($mode === 'archive-list') {
        $inputs = [];
        foreach ($archive() as $row) {
            $reference = $row['review_ref'];
            $case = $archive($reference);
            if (($case['status'] ?? null) === 'ready') {
                $inputs[] = [$reference, $case['model_input']['messages']];
            }
        }
        echo json_encode($inputs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    $reference = null;
    if ($mode === 'archive-sample') {
        $line = fgets(STDIN, 131);
        if (!is_string($line) || preg_match('/\A[0-9a-f]{64}\.[0-9a-f]{64}\n\z/D', $line) !== 1) exit(2);
        $reference = rtrim($line, "\n");
        if (($archive($reference)['status'] ?? null) !== 'ready') exit(3);
    }
    // The existing forced command also validates model, request options and size.
    $payload = stream_get_contents(STDIN, 10001);
    if (!is_string($payload) || $payload === '' || strlen($payload) > 10000 || !feof(STDIN)) exit(2);
    $directory = dirname($root, 2) . '/private/manager-qwen-shadow';
    $request = ManagerQwenSshTransport::fromFiles(
        $directory . '/bridge_ed25519',
        $directory . '/bridge_known_hosts'
    );
    $response = $request === null ? null : $request('/v1/chat/completions', $payload, 80000);
    if ($response === null) exit(1);
    if ($reference !== null && ($archive($reference)['status'] ?? null) !== 'ready') exit(3);
    if (fwrite(STDOUT, $response) !== strlen($response)) exit(1);
} catch (Throwable $ignored) {
    exit(1);
}

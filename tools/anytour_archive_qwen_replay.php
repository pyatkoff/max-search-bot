<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$compareLocal = $argv === [$argv[0], '--compare-local'];
if ($argc !== 1 && !$compareLocal) {
    fwrite(STDERR, "Usage: php tools/anytour_archive_qwen_replay.php [--compare-local]\n");
    exit(2);
}

require_once dirname(__DIR__) . '/services/AnyTourArchiveQwenReplay.php';
require_once dirname(__DIR__) . '/services/ManagerQwenSshTransport.php';

try {
    umask(0077);
    $now = time();
    if (!AnyTourArchiveQwenReplay::nightWindow($now)) exit;
    $root = dirname(__DIR__);
    $private = dirname($root, 2) . '/private';
    $ledger = $private . '/anytour-archive-qwen-replay';
    $bridge = $private . '/manager-qwen-shadow';
    if (!ManagerQwenShadowLedger::privateDirectory($ledger)) {
        throw new RuntimeException('archive_ledger_unavailable');
    }
    $ssh = ManagerQwenSshTransport::fromFiles($bridge . '/bridge_ed25519', $bridge . '/bridge_known_hosts');
    if ($ssh === null) {
        throw new RuntimeException('archive_transport_unavailable');
    }

    require_once $root . '/config.php';
    require_once $root . '/services/VirtualReplySourceReader.php';
    require_once $root . '/services/VirtualReplySampling.php';
    if (ProjectConfig::projectId() !== 'anytour') {
        throw new RuntimeException('archive_project_invalid');
    }
    ProjectAccessService::initializeReadOnly();
    $pdo = ConversationDb::connection();
    $reader = new VirtualReplySourceReader($pdo);
    $sampling = new VirtualReplySampling($pdo, static fn(): int => time());
    if (!$sampling->available()) {
        throw new RuntimeException('archive_sampling_unavailable');
    }
    $result = AnyTourArchiveQwenReplay::tick(
        new ManagerQwenShadowLedger($ledger),
        static fn(int $after, int $limit): array => $reader->scan('telegram_archive', $after, $limit),
        static fn(int $id): ?array => $reader->snapshot('telegram_archive', $id),
        $sampling->allowsArchiveDevelopmentReplay(...),
        static fn(string $payload): ?string => $ssh('/v1/chat/completions', $payload, 80000),
        $now,
        $compareLocal
    );
    echo ManagerQwenShadowLedger::json(['observed_at'=>$now] + $result) . "\n";
} catch (Throwable $ignored) {
    echo ManagerQwenShadowLedger::json(['observed_at'=>$now, 'state'=>'tick_failed']) . "\n";
    fwrite(STDERR, "anytour_archive_qwen_replay_failed\n");
    exit(1);
}

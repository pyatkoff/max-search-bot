<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc !== 1) exit(2);
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);

try {
    $root = dirname(__DIR__);
    require_once $root . '/config.php';
    require_once $root . '/services/ProjectAccessService.php';
    require_once $root . '/services/VirtualReplySampling.php';
    require_once $root . '/services/VirtualReplySourceReader.php';
    require_once $root . '/services/AnyTourArchiveBenchmarkPilot.php';
    require_once $root . '/services/AnyTourArchiveTrainingReference.php';

    if (ProjectConfig::projectId() !== 'anytour') throw new RuntimeException('training_project_unavailable');
    ProjectAccessService::initializeReadOnly();
    $pdo = ConversationDb::connection();
    $sampling = new VirtualReplySampling($pdo, static fn(): int => time());
    if (!$sampling->available()) throw new RuntimeException('training_sampling_unavailable');
    $reader = new VirtualReplySourceReader($pdo);

    $private = dirname($root, 2) . '/private';
    $benchmark = $private . '/anytour-archive-benchmark-v3';
    $splitPath = $benchmark . '/split.key';
    if (!ManagerQwenShadowLedger::privateDirectory($benchmark) || !ManagerQwenShadowLedger::privateFile($splitPath)) {
        throw new RuntimeException('training_split_unavailable');
    }
    $split = file_get_contents($splitPath, false, null, 0, 33);
    if (!is_string($split) || strlen($split) !== 32) throw new RuntimeException('training_split_invalid');

    $bytes = stream_get_contents(STDIN, 16385);
    if (!is_string($bytes) || strlen($bytes) > 16384) throw new RuntimeException('training_review_invalid');
    $review = json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);
    if (!is_array($review)) throw new RuntimeException('training_review_invalid');
    $state = AnyTourArchiveTrainingReference::save($private . '/anytour-archive-qwen-replay', $review,
        $reader->archiveBenchmarkPair(...),
        static fn(string $peer): bool => !AnyTourArchiveBenchmarkPilot::evalPeer($peer, $split)
            && $sampling->allowsArchiveDevelopmentReplay($peer),
        time()
    );
    echo ManagerQwenShadowLedger::json(['state'=>$state]) . "\n";
} catch (Throwable $ignored) {
    fwrite(STDERR, "archive_training_reference_unavailable\n");
    exit(1);
}

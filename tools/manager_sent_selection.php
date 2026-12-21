<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if ($argc !== 3 || (int)$argv[1] < 1 || (string)(int)$argv[1] !== $argv[1]
    || !preg_match('/\A[a-f0-9]{64}\z/D', $argv[2])) exit(2);
try {
    require_once dirname(__DIR__).'/config.php';
    require_once dirname(__DIR__).'/services/ManagerSentSelectionWorker.php';
    if (ProjectConfig::projectId() === 'anytour' && ConversationDb::isConfigured()) {
        ManagerSentSelectionWorker::observe(ConversationDb::connection(), (int)$argv[1], $argv[2]);
    }
} catch (Throwable $ignored) {
    // No transcript, URLs, response data or exception details go to logs.
    exit(1);
}

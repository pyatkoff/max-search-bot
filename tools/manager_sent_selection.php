<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if ($argc !== 3 || (int)$argv[1] < 1 || (string)(int)$argv[1] !== $argv[1]
    || !preg_match('/\A[a-f0-9]{64}\z/D', $argv[2])) exit(2);
$reason = 7;
try {
    require_once dirname(__DIR__).'/config.php';
    require_once dirname(__DIR__).'/services/ManagerSentSelectionWorker.php';
    if (ProjectConfig::projectId() === 'anytour' && ConversationDb::isConfigured()) {
        $ok = ManagerSentSelectionWorker::observe(ConversationDb::connection(), (int)$argv[1], $argv[2], null, $reason);
        if (!$ok && !$reason) $reason = 8;
    }
} catch (Throwable $ignored) {
    // No transcript, URLs, response data or exception details go to logs.
    $failed = true;
} finally {
    try {
        if (function_exists('syslog')) @syslog(LOG_INFO, 'qq.capture.v1 code='.$reason);
    } catch (Throwable $ignored) {}
}
if (isset($failed)) exit(1);

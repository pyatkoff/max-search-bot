<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$hours = $argv[1] ?? '1';
if (count($argv) > 2 || !preg_match('/\A(?:[1-9]|[1-6][0-9]|7[0-2])\z/D', $hours)) {
    fwrite(STDERR,"Usage: php tools/manager_ghost_usage.php [1–72 hours]\n");
    exit(2);
}
try {
    require_once dirname(__DIR__).'/config.php';
    require_once dirname(__DIR__).'/services/ManagerGhostUsage.php';
    $to = time();
    $from = gmdate('Y-m-d H:i:s', $to - ((int)$hours * 3600));
    $to = gmdate('Y-m-d H:i:s', $to);
    echo json_encode(['from_utc'=>$from,'to_utc'=>$to]
        + ManagerGhostUsage::summary(ConversationDb::connection(), $from, $to), JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $ignored) {
    fwrite(STDERR,"ghost_usage_unavailable\n");
    exit(1);
}

<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__,2).'/services/ManagerAutomaticDraftDispatch.php';

if (PHP_SAPI === 'cli-server') {
    final class ConversationDb
    {
        public static PDO $pdo;
        public static function connection(): PDO { return self::$pdo; }
    }

    // Expose the flush boundary without requiring a PHP-FPM binary in CI.
    function fastcgi_finish_request(): bool
    {
        $GLOBALS['events'][] = 'ack';
        return true;
    }

    $events = [];
    $mode = trim($_SERVER['REQUEST_URI'], '/');
    $pdo = ConversationDb::$pdo = new PDO('sqlite::memory:');
    $pdo->sqliteCreateFunction('trace_write', static function () use (&$events): int {
        $events[] = 'telemetry';
        return 0;
    });
    $pdo->exec('CREATE TABLE manager_ghost_trigger_latency (
        incoming_message_id INTEGER, trigger_source TEXT, trigger_attempt_ms INTEGER,
        worker_enter_ms INTEGER, saved_ms INTEGER, queue_lane TEXT,
        PRIMARY KEY (incoming_message_id, trigger_source, trigger_attempt_ms));
        CREATE TRIGGER observe_attempt BEFORE INSERT ON manager_ghost_trigger_latency BEGIN SELECT trace_write(); END;');

    if ($mode === 'write_failure') {
        $pdo->exec("CREATE TRIGGER reject_update BEFORE UPDATE ON manager_ghost_trigger_latency
            BEGIN SELECT RAISE(FAIL, 'fixture telemetry unavailable'); END;");
    }
    $now = ManagerGhostTriggerLatency::now();
    $report = static function () use ($pdo, &$events, $now): void {
        $rows = $pdo->query('SELECT * FROM manager_ghost_trigger_latency')->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['events'=>$events, 'rows'=>$rows, 'saved_ms'=>$now], JSON_THROW_ON_ERROR);
    };
    if ($mode !== 'none') ManagerAutomaticDraftDispatch::rememberInbound(10, 20, $now, 'waiting_manager');
    if (in_array($mode, ['early', 'shutdown', 'write_failure'], true)) ManagerAutomaticDraftDispatch::beforeManagerPush(10);
    if ($mode === 'late') ManagerAutomaticDraftDispatch::beforeManagerPush(11);
    $events[] = 'push';
    if ($mode === 'shutdown') {
        register_shutdown_function($report);
        return;
    }
    ManagerAutomaticDraftDispatch::afterResponse();
    ManagerAutomaticDraftDispatch::afterResponse();
    $report();
    return;
}

$server = proc_open([PHP_BINARY, '-d', 'disable_functions=exec', '-S', '127.0.0.1:0', __FILE__],
    [['file','/dev/null','r'], ['file','/dev/null','w'], ['pipe','w']], $pipes);
if (!is_resource($server)) throw new RuntimeException('Cannot start the webhook dispatch fixture');
try {
    stream_set_timeout($pipes[2], 5);
    $startup = (string)fgets($pipes[2]);
    if (!preg_match('/127\.0\.0\.1:[0-9]+/', $startup, $address)) throw new RuntimeException('Webhook fixture did not listen');
    $context = stream_context_create(['http'=>['timeout'=>5]]);
    foreach (['early', 'late', 'none', 'shutdown', 'write_failure'] as $mode) {
        $payload = file_get_contents('http://'.$address[0].'/'.$mode, false, $context);
        $result = json_decode((string)$payload, true, flags:JSON_THROW_ON_ERROR);
        $expectedEvents = match ($mode) {
            'none' => ['push'],
            'shutdown' => ['push', 'telemetry'],
            default => ['push', 'ack', 'telemetry'],
        };
        if ($result['events'] !== $expectedEvents) {
            throw new RuntimeException('Wrong push/ACK/telemetry ordering for '.$mode.': '.json_encode($result['events']));
        }
        $rows = $result['rows'];
        if ($mode === 'none') {
            if ($rows !== []) throw new RuntimeException('Ineligible input created an attempt');
        } elseif (count($rows) !== 1 || $rows[0]['incoming_message_id'] !== 20 || $rows[0]['trigger_source'] !== 'event'
            || $rows[0]['queue_lane'] !== ($mode === 'write_failure' ? null : 'waiting')
            || $rows[0]['saved_ms'] !== ($mode === 'write_failure' ? null : $result['saved_ms'])
            || $rows[0]['trigger_attempt_ms'] < $result['saved_ms'] || $rows[0]['worker_enter_ms'] !== null) {
            throw new RuntimeException('Invalid or duplicate parent launch receipt for '.$mode);
        }
        echo 'PASS Ghost webhook dispatch: '.$mode.PHP_EOL;
    }
} finally {
    proc_terminate($server);
    fclose($pipes[2]);
    proc_close($server);
}

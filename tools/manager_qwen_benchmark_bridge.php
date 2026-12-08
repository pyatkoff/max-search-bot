<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc !== 1) exit(2);

require_once dirname(__DIR__) . '/services/ManagerQwenSshTransport.php';

try {
    // The existing forced command also validates model, request options and size.
    $payload = stream_get_contents(STDIN, 10001);
    if (!is_string($payload) || $payload === '' || strlen($payload) > 10000 || !feof(STDIN)) {
        exit(2);
    }
    $directory = dirname(__DIR__, 3) . '/private/manager-qwen-shadow';
    $request = ManagerQwenSshTransport::fromFiles(
        $directory . '/bridge_ed25519',
        $directory . '/bridge_known_hosts'
    );
    $response = $request === null ? null : $request('/v1/chat/completions', $payload, 80000);
    if ($response === null || fwrite(STDOUT, $response) !== strlen($response)) {
        exit(1);
    }
} catch (Throwable $ignored) {
    exit(1);
}

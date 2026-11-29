<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$transport = (string)file_get_contents($root . '/services/MaxTransport.php');
$legacy = (string)file_get_contents($root . '/maxsearchbaseclass.php');
$admin = (string)file_get_contents($root . '/repair_max_search_subscription.php');
$config = (string)file_get_contents($root . '/services/MaxTlsConfig.php');

function maxTlsTransportAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

maxTlsTransportAssert(substr_count($transport, 'MaxTlsConfig::curlOptions(false)') === 2, 'MAX request and multipart upload must share verified TLS config');
maxTlsTransportAssert(str_contains($legacy, 'MaxTlsConfig::curlOptions(false)'), 'legacy MAX API helper must share verified TLS config');
maxTlsTransportAssert(str_contains($admin, 'MaxTlsConfig::curlOptions(false)'), 'MAX subscription admin must share verified TLS config');

foreach ([$transport, $legacy, $admin] as $source) {
    maxTlsTransportAssert(!preg_match('/CURLOPT_SSL_VERIFYPEER\s*(?:=>|,)\s*false/', $source), 'MAX runtime must not disable peer verification directly');
    maxTlsTransportAssert(!preg_match('/CURLOPT_SSL_VERIFYHOST\s*(?:=>|,)\s*(?:false|0)/', $source), 'MAX runtime must not disable hostname verification directly');
}

foreach (['CURLOPT_SSL_VERIFYPEER => true', 'CURLOPT_SSL_VERIFYHOST => 2', 'MAX_SEARCH_MAX_API_INSECURE_COMPAT'] as $needle) {
    maxTlsTransportAssert(str_contains($config, $needle), 'central MAX TLS config is missing: ' . $needle);
}

require_once $root . '/services/MaxTransport.php';

$collectRetryAfter = new ReflectionMethod(MaxTransport::class, 'retryAfterHeaderCollector');
$collect = static function (array $lines) use ($collectRetryAfter): array {
    $value = $status = null;
    $header = $collectRetryAfter->invokeArgs(null, [&$value, &$status]);
    foreach ($lines as $line) {
        maxTlsTransportAssert($header(null, $line) === strlen($line), 'header observer must consume the complete line');
    }
    return [$status, $value];
};
$now = time();
$future = $now + 120;
$httpDate = gmdate('D, d M Y H:i:s \G\M\T', $future);
$retryDeadline = new ReflectionMethod(MaxTransport::class, 'retryAfterDeadline');
$receivedAt = $now + 18;
[$status, $retryAfter] = $collect(["HTTP/1.1 100 Continue\r\n", "\r\n", "HTTP/2 429\r\n", "rEtRy-AfTeR:\t30 \r\n", "\r\n"]);
maxTlsTransportAssert($status === 429 && $retryAfter === 30
    && $retryDeadline->invoke(null, $retryAfter, $receivedAt) === $receivedAt + 30,
    'relative Retry-After starts after the complete response, including elapsed body time');

[$status, $retryAfter] = $collect(["HTTP/1.1 503 Unavailable\r\n", "Retry-After: {$httpDate}\r\n", "\r\n"]);
maxTlsTransportAssert($status === 503 && $retryAfter instanceof DateTimeImmutable
    && $retryDeadline->invoke(null, $retryAfter, $receivedAt) === $future
    && $retryDeadline->invoke(null, $retryAfter, $future + 18) === $future,
    'an absolute Retry-After retains its exact GMT time');
maxTlsTransportAssert($collect(["HTTP/1.1 429 Too Many Requests\r\n", "Retry-After: 30\r\n", "\r\n", "HTTP/2 200\r\n", "\r\n"]) === [200, null],
    'a new response section clears earlier Retry-After');

foreach ([
    ["Retry-After: unavailable\r\n"],
    ["Retry-After: Mon, 01 Jan 2024 00:00:00 GMT\0\r\n"],
    ["Retry-After: 2147483648\r\n"],
    ["Retry-After: 30\r\n", "retry-after: 60\r\n"],
    ["Retry-After: 30\r\n", "\tunexpected continuation\r\n"],
    ["Retry-After: " . str_repeat('0', 128) . "\r\n"],
    ["\r\n", "Retry-After: 30\r\n"],
] as $headers) {
    maxTlsTransportAssert($collect(array_merge(["HTTP/2 429\r\n"], $headers, ["\r\n"])) === [429, null],
        'missing, malformed, oversized, duplicate or trailer Retry-After stays unknown');
}
$curlFailure = new ReflectionMethod(MaxTransport::class, 'curlFailure');
$failedBody = static function (int $httpStatus, array $headers) use ($collect, $curlFailure, $retryDeadline, $receivedAt): array {
    [$headerStatus, $retryAfter] = $collect($headers);
    $deadline = $retryAfter === null ? null : $retryDeadline->invoke(null, $retryAfter, $receivedAt);
    return $curlFailure->invoke(null, $httpStatus, $headerStatus, $deadline, 18, 'short body');
};
$failure = $failedBody(429, ["HTTP/2 429\r\n", "Retry-After: {$httpDate}\r\n", "\r\n"]);
maxTlsTransportAssert($failure['http_code'] === 429 && ($failure['retry_after_at'] ?? null) === $future,
    'late body failure preserves the completed final limiting response and trusted deadline');
$failure = $failedBody(429, ["HTTP/2 429\r\n", "Retry-After: 30\r\n", "\r\n"]);
maxTlsTransportAssert($failure['http_code'] === 429 && ($failure['retry_after_at'] ?? null) === $receivedAt + 30,
    'late body failure starts the relative delay after the failure is observed');

$failure = $failedBody(503, ["HTTP/2 503\r\n", "Retry-After: unknown\r\n", "\r\n"]);
maxTlsTransportAssert($failure['http_code'] === 503 && !isset($failure['retry_after_at']),
    'late body failure with a malformed header preserves only the limiting status');
$failure = $failedBody(503, ["HTTP/2 503\r\n", "\r\n"]);
maxTlsTransportAssert($failure['http_code'] === 503 && !isset($failure['retry_after_at']),
    'late body failure with no Retry-After preserves an unknown-duration hold');

foreach ([
    [429, ["HTTP/2 429\r\n", "Retry-After: {$httpDate}\r\n"]],
    [429, ["HTTP/1.1 100 Continue\r\n", "\r\n", "HTTP/2 429\r\n"]],
    [503, ["HTTP/2 429\r\n", "Retry-After: {$httpDate}\r\n", "\r\n"]],
    [429, []],
] as [$httpStatus, $headers]) {
    $failure = $failedBody($httpStatus, $headers);
    maxTlsTransportAssert($failure['http_code'] === 0 && !isset($failure['retry_after_at']),
        'truncated, interim, mismatching or uncaptured headers are not a conclusive rate-limit response');
}
maxTlsTransportAssert(MaxTransport::lastRetryAfterAt() === null, 'header validation does not change the last request state');

echo "MAX transport TLS verification contract OK\n";

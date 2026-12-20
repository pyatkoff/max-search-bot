<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/services/ManagerQwenSshTransport.php';

function transportCheck(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
    echo "PASS $test\n";
}

function transportMethod(string $name, mixed ...$arguments): mixed
{
    return (new ReflectionMethod(ManagerQwenSshTransport::class, $name))->invoke(null, ...$arguments);
}

function childExchange(string $code, string $input, int $timeoutMs = 1800): ?string
{
    return transportMethod('exchange', [PHP_BINARY, '-n', '-r', $code], $input, $timeoutMs);
}

$payload = "{\"a\":\"песчаный \\n 🚀\"}";
$line = transportMethod('requestLine', '/v1/chat/completions', $payload, 80000);
transportCheck(is_string($line) && str_ends_with($line, "\n") && substr_count($line, "\n") === 1
    && preg_match('~\A[\x20-\x7e]+\n\z~D', $line) === 1
    && json_decode($line, true) === ['path'=>'/v1/chat/completions', 'payload'=>$payload], 'single ASCII line preserves Unicode payload');
transportCheck(json_decode(transportMethod('requestLine', '/health', null, 1200), true)
    === ['path'=>'/health', 'payload'=>null], 'health uses null payload');
transportCheck(json_decode(transportMethod('requestLine', '/v1/models', null, 1200), true)
    === ['path'=>'/v1/models', 'payload'=>null], 'models uses null payload');
foreach ([['/health', '{}', 1200], ['/v1/models?x', null, 1200], ['/foo', null, 1200],
    ['/v1/chat/completions', null, 80000], ['/v1/chat/completions', '{"bad":"' . "\xFF" . '"}', 80000],
    ['/v1/chat/completions', '[]', 80000], ['/health', null, 1201], ['/health', null, 0],
    ['/v1/chat/completions', '{}', 80001]] as [$path, $value, $timeout]) {
    transportCheck(transportMethod('requestLine', $path, $value, $timeout) === null, 'invalid route, payload or deadline rejected');
}
$raw = '{"data":"' . str_repeat('x', 10000 - strlen('{"data":""}')) . '"}';
transportCheck(strlen($raw) === 10000 && transportMethod('requestLine', '/v1/chat/completions', $raw, 80000) !== null
    && transportMethod('requestLine', '/v1/chat/completions', $raw . ' ', 80000) === null, 'completion request byte boundary');

$arguments = transportMethod('arguments', '/var/private/identity', '/var/private/pinned');
transportCheck(array_slice($arguments, 0, 3) === ['/usr/bin/ssh', '-F', '/dev/null']
    && array_slice($arguments, -3) === ['--', 'codex@45.67.128.147', 'anytour-qwen-model-v1']
    && !array_diff(['-T','BatchMode=yes','IdentitiesOnly=yes','IdentityAgent=none','CertificateFile=/dev/null',
        'StrictHostKeyChecking=yes','GlobalKnownHostsFile=/dev/null','UserKnownHostsFile=/var/private/pinned',
        'ClearAllForwardings=yes','ForwardAgent=no','ForwardX11=no','ControlPath=none','ProxyCommand=none'], $arguments),
    'fixed restricted SSH argv');

$temporary = realpath(sys_get_temp_dir()) . '/qwen-ssh-fixture-' . bin2hex(random_bytes(6));
if (!mkdir($temporary, 0700)) throw new RuntimeException('fixture_directory');
$oldUmask = umask(0077);
try {
    $file = $temporary . '/file';
    file_put_contents($file, 'fixture');
    transportCheck(transportMethod('readPrivate', $file, 128) === 'fixture', 'owned private regular file allowed');
    chmod($file, 0640);
    transportCheck(transportMethod('readPrivate', $file, 128) === null, 'shared file rejected');
    chmod($file, 0600);
    symlink($file, $temporary . '/link');
    transportCheck(transportMethod('readPrivate', $temporary . '/link', 128) === null, 'symlink rejected');
    link($file, $temporary . '/hardlink');
    transportCheck(transportMethod('readPrivate', $file, 128) === null, 'hardlinked file rejected');
    unlink($temporary . '/hardlink');
    chmod($temporary, 0750);
    transportCheck(transportMethod('readPrivate', $file, 128) === null, 'shared directory rejected');
    chmod($temporary, 0700);
    transportCheck(ManagerQwenSshTransport::fromFiles($file, $file) === null, 'invalid host pin fails closed');
} finally {
    umask($oldUmask);
    if (is_file($temporary . '/hardlink')) unlink($temporary . '/hardlink');
    if (is_link($temporary . '/link')) unlink($temporary . '/link');
    if (is_file($temporary . '/file')) unlink($temporary . '/file');
    rmdir($temporary);
}

$ed25519 = pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . str_repeat('x', 32);
$wrongPin = '45.67.128.147 ssh-ed25519 ' . base64_encode($ed25519) . "\n";
transportCheck(transportMethod('validKnownHosts', $wrongPin) === false, 'well-formed different host key rejected');
if (isset($argv[1])) {
    $readback = file_get_contents($argv[1]);
    transportCheck(is_string($readback) && transportMethod('validKnownHosts', $readback) === true,
        'deployed public host key matches compiled fingerprint');
    transportCheck(transportMethod('validKnownHosts', $readback . $wrongPin) === false,
        'another known-host entry is rejected');
}

$maxRead = str_repeat('y', 24576);
$largeInput = str_repeat('x', 24000) . "\n";
$out = childExchange('fwrite(STDOUT, str_repeat("y", 24576)); fwrite(STDERR, str_repeat("z", 90000));'
    . ' $got=stream_get_contents(STDIN); exit(strlen($got)===24001&&str_ends_with($got,"\n")?0:4);', $largeInput);
transportCheck($out === $maxRead, 'concurrent pipe streaming and exact response limit');
transportCheck(childExchange('stream_get_contents(STDIN); echo str_repeat("x",24577);', $line) === null,
    'oversized response discarded');
transportCheck(childExchange('stream_get_contents(STDIN); echo "body"; exit(255);', $line) === null,
    'nonzero SSH exit discards stdout');
transportCheck(childExchange('stream_get_contents(STDIN);', $line) === null, 'empty response discarded');
$polls=0;
$cancelled=transportMethod('exchange',[PHP_BINARY,'-n','-r',
    'stream_get_contents(STDIN); echo "late"; usleep(300000);'],$line,1800,
    static function()use(&$polls):bool{return ++$polls>=2;});
transportCheck($cancelled===null&&$polls===2,'newer customer input stops an in-flight child and discards partial output');
$start = hrtime(true);
transportCheck(childExchange('stream_get_contents(STDIN); echo "body"; usleep(2500000);', $line, 120) === null
    && hrtime(true) - $start < 1000000000, 'monotonic deadline terminates running child');

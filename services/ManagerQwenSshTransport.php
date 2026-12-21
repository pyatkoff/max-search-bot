<?php

declare(strict_types=1);

final class ManagerQwenSshTransport
{
    private const SSH = '/usr/bin/ssh';
    private const HOST = '45.67.128.147';
    private const TARGET = 'codex@' . self::HOST;
    private const COMMAND = 'anytour-qwen-model-v1';
    private const HOST_KEY_SHA256 = 'HezAiS4Oj59Jmbfo7x1UJGFBPMC3jd8HgpMYW7a37A0';
    private const MAX_PAYLOAD_BYTES = 10000;
    private const MAX_RESPONSE_BYTES = 24576;
    private const ROUTES = ['/health'=>1200, '/v1/models'=>1200, '/v1/chat/completions'=>80000];

    private function __construct(private string $keyPath, private string $knownHostsPath)
    {
    }

    public static function fromFiles(string $keyPath, string $knownHostsPath): ?self
    {
        if (!function_exists('posix_geteuid') || !function_exists('proc_open')
            || !function_exists('proc_get_status') || !function_exists('proc_terminate')
            || !function_exists('proc_close') || !is_executable(self::SSH)
            || !self::validFiles($keyPath, $knownHostsPath)) {
            return null;
        }
        return new self($keyPath, $knownHostsPath);
    }

    public function __invoke(string $path, ?string $payload, int $timeoutMs, ?callable $cancel=null, ?int $deadlineMs=null): ?string
    {
        $line = self::requestLine($path, $payload, $timeoutMs);
        if ($line === null || !self::validFiles($this->keyPath, $this->knownHostsPath)) return null;
        return self::exchange(self::arguments($this->keyPath, $this->knownHostsPath), $line, $timeoutMs, $cancel, $deadlineMs);
    }

    private static function requestLine(string $path, ?string $payload, int $timeoutMs): ?string
    {
        $limit = self::ROUTES[$path] ?? 0;
        if ($timeoutMs < 1 || $timeoutMs > $limit
            || ($path === '/v1/chat/completions') !== ($payload !== null)) return null;
        try {
            if ($payload !== null && (strlen($payload) > self::MAX_PAYLOAD_BYTES
                || !(json_decode($payload, false, 32, JSON_THROW_ON_ERROR) instanceof stdClass))) return null;
            // JSON's default escaping keeps this outer framing line ASCII even for Unicode model input.
            return json_encode(['path'=>$path, 'payload'=>$payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        } catch (JsonException $ignored) {
            return null;
        }
    }

    private static function arguments(string $keyPath, string $knownHostsPath): array
    {
        return [self::SSH, '-F', '/dev/null', '-T', '-p', '22', '-i', $keyPath,
            '-o', 'BatchMode=yes', '-o', 'ConnectionAttempts=1', '-o', 'ConnectTimeout=1',
            '-o', 'IdentitiesOnly=yes', '-o', 'IdentityAgent=none', '-o', 'CertificateFile=/dev/null',
            '-o', 'PreferredAuthentications=publickey', '-o', 'PasswordAuthentication=no',
            '-o', 'KbdInteractiveAuthentication=no', '-o', 'StrictHostKeyChecking=yes',
            '-o', 'HostKeyAlgorithms=ssh-ed25519', '-o', 'UpdateHostKeys=no',
            '-o', 'GlobalKnownHostsFile=/dev/null', '-o', 'UserKnownHostsFile=' . $knownHostsPath,
            '-o', 'ClearAllForwardings=yes', '-o', 'ForwardAgent=no', '-o', 'ForwardX11=no',
            '-o', 'ControlMaster=no', '-o', 'ControlPath=none', '-o', 'PermitLocalCommand=no',
            '-o', 'ProxyCommand=none', '-o', 'LogLevel=ERROR', '--', self::TARGET, self::COMMAND];
    }

    private static function validFiles(string $keyPath, string $knownHostsPath): bool
    {
        // Only the SSH client reads or interprets the private identity.
        if (self::privateStat($keyPath, 4096) === false) return false;
        $knownHosts = self::readPrivate($knownHostsPath, 512);
        return $knownHosts !== null && self::validKnownHosts($knownHosts);
    }

    private static function validKnownHosts(string $line): bool
    {
        if (preg_match('~\A' . preg_quote(self::HOST, '~') . ' ssh-ed25519 ([A-Za-z0-9+/]+={0,2})\n?\z~D', $line, $matches) !== 1) return false;
        $blob = base64_decode($matches[1], true);
        return is_string($blob) && $matches[1] === base64_encode($blob) && strlen($blob) === 51
            && str_starts_with($blob, self::ed25519Prefix())
            && hash_equals(self::HOST_KEY_SHA256, rtrim(base64_encode(hash('sha256', $blob, true)), '='));
    }

    private static function ed25519Prefix(): string
    {
        return pack('N', 11) . 'ssh-ed25519' . pack('N', 32);
    }

    private static function privateStat(string $path, int $limit): array|false
    {
        // Disallow OpenSSH token expansion and any ambiguous spelling of an identity path.
        if (preg_match('~\A/[A-Za-z0-9._/-]{1,511}\z~D', $path) !== 1) return false;
        clearstatcache(true);
        if (realpath($path) !== $path) return false;
        $uid = posix_geteuid();
        $dir = dirname($path);
        $parent = @lstat($dir);
        if ($parent === false || $parent['uid'] !== $uid || ($parent['mode'] & 0170777) !== 0040700) return false;
        for ($ancestor = dirname($dir); $ancestor !== $dir; $ancestor = dirname($dir)) {
            $info = @lstat($ancestor);
            if ($info === false || ($info['mode'] & 0170000) !== 0040000
                || !in_array($info['uid'], [0, $uid], true)
                || (($info['mode'] & 0022) !== 0 && ($info['mode'] & 01000) === 0)) return false;
            $dir = $ancestor;
        }
        $file = @lstat($path);
        return self::privateFile($file, $uid, $limit) ? $file : false;
    }

    private static function readPrivate(string $path, int $limit): ?string
    {
        $file = self::privateStat($path, $limit);
        if ($file === false) return null;
        $handle = @fopen($path, 'rb');
        if ($handle === false) return null;
        try {
            $current = fstat($handle);
            if (!self::privateFile($current, $file['uid'], $limit) || $current['dev'] !== $file['dev']
                || $current['ino'] !== $file['ino']) return null;
            $bytes = stream_get_contents($handle, $limit + 1);
            return is_string($bytes) && strlen($bytes) === $current['size'] ? $bytes : null;
        } finally {
            fclose($handle);
        }
    }

    private static function privateFile(array|false $stat, int $uid, int $limit): bool
    {
        return $stat !== false && $stat['uid'] === $uid && $stat['nlink'] === 1
            && in_array($stat['mode'] & 0177777, [0100400, 0100600], true)
            && $stat['size'] > 0 && $stat['size'] <= $limit;
    }

    private static function exchange(array $arguments, string $line, int $timeoutMs, ?callable $cancel=null, ?int $deadlineMs=null): ?string
    {
        // The request and identity checks also consume the automatic webhook budget.
        if ($deadlineMs !== null) {
            $timeoutMs = min($timeoutMs, $deadlineMs - (int)(microtime(true) * 1000));
            if ($timeoutMs <= 0) return null;
        }
        $deadline = hrtime(true) + $timeoutMs * 1000000;
        $pipes = [];
        $process = @proc_open($arguments, [0=>['pipe', 'r'], 1=>['pipe', 'w'], 2=>['file', '/dev/null', 'ab']],
            $pipes, null, ['PATH'=>'/usr/bin:/bin', 'LANG'=>'C', 'LC_ALL'=>'C']);
        if (!is_resource($process)) return null;
        $stdin = $pipes[0];
        $stdout = $pipes[1];
        $exit = null;
        try {
            if (!stream_set_blocking($stdin, false) || !stream_set_blocking($stdout, false)) return null;
            $written = 0;
            $length = strlen($line);
            $output = '';
            while (hrtime(true) < $deadline) {
                if ($cancel !== null && $cancel()) return null;
                if ($stdin !== null && $written === $length) {
                    fclose($stdin);
                    $stdin = null;
                }
                if ($exit === null) {
                    $status = proc_get_status($process);
                    if (!$status['running']) {
                        // PHP 8.2 can report the exit status only on the first observation.
                        $exit = $status['exitcode'];
                        if ($exit !== 0) return null;
                    }
                }
                if ($stdout !== null && feof($stdout)) {
                    fclose($stdout);
                    $stdout = null;
                }
                if ($exit === 0 && $stdout === null) {
                    return $written === $length && $output !== '' && hrtime(true) < $deadline ? $output : null;
                }

                $read = $stdout === null ? [] : [$stdout];
                $write = $stdin === null ? [] : [$stdin];
                $remaining = $deadline - hrtime(true);
                if ($remaining <= 0) return null;
                $waitUs = max(1, min(20000, intdiv($remaining, 1000)));
                if (!$read && !$write) {
                    usleep($waitUs);
                    continue;
                }
                $exception = null;
                if (@stream_select($read, $write, $exception, 0, $waitUs) === false) return null;
                if ($read) {
                    $chunk = @fread($stdout, min(8192, self::MAX_RESPONSE_BYTES + 1 - strlen($output)));
                    if ($chunk === false || strlen($output) + strlen($chunk) > self::MAX_RESPONSE_BYTES) return null;
                    $output .= $chunk;
                }
                if ($write) {
                    $count = @fwrite($stdin, substr($line, $written, 8192));
                    if ($count === false) return null;
                    $written += $count;
                }
            }
            return null;
        } finally {
            if ($exit === null) @proc_terminate($process, 9);
            if (is_resource($stdin)) fclose($stdin);
            if (is_resource($stdout)) fclose($stdout);
            proc_close($process);
        }
    }
}

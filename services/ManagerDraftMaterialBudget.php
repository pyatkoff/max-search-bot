<?php
declare(strict_types=1);

/** One monotonic deadline for optional network context in a fast Ghost Text job. */
final class ManagerDraftMaterialBudget
{
    private readonly int $deadline;

    public function __construct(int $milliseconds = 500)
    {
        $this->deadline = hrtime(true) + $milliseconds * 1_000_000;
    }

    public function remainingMilliseconds(): int
    {
        return max(0, intdiv($this->deadline - hrtime(true), 1_000_000));
    }

    public function curlOptions(int $connect, int $total, bool $pinned = false): ?array
    {
        // A synchronous system resolver can outlive libcurl's millisecond timeout.
        if (!function_exists('curl_version')
            || (!$pinned && !(curl_version()['features'] & CURL_VERSION_ASYNCHDNS))) return null;
        $remaining = min($total, $this->remainingMilliseconds());
        if ($remaining === 0) return null;
        return [CURLOPT_CONNECTTIMEOUT_MS=>min($connect, $remaining), CURLOPT_TIMEOUT_MS=>$remaining, CURLOPT_NOSIGNAL=>true];
    }

    /** Keep DNS pinning and bound the system resolver with the same deadline. */
    public function resolve(string $host, int $type): array
    {
        if (PHP_SAPI !== 'cli' || !function_exists('proc_open') || !is_executable('/usr/bin/timeout')) return [];
        $remaining = $this->remainingMilliseconds();
        if ($remaining === 0) return [];
        $seconds = intdiv($remaining, 1000).'.'.str_pad((string)($remaining % 1000), 3, '0', STR_PAD_LEFT);
        $program = <<<'CODE'
        $records = @dns_get_record($argv[1], (int)$argv[2]);
        $ips = array_unique(array_filter(array_map(
            static fn(array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null,
            $records ?: []
        )));
        echo json_encode(count($ips) <= 16 ? array_values($ips) : []);
        CODE;
        $process = @proc_open(['/usr/bin/timeout', '-s', 'KILL', $seconds, PHP_BINARY, '-n', '-r', $program, '--', $host, (string)$type],
            [0=>['file','/dev/null','r'], 1=>['pipe','w'], 2=>['file','/dev/null','w']], $pipes);
        if (!is_resource($process)) return [];
        $output = stream_get_contents($pipes[1], 1024);
        fclose($pipes[1]);
        $exit = proc_close($process);
        if ($exit !== 0 || !is_string($output) || $this->remainingMilliseconds() === 0) return [];
        $addresses = json_decode($output, true);
        return is_array($addresses) ? $addresses : [];
    }
}

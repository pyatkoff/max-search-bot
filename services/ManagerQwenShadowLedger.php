<?php

declare(strict_types=1);

/** Single-worker, private filesystem receipts. No primary queue or draft dependencies. */
final class ManagerQwenShadowLedger
{
    private const RETENTION_DAYS = 7;
    private const MAX_REJECTED_BODY_BYTES = 24576;

    public function __construct(private readonly string $directory) {}

    /** @return resource|false */
    public function lock()
    {
        $path = $this->directory . '/tick.lock';
        if (self::present($path) && !self::privateFile($path)) {
            throw new RuntimeException('ledger_lock_invalid');
        }
        $lock = @fopen($path, 'c+b');
        if ($lock === false || !self::privateFile($path)) {
            if (is_resource($lock)) fclose($lock);
            throw new RuntimeException('ledger_lock_unavailable');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return false;
        }
        return $lock;
    }

    public function progress(string $contract): array
    {
        $progress = ['minute'=>-1, 'last_key'=>null, 'contract'=>$contract, 'after'=>[]];
        $path = $this->directory . '/progress.json';
        if (!self::present($path)) return $progress;
        $saved = self::read($path, 2048);
        if (!is_int($saved['minute'] ?? null) || $saved['minute'] < -1
            || !self::digest($saved['contract'] ?? null)
            || !array_key_exists('last_key', $saved)
            || ($saved['last_key'] !== null && !self::digest($saved['last_key']))
            || !is_array($saved['after'] ?? null)) {
            throw new RuntimeException('ledger_progress_invalid');
        }
        return $saved;
    }

    public function writeProgress(array $progress): void
    {
        $this->write($this->directory . '/progress.json', $progress, true);
    }

    public function seen(string $key): bool
    {
        return self::present($this->casePath($key, 'claim'));
    }

    public function claim(string $key, array $metadata): void
    {
        $this->write($this->casePath($key, 'claim'), $metadata);
    }

    public function claimMetadata(string $key): array
    {
        return self::read($this->casePath($key, 'claim'), 2048);
    }

    /** The caller holds the replay lock across source validation and this write. */
    public function saveArchiveTrainingReference(string $step, array $record): string
    {
        $path = $this->casePath($step, 'reference');
        $limit = 65536;
        if (strlen(self::json($record)) >= $limit) throw new RuntimeException('ledger_reference_size');
        if (self::present($path)) {
            if (self::read($path, $limit) !== $record) throw new RuntimeException('ledger_reference_conflict');
            return 'already_saved';
        }
        $this->write($path, $record);
        return 'saved';
    }

    public function recover(?string $key, int $now): bool
    {
        if ($key === null || !$this->seen($key) || self::present($this->casePath($key, 'receipt'))) return false;
        $this->finish($key, 'unknown', $now, null);
        return true;
    }

    /** @param null|array{reason: string, body: string} $rejection */
    public function finish(string $key, string $state, int $now, ?int $elapsedMs, ?array $proposal = null,
        ?string $baselineAction = null, ?array $rejection = null, array $inferenceMetrics = []): void
    {
        $receipt = ['state'=>$state, 'finished_at'=>$now, 'elapsed_ms'=>$elapsedMs];
        if ($inferenceMetrics !== []) $receipt['inference_metrics'] = $inferenceMetrics;
        if ($proposal !== null) {
            $day = intdiv($now, 86400);
            $resultDirectory = $this->ensureResultDirectory($day);
            $this->write($resultDirectory . '/' . $key . '.json', $proposal);
            $receipt['result_day'] = $day;
            $receipt['result_expires_at'] = ($day + self::RETENTION_DAYS) * 86400;
            $receipt['qwen_next_action'] = $proposal['next_action'];
            $receipt['action_matches_baseline'] = $baselineAction === null ? null : $proposal['next_action'] === $baselineAction;
        }
        $receiptPath = $this->casePath($key, 'receipt');
        if ($state === 'invalid_response' && $rejection !== null) {
            $receipt['rejection_reason'] = $rejection['reason'];
            $receipt['rejection_response_bytes'] = strlen($rejection['body']);
            $receipt['rejection_raw_saved'] = false;
            if ($receipt['rejection_response_bytes'] <= self::MAX_REJECTED_BODY_BYTES) {
                try {
                    $day = intdiv($now, 86400);
                    $directory = $this->ensureResultDirectory($day);
                    // Rejected bodies are never addressable as drafts. Base64 preserves invalid UTF-8.
                    $this->write($directory . '/' . $key . '.rejected.json', [
                        'reason'=>$rejection['reason'],
                        'response_base64'=>base64_encode($rejection['body']),
                    ]);
                    $receipt['rejection_raw_saved'] = true;
                    $receipt['rejection_day'] = $day;
                    $receipt['rejection_expires_at'] = ($day + self::RETENTION_DAYS) * 86400;
                } catch (RuntimeException $ignored) {
                    // Optional evidence must not change the terminal outcome or replay the call.
                }
            }
        }
        $this->write($receiptPath, $receipt);
    }

    /** At most 64 removals per tick, with a durable daily cursor after downtime. */
    public function prune(int $now): void
    {
        $expireThrough = intdiv($now, 86400) - self::RETENTION_DAYS;
        $path = $this->directory . '/prune.json';
        if (!self::present($path)) {
            // Initialize before the first result is created.
            $this->write($path, ['through'=>$expireThrough]);
            return;
        }
        $saved = self::read($path, 256);
        $through = $saved['through'] ?? null;
        if (!is_int($through) || $through < 0) throw new RuntimeException('ledger_prune_invalid');
        $remaining = 64;
        while ($through < $expireThrough && $remaining > 0) {
            $directory = $this->resultDirectory($through + 1);
            if (self::present($directory)) {
                $remaining = $this->pruneDay($directory, $remaining);
                if ($remaining === 0) break;
            }
            $through++;
            $remaining--;
        }
        if ($through !== $saved['through']) $this->write($path, ['through'=>$through], true);
    }

    private function pruneDay(string $directory, int $remaining): int
    {
        if (!self::privateDirectory($directory) || ($handle = @opendir($directory)) === false) {
            throw new RuntimeException('ledger_prune_directory_invalid');
        }
        try {
            while ($remaining > 0 && ($name = readdir($handle)) !== false) {
                if ($name === '.' || $name === '..') continue;
                $path = $directory . '/' . $name;
                if (preg_match('/\A(?:[a-f0-9]{64}(?:\.rejected)?\.json|\.shadow-[a-f0-9]{32}\.tmp)\z/D', $name) !== 1
                    || !self::privateFile($path) || !@unlink($path)) {
                    throw new RuntimeException('ledger_prune_file_invalid');
                }
                $remaining--;
            }
        } finally {
            closedir($handle);
        }
        if ($remaining > 0 && !@rmdir($directory)) throw new RuntimeException('ledger_prune_failed');
        return $remaining;
    }

    private function ensureResultDirectory(int $day): string
    {
        $directory = $this->resultDirectory($day);
        if (!self::present($directory) && !@mkdir($directory, 0700)) {
            throw new RuntimeException('ledger_result_directory_unavailable');
        }
        if (!self::privateDirectory($directory)) {
            throw new RuntimeException('ledger_result_directory_invalid');
        }
        return $directory;
    }

    private function resultDirectory(int $day): string
    {
        return $this->directory . '/results-' . $day;
    }

    private function casePath(string $key, string $kind): string
    {
        if (!self::digest($key)) throw new RuntimeException('ledger_key_invalid');
        return $this->directory . '/' . $key . '.' . $kind . '.json';
    }

    private function write(string $path, array $value, bool $replace = false): void
    {
        if (self::present($path) && (!$replace || !self::privateFile($path))) {
            throw new RuntimeException('ledger_target_invalid');
        }
        $temporary = dirname($path) . '/.shadow-' . bin2hex(random_bytes(16)) . '.tmp';
        $bytes = self::json($value) . "\n";
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) throw new RuntimeException('ledger_write_unavailable');
        try {
            if (!self::privateFile($temporary) || fwrite($handle, $bytes) !== strlen($bytes)
                || !fflush($handle) || !fsync($handle) || !@rename($temporary, $path)) {
                throw new RuntimeException('ledger_write_failed');
            }
        } finally {
            fclose($handle);
            if (is_file($temporary)) @unlink($temporary);
        }
    }

    public static function present(string $path): bool
    {
        clearstatcache(true, $path);
        return @lstat($path) !== false;
    }

    public static function privateFile(string $path): bool
    {
        clearstatcache(true, $path);
        $st = @lstat($path);
        return $st !== false && ($st['mode'] & 0177777) === 0100600 && $st['nlink'] === 1;
    }

    public static function privateDirectory(string $path): bool
    {
        clearstatcache(true, $path);
        $st = @lstat($path);
        return $st !== false && ($st['mode'] & 0177777) === 0040700 && realpath($path) === $path;
    }

    public static function read(string $path, int $limit): array
    {
        if (!self::privateFile($path)) throw new RuntimeException('shadow_file_invalid');
        $bytes = @file_get_contents($path, false, null, 0, $limit + 1);
        if (!is_string($bytes) || strlen($bytes) > $limit) throw new RuntimeException('shadow_read_failed');
        $value = json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($value) || array_is_list($value)) throw new RuntimeException('shadow_file_invalid');
        return $value;
    }

    public static function digest(mixed $value, int $length = 64): bool
    {
        return is_string($value) && strlen($value) === $length && ctype_xdigit($value) && strtolower($value) === $value;
    }

    public static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 32);
    }
}

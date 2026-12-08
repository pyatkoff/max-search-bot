<?php

declare(strict_types=1);

require_once __DIR__ . '/ManagerQwenShadowService.php';

/** Bounded, read-only view of the existing private comparison receipts. */
final class ManagerQwenShadowPilotStatus
{
    private const MAX_DIRECTORY_ENTRIES = 256;
    private const MAX_CLAIMS = 64;
    private const LANES = ['manual', 'prepared'];
    private const TERMINAL_STATES = ['ready', 'unknown', 'invalid_response', 'revoked', 'unsupported_input'];

    public static function read(string $appRoot): array
    {
        $directory = dirname($appRoot, 2) . '/private/manager-qwen-shadow';
        $config = $directory . '/config.json';
        try {
            if (ManagerQwenShadowLedger::present($directory)
                && (!ManagerQwenShadowLedger::privateDirectory($directory) || !is_readable($directory)
                    || !is_executable($directory))) {
                return ['mode'=>'invalid'];
            }
            if (!ManagerQwenShadowLedger::present($config)) return ['mode'=>'closed'];
            $settings = ManagerQwenShadowService::settings($config, $appRoot);
            // An existing opt-in cohort does not activate the all-manager pilot.
            if (($settings['manager_ids'] ?? null) !== 'all') return ['mode'=>'closed'];
            return ['mode'=>'all'] + self::summarize($settings['ledger_dir']);
        } catch (Throwable $ignored) {
            return ['mode'=>'invalid'];
        }
    }

    /** Project only numeric fields from an already validated synthetic completion. */
    public static function syntheticMeasurement(string $response, int $elapsedMs): array
    {
        $body = json_decode($response, true, 12, JSON_THROW_ON_ERROR);
        $measurement = ['elapsed_ms'=>$elapsedMs];
        foreach (['prompt_tokens', 'completion_tokens'] as $name) {
            $value = $body['usage'][$name] ?? null;
            $measurement[$name] = is_int($value) && $value >= 0 ? $value : null;
        }
        foreach (['prompt_ms', 'predicted_ms', 'prompt_per_second', 'predicted_per_second'] as $name) {
            $value = $body['timings'][$name] ?? null;
            $measurement[$name] = (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0
                ? $value : null;
        }
        return $measurement;
    }

    private static function summarize(string $directory): array
    {
        if (!ManagerQwenShadowLedger::privateDirectory($directory) || ($handle = @opendir($directory)) === false) {
            return ['coverage'=>'unavailable'];
        }
        $summary = array_fill_keys(self::LANES, array_fill_keys([...self::TERMINAL_STATES, 'pending'], 0));
        $actionCounts = array_fill_keys(self::LANES, ['agrees'=>0, 'differs'=>0, 'unknown'=>0]);
        $latencies = array_fill_keys(self::LANES, []);
        $coverage = 'complete';
        $invalid = 0;
        $entries = 0;
        $claims = 0;
        try {
            while (($entry = readdir($handle)) !== false) {
                if ($entry === '.' || $entry === '..') continue;
                if (++$entries > self::MAX_DIRECTORY_ENTRIES) {
                    $coverage = 'bounded';
                    break;
                }
                if (!preg_match('/\A([a-f0-9]{64})\.claim\.json\z/D', $entry, $parts)) continue;
                if (++$claims > self::MAX_CLAIMS) {
                    $coverage = 'bounded';
                    break;
                }
                try {
                    $claim = ManagerQwenShadowLedger::read($directory . '/' . $entry, 4096);
                    $lane = $claim['lane'] ?? null;
                    if (!in_array($lane, self::LANES, true)
                        || !ManagerQwenShadowLedger::digest($claim['baseline_id'] ?? null, $lane === 'manual' ? 32 : 64)
                        || !ManagerQwenShadowLedger::digest($claim['input_sha256'] ?? null)
                        || !ManagerQwenShadowLedger::digest($claim['context_revision'] ?? null)
                        || !ManagerQwenShadowLedger::digest($claim['contract_revision'] ?? null)
                        || !is_int($claim['started_at'] ?? null)) {
                        throw new RuntimeException('invalid_claim');
                    }
                    $receipt = self::readReceipt($directory . '/' . $parts[1] . '.receipt.json');
                    $state = $receipt['state'] ?? 'pending';
                    $summary[$lane][$state]++;
                    if ($state !== 'ready') continue;
                    $agreement = match ($receipt['action_matches_baseline'] ?? null) {
                        true => 'agrees',
                        false => 'differs',
                        default => 'unknown',
                    };
                    $actionCounts[$lane][$agreement]++;
                    if ($receipt['elapsed_ms'] !== null) $latencies[$lane][] = $receipt['elapsed_ms'];
                } catch (Throwable $ignored) {
                    $invalid++;
                }
            }
        } finally {
            closedir($handle);
        }

        $readyComparison = [];
        foreach (self::LANES as $lane) {
            $readyComparison[$lane] = [
                'action'=>$actionCounts[$lane],
                'latency_ms'=>self::latencySummary($latencies[$lane]),
            ];
        }

        // Entries appear in filesystem order. At a cap, counts are lower bounds and
        // latency percentiles describe only the observed sample.
        // Atomic appends can appear during this observation. No draft bodies are read.
        return ['coverage'=>$coverage, 'invalid_pairs'=>$invalid, 'lanes'=>$summary,
            'ready_comparison'=>$readyComparison];
    }

    private static function latencySummary(array $samples): array
    {
        $count = count($samples);
        if ($count === 0) return ['sample_count'=>0, 'median'=>null, 'p90'=>null];

        sort($samples, SORT_NUMERIC);
        $lower = $samples[intdiv($count - 1, 2)];
        $upper = $samples[intdiv($count, 2)];
        return [
            'sample_count'=>$count,
            // Whole milliseconds, rounding down a half-millisecond midpoint.
            'median'=>$lower + intdiv($upper - $lower, 2),
            'p90'=>$samples[(int)ceil($count * 0.9) - 1],
        ];
    }

    private static function readReceipt(string $path): ?array
    {
        if (!ManagerQwenShadowLedger::present($path)) return null;
        $receipt = ManagerQwenShadowLedger::read($path, 1024);
        $state = $receipt['state'] ?? null;
        if (!in_array($state, self::TERMINAL_STATES, true) || !is_int($receipt['finished_at'] ?? null)
            || !array_key_exists('elapsed_ms', $receipt) || ($receipt['elapsed_ms'] !== null
                && (!is_int($receipt['elapsed_ms']) || $receipt['elapsed_ms'] < 0))
            || ($state === 'ready' && !is_int($receipt['result_day'] ?? null))) {
            throw new RuntimeException('invalid_receipt');
        }
        return $receipt;
    }
}

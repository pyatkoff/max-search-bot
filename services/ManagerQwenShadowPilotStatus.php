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

    private static function summarize(string $directory): array
    {
        if (!ManagerQwenShadowLedger::privateDirectory($directory) || ($handle = @opendir($directory)) === false) {
            return ['coverage'=>'unavailable'];
        }
        $summary = array_fill_keys(self::LANES, array_fill_keys([...self::TERMINAL_STATES, 'pending'], 0));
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
                    $state = self::receiptState($directory . '/' . $parts[1] . '.receipt.json');
                    $summary[$lane][$state]++;
                } catch (Throwable $ignored) {
                    $invalid++;
                }
            }
        } finally {
            closedir($handle);
        }

        // Entries appear in filesystem order. At a cap, counts are lower bounds.
        // Atomic appends can appear during this observation. No draft bodies are read.
        return ['coverage'=>$coverage, 'invalid_pairs'=>$invalid, 'lanes'=>$summary];
    }

    private static function receiptState(string $path): string
    {
        if (!ManagerQwenShadowLedger::present($path)) return 'pending';
        $receipt = ManagerQwenShadowLedger::read($path, 1024);
        $state = $receipt['state'] ?? null;
        if (!in_array($state, self::TERMINAL_STATES, true) || !is_int($receipt['finished_at'] ?? null)
            || !array_key_exists('elapsed_ms', $receipt) || ($receipt['elapsed_ms'] !== null
                && (!is_int($receipt['elapsed_ms']) || $receipt['elapsed_ms'] < 0))
            || ($state === 'ready' && !is_int($receipt['result_day'] ?? null))) {
            throw new RuntimeException('invalid_receipt');
        }
        return $state;
    }
}

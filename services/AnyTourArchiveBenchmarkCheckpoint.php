<?php

declare(strict_types=1);

require_once __DIR__ . '/AnyTourArchiveBenchmarkPilot.php';

/** The caller holds the APP pilot's exclusive lock across load, collection and commit. */
final class AnyTourArchiveBenchmarkCheckpoint
{
    private const LIMIT = 32 * 1024 * 1024;
    private const NAME = '/\Apilot-[0-9]{8}-[0-9]{6}-[a-f0-9]{12}\.jsonl\z/D';

    public function __construct(
        private readonly string $directory,
        private readonly string $contract,
        private readonly int $target,
    ) {
        if (!ManagerQwenShadowLedger::privateDirectory($directory)) {
            throw new RuntimeException('benchmark_directory_invalid');
        }
    }

    public static function contract(string $key): string
    {
        $inputs = ['archive-pilot-resume-v1', hash('sha256', $key)];
        foreach ([
            __FILE__,
            __DIR__ . '/AnyTourArchiveBenchmarkPilot.php',
            __DIR__ . '/VirtualReplySourceReader.php',
            __DIR__ . '/VirtualReplySampling.php',
            __DIR__ . '/ManagerAiTextRedactor.php',
            __DIR__ . '/ManagerExternalBenchmarkTextRedactor.php',
        ] as $path) {
            $hash = hash_file('sha256', $path);
            if ($hash === false) throw new RuntimeException('benchmark_contract_unavailable');
            $inputs[] = $hash;
        }
        return hash('sha256', implode("\n", $inputs));
    }

    public function load(bool $resume, int $initialAfter = 0): array
    {
        $files = glob($this->directory . '/pilot-*.jsonl');
        if ($files === false || count($files) > 1) throw new RuntimeException('benchmark_output_ambiguous');
        $state = $this->directory . '/state.json';
        $pending = $this->directory . '/state.pending.json';
        $hasState = ManagerQwenShadowLedger::present($state);
        $hasPending = ManagerQwenShadowLedger::present($pending);
        if (!$resume && ($files || $hasState || $hasPending)) throw new RuntimeException('benchmark_output_exists');
        if ($resume && !$files && !$hasState && !$hasPending) throw new RuntimeException('benchmark_output_missing');

        if ($hasPending) {
            $next = ManagerQwenShadowLedger::read($pending, 65536);
            $target = $this->path($next['filename'] ?? null);
            if (($next['contract'] ?? null) !== $this->contract) throw new RuntimeException('benchmark_contract_changed');
            $bytes = ManagerQwenShadowLedger::present($target) ? self::readOutput($target) : '';
            $digest = hash('sha256', $bytes);
            $this->validate($next, $bytes, $digest === ($next['output_sha256'] ?? null));
            if (ManagerQwenShadowLedger::present($target) && $digest === $next['output_sha256']) {
                // Both files contain the proposed generation. Publish only its checkpoint.
                $this->writeAtomically($state, ManagerQwenShadowLedger::json($next) . "\n");
            } elseif ($digest !== ($next['previous_sha256'] ?? null)) {
                throw new RuntimeException('benchmark_checkpoint_diverged');
            }
            if (!unlink($pending)) throw new RuntimeException('benchmark_checkpoint_cleanup');
        }

        if (ManagerQwenShadowLedger::present($state)) {
            $current = ManagerQwenShadowLedger::read($state, 65536);
            $path = $this->path($current['filename'] ?? null);
            if ($files !== [$path]) throw new RuntimeException('benchmark_output_mismatch');
            $bytes = self::readOutput($path);
            $this->validate($current, $bytes);
            return ['state' => $current, 'bytes' => $bytes];
        }

        $bytes = $files ? self::readOutput($files[0]) : '';
        $cases = [];
        foreach ($this->index($bytes) as $caseId => $category) {
            $cases[$caseId] = ['category' => $category, 'peer' => null, 'fallback' => false];
        }
        $filename = $files ? basename($files[0]) : 'pilot-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.jsonl';
        $current = $this->snapshot($filename, $bytes, $initialAfter, 0, $cases, hash('sha256', $bytes));
        $this->validate($current, $bytes);
        return ['state' => $current, 'bytes' => $bytes];
    }

    public function commit(array $loaded, array $result): void
    {
        $current = $loaded['state'];
        $legacy = in_array(null, array_column($current['cases'], 'peer'), true);
        $resolved = $result['summary']['stop'] === 'legacy_reconciled';
        $bytes = $loaded['bytes'];
        foreach ($result['rows'] as $row) {
            $bytes .= ManagerQwenShadowLedger::json($row) . "\n";
        }
        if (strlen($bytes) > self::LIMIT) throw new RuntimeException('benchmark_output_size');
        $next = $this->snapshot(
            $current['filename'], $bytes,
            $legacy ? 0 : $result['after'],
            $legacy && !$resolved ? $result['after'] : 0,
            $result['cases'], $current['output_sha256']
        );
        $this->validate($next, $bytes);
        $encoded = ManagerQwenShadowLedger::json($next) . "\n";
        $pending = $this->directory . '/state.pending.json';
        $this->writeAtomically($pending, $encoded);
        $output = $this->path($next['filename']);
        if ($next['output_sha256'] !== $next['previous_sha256'] || !ManagerQwenShadowLedger::present($output)) {
            // Atomic replace appends logically while keeping the existing filename and bytes.
            $this->writeAtomically($output, $bytes);
        }
        $this->writeAtomically($this->directory . '/state.json', $encoded);
        if (!unlink($pending)) throw new RuntimeException('benchmark_checkpoint_cleanup');
    }

    private function snapshot(
        string $filename, string $bytes, int $after, int $legacyAfter, array $cases, string $before
    ): array {
        return [
            'contract' => $this->contract, 'filename' => $filename, 'target' => $this->target,
            'last_scanned_id' => $after, 'legacy_after' => $legacyAfter, 'quota_counts' => $this->counts($cases),
            'cases' => $cases, 'previous_sha256' => $before, 'output_sha256' => hash('sha256', $bytes),
        ];
    }

    private function validate(array $state, string $bytes, bool $checkOutput = true): void
    {
        if (($state['contract'] ?? null) !== $this->contract || ($state['target'] ?? null) !== $this->target) {
            throw new RuntimeException('benchmark_contract_changed');
        }
        if (!is_int($state['last_scanned_id'] ?? null) || $state['last_scanned_id'] < 0
            || !is_int($state['legacy_after'] ?? null) || $state['legacy_after'] < 0
            || !self::digest($state['previous_sha256'] ?? null) || !self::digest($state['output_sha256'] ?? null)
            || !is_array($state['cases'] ?? null) || count($state['cases']) > $this->target) {
            throw new RuntimeException('benchmark_checkpoint_invalid');
        }
        $counts = $this->counts($state['cases']);
        if ($counts !== ($state['quota_counts'] ?? null) || max($counts) > intdiv($this->target, count($counts))) {
            throw new RuntimeException('benchmark_quota_invalid');
        }
        if ($checkOutput) {
            $expected = array_map(static fn(array $case): string => $case['category'], $state['cases']);
            if (hash('sha256', $bytes) !== $state['output_sha256'] || $this->index($bytes) !== $expected) {
                throw new RuntimeException('benchmark_output_mismatch');
            }
        }
    }

    private function counts(array $cases): array
    {
        $counts = array_fill_keys(AnyTourArchiveBenchmarkPilot::CATEGORIES, 0);
        $seen = [];
        foreach ($cases as $caseId => $case) {
            if (!self::digest($caseId) || !is_array($case) || !isset($counts[$case['category'] ?? ''])
                || !is_bool($case['fallback'] ?? null) || !array_key_exists('peer', $case)
                || ($case['fallback'] && $case['category'] !== 'details')) {
                throw new RuntimeException('benchmark_case_invalid');
            }
            $peer = $case['peer'];
            if ($peer !== null) {
                if (!self::digest($peer) || isset($seen[$peer])) throw new RuntimeException('benchmark_duplicate_peer');
                $seen[$peer] = true;
            }
            $counts[$case['category']]++;
        }
        return $counts;
    }

    private function index(string $bytes): array
    {
        if ($bytes === '') return [];
        if (!str_ends_with($bytes, "\n")) throw new RuntimeException('benchmark_output_incomplete');
        $index = [];
        foreach (explode("\n", substr($bytes, 0, -1)) as $line) {
            $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            $id = $row['case_id'] ?? null;
            $category = $row['category'] ?? null;
            if (!self::digest($id) || isset($index[$id]) || !in_array($category, AnyTourArchiveBenchmarkPilot::CATEGORIES, true)) {
                throw new RuntimeException('benchmark_row_invalid');
            }
            $index[$id] = $category;
        }
        return $index;
    }

    private function path(mixed $name): string
    {
        if (!is_string($name) || !preg_match(self::NAME, $name)) throw new RuntimeException('benchmark_filename_invalid');
        return $this->directory . '/' . $name;
    }

    private static function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
    }

    private static function readOutput(string $path): string
    {
        if (!ManagerQwenShadowLedger::privateFile($path)) throw new RuntimeException('benchmark_output_mode');
        $bytes = file_get_contents($path, false, null, 0, self::LIMIT + 1);
        if ($bytes === false || strlen($bytes) > self::LIMIT) throw new RuntimeException('benchmark_output_size');
        return $bytes;
    }

    private function writeAtomically(string $path, string $bytes): void
    {
        if (ManagerQwenShadowLedger::present($path) && !ManagerQwenShadowLedger::privateFile($path)) {
            throw new RuntimeException('benchmark_write_target');
        }
        $temporary = $this->directory . '/.pilot-' . bin2hex(random_bytes(12)) . '.tmp';
        $handle = fopen($temporary, 'xb');
        if ($handle === false) throw new RuntimeException('benchmark_write_open');
        try {
            if (!ManagerQwenShadowLedger::privateFile($temporary) || fwrite($handle, $bytes) !== strlen($bytes)
                || !fflush($handle) || !fsync($handle) || !rename($temporary, $path)) {
                throw new RuntimeException('benchmark_write_failed');
            }
        } finally {
            fclose($handle);
            if (is_file($temporary)) unlink($temporary);
        }
    }
}

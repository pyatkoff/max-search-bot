<?php

declare(strict_types=1);

require_once __DIR__ . '/AnyTourArchiveQwenReplay.php';

/** Bounded, read-only view over the APP archive replay worker's private receipts. */
final class AnyTourArchiveQwenReplayReader
{
    private const LOG_BYTES = 98304;
    private const BASELINE = AnyTourArchiveQwenReplay::MODELS[0];
    private const MAX_RECENT = 12;
    private const MAX_RESULTS_PER_DAY = 151;
    private const STATES = ['ready', 'source_changed', 'invalid_response', 'unknown', 'busy',
        'slot_consumed', 'archive_caught_up', 'no_candidate', 'tick_failed'];

    private const FAILURE_STAGES = ['ledger', 'bridge', 'project', 'sampling',
        'comparison_config', 'source_scan', 'replay', 'unclassified'];

    public function __construct(private string $directory) {}

    public static function forApp(string $root): self
    {
        return new self(dirname($root, 2) . '/private/anytour-archive-qwen-replay');
    }

    public function status(int $now, string $authorizationKey, int $limit = self::MAX_RECENT): array
    {
        $base = ['ok'=>true, 'project_key'=>'anytour', 'worker'=>'app_archive_replay', 'model'=>'qwen4-anytour'];
        if (!ManagerQwenShadowLedger::present($this->directory)) {
            return $base + ['status'=>'not_installed'];
        }
        $this->requireDirectory();
        $start = intdiv($now - 22 * 3600, 86400) * 86400 + 22 * 3600;
        $end = $start + 5 * 3600;
        $counts = array_fill_keys(self::STATES, 0);
        $terminalTicks = array_fill_keys(AnyTourArchiveQwenReplay::MODELS,
            array_fill_keys(['ready', 'source_changed', 'invalid_response', 'unknown'], 0));
        $failures = array_fill_keys(self::FAILURE_STAGES, 0);
        $scanned = 0;
        $recoveredUnknown = 0;
        $last = null;
        foreach ($this->ticks() as $tick) {
            $at = $tick['observed_at'] ?? null;
            $state = $tick['state'] ?? null;
            if (!is_int($at) || $at < $start || $at >= $end || $at > $now
                || !is_string($state) || !isset($counts[$state])) continue;
            $counts[$state]++;
            if ($state === 'tick_failed') {
                $stage = $tick['stage'] ?? null;
                $failures[is_string($stage) && isset($failures[$stage]) ? $stage : 'unclassified']++;
            }
            $model = $tick['model'] ?? self::BASELINE;
            if (is_string($model) && isset($terminalTicks[$model][$state])) $terminalTicks[$model][$state]++;
            if (is_int($tick['scanned'] ?? null) && $tick['scanned'] >= 0 && $tick['scanned'] <= 24) {
                $scanned += $tick['scanned'];
            }
            if (($tick['recovered_unknown'] ?? false) === true) $recoveredUnknown++;
            if ($last === null || $at >= $last['at']) $last = ['at'=>$at, 'state'=>$state];
        }

        $ready = $this->readyReceipts($start, min($end, $now + 1));
        $recent = [];
        foreach (array_slice($ready, 0, min(self::MAX_RECENT, $limit)) as $case) {
            $recent[] = ['review_ref'=>self::reference($case['key'], $authorizationKey),
                'finished_at'=>gmdate(DATE_ATOM, $case['at']), 'model'=>$case['model']];
        }
        return $base + [
            'status'=>$last === null ? 'waiting_for_tick' : 'observed',
            'window'=>['start'=>gmdate(DATE_ATOM, $start), 'end'=>gmdate(DATE_ATOM, $end), 'active'=>$now < $end],
            'last_tick'=>$last === null ? null : ['at'=>gmdate(DATE_ATOM, $last['at']), 'state'=>$last['state']],
            'tick_states'=>$counts, 'tick_failures_by_stage'=>$failures, 'archive_rows_scanned'=>$scanned, 'interrupted_attempts_recovered'=>$recoveredUnknown,
            'ready_steps'=>count(array_unique(array_column($ready, 'step'))),
            'ready_steps_all_local_models'=>$this->completeLocalSteps($ready),
            'dialogues_with_ready_steps'=>count(array_unique(array_column($ready, 'dialogue'))),
            'models'=>$this->modelMetrics($ready, $terminalTicks),
            'quality_reviews'=>['status'=>'not_recorded', 'count'=>null],
            'recent_ready'=>$recent,
        ];
    }

    public function readCase(string $reference, int $now, string $authorizationKey, callable $sourceStillAllowed): array
    {
        $unavailable = ['ok'=>false, 'project_key'=>'anytour', 'status'=>'case_unavailable'];
        $key = substr($reference, 0, 64);
        if (!ManagerQwenShadowLedger::digest($key)
            || !hash_equals(self::reference($key, $authorizationKey), $reference)) return $unavailable;
        return $this->readRetainedCase($key, $now, $sourceStillAllowed);
    }

    /** Internal APP callers must supply current source and cohort authorization. */
    public function readRetainedCase(string $key, int $now, callable $sourceStillAllowed): array
    {
        $unavailable = ['ok'=>false, 'project_key'=>'anytour', 'status'=>'case_unavailable'];
        if (!ManagerQwenShadowLedger::digest($key)
            || !ManagerQwenShadowLedger::present($this->directory)) return $unavailable;
        $this->requireDirectory();
        $receiptPath = $this->directory . '/' . $key . '.receipt.json';
        if (!ManagerQwenShadowLedger::present($receiptPath)) return $unavailable;
        $receipt = ManagerQwenShadowLedger::read($receiptPath, 2048);
        if (($receipt['state'] ?? null) !== 'ready' || !is_int($receipt['result_day'] ?? null)
            || !is_int($receipt['result_expires_at'] ?? null) || $receipt['result_expires_at'] <= $now
            || !is_int($receipt['finished_at'] ?? null) || $receipt['finished_at'] > $now
            || $receipt['result_day'] !== intdiv($receipt['finished_at'], 86400)) return $unavailable;
        $claim = $this->claim($key);
        if (!$sourceStillAllowed($key, $claim)) return $unavailable;
        $resultDir = $this->directory . '/results-' . $receipt['result_day'];
        if (!ManagerQwenShadowLedger::privateDirectory($resultDir)) return $unavailable;
        $path = $resultDir . '/' . $key . '.json';
        if (!ManagerQwenShadowLedger::present($path)) return $unavailable;
        $result = ManagerQwenShadowLedger::read($path, 24576);
        $encoded = $result['archive_model_input'] ?? null;
        if (!is_string($encoded) || strlen($encoded) > 10000
            || !ManagerQwenShadowLedger::digest($claim['input_sha256'] ?? null)
            || !hash_equals($claim['input_sha256'], hash('sha256', $encoded))) return $unavailable;
        $input = json_decode($encoded, true, 12, JSON_THROW_ON_ERROR);
        $rawContext = $input['messages'][1]['content'] ?? null;
        $model = $claim['model'] ?? null;
        if (!in_array($model, AnyTourArchiveQwenReplay::MODELS, true) || ($input['model'] ?? null) !== $model
            || ($input['messages'][1]['role'] ?? null) !== 'user'
            || !is_string($rawContext)) return $unavailable;
        $context = json_decode($rawContext, true, 12, JSON_THROW_ON_ERROR);
        $draft = $result['draft'] ?? null;
        $proposal = ['next_action'=>$result['next_action'] ?? null, 'draft'=>$draft, 'rationale'=>$result['rationale'] ?? null];
        if (!is_array($context['messages'] ?? null) || !array_is_list($context['messages']) || !$context['messages']
            || $proposal['next_action'] !== ($receipt['qwen_next_action'] ?? null)
            || !is_string($proposal['next_action']) || !is_string($proposal['rationale'])
            || ($draft !== null && !is_string($draft)) || !$sourceStillAllowed($key, $claim)) return $unavailable;
        return ['ok'=>true, 'project_key'=>'anytour', 'status'=>'ready', 'model'=>$model,
            'finished_at'=>gmdate(DATE_ATOM, $receipt['finished_at']), 'elapsed_ms'=>$receipt['elapsed_ms'] ?? null,
            'context'=>$context, 'proposal'=>$proposal];
    }

    private function requireDirectory(): void
    {
        if (!ManagerQwenShadowLedger::privateDirectory($this->directory)) {
            throw new RuntimeException('archive_replay_read_unavailable');
        }
    }

    private function ticks(): array
    {
        $path = $this->directory . '/cron.log';
        if (!ManagerQwenShadowLedger::present($path)) return [];
        if (!ManagerQwenShadowLedger::privateFile($path)) throw new RuntimeException('archive_replay_log_unavailable');
        $file = @fopen($path, 'rb');
        if ($file === false) throw new RuntimeException('archive_replay_log_unavailable');
        try {
            $stat = fstat($file);
            if ($stat === false) throw new RuntimeException('archive_replay_log_unavailable');
            $offset = max(0, $stat['size'] - self::LOG_BYTES);
            if (fseek($file, $offset) !== 0) throw new RuntimeException('archive_replay_log_unavailable');
            $bytes = stream_get_contents($file, min(self::LOG_BYTES, $stat['size']));
            if (!is_string($bytes)) throw new RuntimeException('archive_replay_log_unavailable');
        } finally {
            fclose($file);
        }
        $lines = explode("\n", $bytes);
        array_pop($lines); // A concurrently appended, incomplete line is not a receipt.
        if ($offset > 0) array_shift($lines);
        $ticks = [];
        foreach ($lines as $line) {
            if ($line === '' || strlen($line) > 512) continue;
            $tick = json_decode($line, true, 8);
            if (is_array($tick)) $ticks[] = $tick;
        }
        return $ticks;
    }

    private function readyReceipts(int $start, int $end): array
    {
        $ready = [];
        for ($day = intdiv($start, 86400); $day <= intdiv($end - 1, 86400); $day++) {
            $directory = $this->directory . '/results-' . $day;
            if (!ManagerQwenShadowLedger::present($directory)) continue;
            if (!ManagerQwenShadowLedger::privateDirectory($directory)) {
                throw new RuntimeException('archive_replay_read_unavailable');
            }
            $count = 0;
            foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $file) {
                if (preg_match('/\A([a-f0-9]{64})\.json\z/D', $file->getFilename(), $matches) !== 1) continue;
                if (++$count > self::MAX_RESULTS_PER_DAY) throw new RuntimeException('archive_replay_result_limit');
                $key = $matches[1];
                $path = $this->directory . '/' . $key . '.receipt.json';
                if (!ManagerQwenShadowLedger::present($path) || !ManagerQwenShadowLedger::privateFile($file->getPathname())) continue;
                $receipt = ManagerQwenShadowLedger::read($path, 2048);
                $at = $receipt['finished_at'] ?? null;
                if (($receipt['state'] ?? null) !== 'ready' || !is_int($at) || $at < $start || $at >= $end
                    || !is_int($receipt['result_expires_at'] ?? null) || $receipt['result_expires_at'] < $end) continue;
                $claim = $this->claim($key);
                $dialogue = $claim['dialogue_key'] ?? null;
                $model = $claim['model'] ?? self::BASELINE;
                $step = $claim['step_key'] ?? ($model === self::BASELINE ? $key : null);
                if (ManagerQwenShadowLedger::digest($dialogue) && ManagerQwenShadowLedger::digest($step)
                    && in_array($model, AnyTourArchiveQwenReplay::MODELS, true)) {
                    $ready[] = ['key'=>$key, 'at'=>$at, 'dialogue'=>$dialogue, 'step'=>$step, 'model'=>$model,
                        'elapsed_ms'=>$receipt['elapsed_ms'] ?? null,
                        'inference_metrics'=>$receipt['inference_metrics'] ?? []];
                }
            }
        }
        usort($ready, static fn(array $a, array $b): int => ($b['at'] <=> $a['at']) ?: strcmp($a['key'], $b['key']));
        return $ready;
    }

    private function completeLocalSteps(array $ready): int
    {
        $modelsByStep = [];
        foreach ($ready as $case) $modelsByStep[$case['step']][$case['model']] = true;
        return count(array_filter($modelsByStep,
            static fn(array $models): bool => count($models) === count(AnyTourArchiveQwenReplay::MODELS)));
    }

    private function modelMetrics(array $ready, array $terminalTicks): array
    {
        $byModel = array_fill_keys(AnyTourArchiveQwenReplay::MODELS, []);
        foreach ($ready as $case) $byModel[$case['model']][] = $case;
        $metrics = [];
        foreach ($byModel as $model => $cases) {
            $elapsed = self::percentiles(array_column($cases, 'elapsed_ms'));
            $inference = array_column($cases, 'inference_metrics');
            $metrics[$model] = [
                'ready_steps'=>count(array_unique(array_column($cases, 'step'))),
                'dialogues_with_ready_steps'=>count(array_unique(array_column($cases, 'dialogue'))),
                'recorded_terminal_ticks'=>$terminalTicks[$model],
                'timing_samples'=>$elapsed['samples'],
                'ready_elapsed_ms_p50'=>$elapsed['p50'],
                'ready_elapsed_ms_p90'=>$elapsed['p90'],
                'request_ms'=>self::percentiles(array_column($inference, 'request_ms')),
                'completion_tokens'=>self::percentiles(array_column($inference, 'completion_tokens')),
                'generation_tokens_per_second'=>self::percentiles(array_column($inference, 'generation_tokens_per_second')),
            ];
        }
        return $metrics;
    }

    /** Missing provider fields leave their own sample count at zero. */
    private static function percentiles(array $values): array
    {
        $samples = array_values(array_filter($values, static fn(mixed $value): bool =>
            (is_int($value) || is_float($value)) && is_finite($value) && $value >= 0));
        sort($samples, SORT_NUMERIC);
        $count = count($samples);
        return ['samples'=>$count,
            'p50'=>$count ? $samples[(int)ceil($count * 0.5) - 1] : null,
            'p90'=>$count ? $samples[(int)ceil($count * 0.9) - 1] : null];
    }

    private function claim(string $key): array
    {
        return (new ManagerQwenShadowLedger($this->directory))->claimMetadata($key);
    }

    private static function reference(string $key, string $authorizationKey): string
    {
        return $key . '.' . hash_hmac('sha256', "anytour.archive.qwen.review.v1\n" . $key, $authorizationKey);
    }
}

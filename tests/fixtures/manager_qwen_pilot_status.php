<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/services/ManagerQwenShadowPilotStatus.php';

function qwenPilotStatusCheck(bool $condition, string $reason): void
{
    if (!$condition) throw new RuntimeException($reason);
}

function qwenPilotStatusClaim(string $lane): array
{
    return [
        'lane'=>$lane,
        'baseline_id'=>str_repeat('a', $lane === 'manual' ? 32 : 64),
        'input_sha256'=>str_repeat('b', 64),
        'context_revision'=>str_repeat('c', 64),
        'contract_revision'=>str_repeat('d', 64),
        'started_at'=>1800000000,
    ];
}

function qwenPilotStatusRemove(string $directory): void
{
    foreach (scandir($directory) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $path = $directory . '/' . $entry;
        if (is_dir($path) && !is_link($path)) qwenPilotStatusRemove($path);
        else unlink($path);
    }
    rmdir($directory);
}

function qwenPilotStatusFromCli(string $app, string $ignoredEnvironmentConfig): array
{
    $repo = dirname(__DIR__, 2);
    mkdir($app . '/tools', 0700);
    mkdir($app . '/services', 0700);
    foreach (['ManagerQwenShadowPilotStatus.php', 'ManagerQwenShadowService.php',
        'ManagerQwenShadowLedger.php', 'ManagerAiTextRedactor.php'] as $name) {
        copy($repo . '/services/' . $name, $app . '/services/' . $name);
    }
    $entry = $app . '/tools/manager_qwen_shadow.php';
    copy($repo . '/tools/manager_qwen_shadow.php', $entry);
    $process = proc_open([PHP_BINARY, $entry, 'pilot-status'],
        [1=>['pipe', 'w'], 2=>['pipe', 'w']], $pipes, null, ['ANYTOUR_QWEN_SHADOW_CONFIG'=>$ignoredEnvironmentConfig]);
    qwenPilotStatusCheck(is_resource($process), 'cannot start fixture CLI');
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    qwenPilotStatusCheck(proc_close($process) === 0 && $err === '', 'fixture CLI failed');
    return json_decode($out, true, 12, JSON_THROW_ON_ERROR);
}

$oldUmask = umask(0077);
$fixture = realpath(sys_get_temp_dir()) . '/manager-qwen-status-' . bin2hex(random_bytes(6));
mkdir($fixture, 0700);
try {
    $app = $fixture . '/www/app';
    $private = $fixture . '/private/manager-qwen-shadow';
    mkdir($app, 0700, true);
    qwenPilotStatusCheck(ManagerQwenShadowPilotStatus::read($app) === ['mode'=>'closed'], 'missing switch closes pilot');
    mkdir($private, 0700, true);
    $config = $private . '/config.json';
    $ledgerDir = $private . '/ledger';
    mkdir($ledgerDir, 0700);
    $settings = ['enabled'=>true, 'model_id'=>'qwen4-anytour', 'transport'=>'epyc_ssh',
        'ledger_dir'=>$ledgerDir, 'manager_ids'=>'all'];
    $configure = static function (array $changes = []) use ($config, $settings): void {
        file_put_contents($config, ManagerQwenShadowLedger::json(array_replace($settings, $changes)));
    };
    $configure(['enabled'=>false]);
    qwenPilotStatusCheck(ManagerQwenShadowPilotStatus::read($app) === ['mode'=>'closed'], 'disabled switch closes pilot');
    $configure(['manager_ids'=>[7]]);
    qwenPilotStatusCheck(ManagerQwenShadowPilotStatus::read($app) === ['mode'=>'closed'], 'existing subset is outside all-mode');
    $configure();
    chmod($config, 0644);
    qwenPilotStatusCheck(ManagerQwenShadowPilotStatus::read($app) === ['mode'=>'invalid'], 'public config is invalid');
    chmod($config, 0600);
    $empty = ManagerQwenShadowPilotStatus::read($app);
    qwenPilotStatusCheck($empty['mode'] === 'all' && $empty['coverage'] === 'complete'
        && $empty['invalid_pairs'] === 0 && $empty['lanes']['manual']['ready'] === 0
        && $empty['lanes']['prepared']['ready'] === 0
        && $empty['ready_comparison']['manual']['latency_ms'] === ['sample_count'=>0, 'median'=>null, 'p90'=>null],
        'all-mode config is valid with an empty ledger and unmeasured latency');

    $now = 1800000000;
    $ledger = new ManagerQwenShadowLedger($ledgerDir);
    $fixtureCases = [
        ['manual', 'ready', 76, 'clarify'],
        ['manual', 'ready', 101, 'check_offer'],
        ['manual', 'ready', null, null],
        ['prepared', 'ready', 65, null],
        ['prepared', 'ready', 90, 'check_offer'],
        ['prepared', 'unknown', 53000, null],
        ['manual', 'pending', null, null],
        ['manual', 'invalid_response', 51000, null],
        ['prepared', 'revoked', 50000, null],
        ['manual', 'unsupported_input', null, null],
    ];
    foreach ($fixtureCases as $index => [$lane, $state, $elapsed, $baselineAction]) {
        $key = hash('sha256', 'fixture-case-' . $index);
        $ledger->claim($key, qwenPilotStatusClaim($lane));
        if ($state === 'pending') continue;
        $body = $state === 'ready'
            ? ['next_action'=>'clarify', 'draft'=>'PRIVATE_DRAFT_FIXTURE', 'rationale'=>'PRIVATE_REASON_FIXTURE'] : null;
        $ledger->finish($key, $state, $now + 5, $elapsed, $body, $baselineAction);
        if ($state === 'ready' && $elapsed === null) {
            $receiptPath = $ledgerDir . '/' . $key . '.receipt.json';
            $legacyReceipt = ManagerQwenShadowLedger::read($receiptPath, 1024);
            unset($legacyReceipt['action_matches_baseline']);
            file_put_contents($receiptPath, ManagerQwenShadowLedger::json($legacyReceipt));
        }
    }
    $invalidKey = hash('sha256', 'fixture-invalid');
    $ledger->claim($invalidKey, qwenPilotStatusClaim('manual'));
    file_put_contents($ledgerDir . '/' . $invalidKey . '.receipt.json', '{"state":"unknown"}');
    $orphan = hash('sha256', 'fixture-orphan');
    $ledger->finish($orphan, 'unknown', $now + 1, null);
    $before = scandir($ledgerDir);
    $status = ManagerQwenShadowPilotStatus::read($app);
    qwenPilotStatusCheck($status === [
        'mode'=>'all', 'coverage'=>'complete', 'invalid_pairs'=>1,
        'lanes'=>[
            'manual'=>['ready'=>3, 'unknown'=>0, 'invalid_response'=>1, 'revoked'=>0, 'unsupported_input'=>1, 'pending'=>1],
            'prepared'=>['ready'=>2, 'unknown'=>1, 'invalid_response'=>0, 'revoked'=>1, 'unsupported_input'=>0, 'pending'=>0],
        ],
        'ready_comparison'=>[
            'manual'=>[
                'action'=>['agrees'=>1, 'differs'=>1, 'unknown'=>1],
                'latency_ms'=>['sample_count'=>2, 'median'=>88, 'p90'=>101],
            ],
            'prepared'=>[
                'action'=>['agrees'=>0, 'differs'=>1, 'unknown'=>1],
                'latency_ms'=>['sample_count'=>2, 'median'=>77, 'p90'=>90],
            ],
        ],
    ], 'state counts stay separate from ready action agreement and observed latency');
    qwenPilotStatusCheck(scandir($ledgerDir) === $before && !file_exists($ledgerDir . '/tick.lock'), 'status leaves private ledger intact');
    qwenPilotStatusCheck(qwenPilotStatusFromCli($app, $fixture . '/not-a-valid-config.json') === $status,
        'CLI uses the fixed private config and emits only the aggregate without an application bootstrap');

    $body = ManagerQwenShadowLedger::json($status);
    foreach (['PRIVATE_DRAFT_FIXTURE', 'PRIVATE_REASON_FIXTURE', $invalidKey, (string)$now, $ledgerDir,
        'input_sha256', 'baseline_id', 'manager_ids'] as $value) {
        qwenPilotStatusCheck(!str_contains($body, $value), 'case data escaped the aggregate');
    }

    $boundedDir = $private . '/bounded-ledger';
    mkdir($boundedDir, 0700);
    $boundedLedger = new ManagerQwenShadowLedger($boundedDir);
    $configure(['ledger_dir'=>$boundedDir]);
    for ($index = 0; $index < 65; $index++) {
        $key = hash('sha256', 'oversized-claim-set-' . $index);
        $boundedLedger->claim($key, qwenPilotStatusClaim('manual'));
    }
    $bounded = ManagerQwenShadowPilotStatus::read($app);
    qwenPilotStatusCheck($bounded['coverage'] === 'bounded' && $bounded['lanes']['manual']['pending'] === 64
        && $bounded['lanes']['prepared']['ready'] === 0, 'claim cap reports lower bounds');

    $largeDir = $private . '/large-directory';
    mkdir($largeDir, 0700);
    $configure(['ledger_dir'=>$largeDir]);
    for ($index = 0; $index < 257; $index++) file_put_contents($largeDir . '/unrelated-' . $index, '');
    $large = ManagerQwenShadowPilotStatus::read($app);
    qwenPilotStatusCheck($large['coverage'] === 'bounded' && $large['lanes']['manual']['ready'] === 0,
        'directory cap cannot turn an incomplete zero into confirmed absence');

    $metrics = ManagerQwenShadowPilotStatus::syntheticMeasurement(ManagerQwenShadowLedger::json([
        'choices'=>[['message'=>['content'=>'PRIVATE_DRAFT_FIXTURE']]],
        'usage'=>['prompt_tokens'=>235, 'completion_tokens'=>80, 'unknown'=>11],
        'timings'=>['prompt_ms'=>800, 'predicted_ms'=>10000, 'prompt_per_second'=>'invalid',
            'predicted_per_second'=>8, 'unknown'=>'PRIVATE_EXTRA_FIXTURE'],
    ]), 11000);
    qwenPilotStatusCheck($metrics === [
        'elapsed_ms'=>11000, 'prompt_tokens'=>235, 'completion_tokens'=>80, 'prompt_ms'=>800,
        'predicted_ms'=>10000, 'prompt_per_second'=>null, 'predicted_per_second'=>8,
    ], 'synthetic diagnostics only expose known numeric fields');
    $legacyMetrics = ManagerQwenShadowPilotStatus::syntheticMeasurement('{}', 11000);
    qwenPilotStatusCheck($legacyMetrics['elapsed_ms'] === 11000 && $legacyMetrics['completion_tokens'] === null
        && $legacyMetrics['predicted_per_second'] === null, 'older providers can omit model metrics');

    echo "Manager Qwen pilot status regression: ok\n";
} finally {
    qwenPilotStatusRemove($fixture);
    umask($oldUmask);
}

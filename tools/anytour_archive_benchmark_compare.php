<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc !== 1) {
    fwrite(STDERR, "Usage: php tools/anytour_archive_benchmark_compare.php\n");
    exit(2);
}
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);

require_once dirname(__DIR__) . '/services/ManagerQwenShadowLedger.php';
require_once dirname(__DIR__) . '/services/ManagerQwenSshTransport.php';

function comparisonCases(string $directory): array
{
    $files = glob($directory . '/pilot-*.jsonl');
    if (!is_array($files) || count($files) !== 1
        || !preg_match('/\Apilot-[0-9]{8}-[0-9]{6}-[a-f0-9]{12}\.jsonl\z/D', basename($files[0]))
        || !ManagerQwenShadowLedger::privateFile($files[0])) {
        throw new RuntimeException('input');
    }

    $input = fopen($files[0], 'rb');
    if ($input === false) throw new RuntimeException('input_open');
    $cases = [];
    try {
        for ($row = 1; $row <= 11; $row++) {
            $line = fgets($input, 1048577);
            if ($line === false || !str_ends_with($line, "\n")) throw new RuntimeException('input_rows');
            if ($row === 7) continue;

            $case = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            $id = $case['case_id'] ?? null;
            $messages = $case['frozen_payload'] ?? null;
            if (!ManagerQwenShadowLedger::digest($id) || isset($cases[$id])
                || !is_array($messages) || !array_is_list($messages) || count($messages) !== 2
                || !is_string($case['human_manager_reply'] ?? null)
                || trim($case['human_manager_reply']) === '') {
                throw new RuntimeException('input_case');
            }
            foreach (['system', 'user'] as $index => $role) {
                $message = $messages[$index];
                if (!is_array($message) || count($message) !== 2 || ($message['role'] ?? null) !== $role
                    || !is_string($message['content'] ?? null) || trim($message['content']) === '') {
                    throw new RuntimeException('input_message');
                }
            }
            $cases[$id] = ['messages' => $messages, 'manager' => $case['human_manager_reply']];
        }
    } finally {
        fclose($input);
    }
    return $cases;
}

function comparisonAnswer(?string $raw, string $alias): array
{
    $response = $raw === null ? null : json_decode($raw, true, 32);
    if (($response['model'] ?? null) !== $alias) {
        return ['state' => $raw === null ? 'unavailable' : 'invalid', 'tokens' => null, 'answer' => null];
    }
    $answer = $response['choices'][0]['message']['content'] ?? null;
    $value = is_string($answer) ? json_decode($answer, true, 12) : null;
    $action = $value['next_action'] ?? null;
    $draft = $value['draft'] ?? null;
    $hasDraft = is_string($draft) && trim($draft) !== '';
    $valid = is_array($value) && count($value) === 3 && array_key_exists('draft', $value)
        && is_string($value['rationale'] ?? null) && trim($value['rationale']) !== ''
        && in_array($action, ['clarify', 'answer_question', 'check_offer', 'prepare_selection', 'no_contact'], true)
        && ($draft === null || $hasDraft)
        && (!in_array($action, ['clarify', 'answer_question'], true) || $hasDraft)
        && ($action !== 'no_contact' || $draft === null);
    $tokens = $response['usage']['completion_tokens'] ?? null;
    return [
        'state' => $raw === null ? 'unavailable' : ($valid ? 'valid' : 'invalid'),
        'tokens' => is_int($tokens) && $tokens >= 0 ? $tokens : null,
        'answer' => is_string($answer) ? $answer : null,
    ];
}

function comparisonPercentile(array $samples, float $percentile): ?int
{
    if ($samples === []) return null;
    sort($samples, SORT_NUMERIC);
    return $samples[(int) ceil(count($samples) * $percentile) - 1];
}

$stage = 'input';
try {
    $private = dirname(__DIR__, 3) . '/private';
    $directory = $private . '/anytour-archive-benchmark-v2';
    if (!ManagerQwenShadowLedger::privateDirectory($directory)) throw new RuntimeException('input_directory');

    $aliases = ['qwen4-anytour', 'qwen35-4B', 'qwen35-9B'];
    $options = [
        'temperature' => 0, 'max_tokens' => 420, 'stream' => false,
        'chat_template_kwargs' => ['enable_thinking' => false],
        'response_format' => ['type' => 'json_object'],
    ];
    $cases = comparisonCases($directory);
    $payloads = [];
    foreach ($cases as $id => $case) {
        foreach ($aliases as $alias) {
            $payloads[$id][$alias] = ManagerQwenShadowLedger::json(
                ['model' => $alias, 'messages' => $case['messages']] + $options
            );
            if (strlen($payloads[$id][$alias]) > 10000) throw new RuntimeException('input_size');
        }
    }

    $stage = 'transport';
    $bridge = $private . '/manager-qwen-shadow';
    $ssh = ManagerQwenSshTransport::fromFiles($bridge . '/bridge_ed25519', $bridge . '/bridge_known_hosts');
    if ($ssh === null) throw new RuntimeException('transport_unavailable');
    foreach ($aliases as $alias) {
        $probe = ManagerQwenShadowLedger::json([
            'model' => $alias, 'messages' => [['role' => 'user', 'content' => 'Return a JSON object with ok=true.']],
            'max_tokens' => 32,
        ] + $options);
        $reply = comparisonAnswer($ssh('/v1/chat/completions', $probe, 80000), $alias);
        if ($reply['answer'] === null) throw new RuntimeException('transport_probe');
    }

    $stage = 'comparison';
    $metrics = array_fill_keys($aliases, ['valid' => 0, 'invalid' => 0, 'unavailable' => 0, 'ms' => [], 'tokens' => []]);
    $review = [];
    foreach (array_keys($cases) as $index => $id) {
        $candidates = [['source' => 'manager', 'answer' => $cases[$id]['manager']]];
        for ($offset = 0; $offset < count($aliases); $offset++) {
            $alias = $aliases[($index + $offset) % count($aliases)];
            $started = hrtime(true);
            $response = comparisonAnswer($ssh('/v1/chat/completions', $payloads[$id][$alias], 80000), $alias);
            $elapsed = (int) round((hrtime(true) - $started) / 1000000);
            $state = $response['state'];
            $metrics[$alias][$state]++;
            if ($state === 'valid') $metrics[$alias]['ms'][] = $elapsed;
            if ($response['tokens'] !== null) $metrics[$alias]['tokens'][] = $response['tokens'];
            $candidates[] = ['source' => $alias, 'answer' => $response['answer']];
        }

        shuffle($candidates);
        $review[$id] = [
            'messages' => $cases[$id]['messages'],
            'candidates' => array_column($candidates, 'answer'),
            'source_order' => array_column($candidates, 'source'),
        ];
    }

    $stage = 'result';
    $output = $directory . '/qwen-comparison-' . bin2hex(random_bytes(6)) . '.json';
    $file = fopen($output, 'xb');
    if ($file === false) throw new RuntimeException('result_open');
    try {
        $result = ManagerQwenShadowLedger::json($review) . "\n";
        if (fwrite($file, $result) !== strlen($result) || !fflush($file)) {
            throw new RuntimeException('result_write');
        }
    } finally {
        fclose($file);
    }

    $summary = [];
    foreach ($metrics as $alias => $metric) {
        $summary[$alias] = [
            'valid' => $metric['valid'], 'invalid' => $metric['invalid'], 'unavailable' => $metric['unavailable'],
            'valid_elapsed_ms_p50' => comparisonPercentile($metric['ms'], 0.5),
            'valid_elapsed_ms_p90' => comparisonPercentile($metric['ms'], 0.9),
            'completion_token_samples' => count($metric['tokens']),
            'completion_tokens_p50' => comparisonPercentile($metric['tokens'], 0.5),
        ];
    }
    echo ManagerQwenShadowLedger::json(['cases' => count($cases), 'models' => $summary]) . "\n";
} catch (Throwable $ignored) {
    fwrite(STDERR, "archive_comparison_failed stage=$stage\n");
    exit(1);
}

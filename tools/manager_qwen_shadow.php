<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$command = $argv[1] ?? '';
if (count($argv) !== 2 || !in_array($command, ['tick', 'probe', 'probe-ssh', 'smoke-ssh', 'pilot-status'], true)) {
    fwrite(STDERR, "Usage: php tools/manager_qwen_shadow.php tick|probe|probe-ssh|smoke-ssh|pilot-status\n");
    exit(2);
}

require_once dirname(__DIR__) . '/services/ManagerQwenShadowService.php';

if ($command === 'pilot-status') {
    require_once dirname(__DIR__) . '/services/ManagerQwenShadowPilotStatus.php';
    $status = ManagerQwenShadowPilotStatus::read(dirname(__DIR__));
    echo json_encode($status, JSON_THROW_ON_ERROR) . "\n";
    exit($status['mode'] === 'invalid' || ($status['coverage'] ?? null) === 'unavailable' ? 1 : 0);
}

if ($command === 'probe') {
    echo ManagerQwenShadowService::probe() . "\n";
    exit;
}

try {
    $root = dirname(__DIR__);
    $isSshProbe = $command === 'probe-ssh' || $command === 'smoke-ssh';
    $settings = $isSshProbe ? null : ManagerQwenShadowService::settings(getenv('ANYTOUR_QWEN_SHADOW_CONFIG'), $root);
    $request = null;
    if ($isSshProbe || ($settings['transport'] ?? null) === 'epyc_ssh') {
        require_once $root . '/services/ManagerQwenSshTransport.php';
        $directory = dirname($root, 2) . '/private/manager-qwen-shadow';
        $ssh = ManagerQwenSshTransport::fromFiles($directory . '/bridge_ed25519', $directory . '/bridge_known_hosts');
        if ($isSshProbe) {
            $status = $ssh === null ? 'unavailable' : ManagerQwenShadowService::probe(
                static fn(string $path): ?string => $ssh($path, null, 1200)
            );
            echo 'MANAGER_QWEN_SSH=' . $status . "\n";
            if ($status !== 'ready') exit(1);
            if ($command === 'smoke-ssh') {
                require_once $root . '/services/ManagerQwenShadowPilotStatus.php';
                $response = null;
                $start = hrtime(true);
                $status = ManagerQwenShadowService::syntheticSmoke(
                    static function (string $path, string $payload, int $timeoutMs) use ($ssh, &$response): ?string {
                        $response = $ssh($path, $payload, $timeoutMs);
                        return $response;
                    }
                );
                $elapsedMs = (int) round((hrtime(true) - $start) / 1000000);
                echo 'MANAGER_QWEN_SYNTHETIC=' . $status . "\n";
                if ($status !== 'ready' || !is_string($response)) exit(1);
                $measurement = ManagerQwenShadowPilotStatus::syntheticMeasurement($response, $elapsedMs);
                echo 'MANAGER_QWEN_SYNTHETIC_METRICS=' . json_encode($measurement, JSON_THROW_ON_ERROR) . "\n";
            }
            exit;
        }
        if ($ssh === null) throw new RuntimeException('shadow_transport_unavailable');
        $request = static fn(string $payload): ?string => $ssh('/v1/chat/completions', $payload, 80000);
    }
    $result = ManagerQwenShadowService::tick($settings, static function () use ($root, $settings): ManagerQwenShadowBaselineReader {
        require_once $root . '/config.php';
        require_once $root . '/services/ManagerQwenShadowBaselineReader.php';
        if (ProjectConfig::projectId() !== 'anytour') throw new RuntimeException('shadow_project_invalid');
        ProjectAccessService::initializeReadOnly();
        return new ManagerQwenShadowBaselineReader(ConversationDb::connection(), $settings['manager_ids']);
    }, $request);
    echo json_encode($result, JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $ignored) {
    // The underlying errors can contain private paths, SQL parameters, or provider text.
    fwrite(STDERR, "manager_qwen_shadow_tick_failed\n");
    exit(1);
}

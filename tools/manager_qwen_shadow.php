<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (($argv[1] ?? '') !== 'tick' || count($argv) !== 2) {
    fwrite(STDERR, "Usage: php tools/manager_qwen_shadow.php tick\n");
    exit(2);
}

require_once dirname(__DIR__) . '/services/ManagerQwenShadowService.php';

try {
    $root = dirname(__DIR__);
    $settings = ManagerQwenShadowService::settings(getenv('ANYTOUR_QWEN_SHADOW_CONFIG'), $root);
    $result = ManagerQwenShadowService::tick($settings, static function () use ($root, $settings): ManagerQwenShadowBaselineReader {
        require_once $root . '/config.php';
        require_once $root . '/services/ManagerQwenShadowBaselineReader.php';
        if (ProjectConfig::projectId() !== 'anytour') throw new RuntimeException('shadow_project_invalid');
        ProjectAccessService::initializeReadOnly();
        return new ManagerQwenShadowBaselineReader(ConversationDb::connection(), $settings['manager_ids']);
    });
    echo json_encode($result, JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $ignored) {
    // The underlying errors can contain private paths, SQL parameters, or provider text.
    fwrite(STDERR, "manager_qwen_shadow_tick_failed\n");
    exit(1);
}

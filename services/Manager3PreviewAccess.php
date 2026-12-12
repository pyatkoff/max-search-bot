<?php
declare(strict_types=1);

/** Closed M3.1 presentation only. No account grant, business data or writer. */
final class Manager3PreviewAccess
{
    private static function privateDirectory(string $app): string
    {
        return dirname($app).'/max-search-bot-private-logs';
    }

    public static function allowed(string $app, ?array $manager, int $actor): bool
    {
        if ($actor < 1 || !$manager || (int)($manager['id'] ?? 0) !== $actor ||
            (int)($manager['is_active'] ?? 0) !== 1 ||
            !is_array($manager['projects'] ?? null) ||
            !in_array('anytour', array_column($manager['projects'], 'project_key'), true)) return false;
        $directory = self::privateDirectory($app);
        $path = $directory.'/manager3-preview-allowlist.json';
        if (realpath($directory) !== $directory || is_link($path) || !is_file($path)) return false;
        $raw = @file_get_contents($path, false, null, 0, 8193);
        if (!is_string($raw) || strlen($raw) > 8192) return false;
        $config = json_decode($raw, true, 8);
        if (!is_array($config) || array_keys($config) !== ['schema','manager_ids'] ||
            $config['schema'] !== 'anytour.manager3-preview.v1' ||
            !is_array($config['manager_ids']) || !array_is_list($config['manager_ids']) ||
            count($config['manager_ids']) > 64) return false;
        $ids = $config['manager_ids'];
        foreach ($ids as $id) if (!is_int($id) || $id < 1) return false;
        return count(array_unique($ids)) === count($ids) && in_array($actor, $ids, true);
    }

    public static function serve(string $app): void
    {
        // PHP's session cache limiter may replace the pre-session header.
        // Keep the protected preview explicitly no-store without changing Manager2 session policy.
        header('Cache-Control: no-store');
        try {
            $actor = ManagerHttp::managerId();
            if ($actor <= 0) { self::refuse(); return; }
            ProjectAccessService::initializeReadOnly();
            if (!self::allowed($app, ManagerHttp::manager(), $actor)) { self::refuse(); return; }
            // The demo template needs only immutable asset URLs. Do not block
            // another Manager request on filesystem reads or asset checksums.
            session_write_close();
            require_once $app.'/services/Manager3WorkspaceAssets.php';
            require_once $app.'/manager3/workspace.php';
            $release = Manager3WorkspaceAssets::active($app);
            // Resolve exact asset URLs before emitting any HTML.
            $css = Manager3WorkspaceAssets::href($app, 'manager3.css', $release);
            $js = Manager3WorkspaceAssets::href($app, 'manager3.js', $release);
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') manager3Render($css, $js);
        } catch (Throwable $ignored) {
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            http_response_code(503);
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><meta charset="utf-8"><title>Manager3</title><p>Предпросмотр недоступен.</p><a href="/manager2/">Открыть рабочий кабинет</a>';
        }
    }

    private static function refuse(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        header('Location: /manager/', true, 302);
    }
}

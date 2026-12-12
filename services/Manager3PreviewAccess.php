<?php
declare(strict_types=1);

/** Authenticated shell only. Each passive request rechecks admission separately. */
final class Manager3PreviewAccess
{
    public static function allowed(?array $manager, int $actor): bool
    {
        return $actor > 0 && $manager !== null
            && (string)($manager['id'] ?? '') === (string)$actor
            && (int)($manager['is_active'] ?? 0) === 1
            && ManagerHttp::isAdmin($manager)
            && is_array($manager['projects'] ?? null)
            && in_array('anytour', array_column($manager['projects'], 'project_key'), true);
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
            if (!self::allowed(ManagerHttp::manager(), $actor)) { self::refuse(); return; }
            // The protected template needs only immutable asset URLs. Do not block
            // another Manager request on filesystem reads or asset checksums.
            session_write_close();
            require_once $app.'/services/Manager3WorkspaceAssets.php';
            require_once $app.'/manager3/workspace.php';
            $release = Manager3WorkspaceAssets::active($app);
            // Resolve exact asset URLs before emitting any HTML.
            $css = Manager3WorkspaceAssets::href($app, 'manager3.css', $release);
            $js = Manager3WorkspaceAssets::href($app, 'manager3.js', $release);
            $readerCss = Manager3WorkspaceAssets::href($app, 'reader.css', null);
            $readerJs = Manager3WorkspaceAssets::href($app, 'reader.js', null);
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') manager3Render($css, $js, $readerCss, $readerJs);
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

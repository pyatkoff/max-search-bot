<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerSentSelectionPage.php';

/** One detached CLI attempt, bound to the exact outgoing INSERT. No queue scan or retry. */
final class ManagerSentSelectionDispatch
{
    // No context, exceptions, identifiers or message content. Best effort only.
    public static function metric(int $code): void
    {
        try {
            if (function_exists('syslog')) @syslog(LOG_INFO, 'qq.capture.v1 code='.$code);
        } catch (Throwable $ignored) {}
    }

    public static function binding(int $id, int $conversation, string $platform, string $manager,
        string $native, string $text, string $metadata): ?string
    {
        if ($id < 1 || $conversation < 1 || !in_array($platform, ['max','telegram'], true)
            || (int)$manager < 1 || (string)(int)$manager !== $manager
            || !ManagerSentSelectionPage::eligible($text)) return null;
        return hash('sha256', json_encode([$id,$conversation,$platform,$manager,$native,$text,$metadata], JSON_THROW_ON_ERROR));
    }

    public static function defer(PDO $pdo, int $id, int $conversation, string $platform, string $manager,
        string $native, string $text, string $metadata): void
    {
        $binding = self::binding($id, $conversation, $platform, $manager, $native, $text, $metadata);
        if ($binding === null) { self::metric(1); return; }
        if (PHP_SAPI === 'cli') { self::metric(2); return; }
        if (!function_exists('exec') || !is_executable('/usr/bin/php')
            || !is_executable('/usr/bin/timeout')) { self::metric(3); return; }
        // A calculation can still be in its caller's transaction. By shutdown it
        // must be closed. An aborted INSERT cannot pass the worker's source check.
        register_shutdown_function(static function () use ($pdo, $id, $binding): void {
            try {
                if ($pdo->inTransaction()) { self::metric(4); return; }
                $script = escapeshellarg(dirname(__DIR__).'/tools/manager_sent_selection.php');
                @exec('/usr/bin/timeout -s KILL 7s /usr/bin/php '.$script.' '.$id.' '.escapeshellarg($binding)
                    .' </dev/null >/dev/null 2>&1 &', $output, $status);
                self::metric($status === 0 ? 6 : 5);
            } catch (Throwable $ignored) {
                self::metric(5);
                // Optional evidence never changes the already delivered message or its receipt.
            }
        });
    }
}

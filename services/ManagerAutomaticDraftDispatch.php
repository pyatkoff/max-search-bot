<?php

declare(strict_types=1);

/** Schedule the APP worker without loading model clients into the webhook. */
final class ManagerAutomaticDraftDispatch
{
    private static ?array $inbound = null;

    public static function rememberInbound(int $conversationId,int $messageId): void
    {
        self::$inbound = [$conversationId,$messageId];
    }

    /** Called at the provider ACK, with only the committed conversation ID retained. */
    public static function afterResponse(bool $flushForOtherWork = false): void
    {
        $inbound = self::$inbound;
        self::$inbound = null;
        if (($inbound === null && !$flushForOtherWork) || !function_exists('fastcgi_finish_request')) return;
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (fastcgi_finish_request() && $inbound !== null) self::dispatch(...$inbound);
    }

    public static function dispatch(int $conversationId,int $messageId=0): void
    {
        if ($conversationId < 1 || $messageId < 0 || !is_executable('/usr/bin/php') || !function_exists('exec')) return;
        $script = escapeshellarg(dirname(__DIR__).'/tools/manager_prepared_replies.php');
        @exec('/usr/bin/php '.$script.' open '.$conversationId.' '.$messageId.' </dev/null >/dev/null 2>&1 &');
    }
}

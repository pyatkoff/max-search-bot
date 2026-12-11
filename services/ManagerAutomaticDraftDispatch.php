<?php

declare(strict_types=1);

require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/ManagerGhostTriggerLatency.php';

/** Schedule the APP worker without loading model clients into the webhook. */
final class ManagerAutomaticDraftDispatch
{
    public const INBOUND_QUIET_MS = 300;

    private static ?array $inbound = null;

    public static function rememberInbound(int $conversationId,int $messageId,int $savedMs,string $status): void
    {
        self::$inbound = [$conversationId,$messageId,$savedMs,match($status){'manager'=>'mine','waiting_manager'=>'waiting',default=>null}];
    }

    /** High-resolution server stamps for the native webhook latency measurement. */
    public static function stampWebhookMessage(array $metadata, int $recordedMs, int $receivedMs): array
    {
        return ConversationRecordClock::stamp($metadata,intdiv($recordedMs,1000))+['_webhook_clock_ms'=>[$receivedMs,$recordedMs]];
    }

    public static function webhookMilliseconds(?string $json): ?array
    {
        $seconds = ConversationRecordClock::read($json);
        if ($seconds === null) return null;
        $clock = json_decode($json,true,32)['_webhook_clock_ms'] ?? null;
        if (!is_array($clock) || !array_is_list($clock) || count($clock)!==2
            || !is_int($clock[0]) || !is_int($clock[1]) || intdiv($clock[1],1000)!==$seconds
            || $clock[0]>$clock[1] || $clock[1]-$clock[0]>120_000) return null;
        return ['received_ms'=>$clock[0],'recorded_ms'=>$clock[1]];
    }

    /** Called at the provider ACK, with only the committed conversation ID retained. */
    public static function afterResponse(bool $flushForOtherWork = false): void
    {
        $inbound = self::$inbound;
        self::$inbound = null;
        if (($inbound === null && !$flushForOtherWork) || !function_exists('fastcgi_finish_request')) return;
        try {
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            if (fastcgi_finish_request() && $inbound !== null) self::dispatch(...$inbound);
        } catch (Throwable $ignored) {
            // The minute worker can use the committed input if the event path fails.
        }
    }

    public static function dispatch(int $conversationId,int $messageId=0,?int $savedMs=null,?string $lane=null): void
    {
        if ($conversationId < 1 || $messageId < 0) return;
        $canLaunch=is_executable('/usr/bin/php')&&function_exists('exec');
        $script = escapeshellarg(dirname(__DIR__).'/tools/manager_prepared_replies.php');
        $attempt=$savedMs!==null&&$messageId>0?ManagerGhostTriggerLatency::now():null;
        try {
            if($canLaunch)@exec('/usr/bin/php '.$script.' open '.$conversationId.' '.$messageId
                .($attempt===null?'':' '.$attempt).' </dev/null >/dev/null 2>&1 &');
        } finally {
            if($attempt!==null)ManagerGhostTriggerLatency::attempt($messageId,'event',$attempt,saved:$savedMs,lane:$lane);
        }
    }
}

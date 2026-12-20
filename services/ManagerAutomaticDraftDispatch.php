<?php

declare(strict_types=1);

require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/ManagerGhostTriggerLatency.php';

/** Schedule the APP worker without loading model clients into the webhook. */
final class ManagerAutomaticDraftDispatch
{
    public const INBOUND_QUIET_MS = 0;

    private static ?array $inbound = null;
    private static ?array $handoff = null;

    public static function rememberInbound(int $conversationId,int $messageId,int $savedMs,string $status,?int $managerId): void
    {
        self::$handoff = null;
        $lane=match(true){
            $status==='manager' && $managerId>0=>'mine',
            $status==='waiting_manager' && $managerId===null=>'waiting',
            default=>null,
        };
        self::$inbound = [$conversationId,$messageId,$savedMs,$lane];
    }

    /** A waiting contact can still receive a phone-flow response before the normal ACK. */
    public static function afterAttribution(string $type): void
    {
        $lane=self::$inbound[3]??null;
        if ($lane==='mine' || ($lane==='waiting' && $type==='message')) self::beforeManagerPush(self::$inbound[0]);
    }

    /** Only the successful, committed manager handoff can promote a saved AI-lane input. */
    public static function handoffCommitted(int $conversationId,string $platform): void
    {
        if (PHP_SAPI === 'cli' || self::$inbound === null || self::$inbound[0] !== $conversationId
            || self::$inbound[3] !== null || !in_array($platform,['max','telegram'],true)) return;
        self::$handoff = [$conversationId,$platform,self::$inbound[1],new \stdClass()];
        self::$inbound[3] = 'waiting';
        self::startInbound();
    }

    /** Request-local proof carried only by the greeting's private recorder metadata. */
    public static function handoffToken(int $conversationId,string $platform): ?object
    {
        $ack=self::$handoff;
        return $ack!==null&&$ack[0]===$conversationId&&$ack[1]===$platform ? $ack[3] : null;
    }

    public static function consumeHandoff(int $conversationId,string $platform,object $token): ?int
    {
        if (self::handoffToken($conversationId,$platform)!==$token) return null;
        $messageId=self::$handoff[2];
        self::$handoff=null;
        return $messageId;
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

    /** A routed message may start while the existing manager push is still being delivered. */
    public static function beforeManagerPush(int $conversationId): void
    {
        if (PHP_SAPI === 'cli' || self::$inbound === null || self::$inbound[0] !== $conversationId) return;
        self::startInbound();
    }

    /** Flush the ACK before other work, then start any input routed later in the webhook. */
    public static function afterResponse(bool $flushForOtherWork = false): void
    {
        if (self::$inbound === null && !$flushForOtherWork) return;
        try {
            if (function_exists('fastcgi_finish_request')) {
                if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
                fastcgi_finish_request();
            }
        } catch (Throwable $ignored) {
            // A response flush failure does not invalidate the committed input.
        }
        if (PHP_SAPI !== 'cli') self::startInbound();
    }

    private static function startInbound(): void
    {
        $inbound = self::$inbound;
        self::$inbound = null;
        if ($inbound === null) return;
        try {
            self::dispatch(...$inbound);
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

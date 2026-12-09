<?php

declare(strict_types=1);

/** Schedule the APP worker without loading model clients into the webhook. */
final class ManagerAutomaticDraftDispatch
{
    public static function dispatchInbound(PDO $pdo, int $conversationId, int $touristMessageId): void
    {
        $q=$pdo->prepare("SELECT 1 FROM conversations WHERE id=? AND project_key='anytour'
            AND (status IN ('ai','waiting_manager') OR (status='manager' AND manager_id>0)) AND is_test=0");
        $q->execute([$conversationId]);
        if($q->fetchColumn())self::dispatch($conversationId,$touristMessageId);
    }

    public static function dispatch(int $conversationId, int $touristMessageId = 0): void
    {
        if(!is_executable('/usr/bin/php')||!function_exists('exec'))return;
        $script=escapeshellarg(dirname(__DIR__).'/tools/manager_prepared_replies.php');
        // The minute tick is the recovery route when spawning is disabled by the host.
        @exec('/usr/bin/php '.$script.' open '.max(0,$conversationId).' '.max(0,$touristMessageId).' </dev/null >/dev/null 2>&1 &');
    }
}

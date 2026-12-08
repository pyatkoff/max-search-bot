<?php
declare(strict_types=1);

require_once __DIR__.'/ConversationControlService.php';

/** One conversation-scoped, fail-closed send boundary for Apple repair bot and manager. */
final class AppleService39ReplyFence
{
    public const MANAGER_DISPATCH = 'repair_manager_send_started';

    public static function applies(array $row): bool
    {
        return ($row['project_key'] ?? '')==='appleservice39'
            && in_array($row['channel'] ?? '',['telegram','max'],true);
    }

    public static function key(int $id): string
    {
        if($id<=0)throw new InvalidArgumentException('repair_reply_scope_invalid');
        return 'repair-first-reply:'.$id;
    }

    public static function acquire(PDO $pdo,int $id,int $wait=3): bool
    {
        if($id<=0||$pdo->inTransaction())return false;
        $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        // Existing isolated single-process SQLite fixtures have no advisory locks.
        if($driver==='sqlite')return true;
        if($driver!=='mysql')return false;
        try{
            $q=$pdo->prepare('SELECT GET_LOCK(?,?)');
            $q->execute([self::key($id),max(0,min(3,$wait))]);
            return (string)$q->fetchColumn()==='1';
        }catch(Throwable $e){return false;}
    }

    public static function release(PDO $pdo,int $id): void
    {
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')return;
        try{$q=$pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute([self::key($id)]);}catch(Throwable $e){}
    }

    public static function managerDispatchRecorded(PDO $pdo,int $id): bool
    {
        $q=$pdo->prepare("SELECT 1 FROM conversation_events WHERE conversation_id=? AND event_type=? LIMIT 1");
        $q->execute([$id,self::MANAGER_DISPATCH]);
        return (bool)$q->fetchColumn();
    }

    /** Persist the boundary before the provider call, even if its outcome is uncertain. */
    public static function markManagerDispatch(PDO $pdo,int $id,int $manager,string $kind): bool
    {
        if($pdo->inTransaction()||$id<=0||$manager<=0||!in_array($kind,['text','media'],true))return false;
        try{
            if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
                $q=$pdo->prepare('SELECT IS_USED_LOCK(?) = CONNECTION_ID()');
                $q->execute([self::key($id)]);
                if((string)$q->fetchColumn()!=='1')return false;
            }
            if(self::managerDispatchRecorded($pdo,$id))return true;
            ConversationControlService::event($id,self::MANAGER_DISPATCH,'manager',$manager,['kind'=>$kind]);
            return true;
        }catch(Throwable $e){return false;}
    }
}

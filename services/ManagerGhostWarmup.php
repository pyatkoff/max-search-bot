<?php
declare(strict_types=1);
require_once __DIR__.'/ManagerGhostHistory.php';
require_once __DIR__.'/ManagerPreparationPolicy.php';
require_once __DIR__.'/ManagerConversationService.php';
require_once __DIR__.'/ManagerDeliveryStateService.php';
require_once __DIR__.'/InternalOwnerDialogueScope.php';

/** Prepare reusable history without calling a model, fetching links or acknowledging a chat. */
final class ManagerGhostWarmup
{
    private static function eligible(): string
    {
        return "c.project_key='anytour' AND c.is_test=0 AND c.channel IN ('telegram','max')
            AND ((c.status='manager' AND c.manager_id>0) OR (c.status IN ('ai','waiting_manager') AND c.manager_id IS NULL))
            AND NOT ".InternalOwnerDialogueScope::conversationSql('c');
    }

    private static function scope(PDO $pdo,int $cid): ?array
    {
        $q=$pdo->prepare('SELECT c.manager_id,c.status,c.channel FROM conversations c WHERE c.id=? AND '.self::eligible());
        $q->execute([$cid]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||($row['channel']==='max'&&ManagerDeliveryStateService::activeFailure($cid)!==null))return null;
        $owner=(int)$row['manager_id'];
        $decision=$owner?ManagerPreparationPolicy::effective($pdo,$owner,$cid,'anytour')
            :ManagerPreparationPolicy::waitingQueueDecision($pdo,$cid,'anytour');
        if(!$decision['allowed'])return null;
        $q=$pdo->prepare("SELECT m.id FROM managers m JOIN manager_projects mp ON mp.manager_id=m.id
            JOIN projects p ON p.id=mp.project_id WHERE m.is_active=1 AND p.is_active=1 AND p.project_key='anytour' AND "
            .($owner?'m.id=?':"m.role='admin'").' ORDER BY m.id LIMIT 1');
        $q->execute($owner?[$owner]:[]);
        $actor=(int)$q->fetchColumn();
        $visible=$actor?ManagerConversationService::visibleConversation($cid,$actor):null;
        if(!$visible||$visible['project_key']!=='anytour'||(int)$visible['manager_id']!==$owner
            ||$visible['status']!==$row['status']||$visible['channel']!==$row['channel'])return null;
        return [$row,$actor,$decision['binding']];
    }

    /** One refresh per chat, outside the user request. Other SAPIs rely on the tick. */
    public static function afterResponse(int $cid): void
    {
        static $scheduled=[];
        if($cid<1||isset($scheduled[$cid])||!function_exists('fastcgi_finish_request'))return;
        $scheduled[$cid]=true;
        register_shutdown_function(static function()use($cid):void{
            try{
                if(ProjectConfig::projectId()!=='anytour')return;
                if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
                fastcgi_finish_request();
                self::refresh(ConversationDb::connection(),$cid);
            }catch(Throwable $ignored){/* The tick also reconciles missed events. */}
        });
    }

    private static function forget(PDO $pdo,int $cid): void
    {
        $q=$pdo->prepare('DELETE FROM manager_ghost_history WHERE conversation_id=?');
        $q->execute([$cid]);
    }

    /** Re-check source and policy on use even when a delayed warmer loses a race. */
    public static function refresh(PDO $pdo,int $cid): bool
    {
        try {
            if($cid<1||$pdo->inTransaction()||ProjectConfig::projectId()!=='anytour'||$pdo!==ConversationDb::connection())return false;
            ProjectAccessService::initializeReadOnly();
            $scope=self::scope($pdo,$cid);
            if($scope===null){self::forget($pdo,$cid);return false;}
            $window=ManagerGhostHistory::window($pdo,$cid);
            $history=ManagerGhostHistory::project($pdo,$cid,$window,true);
            if(!$history['records']||self::scope($pdo,$cid)!==$scope){self::forget($pdo,$cid);return false;}
            return ManagerGhostHistory::save($pdo,$cid,$window['latest'],$history['records']);
        } catch(Throwable $ignored){return false;}
    }

    /** Bounded catch-up for existing chats and missed updates, inside the existing minute tick. */
    public static function sweep(PDO $pdo): int
    {
        $count=0;
        try {
            if($pdo->inTransaction()||ProjectConfig::projectId()!=='anytour'||$pdo!==ConversationDb::connection())return 0;
            ProjectAccessService::initializeReadOnly();
            $deadline=hrtime(true)+500_000_000;
            $key="project_key='anytour' AND lane='history'";
            $cursor=$pdo->query("SELECT after_id,version FROM manager_preparation_cursors WHERE $key")->fetch(PDO::FETCH_ASSOC);
            $after=(int)($cursor['after_id']??0);
            $q=$pdo->prepare('SELECT c.id,h.latest_message_id,h.version,
                (SELECT MAX(m.id) FROM messages m WHERE m.conversation_id=c.id) AS latest
                FROM conversations c LEFT JOIN manager_ghost_history h ON h.conversation_id=c.id
                WHERE c.id>? AND (h.conversation_id IS NOT NULL OR ('.self::eligible().')) ORDER BY c.id LIMIT 40');
            $q->execute([$after]);
            $rows=$q->fetchAll(PDO::FETCH_ASSOC);
            $next=0;
            foreach($rows as $row){
                $next=(int)$row['id'];
                if($row['latest']===null){
                    if($row['latest_message_id']!==null)self::forget($pdo,$next);
                }elseif((int)$row['latest']!==(int)$row['latest_message_id']||(int)$row['version']!==ManagerGhostHistory::VERSION){
                    if(self::refresh($pdo,$next))++$count;
                }elseif(self::scope($pdo,$next)===null){
                    self::forget($pdo,$next);
                }
                if(hrtime(true)>=$deadline)break;
            }
            if($cursor){
                $q=$pdo->prepare("UPDATE manager_preparation_cursors SET after_id=?,version=version+1 WHERE $key AND version=?");
                $q->execute([$next,$cursor['version']]);
            }elseif($next>0){
                $q=$pdo->prepare("INSERT INTO manager_preparation_cursors(project_key,lane,after_id,version) VALUES('anytour','history',?,1)");
                $q->execute([$next]);
            }
        } catch(Throwable $ignored){/* The normal authorized read always works from source. */}
        return $count;
    }
}

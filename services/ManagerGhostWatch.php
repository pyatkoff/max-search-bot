<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerPreparationPolicy.php';
require_once __DIR__.'/ManagerGhostHandoff.php';
require_once __DIR__.'/ManagerGhostFocus.php';
require_once __DIR__.'/ManagerGhostSignal.php';

/** Read-only by default. Only the canonical detail/status readers may return text. */
final class ManagerGhostWatch
{
    public static function read(int $cid,int $actor,int $displayed,string $cabinet,bool $foreground=false,
        bool $awaitReady=false,?Closure $revalidate=null): ?array
    {
        if($actor<1||$cid<1||$displayed<0||ProjectConfig::projectId()!=='anytour')return null;
        // HTTP watches use server receipt time, never the end of a delayed request.
        $received=isset($_SERVER['REQUEST_METHOD'])?($_SERVER['REQUEST_TIME_FLOAT']??0):microtime(true);
        $pdo=ConversationDb::connection();
        if($pdo->inTransaction())return null;
        if($cabinet==='manager3'){
            require_once __DIR__.'/Manager3ConversationSnapshot.php';
            $access=Manager3ConversationSnapshot::watchAccess($pdo,$cid,$actor);
            if(!$access)return null;
            $owner=$access['owner'];
            $canPreview=$access['may_preview'];
        }elseif($cabinet==='manager2'){
            $c=ManagerConversationService::visibleConversation($cid,$actor);
            if(($c['project_key']??null)!=='anytour'||$c['status']!=='manager'||(int)$c['manager_id']!==$actor)return null;
            $owner=$actor;
            $canPreview=true;
        }else return null;

        // Subscribe before reading either the transcript tip or the job. A commit
        // before publication is seen by SQL, a later commit marks the slot.
        $signal=$awaitReady&&$foreground&&$displayed>0&&$owner===$actor&&$canPreview
            ?ManagerGhostSignal::listen($cid,$owner):null;
        $binding=$owner>0?"c.status='manager' AND c.manager_id=?":"c.status='waiting_manager' AND c.manager_id IS NULL";
        $q=$pdo->prepare("SELECT m.id,m.sender_type FROM conversations c
            LEFT JOIN messages m ON m.id=(SELECT MAX(t.id) FROM messages t WHERE t.conversation_id=c.id)
            WHERE c.id=? AND c.project_key='anytour' AND c.is_test=0 AND $binding");
        $q->execute($owner>0?[$cid,$owner]:[$cid]);
        $latest=$q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if($latest===false)return null;
        if($foreground&&$owner===$actor&&$canPreview){
            ManagerGhostFocus::observe($cid,$owner,$cabinet,(int)floor($received*1000));
        }
        $changed=(int)$latest['id']!==$displayed;
        $ready=false;
        if(!$changed&&$canPreview&&$displayed>0&&$latest['sender_type']!=='manager'){
            // ghost_id is set on the same commit as the usable automatic reply.
            // A hit can only request a fresh authorized read, never authorize one.
            require_once __DIR__.'/ManagerPreparedReplyService.php';
            $receipt=$latest['sender_type']==='ai'?ManagerGhostHandoff::input($pdo,$cid,$displayed):null;
            $input=$receipt??$displayed;
            if($receipt===null&&$latest['sender_type']!=='customer'){
                $q=$pdo->prepare('SELECT '.ManagerPreparationEligibility::latestSql('?',$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)));
                $q->execute([$cid]);
                $input=(int)$q->fetchColumn();
                $q->closeCursor();
                if(!$input)return compact('changed','ready');
            }
            $job=ManagerPreparedReplyService::automaticJobId($cid,$input);
            $q=$pdo->prepare("SELECT status,expires_at FROM manager_prepared_replies WHERE job_id=? AND conversation_id=? AND manager_id IN (0,?)
                AND project_key='anytour' AND purpose='background' AND (status='pending' OR (status='ready' AND ghost_id IS NOT NULL))
                AND latest_message_id IN (?,?) LIMIT 1");
            $q->execute([$job,$cid,$owner,$displayed,$receipt??$displayed]);
            $candidate=$q->fetch(PDO::FETCH_ASSOC);
            $q->closeCursor();
            $ready=($candidate['status']??null)==='ready'&&ManagerPreparationPolicy::effective($pdo,$owner,$cid,'anytour')['allowed'];
            if($signal&&($candidate['status']??null)==='pending'&&$candidate['expires_at']>gmdate('Y-m-d H:i:s')
                &&($latest['sender_type']==='customer'||$receipt!==null)&&self::recent($pdo,$cid,$input,$owner)){
                $waited=$signal->wait();
                unset($signal);
                // Never renew focus or wait a second time on the same request.
                if($revalidate!==null&&!$revalidate())return null;
                $hint=self::read($cid,$actor,$displayed,$cabinet);
                if($hint!==null&&$waited)$hint['waited']=true;
                return $hint;
            }
        }
        return compact('changed','ready');
    }

    private static function recent(PDO $pdo,int $cid,int $input,int $owner): bool
    {
        try{
            $customer=ManagerPreparationEligibility::customerSql('m',$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            $q=$pdo->prepare("SELECT m.metadata_json FROM messages m WHERE m.id=? AND m.conversation_id=? AND $customer");
            $q->execute([$input,$cid]);
            $stamp=ConversationRecordClock::read($q->fetchColumn());
            $q->closeCursor();
            $age=time()-($stamp??0);
            return $age>=0&&$age<8&&ManagerPreparationPolicy::effective($pdo,$owner,$cid,'anytour')['allowed']
                &&!$pdo->inTransaction();
        }catch(Throwable $ignored){return false;}
    }
}

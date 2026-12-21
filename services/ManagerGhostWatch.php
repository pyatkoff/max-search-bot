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
        bool $awaitReady=false,?Closure $revalidate=null,bool $deadlineHint=false,bool $includeDecision=false): ?array
    {
        $track=$deadlineHint&&$cabinet==='manager3'&&$foreground&&$awaitReady&&$revalidate!==null;
        $decisions=$includeDecision&&$foreground&&$displayed>0&&$revalidate!==null;
        $hint=self::inspect($cid,$actor,$displayed,$cabinet,$foreground,$awaitReady,$revalidate,$track,null,$decisions);
        if(empty($hint['_check_decision']))return $hint;
        // A terminal row is only a wake-up. Revalidate session, ownership, message,
        // policy and full context before returning a fixed, non-insertable action.
        if(!$revalidate())return null;
        $current=self::inspect($cid,$actor,$displayed,$cabinet,false,false,null,false,null,true);
        if(empty($current['_check_decision']))return $current;
        unset($hint['_check_decision']);
        require_once __DIR__.'/ManagerAutomaticDraftService.php';
        $status=ManagerAutomaticDraftService::suggestionStatus($cid,$actor,$displayed,false,true);
        if(!isset($status['decision']))return $hint;
        if(!$revalidate())return null;
        $after=self::inspect($cid,$actor,$displayed,$cabinet,false,false,null,false,null,true);
        if(empty($after['_check_decision']))return $after;
        return $hint+['decision'=>$status['decision']];
    }

    private static function inspect(int $cid,int $actor,int $displayed,string $cabinet,bool $foreground,
        bool $awaitReady,?Closure $revalidate,bool $track,?array $original=null,bool $decisions=false): ?array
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
            $bindingFields=$track?',manager_id,latest_message_id,context_revision,preparation_policy_revision':'';
            $inspectEmpty=$decisions&&$actor===$owner;
            if($inspectEmpty)$bindingFields.=',ghost_id IS NULL AS without_text';
            $textOnly=$inspectEmpty?'':' AND ghost_id IS NOT NULL';
            $q=$pdo->prepare("SELECT status,expires_at$bindingFields FROM manager_prepared_replies WHERE job_id=? AND conversation_id=? AND manager_id IN (0,?)
                AND project_key='anytour' AND purpose='background' AND (status='pending' OR (status='ready'$textOnly))
                AND latest_message_id IN (?,?) LIMIT 1");
            $args=[$job,$cid,$owner,$displayed,$receipt??$displayed];
            $q->execute($args);
            $candidate=$q->fetch(PDO::FETCH_ASSOC);
            $q->closeCursor();
            $ready=($candidate['status']??null)==='ready'&&ManagerPreparationPolicy::effective($pdo,$owner,$cid,'anytour')['allowed'];
            if($ready&&!empty($candidate['without_text']))return ['changed'=>false,'ready'=>false,'_check_decision'=>true];
            if(($signal||($original!==null&&$owner===$actor))&&($candidate['status']??null)==='pending'&&$candidate['expires_at']>gmdate('Y-m-d H:i:s')
                &&($latest['sender_type']==='customer'||$receipt!==null)){
                $clock=self::waitClock($pdo,$cid,$input,$owner);
                if($clock===null)return compact('changed','ready');
                $proof=$track&&$clock['received_ms']!==null?[$args,$candidate,$clock]:null;
                if($original!==null){
                    // This path is reachable only after a real hold, fresh session
                    // validation and another authorized read of the same job.
                    $hint=compact('changed','ready');
                    if($proof===$original){
                        $age=ManagerGhostTriggerLatency::now()-$clock['received_ms'];
                        if($age>=0&&$age<4700)$hint['probe_in_ms']=max(0,4660-$age);
                    }
                    return $hint;
                }
                // An indexed status check can only wake the original read. It
                // never supplies the response, even if the row is now ready.
                $waited=$signal->wait($clock['received_ms'],static function()use($q,$args):bool{
                    $q->execute($args);
                    $pending=$q->fetchColumn()==='pending';
                    $q->closeCursor();
                    return $pending;
                });
                unset($signal);
                // Never renew focus or wait a second time on the same request.
                if($revalidate!==null&&!$revalidate())return null;
                $verify=$waited&&$proof!==null;
                $hint=self::inspect($cid,$actor,$displayed,$cabinet,false,false,null,$verify,$verify?$proof:null,$decisions);
                if($hint!==null&&$waited)$hint['waited']=true;
                return $hint;
            }
        }
        return compact('changed','ready');
    }

    /** Recording gates admission. Only a verified webhook clock starts the delivery deadline. */
    private static function waitClock(PDO $pdo,int $cid,int $input,int $owner): ?array
    {
        try{
            $customer=ManagerPreparationEligibility::customerSql('m',$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            $q=$pdo->prepare("SELECT m.metadata_json FROM messages m WHERE m.id=? AND m.conversation_id=? AND $customer");
            $q->execute([$input,$cid]);
            $metadata=$q->fetchColumn();
            $q->closeCursor();
            if(!is_string($metadata))return null;
            $clock=ManagerAutomaticDraftDispatch::webhookMilliseconds($metadata);
            $age=time()-($clock===null?(ConversationRecordClock::read($metadata)??0):intdiv($clock['recorded_ms'],1000));
            if($age<0||$age>=8||($clock!==null&&$clock['recorded_ms']>ManagerGhostTriggerLatency::now())
                ||!ManagerPreparationPolicy::effective($pdo,$owner,$cid,'anytour')['allowed']
                ||$pdo->inTransaction())return null;
            return $clock??['received_ms'=>null,'recorded_ms'=>null];
        }catch(Throwable $ignored){return null;}
    }
}

<?php
require_once __DIR__.'/ConversationDb.php';
require_once __DIR__.'/ConversationRecorder.php';
require_once __DIR__.'/ProjectConfig.php';
require_once __DIR__.'/SourceHandlingService.php';
require_once __DIR__.'/DiagnosticLogger.php';

/** MAX entry adapter only; SourceHandlingService remains the handoff owner. */
final class MaxStartSourcePolicy
{
    private static ?array $preservedEntry = null;

    /** Request-local proof of the exact successful quiet start; never a caller-supplied claim. */
    public static function preservedEntryReceipt(): ?array
    {
        return self::$preservedEntry;
    }

    public static function apply(array $incoming,string $sourceKey,?Max2HotelCatalogStart $catalog=null): bool
    {
        self::$preservedEntry = null;
        $policyOwned=false;
        $locked=false;
        $lockKey='';
        $pdo=null;
        try {
            if(!ConversationDb::isConfigured()||($incoming['platform']??'')!=='max'||$sourceKey==='')return false;
            $user=(array)($incoming['user']??[]);
            $chat=$user['chat_id']??0;
            $external=trim((string)($user['external_user_id']??''));
            if(!$chat||$external==='')return false;
            $pdo=ConversationDb::connection();
            $project=ProjectConfig::projectId();
            $q=$pdo->prepare("SELECT s.id,s.handling_mode FROM conversation_sources s JOIN projects p ON p.id=s.project_id WHERE p.project_key=? AND s.source_key=? AND s.channel='max' AND s.is_active=1 LIMIT 1");
            $q->execute([$project,$sourceKey]);
            $source=$q->fetch();
            if(!$source||!in_array((string)$source['handling_mode'],['manager','ask'],true))return false;
            $policyOwned=true;

            // Serialize repeated MAX starts on the existing production connection.
            // Isolated SQLite regressions do not have MySQL advisory locks.
            if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
                $lockKey='max-start:'.substr(hash('sha256',$project.'|'.$external),0,48);
                $q=$pdo->prepare('SELECT GET_LOCK(?,3)');
                $q->execute([$lockKey]);
                $locked=(int)$q->fetchColumn()===1;
                if(!$locked)return $catalog===null;
            }
            if ($catalog!==null) {
                return $project==='anytour' && $catalog->store($pdo,$incoming,(int)$source['id']);
            }
            $q=$pdo->prepare("SELECT id,status,manager_id,source_id FROM conversations WHERE project_key=? AND channel='max' AND external_chat_id=? AND status<>? ORDER BY id DESC LIMIT 1");
            $q->execute([$project,(string)$chat,'closed']);
            $existing=$q->fetch();
            if($existing&&((int)($existing['manager_id']??0)>0||in_array((string)$existing['status'],['manager','waiting_manager'],true))){
                // Refresh entry attribution without changing the assigned source or manager.
                $q=$pdo->prepare("UPDATE conversations SET entry_channel=? WHERE id=? AND project_key=? AND channel='max' AND status<>'closed'");
                $q->execute([$sourceKey,(int)$existing['id'],$project]);
                // The authenticated webhook start is activity, not a customer message.
                // Preserve restart recovery without repeating the initial handoff greeting.
                if(($incoming['type']??'')==='bot_started'){
                    if($project==='anytour'){
                        $conversationId=(string)$existing['id'];
                        $payload=['source_key'=>$sourceKey];
                        $preserved=preg_match('/\A[1-9][0-9]{0,19}\z/D',$conversationId)===1
                            &&(string)(int)$existing['id']===$conversationId
                            &&preg_match('/\A[A-Za-z0-9_.:\/-]{1,191}\z/D',$sourceKey)===1;
                        if($preserved)$payload['context_preserved']=['version'=>1,'origin'=>'max_start_source_policy',
                            'reason'=>'existing_handoff_without_reset','conversation_id'=>$conversationId];
                        if(ConversationRecorder::eventForConversation((int)$existing['id'],'bot_started',$payload,'system')&&$preserved){
                            $eventId=(string)$pdo->lastInsertId();
                            if(preg_match('/\A[1-9][0-9]{0,19}\z/D',$eventId)===1)self::$preservedEntry=[
                                'version'=>1,'conversation_id'=>$conversationId,'start_event_id'=>$eventId,'source_key'=>$sourceKey];
                        }
                    }else{
                        ConversationRecorder::eventByChat('max',$chat,'bot_started',['source_key'=>$sourceKey],'system');
                    }
                }
                return true;
            }

            // A platform start is an event, not text written by the tourist.
            $start=$incoming;
            $start['type']='bot_started';
            $start['source_key']=$sourceKey;
            if(!ConversationRecorder::inbound($start))return true;
            $q=$pdo->prepare("SELECT id,status,manager_id FROM conversations WHERE project_key=? AND channel='max' AND external_chat_id=? AND status<>? ORDER BY id DESC LIMIT 1");
            $q->execute([$project,(string)$chat,'closed']);
            $row=$q->fetch();
            if(!$row||(int)($row['manager_id']??0)>0||(string)$row['status']!=='ai')return true;
            $q=$pdo->prepare("UPDATE conversations SET source_id=?,entry_channel=? WHERE id=? AND project_key=? AND status='ai' AND (manager_id IS NULL OR manager_id=0)");
            $q->execute([(int)$source['id'],$sourceKey,(int)$row['id'],$project]);
            SourceHandlingService::handle($start);
            return true;
        } catch(Throwable $e) {
            try { DiagnosticLogger::log('max_start_policy','failed',['policy_resolved'=>$policyOwned],null,'error'); } catch(Throwable $ignored) {}
            // Never replace a resolved manager/ask start with a misleading AI greeting.
            return $catalog===null && $policyOwned;
        } finally {
            if($locked&&$pdo){
                try {$q=$pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lockKey]);} catch(Throwable $ignored) {}
            }
        }
    }
}

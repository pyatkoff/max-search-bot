<?php
declare(strict_types=1);

require_once __DIR__.'/ConversationRecordClock.php';

/** Read-only, bounded first-reply delivery diagnostics. Never authorizes a send. */
final class AppleService39FirstReplyHealth
{
    private const LIMIT = 1000;

    public static function collect(PDO $pdo, ?int $now=null, int $warningSeconds=90): array
    {
        $now ??= time();
        $warningSeconds=max(1,$warningSeconds);
        $report=['ok'=>true,'mode'=>'read_only','warning_after_seconds'=>$warningSeconds,'channels'=>[]];
        foreach(['telegram','max'] as $channel){
            $types=$channel==='telegram'?"'repair_telegram_reply'":"'bot_started','waiting_manager'";
            $source=$pdo->prepare("SELECT COUNT(*) FROM conversation_sources s JOIN projects p ON p.id=s.project_id
                WHERE p.project_key='appleservice39' AND p.is_active=1 AND s.channel=? AND s.source_key=? AND s.is_active=1");
            $source->execute([$channel,$channel.':appleservice39-main']);
            $sourceVerified=(int)$source->fetchColumn()===1;
            // Only open conversations in the dedicated active project/source.
            // Fetch one extra row so bounded coverage is explicit, never silently green.
            $sql="SELECT e.id,e.event_type,e.payload_json,c.id AS conversation_id,c.status,c.manager_id,c.metadata_json,
                EXISTS(SELECT 1 FROM messages m WHERE m.conversation_id=c.id AND m.direction='outbound' AND m.sender_type='manager') AS manager_replied
                FROM conversation_events e JOIN conversations c ON c.id=e.conversation_id
                JOIN projects p ON p.project_key=c.project_key AND p.is_active=1
                JOIN conversation_sources s ON s.id=c.source_id AND s.project_id=p.id AND s.channel=c.channel AND s.is_active=1
                WHERE c.project_key='appleservice39' AND c.channel=? AND s.source_key=? AND c.status IN ('waiting_manager','manager')
                  AND e.event_type IN ($types) ORDER BY e.id DESC LIMIT ".(self::LIMIT+1);
            $q=$pdo->prepare($sql);
            $q->execute([$channel,$channel.':appleservice39-main']);
            $rows=$q->fetchAll(PDO::FETCH_ASSOC);
            $summary=['source_present'=>$sourceVerified,'evidence_present'=>false,
                'scanned_events'=>min(count($rows),self::LIMIT),'truncated'=>count($rows)>self::LIMIT,
                'intents'=>0,'pending_current'=>0,'pending_overdue'=>0,'pending_blocked'=>0,'pending_unverified'=>0,
                'attempted'=>0,'unknown'=>0,'rejected'=>0,'delivered'=>0,'suppressed'=>0,'invalid'=>0,
                'oldest_current_pending_seconds'=>0,'ok'=>true];
            foreach(array_slice($rows,0,self::LIMIT) as $row){
                $payload=json_decode((string)$row['payload_json'],true);
                if(!is_array($payload)){
                    $summary['invalid']++;
                    continue;
                }
                $intent=$channel==='telegram'?$payload:($payload[$row['event_type']==='bot_started'?'repair_entry_reply':'repair_greeting']??null);
                if($intent===null)continue; // ordinary MAX events are not reply intents
                $summary['intents']++;
                $state=$intent['state']??null;
                if(!is_array($intent)||!in_array($state,['pending','attempted','unknown','rejected','delivered','suppressed'],true)){
                    $summary['invalid']++;
                    continue;
                }
                if($state!=='pending'){
                    $summary[$state]++;
                    continue;
                }
                $meta=json_decode((string)$row['metadata_json'],true);
                if((int)$row['manager_replied']===1){
                    $summary['pending_blocked']++;
                    continue;
                }
                if($channel==='max'){
                    // MAX menu/context semantics and native entry identity need a separate admission proof.
                    $summary['pending_unverified']++;
                    continue;
                }
                $code=$intent['entry_code']??null;
                if(!is_array($meta)||!is_string($code)||!is_string($intent['bot_id']??null)
                    ||($intent['source_key']??null)!=='telegram:appleservice39-main'
                    ||($meta['telegram_bot_id']??null)!==$intent['bot_id']
                    ||!preg_match('/\A[a-f0-9]{64}\z/D',(string)($intent['delivery_key']??''))){
                    $summary['pending_unverified']++;
                    continue;
                }
                $current=$code!==''?
                    ((int)($meta['repair_telegram_entry_id']??0)===(int)$row['id']&&($meta['repair_context']['entry_code']??null)===$code):
                    (empty($meta['repair_telegram_entry_id'])&&$row['status']==='waiting_manager'&&$row['manager_id']===null);
                if(!$current){
                    $summary['pending_blocked']++;
                    continue;
                }
                $recorded=ConversationRecordClock::read($row['payload_json']);
                if($recorded===null||$recorded>$now){
                    $summary['pending_unverified']++;
                    continue;
                }
                $age=$now-$recorded;
                $summary['pending_current']++;
                $summary['oldest_current_pending_seconds']=max($summary['oldest_current_pending_seconds'],$age);
                if($age>=$warningSeconds)$summary['pending_overdue']++;
            }
            $summary['evidence_present']=$summary['intents']>0;
            $summary['ok']=$sourceVerified&&!$summary['truncated']&&$summary['pending_overdue']===0&&$summary['pending_unverified']===0
                &&$summary['attempted']===0&&$summary['unknown']===0&&$summary['rejected']===0&&$summary['invalid']===0;
            $report['channels'][$channel]=$summary;
            $report['ok']=$report['ok']&&$summary['ok'];
        }
        return $report;
    }
}

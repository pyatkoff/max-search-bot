<?php
declare(strict_types=1);
require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/ManagerPreparationEligibility.php';

/** A server handoff receipt may trail one input or an uninterrupted burst of customer messages. */
final class ManagerGhostHandoff
{
    public static function input(PDO $pdo,int $cid,int $receipt,bool $lock=false): ?int
    {
        $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $suffix=$lock&&$driver==='mysql'?' FOR UPDATE':'';
        $q=$pdo->prepare("SELECT channel,metadata_json FROM messages WHERE conversation_id=? AND id=?
            AND direction='outbound' AND sender_type='ai' AND sender_id IS NULL AND channel IN ('telegram','max')".$suffix);
        $q->execute([$cid,$receipt]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if(!$row||($input=self::target($row['metadata_json'],$receipt))===null)return null;
        $customer=ManagerPreparationEligibility::customerSql('m',$driver);
        $q=$pdo->prepare("SELECT m.id,m.channel,CASE WHEN $customer THEN 1 ELSE 0 END AS customer
            FROM messages m WHERE m.conversation_id=? AND m.id>=? AND m.id<? ORDER BY m.id LIMIT 121".$suffix);
        $q->execute([$cid,$input,$receipt]);
        $messages=$q->fetchAll(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if(!$messages||(int)$messages[0]['id']!==$input||count($messages)>120)return null;
        foreach($messages as $m){
            if($m['channel']!==$row['channel']||(int)$m['customer']!==1)return null;
        }
        if(count($messages)===1)return $input;
        // A delayed greeting never revives the first draft. Only the newest job, with
        // its full history and proof of the original queue boundary, can ignore it.
        $q=$pdo->prepare("SELECT payload_json FROM conversation_events WHERE conversation_id=?
            AND event_type IN ('waiting_manager','ai_resumed','conversation_closed','conversation_reopened')
            ORDER BY id DESC LIMIT 1".$suffix);
        $q->execute([$cid]);
        $json=$q->fetchColumn();
        $q->closeCursor();
        return self::dispatched($json,$input)?(int)end($messages)['id']:null;
    }

    public static function target(mixed $json,int $receipt): ?int
    {
        if(ConversationRecordClock::read($json)===null)return null;
        $meta=json_decode($json,true,32);
        $input=$meta['ghost_handoff_ack_for']??null;
        return is_int($input)&&$input>0&&$input<$receipt&&($meta['has_buttons']??null)===true?$input:null;
    }

    public static function dispatched(mixed $json,int $input): bool
    {
        if(ConversationRecordClock::read($json)===null)return false;
        $event=json_decode($json,true,16);
        return ($event['source']??null)==='manager_dispatch'&&($event['trip_after_message_id']??null)===$input;
    }
}

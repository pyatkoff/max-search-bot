<?php
declare(strict_types=1);
require_once __DIR__.'/ManagerAutomaticDraftDispatch.php';

/** Only newly stamped customer turns in an unassigned bot chat can be prepared early.
 *  No read, send or ownership permission is granted by this evidence. */
final class ManagerGhostBeforeHandoff
{
    public static function stamped(?string $json): bool
    {
        $meta=json_decode($json??'',true,32);
        return ($meta['_ghost_before_handoff']??false)===true && ($meta['_ghost_quiet_ms']??null)===0
            && in_array($meta['type']??null,['message','contact'],true) && empty($meta['is_bot'])
            && ManagerAutomaticDraftDispatch::webhookMilliseconds($json)!==null;
    }

    public static function eligible(PDO $pdo,int $cid,int $input): bool
    {
        if($input<=0)return false;
        $q=$pdo->prepare("SELECT m.metadata_json FROM conversations c JOIN messages m ON m.conversation_id=c.id
            AND m.id=? AND m.direction='inbound' AND m.sender_type='customer' AND m.channel=c.channel
            WHERE c.id=? AND c.is_test=0 AND c.project_key='anytour' AND c.channel IN ('max','telegram')
            AND c.status='ai' AND c.manager_id IS NULL");
        $q->execute([$input,$cid]);
        $json=$q->fetchColumn();
        return is_string($json)&&self::stamped($json);
    }

    /** A reply recorded by the same webhook can finish before the private draft.
     *  Never treat a normal bot answer as a transferable queue greeting. */
    public static function privateTail(PDO $pdo,int $cid,int $input,int $last,bool $lock=false): bool
    {
        if($last<=$input||!self::eligible($pdo,$cid,$input))return false;
        $suffix=$lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$pdo->prepare("SELECT id,direction,sender_type,sender_id,metadata_json,channel FROM messages
            WHERE conversation_id=? AND id>=? ORDER BY id LIMIT 10".$suffix);
        $q->execute([$cid,$input]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)<2||count($rows)>=10||(int)end($rows)['id']!==$last)return false;
        $first=array_shift($rows);
        if((int)$first['id']!==$input)return false;
        $earliest=$input;
        $sources=[];
        foreach($rows as $row){
            $json=$row['metadata_json'];
            $for=json_decode($json??'',true,32)['ghost_bot_reply_for']??null;
            if($row['direction']!=='outbound'||$row['sender_type']!=='ai'||$row['sender_id']!==null
                ||$row['channel']!==$first['channel']||ConversationRecordClock::read($json)===null
                ||!is_int($for)||$for<1||$for>$input)return false;
            $earliest=min($for,$earliest);
            $sources[$for]=true;
        }
        if($earliest===$input)return true;
        // A bot response to the first of several consecutive inputs can arrive late.
        // Require an uninterrupted run of stamped turns, including every referenced id.
        $q=$pdo->prepare("SELECT id,direction,sender_type,metadata_json,channel FROM messages
            WHERE conversation_id=? AND id>=? AND id<? ORDER BY id LIMIT 121".$suffix);
        $q->execute([$cid,$earliest,$input]);
        $burst=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($burst)>120)return false;
        $allowed=[$input=>true];
        foreach($burst as $turn){
            if($turn['direction']!=='inbound'||$turn['sender_type']!=='customer'
                ||$turn['channel']!==$first['channel']||!self::stamped($turn['metadata_json']))return false;
            $allowed[(int)$turn['id']]=true;
        }
        return !array_diff_key($sources,$allowed);
    }
}

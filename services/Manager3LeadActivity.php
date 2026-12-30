<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3DialogueActivity.php';
require_once __DIR__.'/Manager3IdeaObligations.php';

/** Last-resort CRM evidence. No message content, saved estimates, delivery
 * inference, inferred trip, contact permission or new card from these facts. */
final class Manager3LeadActivity
{
    public static function refine(PDO $pdo,array $current,array $inputs,array $values,int $now): array
    {
        if (!$current || count($current)>200 || $pdo->inTransaction()) return [];
        $allowed=[];
        foreach ($current as $id=>$item) {
            $value=$values[$id]??null;
            if (!$value || $value['source']!=='baseline' || !empty($value['contextual'])
                || array_diff_key($value,Manager3IdeaValue::general()+['aged'=>true])
                || $item['excluded'] || !empty($item['receipt_failed'])
                || (string)$item['inbound_id']!==(string)$item['input_id']
                || ($item['latest_message_id'] && $item['last_channel']!==$item['channel'])
                || $item['input_at']>$now || !empty($item['restart'])) continue;
            if (array_key_exists($id,$inputs)) {
                $input=$inputs[$id];
                // An unresolved menu item or an older question is not a
                // match. Only a strictly bound, neutral turn can coexist.
                if (!is_array($input) || !$item['input_id'] || !$item['input_at']
                    || ($input['evidence']['id']??null)!==(int)$item['input_id']
                    || ($input['evidence']['at']??null)!==(int)$item['input_at']
                    || isset($input['evidence']['interest']) || isset($input['idea_preview'])
                    || array_diff_key($input,['evidence'=>true,'input_id'=>true,'input_at'=>true])
                    || ($input['input_id']??(int)$item['input_id'])!==(int)$item['input_id']
                    || ($input['input_at']??(int)$item['input_at'])!==(int)$item['input_at']) continue;
            }
            $allowed[$id]=$item;
        }
        if (!$allowed) return [];
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        // Same recipient, booking, profile and frontier gate as the private
        // offer denominator. A marker permits only non-content CRM facts.
        $markers=[];
        $confirmed=Manager3DialogueActivity::scopes($pdo,$allowed,$mysql,$now,$markers);
        $allowed=array_intersect_key($allowed,$confirmed+$markers);
        if (!$allowed) return [];
        $marks=implode(',',array_fill(0,count($allowed),'?'));
        $open=Manager3ReadAccess::openPredicate($pdo);
        $index=$mysql ? ' FORCE INDEX (idx_conversation_events_conversation)' : '';
        $q=$pdo->prepare("SELECT c.id,c.channel,c.customer_id,c.customer_channel_id,c.status,c.manager_id,c.source_id,
                COALESCE(c.lead_stage_key,'new') stage,
                (SELECT MAX(m.id) FROM messages m WHERE m.conversation_id=c.id) frontier,
                e.id event_id,e.event_type,e.actor_type,e.created_at
            FROM conversations c JOIN conversation_events e$index ON e.conversation_id=c.id
            WHERE c.id IN ($marks) AND $open AND (c.lead_outcome IS NULL OR c.lead_outcome='open')
                AND e.event_type IN ('waiting_manager','manager_taken','ai_resumed','bot_started',
                    'conversation_closed','conversation_reopened','tour_booking_record')
            ORDER BY c.id,e.id");
        $q->execute(array_keys($allowed));
        $facts=$blocked=[];
        while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
            $id=(int)$r['id'];
            $item=$allowed[$id];
            if (isset($blocked[$id])) continue;
            foreach (['channel','customer_id','customer_channel_id','status','manager_id','source_id','stage'] as $key) {
                if ((string)$item[$key] !== (string)$r[$key]) continue 2;
            }
            if ((int)$r['frontier']!==(int)$item['latest_message_id']) continue;
            if ($r['event_type']==='tour_booking_record') $blocked[$id]=true;
            if ($r['event_type']==='waiting_manager' && $r['actor_type']==='customer') {
                $facts[$id]=['requests'=>1+($facts[$id]['requests']??0),'taken'=>false,'day'=>$r['created_at']];
            } elseif ($r['event_type']==='manager_taken' && $r['actor_type']==='manager') {
                $facts[$id]??=['requests'=>0,'day'=>$r['created_at']];
                $facts[$id]['taken']=true;
            } else unset($facts[$id]);
        }
        $today=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0);
        $out=[];
        foreach (array_diff_key($facts,$blocked) as $id=>$fact) {
            $day=Manager3IdeaObligations::calendarDay($fact['day']);
            if (!$day || $day<'2000-01-01' || $day>$today->format('Y-m-d')) continue;
            // A bare database date gives only a conservative age in days.
            // These are ranking discounts, not calibrated conversion rates.
            $age=max(0,$today->diff(new DateTimeImmutable($day,$today->getTimezone()))->days-1);
            $stage=in_array($allowed[$id]['stage'],['selecting','offer_sent','clarifying','follow_up'],true);
            $weight=0.01+min($fact['requests'],3)*0.01+($fact['taken']?0.01:0)+($stage?0.01:0);
            $value=$values[$id];
            $p=min($value['probability'],Manager3IdeaValue::general()['probability']*$weight/(1+$age/14));
            if ($p>=$value['probability']) continue;
            $out[$id]=['probability'=>$p,'value_rub'=>(int)round($value['base_rub']*$p),
                'contextual'=>true,'behavioural'=>true,'history_only'=>true,
                'refinement'=>$fact['requests']?'history':'stage']+$value;
        }
        return $out;
    }
}

<?php
declare(strict_types=1);

/** Closed vocabulary shared by the private event writer and aggregate projection. */
final class GhostDelivery
{
    public const STAGES=['observed','received','blocked','visible'];
    public const REASONS=['typing','media','hidden','covered','stale','dismissed','editor','inactive'];
    public const MAX_RENDER_MS=3600000;

    public static function valid(string $event,?string $ghost,?string $cabinet,?int $focus,?string $reason,?int $render): bool
    {
        if($cabinet!==null&&!in_array($cabinet,['manager2','manager3'],true))return false;
        if($focus!==null&&($focus<0||$focus>60000||!in_array($event,['observed','received','shown'],true)))return false;
        // The first input can be observed before any proposal (or even a job) exists.
        if($event==='observed')return $cabinet!==null&&$ghost===null&&$focus!==null&&$render===null&&$reason===null;
        if($event==='blocked'?!in_array($reason,self::REASONS,true):$reason!==null)return false;
        if($render!==null&&($render<0||$render>self::MAX_RENDER_MS||!in_array($event,['visible','shown'],true)))return false;
        if($cabinet===null)return $ghost===null&&$focus===null&&$render===null&&in_array($event,['shown','accepted','edited'],true);
        return is_string($ghost)&&preg_match('/\A[a-f0-9]{64}\z/',$ghost)===1
            &&($event!=='edited'||$cabinet==='manager2')
            &&in_array($event,[...self::STAGES,'shown','accepted','edited'],true);
    }

    /** A delivery receipt may arrive after shown. Never use it to authorize or time a click. */
    public static function collect(array &$job,array $row,int $actor): void
    {
        $event=substr($row['event_type'],strlen('manager_ghost_'));
        if(!in_array($event,[...self::STAGES,'shown'],true))return;
        $cabinet=$row['cabinet'];
        if(isset($job['delivery'][$actor][$cabinet][$event]))return;
        $ms=(int)($row['stage_ms']??0);
        $focus=(int)($row['foreground_ms']??-1);
        $render=(int)($row['render_ms']??-1);
        $point=[];
        if($event==='observed'&&($focus<0||$focus>60000))return;
        if($event==='blocked'){
            if(!in_array($row['obstacle'],self::REASONS,true))return;
            $point['reason']=$row['obstacle'];
        }
        if(in_array($event,['shown','visible'],true)&&$render>=0&&$render<=self::MAX_RENDER_MS)$point['render']=$render;
        if(in_array($event,['received','observed'],true)&&isset($job['saved_ms'])
            &&in_array(intdiv($ms,1000),[(int)$row['recorded'],(int)$row['recorded']-1],true)){
            $elapsed=$ms-$job['saved_ms'];
            // Only compare elapsed intervals. The browser never supplies a wall clock.
            if($elapsed>=0&&($event==='observed'||$elapsed>=$job['duration_ms'])){
                if($focus<=60000&&$focus>=$elapsed)$point['open']=true;
                if($event==='received')$point['delay']=$elapsed-$job['duration_ms'];
            }
        }
        $job['delivery'][$actor][$cabinet][$event]=$point;
    }

    public static function report(array $jobs,Closure $timing): array
    {
        $empty=['observed'=>0,'already_open_at_save'=>0,'received'=>0,'visible'=>0,'shown'=>0,
            'already_open_without_receipt_or_visibility'=>0,'already_open_without_visible'=>0,
            'received_without_visible'=>0,'visible_without_shown'=>0,'shown_with_unacknowledged_report'=>0];
        $groups=array_fill_keys(['manager2','manager3'],$empty+['first_obstacle_without_visible'=>[],
            'by_requested_tier'=>array_fill_keys(['fast','default','none','unknown'],$empty)]);
        $delays=$renders=$openTimes=[];$unknown=0;
        foreach($jobs as $job){
            // A later validated take or impression determines the actor for unassigned jobs.
            $actor=$job['manager']?:($job['observer']??array_key_first($job['delivery']??[]));
            $evidence=$job['delivery'][$actor]??[];
            if(!$evidence&&!$job['shown'])++$unknown;
            foreach($groups as $cabinet=>&$group){
                $events=$evidence[$cabinet]??[];
                $shown=isset($job['shown'][$cabinet]);
                $visible=$shown||isset($events['visible']);
                $received=isset($events['received']);
                $open=isset($events['observed']['open'])||isset($events['received']['open'])
                    ||isset($job['already_open_ms'][$cabinet]);
                $tier=$job['requested_tier']??'unknown';
                if(!isset($group['by_requested_tier'][$tier]))$tier='unknown';
                // Keep the five-second target tied to the verified impression itself.
                if(isset($job['already_open_ms'][$cabinet]))$openTimes[$cabinet][$tier][]=$job['already_open_ms'][$cabinet];
                $signals=['observed'=>isset($events['observed']),
                    'already_open_at_save'=>$open,
                    'received'=>$received,'visible'=>$visible,'shown'=>$shown,
                    'already_open_without_receipt_or_visibility'=>$open&&!$received&&!$visible,
                    'already_open_without_visible'=>$open&&!$visible,'received_without_visible'=>$received&&!$visible,
                    'visible_without_shown'=>$visible&&!$shown,
                    'shown_with_unacknowledged_report'=>$shown&&isset($events['visible'])];
                foreach($signals as $key=>$yes)if($yes){
                    ++$group[$key];
                    ++$group['by_requested_tier'][$tier][$key];
                }
                if(!$visible&&isset($events['blocked'])){
                    $reason=$events['blocked']['reason'];
                    $group['first_obstacle_without_visible'][$reason]=($group['first_obstacle_without_visible'][$reason]??0)+1;
                }
                if(isset($events['received']['delay']))$delays[$cabinet][]=$events['received']['delay'];
                $render=$events['shown']['render']??$events['visible']['render']??null;
                if($render!==null)$renders[$cabinet][]=$render;
            }
            unset($group);
        }
        foreach($groups as $cabinet=>&$group){
            foreach($group['by_requested_tier'] as $tier=>&$bucket){
                $times=$openTimes[$cabinet][$tier]??[];
                $bucket['already_open_input_to_first_shown_seconds']=$timing($times,count($times));
            }
            unset($bucket);
            $group['ready_to_receipt_logged_seconds']=$timing($delays[$cabinet]??[],$group['received']);
            $group['received_to_visible_seconds']=$timing($renders[$cabinet]??[],$group['visible']);
        }
        unset($group);
        return ['by_cabinet'=>$groups,'generated_without_ui_evidence'=>$unknown,
            'unit'=>'Versions prepared in window. Cabinets overlap. Inbound totals use input recording time independently.',
            'scope'=>'Observed is an explicit focused input receipt. Open requires continuous foreground through a server receipt from input save. No proof of automatic refresh.',
            'coverage'=>'Received counts explicit receipts only. Visible includes shown or a separate browser visibility report. Missing evidence is unknown, including older clients. Obstacles can be transient.',
            'timing_scope'=>'Ready to receipt includes reporting. Receipt to visible uses a single browser timer. Neither is the open-chat shown target.'];
    }
}

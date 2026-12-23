<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerConversationAccessPolicy.php';

/** One allocation rule for the admin archive, blind ballots and the vote guard. */
final class ManagerGhostReviewQueue
{
    /** Filter the roster in bulk. An earlier turn cannot be reviewed after seeing a later one. */
    public static function eligible(PDO $pdo,array $rows,array $roster): array
    {
        if(!$rows)return [];
        $visible=[];
        foreach($roster as $member){
            if(!$member['selected'])continue;
            $id=$member['id'];
            foreach(ManagerConversationAccessPolicy::visibleRows($id,$rows) as $row){
                $visible[$row['job_id']][$id]=$member['name'];
            }
        }
        $conversations=array_values(array_unique(array_column($rows,'id')));
        $slots=implode(',',array_fill(0,count($conversations),'?'));
        $q=$pdo->prepare("SELECT p.conversation_id,r.reviewer_id,MAX(p.latest_message_id) AS last_seen
            FROM manager_prepared_replies p JOIN manager_ghost_reviews r ON r.job_id=p.job_id
            WHERE r.reviewed_at IS NOT NULL AND p.conversation_id IN ($slots)
            GROUP BY p.conversation_id,r.reviewer_id");
        $q->execute($conversations);
        $latest=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $last){
            $latest[$last['conversation_id']][$last['reviewer_id']]=$last['last_seen'];
        }
        foreach($rows as $row){
            foreach($latest[$row['id']]??[] as $id=>$last){
                if($last>$row['latest_message_id'])unset($visible[$row['job_id']][$id]);
            }
        }
        return $visible;
    }

    /** Stable control sample, independent of access changes, roster order and refreshes. */
    public static function sampled(string $ghostId): bool
    {
        return hexdec(substr($ghostId,0,6))%10===0;
    }

    public static function plan(array $row,string $revision,?string $astra,array $ratings,array $eligible): array
    {
        $done=0;
        $different=false;
        $critical=$astra==='critical';
        foreach($ratings as $rating){
            $id=(int)$rating['reviewer_id'];
            if($rating['case_revision']!==$revision){
                // Even an obsolete vote occupies the unique (job, reviewer) key.
                unset($eligible[$id]);
                continue;
            }
            if($rating['reviewed_at']===null||$rating['verdict']===null)continue;
            unset($eligible[$id]);
            ++$done;
            $grade=$rating['verdict'];
            if($grade==='critical')$critical=true;
            if($grade!=='insufficient'&&$grade!==$astra)$different=true;
        }
        [$selection,$target,$priority]=match(true){
            $astra===null=>['awaiting_astra',0,0],
            $astra==='insufficient'=>['skipped',0,0],
            $critical=>['risk',2,5],
            $different=>['disagreement',2,4],
            $astra==='major'=>['risk',2,3],
            $astra==='minor'=>['minor',1,2],
            $astra==='ok'&&self::sampled($row['ghost_id'])=>['sample',1,1],
            default=>['skipped',0,0],
        };
        $pending=max(0,$target-$done);
        $rank=[];
        if($pending){
            foreach($eligible as $id=>$name){
                $involved=$id===(int)$row['manager_id']||$id===(int)$row['prepared_for'];
                $rank[$id]=(int)$involved.hash('sha256',$row['ghost_id'].'|'.$id);
            }
            asort($rank,SORT_STRING);
        }
        $assigned=array_slice(array_keys($rank),0,$pending);
        return compact('selection','priority','assigned','pending')+['unavailable'=>$pending-count($assigned)];
    }

    /** Earlier assigned turns in a high-priority conversation go first to preserve the evidence boundary. */
    public static function ordered(array $candidates): array
    {
        $rank=[];
        foreach($candidates as $row){
            $key=[$row['priority'],$row['prepared_at'],$row['latest_message_id'],$row['job_id']];
            $id=$row['id'];
            if(!isset($rank[$id])||$key>$rank[$id])$rank[$id]=$key;
        }
        usort($candidates,static function(array $a,array $b)use($rank): int {
            return ($rank[$b['id']]<=>$rank[$a['id']])
                ?: ([$a['latest_message_id'],$a['job_id']]<=>[$b['latest_message_id'],$b['job_id']]);
        });
        return $candidates;
    }
}

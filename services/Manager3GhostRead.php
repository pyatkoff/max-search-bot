<?php
declare(strict_types=1);

/** Reuse the authorized Manager3 transcript read in a foreground readiness response. */
final class Manager3GhostRead
{
    public static function compare(Manager3ReadPortV1 $app,string $profile,string $csrf,string $binding,
        int $cid,int $actor,int $latest,string $previous): ?array
    {
        if($profile!=='conditional'||!preg_match('/\A[0-9a-f]{64}\z/D',$previous))return null;
        // The current APP reopens the session and checks binding, ACL, policy and the exact message
        // window. The previous digest is only a comparison and never authorizes access.
        [$result,$digest]=Manager3ReadV1::read($app,$csrf,$binding,$cid,$profile,$previous);
        if(($result['viewer_id']??null)!==$actor)throw new Manager3ReadDenied('unavailable',403);
        if(!hash_equals($previous,$digest))return ['changed'=>true];
        $ghost=$result['ghost_audit']??null;
        if(($result['same_transcript']??false)!==true||($ghost['latest_message_id']??null)!==$latest
            ||!isset($ghost['ghost_id'])||trim($ghost['draft']??'')===''
            ||array_diff(array_keys($result),['ok','viewer_id','same_transcript','current_source_id','ghost_audit']))return null;
        return compact('digest','result');
    }
}

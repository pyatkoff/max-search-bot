<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3SolSeries.php';
require_once __DIR__.'/Manager3TurnSignals.php';
require_once __DIR__.'/ManagerGhostWarmup.php';
require_once __DIR__.'/ManagerReplyQueueService.php';
require_once __DIR__.'/ManagerAiTextRedactor.php';
require_once dirname(__DIR__).'/ai/ManagerDraftClient.php';

/** Optional work after draft processing. No queue mutations, acknowledgements or delivery. */
final class Manager3SolWorker
{
    private static function enabled(PDO $pdo): bool
    {
        return PHP_SAPI==='cli'&&ProjectConfig::projectId()==='anytour'
            &&$pdo===ConversationDb::connection()&&!$pdo->inTransaction();
    }

    private static function current(PDO $pdo,int $cid,int $input): ?array
    {
        $scope=ManagerGhostWarmup::scope($pdo,$cid);
        if(!$scope||$scope[0]['status']==='ai')return null;
        $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $mysql=$driver==='mysql';
        $needed=ManagerReplyQueueService::neededSql('c',$mysql,$mysql&&ManagerReplyQueueService::supportsCorrelatedBoundary($pdo));
        $answered=ManagerReplyQueueService::answeredThroughSql('c',$mysql);
        $customer=ManagerPreparationEligibility::customerSql('m',$driver).' AND '.Manager3TurnSignals::notRestartSql('m');
        $last="(SELECT MAX(m.id) FROM messages m WHERE m.conversation_id=c.id AND $customer)";
        $q=$pdo->prepare("SELECT c.id,c.manager_id,c.status,c.channel,$last AS input_id,$answered AS answered,
            CASE WHEN $needed THEN 1 ELSE 0 END AS needed FROM conversations c WHERE c.id=?");
        $q->execute([$cid]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if(!$row||!$row['needed']||(int)$row['input_id']!==$input||$input<=(int)$row['answered']
            ||array_intersect_key($row,$scope[0])!==$scope[0])return null;
        return Manager3SolSeries::snapshots($pdo,[$cid=>$row],[$cid=>$scope[2]],time())[$cid]??null;
    }

    private static function project(array $series): ?array
    {
        $texts=[];
        $selection=$links=false;
        foreach($series as $m){
            $meta=json_decode($m['metadata_json']??'{}',true);
            if(!is_array($meta)||!empty($meta['is_deleted'])||!empty($meta['is_bot']))return null;
            $text=trim($m['text']??'');
            if(($meta['type']??'message')!=='message'||!empty($meta['forwarded'])||!empty($meta['forward_origin'])
                ||!empty($meta['is_forwarded'])||(!empty($meta['linked_message'])&&($meta['linked_message']['type']??null)!=='reply')
                ||$text===''||str_starts_with($text,'📎 ')||preg_match('~^/start(?:\s+\S+)?\s*$~iu',$text)){
                if((int)$m['id']===array_key_last($series))return null;
                $texts[]='[нет прямого текста]';
                continue;
            }
            if((int)$m['id']===array_key_last($series)&&Manager3TurnSignals::classify($text,$meta)==='declined')return null;
            $texts[]=ManagerAiTextRedactor::redact($text,$selection,$links);
        }
        ManagerDraftClient::priorityBody($texts); // Validate the complete projection before claiming it.
        return $texts;
    }

    /** Return the number of provider attempts. A lost result cannot trigger a duplicate charge. */
    public static function run(PDO $pdo,int $cid,int $input,?callable $provider=null): int
    {
        $attempts=0;
        try{
            if(!self::enabled($pdo))return 0;
            ProjectAccessService::initializeReadOnly();
            $snapshot=self::current($pdo,$cid,$input);
            if(!$snapshot)return 0;
            $revision=$snapshot['revision'];
            $q=$pdo->prepare('SELECT 1 FROM manager3_sol_turns WHERE revision=?');
            $q->execute([$revision]);
            if($q->fetchColumn())return 0;
            $q->closeCursor();
            $texts=self::project($snapshot['series']);
            if(!$texts)return 0;
            $q=$pdo->prepare('INSERT INTO manager3_sol_turns(revision,conversation_id,input_message_id,claimed_at_unix) VALUES(?,?,?,?)');
            $q->execute([$revision,$cid,$input,time()]);
            if($q->rowCount()!==1||(self::current($pdo,$cid,$input)['revision']??null)!==$revision)return 0;
            $attempts=1;
            $result=($provider??ManagerDraftClient::requestPriority(...))($texts);
            if(!is_array($result)||array_keys($result)!==['reason']||!in_array($result['reason'],Manager3SolSeries::REASONS,true)
                ||(self::current($pdo,$cid,$input)['revision']??null)!==$revision)return $attempts;
            $q=$pdo->prepare('UPDATE manager3_sol_turns SET reason=? WHERE revision=? AND reason IS NULL');
            $q->execute([$result['reason'],$revision]);
        }catch(Throwable $ignored){/* No raw transcript or provider diagnostics in logs. */}
        return $attempts;
    }

    /** One attempt per tick. Walk recent inputs backwards so cached turns cannot starve the rest. */
    public static function sweep(PDO $pdo,?callable $provider=null): int
    {
        if(!self::enabled($pdo))return 0;
        $key="project_key='anytour' AND lane='sol_turn'";
        $cursor=$pdo->query("SELECT after_id,version FROM manager_preparation_cursors WHERE $key")->fetch(PDO::FETCH_ASSOC);
        $before=(int)($cursor['after_id']??0);
        $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $customer=ManagerPreparationEligibility::customerSql('m',$driver).' AND '.Manager3TurnSignals::notRestartSql('m');
        $stop=hrtime(true)+800_000_000;
        // Bound the primary-key scan even in an installation with very few open conversations.
        $q=$pdo->prepare("SELECT recent.id,c.id AS eligible,SUBSTR(m.metadata_json,1,4097) AS metadata_json
            FROM (SELECT id,conversation_id FROM messages WHERE id<? ORDER BY id DESC LIMIT 128) recent
            LEFT JOIN conversations c ON c.id=recent.conversation_id AND c.project_key='anytour'
                AND c.channel IN ('telegram','max') AND c.is_test=0 AND c.closed_at IS NULL
                AND c.status IN ('manager','waiting_manager')
            LEFT JOIN messages m ON m.id=recent.id AND c.id=m.conversation_id AND $customer
            ORDER BY recent.id DESC");
        $q->execute([$before?:PHP_INT_MAX]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $next=$attempts=0;
        $seen=[];
        foreach($rows as $m){
            if($next&&hrtime(true)>=$stop)break;
            $next=(int)$m['id'];
            $cid=(int)$m['eligible'];
            $at=ConversationRecordClock::read($m['metadata_json']);
            if($at!==null&&$at<time()-ManagerPreparationEligibility::WINDOW_SECONDS-86400){$next=0;break;}
            if(!$m['eligible']||isset($seen[$cid])||$at===null)continue;
            $seen[$cid]=true;
            $attempts=self::run($pdo,$cid,$next,$provider);
            if($attempts)break;
        }
        if(!$attempts&&count($rows)<128&&$next===(int)(end($rows)['id']??0))$next=0;
        if($cursor){
            $q=$pdo->prepare("UPDATE manager_preparation_cursors SET after_id=?,version=version+1 WHERE $key AND version=?");
            $q->execute([$next,$cursor['version']]);
        }else{
            $q=$pdo->prepare("INSERT INTO manager_preparation_cursors(project_key,lane,after_id,version) VALUES('anytour','sol_turn',?,1)");
            $q->execute([$next]);
        }
        return $attempts;
    }
}

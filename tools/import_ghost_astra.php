<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/setup_ghost_review_team.php';

/** Import one encrypted batch into the installed APP. Never print an individual rating or identifier. */
final class GhostAstraImport
{
    private const LIMIT=60000;
    private const OUTCOMES=['inserted','duplicates','rejected','conflicts'];

    private static function error(string $state): array
    {
        return ['ok'=>false,'state'=>$state];
    }

    public static function cli(array $argv): array
    {
        if(count($argv)!==3||!in_array($argv[1],['status','prepare','apply'],true)
            ||!preg_match('/\A--expected-sha=([a-f0-9]{40})\z/D',$argv[2],$match))return self::error('invalid_arguments');
        $input=$argv[1]==='apply'?stream_get_contents(STDIN,self::LIMIT+1):'';
        if(!GhostReviewTeamSetup::installed($match[1]))return self::error('application_sha_mismatch');
        require_once dirname(__DIR__).'/config.php';
        require_once dirname(__DIR__).'/services/ManagerGhostReviewService.php';
        require_once dirname(__DIR__).'/services/ManagerGhostAstraService.php';
        require_once dirname(__DIR__).'/services/ManagerGhostAnalysisService.php';
        ProjectAccessService::initializeReadOnly();
        return self::run(ConversationDb::connection(),$argv[1],$match[1],$input);
    }

    /** Only explicitly named bounded counters may leave the server. */
    private static function counters(array $data,array $fields): array
    {
        $out=[];
        foreach($fields as $field){
            $n=$data[$field]??null;
            if(is_string($n)&&ctype_digit($n))$n=(int)$n;
            if(!is_int($n)||$n<0||$n>10000000)throw new RuntimeException('invalid_counters');
            $out[$field]=$n;
        }
        return $out;
    }

    public static function run(PDO $pdo,string $action,string $sha,string $input=''): array
    {
        if(ProjectConfig::projectId()!=='anytour'||$pdo->inTransaction()
            ||!in_array($action,['status','prepare','apply'],true)||!preg_match('/\A[a-f0-9]{40}\z/D',$sha))
            return self::error('blocked');
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $read=$action==='status';
        if($read&&$mysql)$pdo->exec('SET TRANSACTION READ ONLY');
        $pdo->beginTransaction();
        try {
            $row=$pdo->query('SELECT setup_sha,setup_until,setup_key IS NOT NULL AS ready,last_batch,
                last_inserted AS inserted,last_duplicates AS duplicates,last_rejected AS rejected,last_conflicts AS conflicts'
                .($read?'':',setup_key').' FROM manager_ghost_astra_import WHERE id=1'
                .(!$read&&$mysql?' FOR UPDATE':''))->fetch(PDO::FETCH_ASSOC);
            if(!$row||($row['last_batch']!==null&&!preg_match('/\A[a-f0-9]{32}\z/D',$row['last_batch'])))
                return self::error('setup_unavailable');
            $now=time();
            $state=match(true){
                !$row['ready']=>'not_prepared',
                $row['setup_until']<=gmdate('Y-m-d H:i:s',$now)=>'expired',
                $row['setup_sha']!==$sha=>'setup_sha_mismatch',
                default=>'prepared',
            };
            if($read){
                return ['ok'=>true,'state'=>'status']
                    +self::counters(ManagerGhostAstraService::counts($pdo),['total','shared','differing'])
                    +['setup_state'=>$state,'last_batch'=>$row['last_batch']]+self::counters($row,self::OUTCOMES);
            }
            if($state==='setup_sha_mismatch')return self::error($state);
            if($action==='prepare'){
                if($state!=='prepared'){
                    $pair=sodium_crypto_box_keypair();
                    $row['setup_until']=gmdate('Y-m-d H:i:s',$now+900);
                    $q=$pdo->prepare('UPDATE manager_ghost_astra_import SET setup_key=?,setup_until=?,setup_sha=? WHERE id=1');
                    $q->execute([base64_encode($pair),$row['setup_until'],$sha]);
                    if($q->rowCount()!==1)return self::error('setup_unavailable');
                }else $pair=base64_decode($row['setup_key'],true);
                $result=['ok'=>true,'state'=>'prepared','public_key'=>base64_encode(sodium_crypto_box_publickey($pair)),
                    'setup_until'=>str_replace(' ','T',$row['setup_until']).'Z'];
                sodium_memzero($pair);
            }else{
                if($state==='not_prepared')return self::error($state);
                // Consume even a rejected envelope, retaining the previous successful receipt.
                $pdo->exec('UPDATE manager_ghost_astra_import SET setup_key=NULL,setup_sha=NULL,setup_until=NULL WHERE id=1');
                $result=$state==='expired'?self::error($state):self::apply($pdo,$row,$input,$sha);
            }
            try {if($pdo->commit())return $result;}
            catch(Throwable $ignored){/* Read last_batch via status before any further operation. */}
            return self::error('outcome_unknown');
        }finally{
            if($pdo->inTransaction())$pdo->rollBack();
        }
    }

    private static function apply(PDO $pdo,array $row,string $input,string $sha): array
    {
        $bad=self::error('invalid_envelope');
        if(strlen($input)>self::LIMIT)return $bad;
        $box=base64_decode($input,true);
        if($box===false||strlen($box)<=SODIUM_CRYPTO_BOX_SEALBYTES||base64_encode($box)!==$input)return $bad;
        $pair=base64_decode($row['setup_key'],true);
        $plain=sodium_crypto_box_seal_open($box,$pair);
        sodium_memzero($pair);
        if($plain===false)return $bad;
        $body=json_decode($plain,false,5);
        sodium_memzero($plain);
        if(!is_object($body)||($body->sha??null)!==$sha
            ||!is_string($body->batch??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$body->batch))return $bad;
        $analysis=($body->kind??null)==='ghost-analysis-v1';
        if($analysis){
            if(count((array)$body)!==4||!is_array($body->analyses??null)||!$body->analyses||count($body->analyses)>25)return $bad;
            $rows=$body->analyses;
        }else{
            if(count((array)$body)!==5||($body->model??null)!=='gpt-6.3-astra'||($body->rubric??null)!=='ghost-v1'
                ||!is_array($body->ratings??null)||!$body->ratings||count($body->ratings)>175)return $bad;
            $rows=$body->ratings;
        }
        if($body->batch===$row['last_batch'])return self::error('batch_replayed');

        $pdo->exec('SAVEPOINT before_ratings');
        try {
            $counts=self::counters($analysis?ManagerGhostAnalysisService::ingest($pdo,$rows)
                :ManagerGhostAstraService::ingest($pdo,$rows),self::OUTCOMES);
            if(array_sum($counts)!==count($rows))throw new RuntimeException('incomplete_receipt');
            $q=$pdo->prepare('UPDATE manager_ghost_astra_import SET last_batch=?,last_inserted=?,last_duplicates=?,
                last_rejected=?,last_conflicts=? WHERE id=1');
            $q->execute([$body->batch,...array_values($counts)]);
            if($q->rowCount()!==1)throw new RuntimeException('missing_receipt');
            return ['ok'=>true,'state'=>'applied']+$counts;
        }catch(Throwable $ignored){
            $pdo->exec('ROLLBACK TO SAVEPOINT before_ratings');
            return self::error('setup_unavailable');
        }
    }
}

if(realpath((string)($_SERVER['SCRIPT_FILENAME']??''))===__FILE__){
    ini_set('display_errors','0');
    ini_set('log_errors','0');
    $level=ob_get_level();
    ob_start();
    try {$result=GhostAstraImport::cli($argv);}
    catch(Throwable $ignored){$result=['ok'=>false,'state'=>'setup_unavailable'];}
    while(ob_get_level()>$level)ob_end_clean();
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
    exit($result['ok']?0:2);
}

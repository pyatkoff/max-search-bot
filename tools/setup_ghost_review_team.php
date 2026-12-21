<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

/** One-time APP bootstrap. Only the installed release may open its own sealed roster. */
final class GhostReviewTeamSetup
{
    private const ROOT='/var/www/anytoour/data/www/app.anytoour.ru';
    private const TTL=900;
    private const LIMIT=8192;

    private static function installed(string $sha): bool
    {
        if(realpath(dirname(__DIR__))!==self::ROOT)return false;
        foreach([['rev-parse','HEAD'],['diff','--quiet'],['diff','--cached','--quiet']] as $args){
            $proc=proc_open(['git','-C',self::ROOT,...$args],
                [['file','/dev/null','r'],['pipe','w'],['file','/dev/null','w']],$pipes);
            if(!is_resource($proc))return false;
            $out=stream_get_contents($pipes[1],128);
            fclose($pipes[1]);
            if(proc_close($proc)!==0||($args[0]==='rev-parse'&&trim($out)!==$sha))return false;
        }
        return true;
    }

    public static function cli(array $argv): array
    {
        if(count($argv)!==3||!in_array($argv[1],['status','prepare','apply'],true)
            ||!preg_match('/\A--expected-sha=([a-f0-9]{40})\z/D',$argv[2],$match))return self::error('invalid_arguments');
        $input=$argv[1]==='apply'?stream_get_contents(STDIN,self::LIMIT+1):'';
        if(!self::installed($match[1]))return self::error('application_sha_mismatch');
        require_once self::ROOT.'/config.php';
        require_once self::ROOT.'/services/ManagerGhostReviewService.php';
        require_once self::ROOT.'/services/ManagerGhostReviewTeam.php';
        ProjectAccessService::initializeReadOnly();
        return self::run(ConversationDb::connection(),$argv[1],$match[1],$input);
    }

    private static function error(string $state): array
    {
        return ['ok'=>false,'state'=>$state];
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
            $row=$pdo->query('SELECT revision,setup_sha,setup_until,setup_key IS NOT NULL AS ready'
                .($read?'':',setup_key').' FROM manager_ghost_review_team WHERE id=1'
                .(!$read&&$mysql?' FOR UPDATE':''))->fetch(PDO::FETCH_ASSOC);
            if(!$row)return self::error('team_unavailable');
            $now=time();
            $state=match(true){
                (int)$row['revision']!==0=>'already_configured',
                !$row['ready']=>'not_prepared',
                $row['setup_until']<=gmdate('Y-m-d H:i:s',$now)=>'expired',
                $row['setup_sha']!==$sha=>'setup_sha_mismatch',
                default=>'prepared',
            };
            if($read){
                $team=ManagerGhostReviewTeam::read($pdo);
                if(!in_array($team['team_state'],['pending','auto','manual','incomplete'],true))return self::error('team_unavailable');
                return ['ok'=>true,'state'=>'status','setup_state'=>$state,'team_size'=>$team['team_size'],
                    'team_revision'=>$team['team_revision'],'team_state'=>$team['team_state'],
                    'active_managers'=>count(array_filter($team['roster'],static fn($r)=>$r['role']==='manager')),
                    'active_admins'=>count(array_filter($team['roster'],static fn($r)=>$r['role']==='admin')),
                    'archive_count'=>ManagerGhostReviewService::archiveCount($pdo)]
                    +ManagerGhostReviewService::readiness($pdo);
            }
            if(in_array($state,['already_configured','setup_sha_mismatch'],true))return self::error($state);
            if($action==='prepare'){
                if($state!=='prepared'){
                    $pair=sodium_crypto_box_keypair();
                    $row['setup_until']=gmdate('Y-m-d H:i:s',$now+self::TTL);
                    $q=$pdo->prepare('UPDATE manager_ghost_review_team SET setup_key=?,setup_until=?,setup_sha=? WHERE id=1 AND revision=0');
                    $q->execute([base64_encode($pair),$row['setup_until'],$sha]);
                    if($q->rowCount()!==1)return self::error('team_unavailable');
                }else $pair=base64_decode($row['setup_key'],true);
                $result=['ok'=>true,'state'=>'prepared','public_key'=>base64_encode(sodium_crypto_box_publickey($pair)),
                    'setup_until'=>str_replace(' ','T',$row['setup_until']).'Z'];
                sodium_memzero($pair);
            }else{
                if($state==='not_prepared')return self::error($state);
                $names=$state==='prepared'?self::open($input,$row['setup_key'],$sha):null;
                if($names!==null&&ManagerGhostReviewTeam::initialize($pdo,$names)){
                    $result=['ok'=>true,'state'=>'applied'];
                }else{
                    // A rejected envelope also consumes the one-time setup key.
                    $pdo->exec('UPDATE manager_ghost_review_team SET setup_key=NULL,setup_sha=NULL,setup_until=NULL WHERE id=1 AND revision=0');
                    $result=self::error($state==='expired'?'expired':($names===null?'invalid_envelope':'team_mismatch'));
                }
            }
            try {if($pdo->commit())return $result;}
            catch(Throwable $ignored){/* Read status before any further operation. */}
            return self::error('outcome_unknown');
        }finally{
            if($pdo->inTransaction())$pdo->rollBack();
        }
    }

    private static function open(string $input,string $key,string $sha): ?array
    {
        if(strlen($input)>self::LIMIT)return null;
        $input=rtrim($input,"\r\n");
        $box=base64_decode($input,true);
        if($box===false||strlen($box)<=SODIUM_CRYPTO_BOX_SEALBYTES||base64_encode($box)!==$input)return null;
        $pair=base64_decode($key,true);
        $plain=sodium_crypto_box_seal_open($box,$pair);
        sodium_memzero($pair);
        if($plain===false)return null;
        $body=json_decode($plain,false,5);
        sodium_memzero($plain);
        if(!is_object($body)||count((array)$body)!==2||($body->sha??null)!==$sha)return null;
        $typed=isset($body->reviewers);
        $items=$typed?$body->reviewers:($body->names??null);
        if(!is_array($items)||count($items)!==4)return null;
        $out=[];
        foreach($items as $item){
            if($typed){
                if(!is_object($item)||count((array)$item)!==2||!in_array($item->role??null,['manager','admin'],true))return null;
                if(is_int($item->id??null)&&$item->id>0){
                    $out[]=(array)$item;
                    continue;
                }
            }
            $name=$typed?($item->name??null):$item;
            if(!is_string($name)||trim($name)===''||!preg_match('/\A[^\p{C}]{1,191}\z/u',$name))return null;
            $out[]=$typed?(array)$item:$name;
        }
        return $typed||count(array_unique($out))===4?$out:null;
    }
}

if(realpath((string)($_SERVER['SCRIPT_FILENAME']??''))===__FILE__){
    ini_set('display_errors','0');
    ini_set('log_errors','0');
    $level=ob_get_level();
    ob_start();
    try {$result=GhostReviewTeamSetup::cli($argv);}
    catch(Throwable $ignored){$result=['ok'=>false,'state'=>'setup_unavailable'];}
    while(ob_get_level()>$level)ob_end_clean();
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
    exit($result['ok']?0:2);
}

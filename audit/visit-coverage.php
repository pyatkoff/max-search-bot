<?php
declare(strict_types=1);
/** Fixed scope, no input, no event or account identifiers in the result. */
if(PHP_SAPI!=='cli')exit;
ini_set('display_errors','0');ini_set('log_errors','0');error_reporting(0);
const APPLICATION='/var/www/anytoour/data/www/app.anytoour.ru';
const CURRENT_RELEASE='958426eff492d103ead48848656fa7ced90bdd34';
const OBSERVATION='visit-coverage-20261224';
function must(bool $ok):void{if(!$ok)throw new RuntimeException();}
function summaryQuery():string{
    $mysql=true;
    $cast=$mysql?'CHAR':'TEXT';$peer=$mysql?"CONCAT('-',o.external_user_id)":"'-'||o.external_user_id";
        return 'FROM max_channel_conversion_outbox o JOIN conversations c ON c.id=o.conversation_id AND HEX(c.project_key)=HEX(o.project_key) AND HEX(c.channel)=HEX(o.platform)'
            .' JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id AND HEX(cc.project_key)=HEX(c.project_key) AND HEX(cc.channel)=HEX(c.channel)'
            .' JOIN customers cu ON cu.id=c.customer_id'
            ." WHERE o.project_key='anytour' AND o.counter_id='98615635' AND o.transport_target='anytour_modeled_value_v1' AND o.value_contract='semantic_stage_value_25000_v1'"
            ." AND HEX(o.project_key)=HEX('anytour') AND HEX(o.counter_id)=HEX('98615635') AND HEX(o.transport_target)=HEX('anytour_modeled_value_v1') AND HEX(o.value_contract)=HEX('semantic_stage_value_25000_v1')"
            ." AND NOT (COALESCE(o.value_rub,-1)=0 AND COALESCE(HEX(o.state),'')=HEX('failed') AND COALESCE(HEX(o.last_error),'')=HEX('price_loss_reconciled'))"
            ." AND o.platform IN ('max','telegram') AND c.is_test=0 AND NOT ".InternalOwnerDialogueScope::conversationSql('c')
            .' AND HEX(CAST(cc.external_user_id AS '.$cast.'))=HEX(CAST(o.external_user_id AS '.$cast.'))'
            .' AND HEX(CAST(cc.external_chat_id AS '.$cast.'))=HEX(CAST(c.external_chat_id AS '.$cast.'))'
            ." AND HEX(CAST(c.external_chat_id AS ".$cast."))=HEX(CAST(CASE WHEN o.platform='max' THEN ".$peer.' ELSE o.external_user_id END AS '.$cast.'))';
}
function readScope():array{
    $p=ConversationDb::connection();
    must($p->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'&&!$p->inTransaction());
    $p->exec('SET SESSION TRANSACTION READ ONLY');
    $p->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $p->beginTransaction();
    try{
        ProjectAccessService::initializeReadOnly();
        $q=$p->prepare('SELECT o.platform,o.external_user_id,o.conversation_id,o.event_unix,o.client_id,o.tracker_record_id,'
            .'o.tracker_observed_unix,o.identity_source_key,o.last_error,o.attempts,o.upload_id,o.claimed_at_unix '
            .summaryQuery()." AND HEX(o.platform)=HEX('max') AND o.event_unix>=? AND o.event_unix<?"
            ." AND o.state='ready' AND o.client_id IS NOT NULL AND o.client_id<>'' ORDER BY o.id LIMIT 8");
        $from=strtotime('2026-12-23 00:00:00 +0300');
        $q->execute([$from,$from+86400]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
        must(count($rows)===7&&count(array_unique(array_column($rows,'conversation_id')))===6);
        foreach($rows as$r)must($r['platform']==='max'&&$r['identity_source_key']==='max_tracker'
            &&MaxTrackerLookupProtocol::id((string)$r['external_user_id'])&&MaxTrackerLookupProtocol::id((string)$r['client_id'],40)
            &&MaxTrackerLookupProtocol::id((string)$r['tracker_record_id'])&&(int)$r['tracker_observed_unix']>=946684800
            &&(int)$r['tracker_observed_unix']<=(int)$r['event_unix']&&(int)$r['event_unix']>=$from&&(int)$r['event_unix']<$from+86400
            &&empty($r['upload_id'])&&$r['claimed_at_unix']===null&&(int)$r['attempts']===0);
        return $rows;
    }finally{must($p->rollBack());}
}
// No goal requirement. Fixed path filter, no requested URL, parameter, or person dimensions other than the exact grouping key.
function pathReport(array $ids,int $start,int $now,string $path,float $deadline):array{
    must(in_array($path,['','/new/max2/','/new/max/'],true)&&count($ids)>0&&count($ids)<=7);
    $tests=[];$out=[];
    foreach($ids as$id){
        must(MaxTrackerLookupProtocol::id($id,40));
        $tests[]="ym:s:clientID=='".$id."'";$out[$id]=[];
    }
    $filter='('.implode(' OR ',$tests).')'.($path===''?'':" AND ym:s:startURL=@'".$path."'");
    $from=gmdate('Y-m-d',$start);$to=gmdate('Y-m-d',$now+10800);
    $params=['ids'=>'98615635','date1'=>$from,'date2'=>$to,'timezone'=>'+03:00','metrics'=>'ym:s:visits',
        'dimensions'=>'ym:s:clientID,ym:s:dateTime','filters'=>$filter,'accuracy'=>'full','limit'=>501];
    $ch=curl_init('https://api-metrika.yandex.net/stat/v1/data?'.http_build_query($params,'','&',PHP_QUERY_RFC3986));
    $body='';$remaining=(int)($deadline-microtime(true));must($remaining>=2&&$ch!==false);
    must(curl_setopt_array($ch,[CURLOPT_HTTPGET=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>min(16,$remaining),
        CURLOPT_HTTPHEADER=>['Authorization: OAuth '.METRIKA_OAUTH_TOKEN,'Accept: application/json'],
        CURLOPT_WRITEFUNCTION=>static function($ch,string $s)use(&$body):int{
            if(strlen($body)+strlen($s)>524288)return 0;$body.=$s;return strlen($s);
        }]));
    must(curl_exec($ch)===true&&curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===200);
    $data=json_decode($body,true,30,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
    $q=$data['query'];
    must(array_map('strval',$q['ids'])===['98615635']&&$q['metrics']===['ym:s:visits']&&$q['dimensions']===['ym:s:clientID','ym:s:dateTime']
        &&$q['filters']===$filter&&$q['date1']===$from&&$q['date2']===$to&&($q['timezone']??'+03:00')==='+03:00'
        &&$data['sampled']===false&&count($data['data'])<501&&count($data['data'])===$data['total_rows']);
    $sum=0;
    foreach($data['data']as$row){
        $id=(string)($row['dimensions'][0]['name']??$row['dimensions'][0]['id']??'');
        $day=$row['dimensions'][1]['name'];$at=strtotime($day.' +0300');$n=$row['metrics'][0];
        must(isset($out[$id])&&is_int($at)&&gmdate('Y-m-d H:i:s',$at+10800)===$day&&$at<=$now
            &&is_numeric($n)&&$n==(int)$n&&$n>0&&$n<=100000);
        $out[$id][$at]=(int)$n;$sum+=$n;
    }
    must($sum==$data['totals'][0]);return $out;
}
function campaignTime(int $time):string{
    if($time<strtotime('2026-12-21T01:09:39Z'))return 'before';
    return $time<strtotime('2026-12-23T19:57:12Z')?'during':'after';
}
function dayAge(int $event,?int $at):?int{
    return $at===null?null:min(9999,max(0,intdiv($event-$at,86400)));
}
function times(array $report):?array{
    if(($report['status']??null)!=='ok')return null;
    $result=[];foreach($report['visits'] as $v)$result[strtotime($v['started_at'])]=$v['visits'];
    return $result;
}
function detail(?array $hits,int $at,int $event):?array{
    if($hits===null)return null;
    $prior=array_filter(array_keys($hits),static fn($t)=>$t<=$event);
    $last=$prior?max($prior):null;
    $close=array_filter(array_keys($hits),static fn($t)=>abs($t-$at)<=600);
    return ['before'=>count($prior),'after'=>count($hits)-count($prior),'near_source'=>(bool)$close,'age'=>dayAge($event,$last),
        'last_period'=>$last===null?null:campaignTime($last)];
}
function collectEvidence(array $rows,object $tracker,object $client,int $now,float $deadline,callable $query):array{
    $unique=static fn(string $k):array=>array_values(array_unique(array_map('strval',array_column($rows,$k))));
    $users=$unique('external_user_id');$ids=$unique('client_id');
    $out=['rows'=>count($rows),'users'=>count($users),'distinct_clients'=>count($ids),'cases'=>[]];
    try{$current=$tracker->lookup('98615635',$users);}catch(Throwable $e){$current=null;}
    $batches=[];$events=[];
    foreach($rows as$r)$events[]=['client_id'=>(string)$r['client_id'],'event_unix'=>(int)$r['event_unix']];
    foreach(array_chunk($events,6)as$group){
        try{
            $batch=$client->modeledAttributionVisitsBatch($group,$now);
            foreach($batch['reports']as$item)$batches[$item['client_id']]=$item['report'];
        }catch(Throwable $ignored){}
    }
    $first=max($now-365*86400,min((int)min(array_column($rows,'tracker_observed_unix'))-86400,$now-30*86400));
    $out['history_days']=intdiv($now-$first,86400);$history=[];
    foreach(['all'=>'','max2'=>'/new/max2/','max'=>'/new/max/']as$key=>$path){
        try{$history[$key]=$query($ids,$first,$now,$path,$deadline);}catch(Throwable $e){$history[$key]=null;}
        $out['reports'][$key]=$history[$key]!==null;
    }
    if($history['all']===null)foreach($ids as$id){
        try{$history['all'][$id]=times($client->modeledClientVisits($id,$first,$now));}catch(Throwable $ignored){}
    }
    $single=[];
    foreach($rows as$r){
        $cid=(string)$r['client_id'];$user=(string)$r['external_user_id'];$event=(int)$r['event_unix'];$source=(int)$r['tracker_observed_unix'];
        $cur=$current[$user]??null;
        $relation=$current===null?'unavailable':($cur===null?'absent':(($cur['client_id']??'')!==$cid?'different_client':
            (($cur['record_id']??'')===(string)$r['tracker_record_id']&&($cur['observed_at_unix']??null)===$source?'exact':'same_client')));
        $report=$batches[$cid]??[];
        $window=ModeledConversionAttributionWindow::assess($report,$event,$now);
        if(!array_key_exists($cid,$single)){
            try{$single[$cid]=$client->modeledAttributionVisits($cid,$event,$now);}catch(Throwable $ignored){$single[$cid]=[];}
        }
        $out['cases'][]=[
            'group'=>array_search($user,$users,true)+1,'client_group'=>array_search($cid,$ids,true)+1,
            'stored'=>match($r['last_error']){'metrika_no_prior_visit'=>'missing','metrika_visit_window'=>'old','metrika_visit_unverified'=>'unverified',default=>'other'},
            'source_age'=>dayAge($event,$source),'source_period'=>campaignTime($source),'covered'=>$source>=$first,
            'tracker'=>$relation,'batch'=>$window['reason'],'recent'=>detail(times($report),$source,$event),
            'separate'=>ModeledConversionAttributionWindow::assess($single[$cid],$event,$now)['reason'],
            'history'=>detail($history['all'][$cid]??null,$source,$event),
            'max2'=>detail($history['max2'][$cid]??null,$source,$event),'max'=>detail($history['max'][$cid]??null,$source,$event)];
    }
    return $out;
}
$level=ob_get_level();ob_start(static fn($s)=>'');$phase='source';
$envelope=['task_id'=>OBSERVATION,'status'=>'READ_FAILED','server_writes'=>false,'advertising_writes'=>false,
    'database_writes'=>false,'token_exported'=>false];
try{
    must(getcwd()===APPLICATION&&realpath(APPLICATION)===APPLICATION);
    require_once APPLICATION.'/tools/max2_common_value_state_v2.php';
    must(Max2CommonValueStateCliV2::installedHead(APPLICATION)===CURRENT_RELEASE);
    $phase='config';
    require APPLICATION.'/config.php';
    foreach(['ProjectAccessService','InternalOwnerDialogueScope','MetrikaOfflineClient','MaxTrackerLookupClient']as$service)
        require_once APPLICATION.'/services/'.$service.'.php';
    must(ProjectConfig::projectId()==='anytour'&&(string)METRIKA_COUNTER_ID==='98615635'&&(string)METRIKA_OAUTH_TOKEN!=='');
    $phase='scope';
    $rows=readScope();
    $phase='evidence';$deadline=microtime(true)+132;
    $data=collectEvidence($rows,new MaxTrackerLookupClient(),new MetrikaOfflineClient('98615635',(string)METRIKA_OAUTH_TOKEN,null,$deadline),time(),$deadline,'pathReport');
    $phase='verify';
    must(Max2CommonValueStateCliV2::installedHead(APPLICATION)===CURRENT_RELEASE&&$rows===readScope());
    $envelope+=['summary'=>$data,'checked_at'=>gmdate('c')];$envelope['status']='COLLECTED';
}catch(Throwable $e){$envelope['stage']=$phase;}
while(ob_get_level()>$level)ob_end_clean();
echo json_encode($envelope,JSON_THROW_ON_ERROR)."\n";

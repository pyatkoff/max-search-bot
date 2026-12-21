<?php
declare(strict_types=1);
/** Canonical V1 scope. One bounded read, grouped technical counters only. */
function groupedFailureState(PDO $pdo,int $now): array
{
    if($pdo->inTransaction())throw new RuntimeException('SHADOW_TRANSACTION');
    $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if($driver==='mysql')$pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    elseif($driver==='sqlite')$pdo->exec('PRAGMA query_only=ON');
    else throw new RuntimeException('SHADOW_DRIVER');
    $sql="SELECT /*+ MAX_EXECUTION_TIME(1800) */
        FLOOR((o.event_unix+10800)/86400) AS moscow_day,
        CASE WHEN HEX(o.platform)=HEX('max') THEN 1 WHEN HEX(o.platform)=HEX('telegram') THEN 2 ELSE 0 END AS channel_code,
        CASE WHEN HEX(o.last_error)=HEX('api_row_rejected') THEN 1 WHEN HEX(o.last_error)=HEX('api_rejected') THEN 2
             WHEN HEX(o.last_error)=HEX('scope_unavailable') THEN 3 ELSE 0 END AS reason_code,
        CASE WHEN HEX(o.upload_status)=HEX('PROCESSED') THEN 1 WHEN COALESCE(HEX(o.upload_status),'')='' THEN 2
             WHEN HEX(o.upload_status)=HEX('LINKAGE_FAILURE') THEN 3 ELSE 0 END AS status_code,
        CASE WHEN o.value_origin IS NULL THEN 1 WHEN o.value_origin IN ('owner_day_review_v1','owner_fortnight_review_v1') THEN 2 ELSE 0 END AS source_code,
        COUNT(*) AS events, SUM(o.value_rub) AS value_rub,
        SUM(CASE WHEN o.claimed_at_unix IS NOT NULL THEN 1 ELSE 0 END) AS claimed,
        SUM(CASE WHEN o.attempts>0 THEN 1 ELSE 0 END) AS attempted,
        SUM(CASE WHEN COALESCE(HEX(o.upload_id),'')<>'' THEN 1 ELSE 0 END) AS receipts,
        SUM(CASE WHEN o.value_api_accepted_at_unix IS NOT NULL THEN 1 ELSE 0 END) AS acceptance_clocks,
        SUM(CASE WHEN o.value_processed_at_unix IS NOT NULL THEN 1 ELSE 0 END) AS processing_clocks,
        SUM(CASE WHEN COALESCE(HEX(o.client_id),'')<>'' THEN 1 ELSE 0 END) AS identified,
        SUM(CASE WHEN o.event_unix<".($now-21*86400)." THEN 1 ELSE 0 END) AS older_21_days,
        SUM(CASE WHEN (o.platform='max' AND HEX(o.identity_source_key)=HEX('max_tracker'))
            OR (o.platform='telegram' AND HEX(o.identity_source_key)=HEX('tgmini')) THEN 1 ELSE 0 END) AS ordinary_source,
        SUM(CASE WHEN o.value_profile_id IS NOT NULL THEN 1 ELSE 0 END) AS profile_backed "
        .ModeledConversionDeliveryRegistry::sourceSql($driver==='mysql')
        ." AND HEX(o.counter_id)=HEX('98615635') AND HEX(o.state)=HEX('failed')
          GROUP BY 1,2,3,4,5 ORDER BY 1,2,3,4,5 LIMIT 17";
    $rows=[];$count=0;
    $keys=['moscow_day','channel_code','reason_code','status_code','source_code','events','value_rub',
        'claimed','attempted','receipts','acceptance_clocks','processing_clocks','identified','older_21_days','ordinary_source','profile_backed'];
    if(!$pdo->beginTransaction())throw new RuntimeException('SHADOW_BEGIN');
    try{
        $query=$pdo->query($sql);
        while($r=$query->fetch(PDO::FETCH_ASSOC)){
            if(array_keys($r)!==$keys)throw new RuntimeException('SHADOW_SCHEMA');
            foreach($r as $k=>$v){
                if(!is_numeric($v)||(float)$v!==(float)(int)$v||$v<0||$v>1600000)throw new RuntimeException('SHADOW_AGGREGATE');
                $r[$k]=(int)$v;
            }
            if($r['events']<1||$r['moscow_day']<10957||$r['moscow_day']>intdiv($now+10800,86400))throw new RuntimeException('SHADOW_CLOCK');
            $count+=$r['events'];
            if($count>16)throw new RuntimeException('SHADOW_LIMIT');
            $rows[]=$r;
        }
        $query->closeCursor();
    } finally {
        if(!$pdo->inTransaction()||!$pdo->rollBack())throw new RuntimeException('SHADOW_ROLLBACK');
    }
    return ['at'=>$now,'groups'=>$rows,'diagnostics'=>['read_only_transaction_rolled_back'=>true,'provider_requests'=>0]];
}
function inspectOnce():array
{
    $root='/var/www/anytoour/data/www/app.anytoour.ru';
    if(PHP_SAPI!=='cli')throw new RuntimeException('SHADOW_CLI_REQUIRED');
    require_once $root.'/config.php';
    require_once $root.'/services/ProjectAccessService.php';
    require_once $root.'/services/ModeledConversionDeliveryRegistry.php';
    if(ProjectConfig::projectId()!=='anytour'||!defined('METRIKA_COUNTER_ID')
        ||(string)METRIKA_COUNTER_ID!=='98615635')throw new RuntimeException('SEARCH_PROJECT');
    ProjectAccessService::initializeReadOnly();
    return groupedFailureState(ConversationDb::connection(),time());
}
function sealObservation(array $object,string $scope,string $public):string
{
    $bytes=gzencode(json_encode($object,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),4);
    if($bytes===false||strlen($bytes)>33554432) throw new RuntimeException('SHADOW_SIZE');
    $key=random_bytes(32); $iv=random_bytes(12);
    $cipher=openssl_encrypt($bytes,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,$scope,16);
    if($cipher===false||!openssl_public_encrypt($key,$wrapped,$public,OPENSSL_PKCS1_OAEP_PADDING)) throw new RuntimeException('SHADOW_SEAL');
    return json_encode(['context'=>$scope,'key'=>base64_encode($wrapped),'iv'=>base64_encode($iv),
        'data'=>base64_encode($cipher.$tag)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
}
function observeOnce():string
{
    $scope='__LINKED_CONTEXT__';
    $public=base64_decode('LS0tLS1CRUdJTiBQVUJMSUMgS0VZLS0tLS0KTUlJQm9qQU5CZ2txaGtpRzl3MEJBUUVGQUFPQ0FZOEFNSUlCaWdLQ0FZRUEyb20xVWN0bmwyYmtvQWsrMnJQYgpaMDZlbGpMbUZLSXFsZ3kyNTV1U2VTZjh3ckRaeGFSd3lCUktKOTdxRE9wUzhEUnkydFNxTTA3UmE0NldvSmxpCkJYbkFSMUwxTzNaeEU0MmR5VXlFMFJidWRwNVNlc2ZPL0tpaEQ1NUtYTzMvU3JiSHM1T240WGQzZmVQVmt3ZEsKZ2hWaEJwc1FUVGxwcy9FSVJ2K1I2b2kyaTE3VDhMQjJSM08yNFFrbVQzUS91YWh0V2o1RmJJT0Q4ZDVYeUFpdQpqZmkxZVd4T3h1S2lBWTVPYzhYdFAxYWJKbnNwNkxkSEhWT091SXcvQjBmb1ROUmVQSGpIVUlONUF6N3d0bVFNCjNIZGRONUt3WXo4QS9UdjdvdEJ1aVdrVzFIOVRqU1dsdWx6d1c4eE1GcGh2ZFdEVzZpcWpCclRuSXkvbGZHMW4KNi9ZT0xHTGdsV3VoSFZJcWpsZVNQU0RKcGg0NUJwUWZ6Q29lUWZtQ09WL1hQakdzUnRmVHRKUjc5MU5xR2hFMQpxbzZyQVpac2I1V09NTUpDRy9JaTI0bTVIclhTZGhsV2p4SklEbllkVWdtdG9Pb1JLM1lTaXZGdnlRaC9xRlBOClkzUThnd0dMS09qRmpJQmlrLzdHbGhjcWhzRVREUFhtVjl0MVFkUFFuZzczQWdNQkFBRT0KLS0tLS1FTkQgUFVCTElDIEtFWS0tLS0tCg==',true);

    $payload=['v'=>1,'source'=>'search','ok'=>false];
    try{
       if(PHP_SAPI!=='cli'||time()<=1797865200||time()>=1797886800)throw new RuntimeException('SHADOW_WINDOW');

       $result=inspectOnce();
       if(($result['diagnostics']['read_only_transaction_rolled_back']??false)!==true)throw new RuntimeException('SHADOW_READ_ONLY_REQUIRED');
       if(strlen(json_encode($result,JSON_THROW_ON_ERROR))>8192)throw new RuntimeException('SHADOW_SIZE');
       $payload['result']=$result;
       $payload['ok']=true;
    } catch(Throwable $e) {
        $payload['reason']=$e instanceof PDOException?'SHADOW_QUERY':'SHADOW_INPUT_FAILED';
    }
    return sealObservation($payload,$scope,$public);
}
ini_set('display_errors','0');ini_set('log_errors','0');error_reporting(0);
ob_start();
try { $sealed=observeOnce(); } catch(Throwable $ignored){$sealed='';}
while(ob_get_level()>0) ob_end_clean();
if(!$sealed) exit(8);
echo $sealed;

<?php
declare(strict_types=1);
/* Private MAX2 chat totals. Event and inquiry windows are separate cohorts. */
function max2ChatFunnel(): array {
    $root='/var/www/anytoour/data/www/app.anytoour.ru';
    if (PHP_SAPI!=='cli') throw new RuntimeException('SHADOW_CLI_REQUIRED');
    require_once $root.'/config.php';
    foreach (['ProjectAccessService','InternalOwnerDialogueScope','ConversationRecordClock'] as $name)
        require_once $root.'/services/'.$name.'.php';
    if (ProjectConfig::projectId()!=='anytour'||!defined('METRIKA_COUNTER_ID')
        ||(string)METRIKA_COUNTER_ID!=='98615635') throw new RuntimeException('SEARCH_PROJECT');
    ProjectAccessService::initializeReadOnly();
    return max2ChatTotals(ConversationDb::connection(),intdiv(time(),60)*60);
}

function max2ChatTotals(PDO $pdo,int $until): array {
    $from=1797714000; $day=1797800400; $release=1797833286;
    if ($until<=$release||$until>$day+86400||$until>time()||$pdo->inTransaction()) throw new RuntimeException('SEARCH_INPUT');
    $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver==='mysql') $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    elseif ($driver==='sqlite') $pdo->exec('PRAGMA query_only=ON');
    else throw new RuntimeException('SEARCH_DRIVER');
    $limits=['d20'=>[$from,$day],'d21'=>[$day,$until],'post305'=>[$release,$until]];
    $a=[];$unique=[];$starts=[];$start=hrtime(true);
    foreach ($limits as $k=>[$lo,$hi]) {
        $a[$k]=['tagged_post_starts'=>0,'catalog_tag_claims'=>0,'catalog_organic'=>0,'tagged_chats'=>0,
            'exact_v2_inquiries'=>0,'catalog_v2_inquiries'=>0,'same_period_tagged_post_inquiries'=>0,
            'initial_kopeks'=>0,'deltas'=>0,'delta_kopeks'=>0,'processed'=>0,'processed_kopeks'=>0,
            'accepted'=>0,'unknown'=>0,'failed'=>0,'unverified_accounts'=>0];
    }
    $scope=" JOIN conversations c ON c.id=t.conversation_id
            JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
              AND cc.channel=c.channel AND cc.project_key=c.project_key ";
    $valid="c.project_key='anytour' AND c.channel='max' AND c.is_test=0 AND NOT ".InternalOwnerDialogueScope::conversationSql('c');
    $q=function(string $sql,array $args=[])use($pdo,$start):Generator{
        $st=$pdo->prepare('SELECT /*+ MAX_EXECUTION_TIME(2000) */ '.$sql.' LIMIT 5001');
        $st->execute($args);$n=0;
        while ($r=$st->fetch(PDO::FETCH_ASSOC)) {
            if (++$n>5000||hrtime(true)-$start>20000000000) throw new RuntimeException('SEARCH_LIMIT');
            yield $r;
        }
        $st->closeCursor();
    };
    $peer=function(array $r):bool{
        return preg_match('/^[1-9][0-9]{0,19}$/D',(string)$r['actor'])===1
               && $r['chat']==='-'.$r['actor']&&$r['chat']===$r['peer'];
    };
    $hdr='c.id AS convo,cc.external_user_id AS actor,c.external_chat_id AS chat,cc.external_chat_id AS peer,';
    $unverified=0;
    $pdo->beginTransaction();
    try {
        $sql=$hdr."t.actor_id,t.payload_json FROM conversation_events t $scope
           WHERE $valid AND t.event_type='max2_hotel_entry_observed' AND t.actor_type='system'";
        $tags=[];
        foreach ($q($sql) as $r) {
            $ts=ConversationRecordClock::read($r['payload_json']);
            if (!$ts) {++$unverified;continue;}
            if ($ts<$from||$ts>=$until) continue;
            $e=json_decode($r['payload_json'],true,8);
            if (!$peer($r)||($e['version']??0)!==1||!preg_match('/^[a-f0-9]{64}$/D',(string)($e['tag_sha256']??''))
                ||!preg_match('/^max2-entry:([1-9][0-9]{0,19})$/D',(string)$r['actor_id'],$m)) {++$unverified;continue;}
            if (isset($tags[$e['tag_sha256']])||isset($starts[$m[1]])) throw new RuntimeException('SEARCH_DUPLICATE_TAG');
            $tags[$e['tag_sha256']]=true;$starts[$m[1]]=[$r['convo'],$ts];
        }
        $checks=[];
        foreach (array_chunk(array_keys($starts),64) as $ids) {
            $slots=implode(',',array_fill(0,count($ids),'?'));
            foreach($q("id,conversation_id,publication_id,version_id FROM post_entries
               WHERE availability_reason='' AND publication_id IS NOT NULL AND version_id IS NOT NULL AND id IN ($slots)",$ids) as $r){
                [$id,$ts]=$starts[$r['id']];
                if ((string)$id!==(string)$r['conversation_id']) continue;
                $checks[$r['id']]=[$id,$ts,$r['publication_id'],$r['version_id']];
                foreach ($limits as $k=>[$lo,$hi]) if($ts>=$lo&&$ts<$hi) {
                    ++$a[$k]['tagged_post_starts'];$unique[$k][$id]=true;
                }
            }
        }
        $unverified+=count($starts)-count($checks);
        $sql=$hdr."t.click_digest,t.created_at FROM max2_catalog_entries t $scope WHERE $valid
           AND t.customer_channel_id=cc.id AND t.external_user_id=cc.external_user_id AND t.created_at>=? AND t.created_at<?";
        foreach ($q($sql,[gmdate('Y-m-d H:i:s',$from),gmdate('Y-m-d H:i:s',$until)]) as $r) {
            $ts=strtotime($r['created_at'].' UTC');
            if (!$ts||!$peer($r)||($r['click_digest']!==null&&!preg_match('/^[a-f0-9]{64}$/D',$r['click_digest']))) {++$unverified;continue;}
            foreach ($limits as $k=>[$lo,$hi]) if($ts>=$lo&&$ts<$hi) {
                if ($r['click_digest']===null) ++$a[$k]['catalog_organic'];
                else {++$a[$k]['catalog_tag_claims']; $unique[$k][$r['convo']]=true;}
            }
        }
        $accounts=[];
        $sql=$hdr."t.id,t.entry_id,t.publication_id,t.version_id,t.offer_id,t.inquiry_recorded_at_unix AS ts,
           t.initial_common_kopeks,m.sender_id,CASE WHEN LENGTH(m.metadata_json)<=131072 THEN m.metadata_json END AS meta
           FROM max2_common_value_accounts_v2 t $scope LEFT JOIN messages m ON m.conversation_id=c.id AND m.channel=c.channel
            AND m.id=t.inquiry_native_message_id AND m.direction='inbound' AND m.sender_type='customer'
           WHERE $valid AND t.project_key='anytour' AND t.platform='max' AND t.customer_key=c.customer_id
            AND t.counter_id=98615635 AND t.goal_id=687941321 AND t.target='anytour_modeled_value_v2_max2'
            AND t.binding_kind='UNIQUE_OBSERVED_MAX2' AND t.tracker_record_id IS NOT NULL AND t.immutable_tuple_sha256 IS NOT NULL
            AND t.inquiry_recorded_at_unix>=? AND t.inquiry_recorded_at_unix<? AND t.created_at_unix>=t.inquiry_recorded_at_unix
            AND t.created_at_unix<?";
        foreach ($q($sql,[$from,$until,$until]) as $r) {
            $ts=(int)$r['ts'];
            foreach ($limits as $k=>[$lo,$hi]) if($ts>=$lo&&$ts<$hi) {
                if (!$peer($r)||(string)$r['sender_id']!==(string)$r['actor']||ConversationRecordClock::read($r['meta'])!==$ts
                    ||!preg_match('/^max_[1-9][0-9]{0,18}$/D',(string)$r['offer_id'])) {++$a[$k]['unverified_accounts'];continue;}
                $accounts[$r['id']][]=$k;
                ++$a[$k]['exact_v2_inquiries'];$a[$k]['initial_kopeks']+=(int)$r['initial_common_kopeks'];
                if ($r['entry_id']===null&&$r['publication_id']===null&&$r['version_id']===null) ++$a[$k]['catalog_v2_inquiries'];
                $match=$checks[$r['entry_id']]??null;
                if ($match&&(string)$match[0]===(string)$r['convo']&&$match[1]>=$lo&&$match[1]<=$ts
                    &&(string)$match[2]===(string)$r['publication_id']&&(string)$match[3]===(string)$r['version_id'])
                    ++$a[$k]['same_period_tagged_post_inquiries'];
            }
        }
        foreach(array_chunk(array_keys($accounts),64) as $ids){
            $slots=implode(',',array_fill(0,count($ids),'?'));
            foreach($q("account_id,delta_kopeks,delivery_state,accepted_at_unix,processed_at_unix,provider_status,
              source_quantity,line_quantity,CASE WHEN upload_id IS NULL THEN 0 ELSE 1 END AS uploaded
              FROM max2_common_value_events_v2 WHERE account_id IN ($slots) AND counter_id=98615635 AND goal_id=687941321
              AND target='anytour_modeled_value_v2_max2' AND delta_kopeks>0 AND created_at_unix<?",[...$ids,$until]) as $r){
                foreach($accounts[$r['account_id']] as $k){
                    ++$a[$k]['deltas'];$a[$k]['delta_kopeks']+=(int)$r['delta_kopeks'];
                    if($r['accepted_at_unix']&&(int)$r['accepted_at_unix']<$until&&$r['uploaded']) ++$a[$k]['accepted'];
                    if(in_array($r['delivery_state'],['unknown','failed'],true)) ++$a[$k][$r['delivery_state']];
                    if($r['delivery_state']==='processed'&&$r['uploaded']&&$r['processed_at_unix']&&(int)$r['processed_at_unix']<$until
                       &&$r['provider_status']==='PROCESSED'&&(int)$r['line_quantity']===1&&(int)$r['source_quantity']===1){
                         ++$a[$k]['processed'];$a[$k]['processed_kopeks']+=(int)$r['delta_kopeks'];
                    }
                }
            }
        }
    } finally {
        if (!$pdo->inTransaction()||!$pdo->rollBack()) throw new RuntimeException('SEARCH_ROLLBACK');
    }
    foreach ($limits as $k=>$_) $a[$k]['tagged_chats']=count($unique[$k]??[]);
    return ['periods'=>$a,'windows'=>$limits,'unverified_start_rows'=> $unverified,
        'diagnostics'=>['read_only_transaction_rolled_back'=>true,'campaign_available'=>false,'visit_verified'=>false]];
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
    $public=base64_decode('LS0tLS1CRUdJTiBQVUJMSUMgS0VZLS0tLS0KTUlJQm9qQU5CZ2txaGtpRzl3MEJBUUVGQUFPQ0FZOEFNSUlCaWdLQ0FZRUF0K1l5WitzQTNvei9sQXg4UW9MbgpRbFcyTndvVEE5Qy82TytjbnhyVHloOElqYjZQZkpRODh5OThweDF5NmNpcmNYK1kzUGUxZ0dqYUZXZG9DUFRnClJ5VEpIYVZjZVBwYzVDZVphUFNyWSt4U3R0MHhvM2RkNkJJMldVeUVKYlNJM212dFR0RnRIZk1CaFhZSzVuaEgKWld0b0xUM2RaRTFyYTVLcTJqT0tsN0hnVjl4ZmZ2aCswcUwzeWJRZGVUWWtHRHVtZUhqNnBidERTVU05Yk5OdQpUckVsQlpmb09GbVlPK1k3TXZ1TzIzaHhXSmhxdThOd3pFdDA1empEcFZYZm15MHpjcWFNZ21lUDZORWt6eDVWCmM1S29KSGJJYWJ5Zk0rNzlOSGJxaHpodC9JZG9nT0hSOVNQakNuaFpYamZpWVRrazYrUEtGRjhveW9reUlMaDUKelZFQUhPZXRxanJVKzg1dFN1T3A4dVRCMVRuL1Y5cVM0Vmt3a0pmL3VBOG92ak9Kcy8xWUc4QjZjZU5lR21PTwpUREpWQ1N4anI1TlNwd0NuTDZzaThqVUNzL2ZXMjFIY3grdlBvSUFmNjhFd0x4RStyODNxUmtnYnFmRDRqTm05CjZCenZTbTk2S0xGZ09CdEtwSEYvVDBlcGlGUnBrVjFtSjYrdGpiTmtiTFBQQWdNQkFBRT0KLS0tLS1FTkQgUFVCTElDIEtFWS0tLS0tCg==',true);

    $payload=['v'=>1,'source'=>'search','ok'=>false];
    try{
       if(PHP_SAPI!=='cli'||time()<=1797833286||time()>=1797886800)throw new RuntimeException('SHADOW_WINDOW');
       $result=max2ChatFunnel();
       if(($result['diagnostics']['read_only_transaction_rolled_back']??false)!==true)throw new RuntimeException('SHADOW_READ_ONLY_REQUIRED');
       foreach($result['periods'] as $name=>$period){
          if(!in_array($name,['d20','d21','post305'],true))throw new RuntimeException('SHADOW_FILTER');
          $values=json_decode(json_encode($period,JSON_THROW_ON_ERROR),true,20,JSON_THROW_ON_ERROR); array_walk_recursive($values,static function($v,$k){
            if(!is_int($v)||$v<0||$v>10000000000||!is_string($k)||!preg_match('/^[a-z0-9_]{1,48}$/D',$k))
                throw new RuntimeException('SHADOW_REDACTION');
          });
       }
       if(strlen(json_encode($result,JSON_THROW_ON_ERROR))>60000)throw new RuntimeException('SHADOW_SIZE');
       $payload['result']=$result;
       $payload['ok']=true;
    } catch(Throwable $e) {
        $reason=$e->getMessage();
        $payload['reason']=preg_match('/\A(?:MAX2|SEARCH|SHADOW|SETTINGS|SOURCE)_[A-Z0-9_]{1,60}\z/D',$reason)?$reason:'SHADOW_INPUT_FAILED';
        if($e instanceof PDOException) $payload['sqlstate']=substr((string)$e->getCode(),0,5);
        $payload['position']=basename($e->getFile()).'/'.$e->getLine();
        $payload['errorType']=get_class($e);
    }
    return sealObservation($payload,$scope,$public);
}
ini_set('display_errors','0');ini_set('log_errors','0');error_reporting(0);
ob_start();
try { $sealed=observeOnce(); } catch(Throwable $ignored){$sealed='';}
while(ob_get_level()>0) ob_end_clean();
if(!$sealed) exit(8);
echo $sealed;
